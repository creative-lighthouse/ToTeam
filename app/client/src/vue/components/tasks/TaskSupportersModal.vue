<template>
  <AppModal ref="modal" class="task-supporters-modal" title="Unterstützer verwalten" @close="saver.flush()">
    <div>

      <AppState v-if="loadingMembers" kind="loading">Lade Mitglieder…</AppState>

      <AppState v-else-if="memberOptions.length === 0">Keine weiteren Mitglieder in dieser Organisation.</AppState>

      <MemberPicker v-else v-model="selected" :members="memberOptions" multiple show-select-all @update:model-value="saver.schedule()" />
    </div>

    <template #actions>
      <AppSaveState :state="saver.state.value" :error="saver.error.value" />
      <AppButton variant="primary" @click="done">Fertig</AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref } from 'vue'
import { useTasksStore } from '@stores/tasks'
import AppButton from '@components/ui/AppButton.vue'
import AppModal from '@components/ui/AppModal.vue'
import MemberPicker from '@components/ui/MemberPicker.vue'
import AppState from '@components/ui/AppState.vue'
import AppSaveState from '@components/ui/AppSaveState.vue'
import { useDirectSave } from '@utils/useDirectSave'

const props = defineProps({
  taskId: { type: Number, required: true },
  organizationId: { type: Number, required: true },
  ownerId: { type: Number, default: 0 },
  currentSupporterIds: { type: Array, default: () => [] },
})
const emit = defineEmits(['saved'])
const store = useTasksStore()

const modal = ref(null)
const loadingMembers = ref(false)
const memberOptions = ref([])
const selected = ref([])

async function open() {
  saver.reset()
  selected.value = [...props.currentSupporterIds]
  loadingMembers.value = true
  try {
    const members = await store.fetchOrgMembers(props.organizationId)
    memberOptions.value = members.filter(m => m.ID !== props.ownerId)
  } finally {
    loadingMembers.value = false
  }
  modal.value?.open()
}

function close() {
  modal.value?.close()
}

// Jede Änderung wird direkt gespeichert
const saver = useDirectSave(async () => {
  const response = await store.updateTask(props.taskId, { SupporterIDs: selected.value.map(id => parseInt(id)) }, { silent: true })
  if (!response.success) throw new Error(response.error || 'Fehler beim Speichern der Unterstützer.')
  emit('saved', response.data.task)
})

async function done() {
  if (await saver.flush()) close()
}

defineExpose({ open, close })
</script>
