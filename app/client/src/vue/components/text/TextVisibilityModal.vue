<template>
  <AppModal ref="modal" class="text-visibility-modal" title="Wer sieht diese Seite?" @close="close">
    <div class="modalform">
      <p v-if="page?.RestrictedByAncestor" class="text-visibility-modal_note">
        Eine übergeordnete Seite ist bereits eingeschränkt — diese Seite sieht höchstens, wer die übergeordnete sehen darf.
      </p>

      <label class="text-visibility-modal_option">
        <input v-model="mode" type="radio" value="all" />
        <span>
          <strong>Alle Mitglieder der Organisation</strong>
          <small>Standard</small>
        </span>
      </label>
      <label class="text-visibility-modal_option">
        <input v-model="mode" type="radio" value="roles" />
        <span>
          <strong>Nur bestimmte Rollen</strong>
          <small>Gilt auch für alle Unterseiten. Administratoren sehen immer alles.</small>
        </span>
      </label>

      <div v-if="mode === 'roles'" class="text-visibility-modal_roles">
        <label v-for="role in store.roles" :key="role.ID" class="text-visibility-modal_role">
          <input v-model="selected" type="checkbox" :value="role.ID" />
          {{ role.Title }}
        </label>
      </div>

      <div v-if="error" class="app-modal_error">{{ error }}</div>
    </div>

    <template #actions>
      <AppButton variant="secondary" :disabled="saving" @click="close">Abbrechen</AppButton>
      <AppButton variant="primary" :disabled="saving || (mode === 'roles' && !selected.length)" @click="save">
        {{ saving ? 'Speichern…' : 'Speichern' }}
      </AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref } from 'vue'
import { useTextStore } from '@stores/text'
import AppButton from '@components/ui/AppButton.vue'
import AppModal from '@components/ui/AppModal.vue'

const store = useTextStore()
const modal = ref(null)
const page = ref(null)
const mode = ref('all')
const selected = ref([])
const saving = ref(false)
const error = ref(null)

function open(target) {
  page.value = target
  selected.value = [...(target.VisibleForRoleIDs || [])]
  mode.value = selected.value.length ? 'roles' : 'all'
  error.value = null
  modal.value?.open()
}

function close() {
  modal.value?.close()
}

async function save() {
  saving.value = true
  error.value = null
  try {
    const response = await store.setVisibility(page.value.ID, mode.value === 'all' ? [] : selected.value)
    if (!response.success) {
      error.value = response.error || 'Speichern fehlgeschlagen.'
      return
    }
    close()
  } finally {
    saving.value = false
  }
}

defineExpose({ open, close })
</script>
