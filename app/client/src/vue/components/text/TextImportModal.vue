<template>
  <AppModal ref="modal" class="text-import-modal" title="Importieren" @close="close">
    <div v-if="!result" class="text-import-modal_body">
      <p class="text-import-modal_target">
        <FolderInputIcon :size="16" />
        {{ parent ? `Als Unterseiten von „${parent.Title}“` : 'In ein neues Notizbuch, benannt nach der Datei' }}
      </p>

      <label
        class="text-import-modal_drop"
        :class="{ 'is-over': dragOver, 'has-file': file }"
        @dragover.prevent="dragOver = true"
        @dragleave="dragOver = false"
        @drop.prevent="onDrop"
      >
        <input type="file" :accept="ACCEPT" hidden @change="pick($event.target.files[0])" />
        <UploadIcon :size="28" />
        <span v-if="file"><strong>{{ file.name }}</strong> ({{ size(file.size) }})</span>
        <span v-else>Datei hierher ziehen oder <u>auswählen</u></span>
      </label>

      <ul class="text-import-modal_formats">
        <li><SheetIcon :size="15" /> <strong>CSV</strong> — wird eine Tabelle</li>
        <li><FileTextIcon :size="15" /> <strong>Markdown</strong> (.md) — wird ein Dokument</li>
        <li><FolderArchiveIcon :size="15" /> <strong>Docmost</strong> — Export als „Markdown“ (ZIP), mit Unterseiten und Bildern</li>
        <li><FolderArchiveIcon :size="15" /> <strong>Notion</strong> — Export als „Markdown &amp; CSV“ mit Unterseiten (ZIP); Datenbanken werden Tabellen</li>
        <li><FileJsonIcon :size="15" /> <strong>JSON</strong> — Export aus ToTeam (mit Skript-Rollen)</li>
      </ul>
      <p class="text-import-modal_hint">Bilder landen im Bunny-Speicher der Organisation. Ohne eingerichteten Speicher werden sie übersprungen.</p>

      <p v-if="error" class="app-modal_error">{{ error }}</p>
    </div>

    <div v-else class="text-import-modal_body">
      <p class="text-import-modal_done"><CircleCheckIcon :size="18" /> {{ result.created }} Seite{{ result.created === 1 ? '' : 'n' }} importiert.</p>
      <p v-if="result.skippedImages" class="text-import-modal_hint">{{ result.skippedImages }} Bild{{ result.skippedImages === 1 ? '' : 'er' }} nicht übernommen.</p>
      <ul v-if="result.warnings.length" class="text-import-modal_warnings">
        <li v-for="w in result.warnings" :key="w"><TriangleAlertIcon :size="14" /> {{ w }}</li>
      </ul>
    </div>

    <template #actions>
      <template v-if="!result">
        <AppButton variant="secondary" :disabled="busy" @click="close">Abbrechen</AppButton>
        <AppButton :disabled="!file || busy" @click="upload">{{ busy ? 'Importiere…' : 'Importieren' }}</AppButton>
      </template>
      <template v-else>
        <AppButton variant="secondary" @click="close">Schließen</AppButton>
        <AppButton v-if="result.pages.length" @click="openFirst">Öffnen</AppButton>
      </template>
    </template>
  </AppModal>
</template>

<script setup>
import { ref, computed } from 'vue'
import { useRouter } from 'vue-router'
import {
  UploadIcon, FolderInputIcon, SheetIcon, FileTextIcon, FolderArchiveIcon, FileJsonIcon, CircleCheckIcon, TriangleAlertIcon,
} from '@lucide/vue'
import { useTextStore } from '@stores/text'
import AppModal from '@components/ui/AppModal.vue'
import AppButton from '@components/ui/AppButton.vue'

// Import von CSV, Markdown, Docmost-/Notion-ZIP und ToTeam-JSON (App\Text\Import\TextImporter)
const ACCEPT = '.csv,.md,.markdown,.txt,.json,.zip'

const store = useTextStore()
const router = useRouter()
const modal = ref(null)
const parentId = ref(0)
const file = ref(null)
const busy = ref(false)
const error = ref(null)
const result = ref(null)
const dragOver = ref(false)

const parent = computed(() => (parentId.value ? store.byId.get(parentId.value) : null))

function size(bytes) {
  return bytes > 1048576 ? `${(bytes / 1048576).toFixed(1)} MB` : `${Math.ceil(bytes / 1024)} KB`
}

function pick(selected) {
  error.value = null
  if (!selected) return
  if (!/\.(csv|md|markdown|txt|json|zip)$/i.test(selected.name)) {
    error.value = 'Bitte eine CSV-, Markdown-, JSON- oder ZIP-Datei wählen.'
    return
  }
  file.value = selected
}

function onDrop(event) {
  dragOver.value = false
  pick(event.dataTransfer.files[0])
}

async function upload() {
  busy.value = true
  error.value = null
  try {
    const response = await store.importFile(file.value, parentId.value)
    if (!response?.success) {
      error.value = response?.error || 'Import fehlgeschlagen.'
      return
    }
    result.value = response.data
  } catch (err) {
    error.value = err.message
  } finally {
    busy.value = false
  }
}

function openFirst() {
  const first = result.value.pages[0]
  close()
  router.push(`/text/${first.Hash}`)
}

function open(targetParentId = 0) {
  parentId.value = targetParentId || 0
  file.value = null
  error.value = null
  result.value = null
  modal.value?.open()
}

function close() {
  modal.value?.close()
}

defineExpose({ open, close })
</script>
