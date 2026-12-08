<template>
  <AppModal ref="modal" class="text-versions-modal" title="Versionen" @close="close">
    <div class="text-versions-modal_layout">
      <ul class="text-versions-modal_list">
        <li v-if="loading" class="text-versions-modal_empty">Lade…</li>
        <li v-for="version in versions" :key="version.ID">
          <button
            type="button"
            class="text-versions-modal_item"
            :class="{ 'text-versions-modal_item--active': selected?.ID === version.ID }"
            @click="select(version)"
          >
            <span class="text-versions-modal_date">{{ formatDate(version.LastEdited) }}</span>
            <span class="text-versions-modal_author">{{ version.Author?.Name || 'Übernommen' }}</span>
          </button>
        </li>
      </ul>

      <div class="text-versions-modal_preview">
        <p v-if="!selected" class="text-versions-modal_empty">Version auswählen, um sie anzusehen.</p>
        <template v-else-if="preview">
          <h3 class="text-versions-modal_title">{{ preview.Title }}</h3>
          <TextEditor
            :key="preview.ID"
            :page="{ ...page, Content: preview.Content, Images: previewImages }"
            :editable="false"
            :script="page?.Type === 'script'"
          />
        </template>
        <p v-else class="text-versions-modal_empty">Lade…</p>
      </div>
    </div>

    <template #actions>
      <AppButton variant="secondary" @click="close">Schließen</AppButton>
      <AppButton v-if="canRestore && selected && selected.ID !== versions[0]?.ID" variant="primary" :disabled="restoring" @click="restore">
        {{ restoring ? 'Wird wiederhergestellt…' : 'Diese Version wiederherstellen' }}
      </AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref } from 'vue'
import { useTextStore } from '@stores/text'
import AppButton from '@components/ui/AppButton.vue'
import AppModal from '@components/ui/AppModal.vue'
import TextEditor from '@components/text/TextEditor.vue'

const emit = defineEmits(['restored'])
const store = useTextStore()

const modal = ref(null)
const page = ref(null)
const versions = ref([])
const canRestore = ref(false)
const loading = ref(false)
const selected = ref(null)
const preview = ref(null)
const previewImages = ref({})
const restoring = ref(false)

const dateFormat = new Intl.DateTimeFormat('de-DE', { dateStyle: 'medium', timeStyle: 'short' })
function formatDate(value) {
  return value ? dateFormat.format(new Date(value.replace(' ', 'T'))) : ''
}

async function open(target) {
  page.value = target
  versions.value = []
  selected.value = null
  preview.value = null
  modal.value?.open()
  loading.value = true
  try {
    const response = await store.fetchVersions(target.ID)
    versions.value = response.versions || []
    canRestore.value = !!response.CanRestore
  } finally {
    loading.value = false
  }
}

async function select(version) {
  selected.value = version
  preview.value = null
  const response = await store.fetchVersion(version.ID)
  if (selected.value?.ID === version.ID) {
    preview.value = response.version
    previewImages.value = response.images || {}
  }
}

async function restore() {
  if (!confirm('Diese Version wiederherstellen? Der aktuelle Stand bleibt als Version erhalten.')) return
  restoring.value = true
  try {
    const response = await store.restoreVersion(selected.value.ID)
    if (!response.success) {
      alert('Fehler: ' + (response.error || 'Wiederherstellen fehlgeschlagen.'))
      return
    }
    close()
    emit('restored', response.data.page)
  } finally {
    restoring.value = false
  }
}

function close() {
  modal.value?.close()
}

defineExpose({ open, close })
</script>
