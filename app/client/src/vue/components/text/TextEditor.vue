<template>
  <div ref="root" class="text-editor" :class="{ 'text-editor--editable': editable, 'text-editor--script': script, 'text-editor--comments': comments?.visible }">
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
    <!-- Kommentieren-Modus: Knopf unter der markierten Stelle -->
    <button
      v-if="commentButton"
      type="button"
      class="text-editor_comment-btn no-print"
      :style="{ top: `${commentButton.top}px`, left: `${commentButton.left}px` }"
      @pointerdown.prevent
      @mousedown.prevent
      @click="commentSelection"
    ><MessageSquarePlusIcon :size="14" /> Kommentieren</button>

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
import { ref, reactive, computed, provide, inject, watch, onMounted, onBeforeUnmount } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { jumpToOccurrence } from '@utils/textEditor/findInDoc'
import { VersionDiffHighlights, versionDiffKey, computeDocDiff } from '@utils/textEditor/versionDiff'
import { CommentHighlights, commentsKey, resolveAll, resolveAnchor, buildTextIndex, anchorFromRange } from '@utils/textEditor/comments'
import { useEditor, EditorContent } from '@tiptap/vue-3'
import { DragHandle } from '@tiptap/extension-drag-handle-vue-3'
import Collaboration from '@tiptap/extension-collaboration'
import CollaborationCaret from '@tiptap/extension-collaboration-caret'
import { YJS_FIELD } from '@shared/textSchema'
import { GripVerticalIcon, MessageSquarePlusIcon } from '@lucide/vue'
import { buildTextExtensions } from '@utils/textEditor/extensions'
import { useTextStore } from '@stores/text'
import TextEditorToolbar from '@components/text/TextEditorToolbar.vue'
import BoardImageStorageModal from '@components/board/BoardImageStorageModal.vue'
import { toast } from '@utils/toast'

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
// Kommentare (von TextPageView bereitgestellt; fehlt bei Seiten ohne Kommentare)
const comments = inject('textComments', null)
// Versionsvorschau: Änderungen gegenüber der Version davor (TextVersionPreview)
const versionDiff = inject('textVersionDiff', null)
const root = ref(null)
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
    extra: [...collabExtensions, ...(comments ? [CommentHighlights] : []), ...(versionDiff ? [VersionDiffHighlights] : []), ...props.extensions],
  }),
  editorProps: {
    handlePaste: (_view, event) => handleFiles(event.clipboardData?.files),
    handleDrop: (_view, event, _slice, moved) => !moved && handleFiles(event.dataTransfer?.files),
    handleDOMEvents: {
      // Klick auf eine kommentierte Stelle öffnet den Kommentar
      click: (_view, event) => {
        const mark = comments?.visible && event.target.closest?.('[data-comment-id]')
        const id = mark && Number(mark.dataset.commentId)
        if (id) comments.setActive(id)
        return false
      },
    },
  },
  onCreate: ({ editor }) => {
    emit('ready', editor)
    refreshComments()
    refreshVersionDiff()
  },
  onUpdate: ({ editor }) => {
    docVersion.value++
    scheduleCommentRefresh()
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

// ── Kommentare: Stellen markieren, anspringen, neue anlegen ────────────
let commentRanges = new Map()
let commentTimer = null

/** Kommentare im aktuellen Text suchen und markieren (bzw. Markierungen entfernen) */
function refreshComments() {
  const instance = editor.value
  if (!comments || !instance || instance.isDestroyed) return
  const doc = instance.state.doc
  commentRanges = comments.visible ? resolveAll(doc, comments.list) : new Map()
  comments.positions = Object.fromEntries([...commentRanges].map(([id, range]) => [id, range.from]))
  const ranges = [...commentRanges].map(([id, range]) => ({ id, ...range }))
  const draft = comments.visible && comments.draft && resolveAnchor(buildTextIndex(doc), {
    Quote: comments.draft.quote, Prefix: comments.draft.prefix, Suffix: comments.draft.suffix,
  })
  if (draft) ranges.push({ id: 'draft', ...draft })
  instance.view.dispatch(instance.state.tr.setMeta(commentsKey, { ranges, activeId: comments.activeId }).setMeta('addToHistory', false))
}

function scheduleCommentRefresh() {
  if (!comments?.visible) return
  clearTimeout(commentTimer)
  commentTimer = setTimeout(refreshComments, 300)
}

if (comments) {
  watch(() => [comments.list, comments.visible, comments.activeId, comments.draft], refreshComments)

  // Aus der Kommentarliste: zur Stelle scrollen
  comments.jump = id => {
    const range = commentRanges.get(id)
    if (!range || !editor.value) return false
    const dom = editor.value.view.domAtPos(range.from)
    const element = dom.node.nodeType === 1 ? dom.node : dom.node.parentElement
    element?.scrollIntoView({ behavior: 'smooth', block: 'center' })
    return true
  }
}

// ── Versionsvorschau: Änderungen markieren ───────────────────────────
let cachedDiff = null

function refreshVersionDiff() {
  const instance = editor.value
  if (!versionDiff || !instance || instance.isDestroyed) return
  if (!cachedDiff && versionDiff.previous) {
    try {
      cachedDiff = computeDocDiff(instance.schema.nodeFromJSON(versionDiff.previous), instance.state.doc)
    } catch {
      // Alte Fassung passt nicht mehr zum Schema: dann ohne Hervorhebung
      cachedDiff = { inserts: [], deletes: [], counts: null }
    }
    versionDiff.counts = cachedDiff.counts
  }
  instance.view.dispatch(instance.state.tr.setMeta(versionDiffKey, versionDiff.enabled ? cachedDiff : null).setMeta('addToHistory', false))
}

if (versionDiff) {
  watch(() => versionDiff.previous, () => {
    cachedDiff = null
    refreshVersionDiff()
  })
  watch(() => versionDiff.enabled, refreshVersionDiff)
}

// Knopf "Kommentieren" unter einer Markierung (geht auch ohne Bearbeiten-Recht,
// daher direkt über die DOM-Auswahl statt über die des Editors)
const commentButton = ref(null)
let selectionRange = null
let selectionFrame = 0
let hideTimer = null

function onSelectionChange() {
  cancelAnimationFrame(selectionFrame)
  selectionFrame = requestAnimationFrame(updateCommentButton)
}

/** Knopf ausblenden — leicht verzögert: auf Touch-Geräten verschwindet die
 * Auswahl beim Tippen auf den Knopf schon vor dessen click */
function hideCommentButton(immediately = false) {
  clearTimeout(hideTimer)
  const hide = () => {
    commentButton.value = null
    selectionRange = null
  }
  if (immediately) hide()
  else hideTimer = setTimeout(hide, 300)
}

function updateCommentButton() {
  const view = editor.value?.view
  if (!comments?.canCreate || !view || !root.value) return hideCommentButton(true)
  const selection = window.getSelection()
  if (!selection?.rangeCount || selection.isCollapsed) return hideCommentButton()
  const range = selection.getRangeAt(0)
  if (!view.dom.contains(range.commonAncestorContainer)) return hideCommentButton()
  try {
    const from = view.posAtDOM(range.startContainer, range.startOffset)
    const to = view.posAtDOM(range.endContainer, range.endOffset)
    if (to <= from) return hideCommentButton()
    clearTimeout(hideTimer)
    selectionRange = { from, to }
  } catch {
    return hideCommentButton()
  }
  const rect = range.getBoundingClientRect()
  const box = root.value.getBoundingClientRect()
  commentButton.value = {
    top: rect.bottom - box.top + 8,
    left: Math.min(Math.max(rect.left + rect.width / 2 - box.left, 60), box.width - 60),
  }
}

function commentSelection() {
  const instance = editor.value
  if (!instance || !selectionRange) return
  const anchor = anchorFromRange(instance.state.doc, selectionRange.from, selectionRange.to)
  window.getSelection()?.removeAllRanges()
  hideCommentButton(true)
  if (anchor) comments.startComment(anchor)
}

onMounted(() => document.addEventListener('selectionchange', onSelectionChange))
onBeforeUnmount(() => {
  document.removeEventListener('selectionchange', onSelectionChange)
  cancelAnimationFrame(selectionFrame)
  clearTimeout(commentTimer)
  clearTimeout(hideTimer)
})
if (comments) watch(() => comments.canCreate, updateCommentButton)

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
        toast.error('Fehler', { text: (response?.error || 'Bild konnte nicht hochgeladen werden.') })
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
  refreshComments()
}

onBeforeUnmount(() => storageModal.value?.close())

defineExpose({ editor, setContent, docVersion })
</script>
