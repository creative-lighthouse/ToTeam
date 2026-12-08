<template>
  <AppModal ref="modal" class="text-trash-modal" title="Papierkorb" @close="close">
    <p class="text-trash-modal_note">Gelöschte Seiten bleiben {{ days }} Tage hier und werden danach endgültig gelöscht.</p>
    <p v-if="loading" class="text-trash-modal_empty">Lade…</p>
    <p v-else-if="!pages.length" class="text-trash-modal_empty">Der Papierkorb ist leer.</p>
    <ul v-else class="text-trash-modal_list">
      <li v-for="page in pages" :key="page.ID" class="text-trash-modal_item">
        <TextPageIcon :icon="page.Icon" :type="page.Type" :size="20" class="text-trash-modal_icon" />
        <span class="text-trash-modal_info">
          <strong>{{ page.Title }}</strong>
          <small>
            {{ page.ChildCount ? `mit ${page.ChildCount} Unterseite${page.ChildCount === 1 ? '' : 'n'} · ` : '' }}
            gelöscht {{ formatDate(page.DeletedAt) }}{{ page.DeletedBy ? ` von ${page.DeletedBy.Name}` : '' }}
          </small>
        </span>
        <span class="text-trash-modal_actions">
          <AppButton variant="secondary" size="small" :disabled="busy === page.ID" @click="restore(page)">Wiederherstellen</AppButton>
          <AppButton variant="danger" size="small" :disabled="busy === page.ID" @click="purge(page)">Endgültig löschen</AppButton>
        </span>
      </li>
    </ul>

    <template #actions>
      <AppButton variant="secondary" @click="close">Schließen</AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import { useTextStore } from '@stores/text'
import AppButton from '@components/ui/AppButton.vue'
import AppModal from '@components/ui/AppModal.vue'
import TextPageIcon from '@components/text/TextPageIcon.vue'

const store = useTextStore()
const router = useRouter()
const modal = ref(null)
const pages = ref([])
const days = ref(30)
const loading = ref(false)
const busy = ref(null)

const dateFormat = new Intl.DateTimeFormat('de-DE', { dateStyle: 'medium', timeStyle: 'short' })
function formatDate(value) {
  return value ? dateFormat.format(new Date(value.replace(' ', 'T'))) : ''
}

async function load() {
  loading.value = true
  try {
    const response = await store.fetchTrash()
    pages.value = response.pages || []
    days.value = response.days || 30
  } finally {
    loading.value = false
  }
}

function open() {
  modal.value?.open()
  load()
}

function close() {
  modal.value?.close()
}

async function restore(page) {
  busy.value = page.ID
  try {
    const response = await store.restorePage(page.ID)
    if (!response.success) {
      alert('Fehler: ' + (response.error || 'Wiederherstellen fehlgeschlagen.'))
      return
    }
    close()
    router.push(`/text/${page.Hash}`)
  } finally {
    busy.value = null
  }
}

async function purge(page) {
  if (!confirm(`„${page.Title}“${page.ChildCount ? ' samt Unterseiten' : ''} endgültig löschen? Das lässt sich nicht rückgängig machen.`)) return
  busy.value = page.ID
  try {
    const response = await store.purgePage(page.ID)
    if (!response.success) alert('Fehler: ' + (response.error || 'Löschen fehlgeschlagen.'))
    await load()
  } finally {
    busy.value = null
  }
}

defineExpose({ open, close })
</script>
