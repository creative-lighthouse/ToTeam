<template>
  <AppModal ref="modal" class="org-member-roles-modal" :title="`Rollen für ${memberName}`" @close="saver.flush()">
    <div>

      <AppState v-if="availableRoles.length === 0">Diese Organisation hat noch keine Rollen.</AppState>

      <AppChipSelect
        v-else
        v-model="selected"
        aria-label="Rollen"
        @update:model-value="saver.schedule()"
        :options="availableRoles.map(role => ({ value: role.ID, label: role.Title }))"
      />
    </div>

    <template #actions>
      <AppSaveState :state="saver.state.value" :error="saver.error.value" />
      <AppButton variant="primary" @click="done">Fertig</AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref } from 'vue'
import { useOrgRolesStore } from '@stores/orgRoles'
import AppButton from '@components/ui/AppButton.vue'
import AppModal from '@components/ui/AppModal.vue'
import AppChipSelect from '@components/ui/AppChipSelect.vue'
import AppState from '@components/ui/AppState.vue'
import AppSaveState from '@components/ui/AppSaveState.vue'
import { useDirectSave } from '@utils/useDirectSave'

const props = defineProps({
  membershipId: { type: Number, required: true },
  memberName: { type: String, default: '' },
  currentRoleIds: { type: Array, default: () => [] },
  availableRoles: { type: Array, default: () => [] },
})
const emit = defineEmits(['saved'])
const orgRolesStore = useOrgRolesStore()

const modal = ref(null)
const selected = ref([])

function open() {
  selected.value = [...props.currentRoleIds]
  saver.reset()
  modal.value?.open()
}

function close() {
  modal.value?.close()
}

// Jede Änderung wird direkt gespeichert
const saver = useDirectSave(async () => {
  const response = await orgRolesStore.assignRolesToMember(props.membershipId, selected.value.map(id => parseInt(id)))
  if (!response.success) throw new Error(response.error || 'Fehler beim Speichern der Rollen.')
  emit('saved', response.data.membership)
})

async function done() {
  if (await saver.flush()) close()
}

defineExpose({ open, close })
</script>
