<template>
  <div class="text-editor" :class="{ 'text-editor--editable': editable, 'text-editor--script': script }">
    <TextEditorToolbar v-if="editor && editable && toolbar" :editor="editor" class="text-editor_toolbar" @pick-image="pickImage" />
    <!-- Griff links am Block (beim Hovern): Absatz, Liste, Tabelle, Bild … per Drag & Drop verschieben -->
    <DragHandle v-if="editor && editable" :editor="editor" class="text-editor_drag-handle">
      <GripVerticalIcon :size="16" />
    </DragHandle>
    <EditorContent :editor="editor" class="text-editor_content text-content" />
    <!-- Klick unter den Text: neue Zeile am Ende (wie in Notion) -->
    <div v-if="editor && editable" class="text-editor_tail" aria-hidden="true" @mousedown.prevent="appendLine" />
    <input ref="fileInput" type="file" accept="image/jpeg,image/png,image/webp,image/gif" multiple hidden @change="onFilesPicked" />
    <p v-if="uploading" class="text-editor_status">Bild wird hochgeladen…</p>

    <BoardImageStorageModal
      ref="storageModal"
      :storage="storageInfo"
      title="Bilder in Texten"
      subject="Bilder in Text-Seiten"
      @configured="onStorageConfigured"
    />
  </div>
</template>

<script setup>
import { ref, reactive, computed, provide, watch, onBeforeUnmount } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { jumpToOccurrence } from '@utils/textEditor/findInDoc'
import { useEditor, EditorContent } from '@tiptap/vue-3'
import { DragHandle } from '@tiptap/extension-drag-handle-vue-3'
import Collaboration from '@tiptap/extension-collaboration'
import CollaborationCaret from '@tiptap/extension-collaboration-caret'
import { YJS_FIELD } from '@shared/textSchema'
import { GripVerticalIcon } from '@lucide/vue'
import { buildTextExtensions } from '@utils/textEditor/extensions'
import { useTextStore } from '@stores/text'
import TextEditorToolbar from '@components/text/TextEditorToolbar.vue'
import BoardImageStorageModal from '@components/board/BoardImageStorageModal.vue'

/**
 * Ein TipTap-Editor für eine Text-Seite — für alle Seitentypen und alle Modi
 * (auch die reine Ansicht: dann nicht bearbeitbar). Gibt Änderungen als
 * TipTap-JSON über `change` weiter; gespeichert wird in der Seitenansicht.
 */
const props = defineProps({
  page: { type: Object, required: true },
  editable: { type: Boolean, default: false },
  script: { type: Boolean, default: false },
  toolbar: { type: Boolean, default: true },
  placeholder: { type: String, default: undefined },
  // Zusätzliche TipTap-Erweiterungen
  extensions: { type: Array, default: () => [] },
  // Echtzeit: { ydoc, provider, user } — dann kommt der Inhalt aus dem Y.Doc statt aus page.Content
  collab: { type: Object, default: null },
})

const emit = defineEmits(['change', 'ready'])

const store = useTextStore()
const fileInput = ref(null)
const storageModal = ref(null)
const uploading = ref(false)
const docVersion = ref(0)

let lastImageRefresh = 0

// Für die Node-Views (Bilder, Seitenlinks) und das Slash-Menü
const ctx = reactive({
  // Reaktiv (editor.isEditable ist es nicht) — für die Node-Views
  editable: computed(() => props.editable),
  images: computed(() => props.page.Images || {}),
  links: computed(() => props.page.Links || {}),
  pagesById: computed(() => store.byId),
  pickImage,
  refreshImages() {
    // Signierte URLs laufen ab — höchstens einmal pro Minute neu holen
    if (Date.now() - lastImageRefresh < 60000) return
    lastImageRefresh = Date.now()
    store.refreshImages(props.page.ID)
  },
})
provide('textEditorContext', ctx)
provide('textDocVersion', docVersion)

const storageInfo = computed(() => {
  const org = store.organizations.find(o => o.ID === props.page.Organization?.ID)
  return {
    configured: !!org?.HasStorage,
    canManage: !!org?.CanManageStorage,
    organizationId: props.page.Organization?.ID,
    organizationTitle: props.page.Organization?.Title,
  }
})

// Echtzeit: Inhalt im Y.Doc, Cursor der anderen mit Name und Farbe
const collabExtensions = props.collab
  ? [
      Collaboration.configure({ document: props.collab.ydoc, field: YJS_FIELD }),
      CollaborationCaret.configure({
        provider: props.collab.provider,
        user: { name: props.collab.user.name, color: props.collab.user.color },
      }),
    ]
  : []

const editor = useEditor({
  content: props.collab ? undefined : props.page.Content,
  editable: props.editable,
  extensions: buildTextExtensions({
    ctx,
    pages: () => store.pages.filter(p => p.ID !== props.page.ID),
    script: props.script,
    placeholder: props.placeholder,
    collaboration: !!props.collab,
    extra: [...collabExtensions, ...props.extensions],
  }),
  editorProps: {
    handlePaste: (_view, event) => handleFiles(event.clipboardData?.files),
    handleDrop: (_view, event, _slice, moved) => !moved && handleFiles(event.dataTransfer?.files),
  },
  onCreate: ({ editor }) => emit('ready', editor),
  onUpdate: ({ editor }) => {
    docVersion.value++
    emit('change', editor.getJSON())
  },
})

watch(() => props.editable, value => editor.value?.setEditable(value, false))

// ── Fundstelle aus der Suche anspringen (?find=begriff&n=vorkommen) ─────
// Bei Echtzeit-Seiten kommt der Inhalt erst nach dem Verbinden — daher ein paar Versuche.
const route = useRoute()
const router = useRouter()
let findTimer = null

function tryJump(attempt = 0) {
  const term = route.query.find
  if (!term || !editor.value) return
  if (jumpToOccurrence(editor.value, String(term), Number(route.query.n) || 0) || attempt >= 24) {
    const { find: _f, n: _n, ...rest } = route.query
    router.replace({ query: rest })
    return
  }
  findTimer = setTimeout(() => tryJump(attempt + 1), 250)
}

watch(() => [route.query.find, route.query.n, !!editor.value], () => {
  clearTimeout(findTimer)
  if (route.query.find && editor.value) findTimer = setTimeout(() => tryJump(), 150)
}, { immediate: true })

onBeforeUnmount(() => clearTimeout(findTimer))

/**
 * Klick unter den Text: ist der letzte Block schon ein leerer Absatz, dorthin
 * springen, sonst einen anhängen. So kommt man auch nach einer Tabelle, einem
 * Bild oder einer Hinweisbox wieder in eine normale Zeile.
 */
function appendLine() {
  const instance = editor.value
  if (!instance) return
  const { doc } = instance.state
  const last = doc.lastChild
  if (last && last.type.name === 'paragraph' && last.content.size === 0) {
    instance.chain().focus('end').run()
    return
  }
  instance.chain().insertContentAt(doc.content.size, { type: 'paragraph' }).focus('end').run()
}

function pickImage() {
  fileInput.value?.click()
}

function onFilesPicked(event) {
  handleFiles(event.target.files)
  event.target.value = ''
}

/** Bilder hochladen und an der Cursorposition einfügen; true = Ereignis behandelt */
function handleFiles(fileList) {
  const files = Array.from(fileList || []).filter(f => /^image\/(jpeg|png|webp|gif)$/.test(f.type))
  if (!files.length || !props.editable) return false
  uploadAll(files)
  return true
}

async function uploadAll(files) {
  uploading.value = true
  try {
    for (const file of files) {
      const response = await store.uploadImage(props.page.ID, file)
      if (response?.needsStorage) {
        storageModal.value?.open()
        return
      }
      if (!response?.success) {
        alert('Fehler: ' + (response?.error || 'Bild konnte nicht hochgeladen werden.'))
        return
      }
      editor.value?.chain().focus().insertTextImage({ imageId: response.data.image.id }).run()
    }
  } finally {
    uploading.value = false
  }
}

function onStorageConfigured() {
  store.fetchIndex(store.organizationId)
}

/** Inhalt von außen ersetzen (z.B. nach "Neu laden" bei einem Konflikt) */
function setContent(doc) {
  editor.value?.commands.setContent(doc, { emitUpdate: false })
  docVersion.value++
}

onBeforeUnmount(() => storageModal.value?.close())

defineExpose({ editor, setContent, docVersion })
</script>
