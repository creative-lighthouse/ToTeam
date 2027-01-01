<template>
  <AppModal ref="modal" class="script-role-edit-modal" :title="isNew ? 'Rolle anlegen' : 'Rolle bearbeiten'" @close="close">
    <form id="script-role-edit-form" class="modalform" @submit.prevent="submit">

      <label class="field">
        Titel *
        <input id="script-role-title" ref="titleInput" v-model="form.Title" type="text" placeholder="z.B. Hamlet" required />
      </label>

      <label class="field">
        Beschreibung
        <textarea
          id="script-role-description"
          v-model="form.Description"
          rows="3"
          placeholder="z.B. Alter, Charaktereigenschaften, Hinweise für die Besetzung…"
        />
      </label>

      <p class="field script-role-edit-modal_hint">
        Wer die Rolle spielt, legst du in der Rollenverteilung eines Events fest – pro Tag für die Termine mit Rollenplan.
      </p>

      <div v-if="error" class="app-modal_error">{{ error }}</div>
    </form>

    <template #actions>
      <AppButton variant="secondary" :disabled="saving" @click="close">Abbrechen</AppButton>
      <AppButton type="submit" form="script-role-edit-form" variant="primary" :disabled="saving || !form.Title.trim()">
        {{ saving ? 'Speichern…' : (isNew ? 'Anlegen' : 'Speichern') }}
      </AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref, reactive, nextTick } from 'vue'
import { useSkriptStore } from '@stores/skript'
import AppButton from '@components/ui/AppButton.vue'
import AppModal from '@components/ui/AppModal.vue'

const emit = defineEmits(['saved'])
const store = useSkriptStore()

const modal = ref(null)
const saving = ref(false)
const error = ref(null)
let currentRole = null
// Beim Anlegen: Seite des Skripts, zu dem die Rolle gehört
let scriptPageId = null
const isNew = ref(false)
const titleInput = ref(null)

const form = reactive({
  Title: '',
  Description: '',
})

function open(role) {
  currentRole = role
  scriptPageId = null
  isNew.value = false
  form.Title = role.Title
  form.Description = role.Description || ''
  error.value = null
  modal.value?.open()
}

/** Neue Rolle für das Skript (Seiten-ID) anlegen, optional mit vorbelegtem Namen */
function openNew(pageId, title = '') {
  currentRole = null
  scriptPageId = pageId
  isNew.value = true
  form.Title = title
  form.Description = ''
  error.value = null
  modal.value?.open()
  nextTick(() => titleInput.value?.focus())
}

function close() {
  modal.value?.close()
}

async function submit() {
  if (!form.Title.trim() || (!currentRole && !scriptPageId)) return

  saving.value = true
  error.value = null

  try {
    const values = { Title: form.Title.trim(), Description: form.Description.trim() }
    const response = isNew.value
      ? await store.createRole(scriptPageId, values)
      : await store.updateRole(currentRole.ID, values)

    if (response.success) {
      emit('saved', response.data.role)
      close()
    } else {
      error.value = response.error || 'Fehler beim Speichern der Rolle.'
    }
  } catch (err) {
    error.value = err.message || 'Unbekannter Fehler.'
  } finally {
    saving.value = false
  }
}

defineExpose({ open, openNew, close })
</script>
