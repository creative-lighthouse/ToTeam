<template>
  <AppModal ref="modal" class="task-rooms-modal" title="Räume verwalten" @close="saver.flush()">
    <div>

      <AppState v-if="loadingRooms" kind="loading">Lade Räume…</AppState>

      <AppState v-else-if="roomOptions.length === 0">Keine Räume in dieser Organisation.</AppState>

      <AppChipSelect
        v-else
        v-model="selected"
        aria-label="Räume"
        @update:model-value="saver.schedule()"
        :options="roomOptions.map(r => ({ value: r.ID, label: r.Title }))"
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
import { useTasksStore } from '@stores/tasks'
import { useRoomsStore } from '@stores/rooms'
import AppButton from '@components/ui/AppButton.vue'
import AppModal from '@components/ui/AppModal.vue'
import AppChipSelect from '@components/ui/AppChipSelect.vue'
import AppState from '@components/ui/AppState.vue'
import AppSaveState from '@components/ui/AppSaveState.vue'
import { useDirectSave } from '@utils/useDirectSave'

const props = defineProps({
  taskId: { type: Number, required: true },
  organizationId: { type: Number, required: true },
  currentRoomIds: { type: Array, default: () => [] },
})
const emit = defineEmits(['saved'])
const tasksStore = useTasksStore()
const roomsStore = useRoomsStore()

const modal = ref(null)
const loadingRooms = ref(false)
const roomOptions = ref([])
const selected = ref([])

async function open() {
  saver.reset()
  selected.value = [...props.currentRoomIds]
  loadingRooms.value = true
  try {
    await roomsStore.fetchRooms()
    roomOptions.value = roomsStore.rooms.filter(r => r.Organization?.ID === props.organizationId)
  } finally {
    loadingRooms.value = false
  }
  modal.value?.open()
}

function close() {
  modal.value?.close()
}

// Jede Änderung wird direkt gespeichert
const saver = useDirectSave(async () => {
  const response = await tasksStore.updateTask(props.taskId, { RoomIDs: selected.value.map(id => parseInt(id)) }, { silent: true })
  if (!response.success) throw new Error(response.error || 'Fehler beim Speichern der Räume.')
  emit('saved', response.data.task)
})

async function done() {
  if (await saver.flush()) close()
}

defineExpose({ open, close })
</script>
