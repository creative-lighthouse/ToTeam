<template>
  <AppModal ref="modal" class="text-visibility-modal" title="Wer sieht diese Seite?" @close="saver.flush()">
    <div class="modalform">
      <p v-if="page?.RestrictedByAncestor" class="text-visibility-modal_note">
        Eine übergeordnete Seite ist bereits eingeschränkt — diese Seite sieht höchstens, wer die übergeordnete sehen darf.
      </p>

      <label class="text-visibility-modal_option">
        <input v-model="mode" type="radio" value="all" @change="onChange" />
        <span>
          <strong>Alle Mitglieder der Organisation</strong>
          <small>Standard</small>
        </span>
      </label>
      <label class="text-visibility-modal_option">
        <input v-model="mode" type="radio" value="roles" @change="onChange" />
        <span>
          <strong>Nur bestimmte Rollen</strong>
          <small>Gilt auch für alle Unterseiten. Administratoren sehen immer alles.</small>
        </span>
      </label>

      <AppChipSelect
        v-if="mode === 'roles'"
        v-model="selected"
        class="text-visibility-modal_roles"
        aria-label="Rollen"
        :options="store.roles.map(role => ({ value: role.ID, label: role.Title }))"
        @update:model-value="onChange"
      />
    </div>

    <template #actions>
      <AppSaveState
        :state="saver.state.value"
        :error="saver.error.value"
        :hint="mode === 'roles' && !selected.length ? 'Wähle mindestens eine Rolle' : undefined"
      />
      <AppButton variant="primary" @click="done">Fertig</AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref } from 'vue'
import { useTextStore } from '@stores/text'
import AppButton from '@components/ui/AppButton.vue'
import AppChipSelect from '@components/ui/AppChipSelect.vue'
import AppModal from '@components/ui/AppModal.vue'
import AppSaveState from '@components/ui/AppSaveState.vue'
import { useDirectSave } from '@utils/useDirectSave'

const store = useTextStore()
const modal = ref(null)
const page = ref(null)
const mode = ref('all')
const selected = ref([])

function open(target) {
  page.value = target
  selected.value = [...(target.VisibleForRoleIDs || [])]
  mode.value = selected.value.length ? 'roles' : 'all'
  saver.reset()
  modal.value?.open()
}

function close() {
  modal.value?.close()
}

// Jede Änderung wird direkt gespeichert. "Nur bestimmte Rollen" ohne Rolle
// ist kein gültiger Stand: dann bleibt gespeichert, was vorher galt.
const saver = useDirectSave(async () => {
  const response = await store.setVisibility(page.value.ID, mode.value === 'all' ? [] : selected.value)
  if (!response.success) throw new Error(response.error || 'Speichern fehlgeschlagen.')
})

function onChange() {
  if (mode.value === 'roles' && !selected.value.length) {
    saver.reset()
    return
  }
  saver.schedule()
}

async function done() {
  if (await saver.flush()) close()
}

defineExpose({ open, close })
</script>
