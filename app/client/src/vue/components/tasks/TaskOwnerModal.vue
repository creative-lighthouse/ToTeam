<template>
  <AppModal ref="modal" class="task-owner-modal" title="Verantwortlichen ändern" @close="saver.flush()">
    <div>

      <AppState v-if="loadingMembers" kind="loading">Lade Mitglieder…</AppState>

      <AppState v-else-if="memberOptions.length === 0">Keine Mitglieder in dieser Organisation.</AppState>

      <MemberPicker
        v-else
        v-model="selected"
        :members="memberOptions"
        pin-self
        :self-id="authStore.user?.ID ?? null"
        autofocus
        @update:model-value="onSelect"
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
import { useAuthStore } from '@stores/auth'
import AppButton from '@components/ui/AppButton.vue'
import AppModal from '@components/ui/AppModal.vue'
import MemberPicker from '@components/ui/MemberPicker.vue'
import AppState from '@components/ui/AppState.vue'
import AppSaveState from '@components/ui/AppSaveState.vue'
import { useDirectSave } from '@utils/useDirectSave'

const props = defineProps({
  taskId: { type: Number, required: true },
  organizationId: { type: Number, required: true },
  currentOwnerId: { type: Number, default: 0 },
})
const emit = defineEmits(['saved'])
const store = useTasksStore()
const authStore = useAuthStore()

const modal = ref(null)
const loadingMembers = ref(false)
const memberOptions = ref([])
const selected = ref(null)

async function open() {
  saver.reset()
  savedOwnerId = props.currentOwnerId || 0
  selected.value = props.currentOwnerId || null
  loadingMembers.value = true
  try {
    memberOptions.value = await store.fetchOrgMembers(props.organizationId)
  } finally {
    loadingMembers.value = false
  }
  modal.value?.open()
}

function close() {
  modal.value?.close()
}

// Die Auswahl wird direkt gespeichert — etwas verzögert, weil die Pfeiltasten
// in der Liste die Auswahl schon beim Durchblättern ändern. Ohne Auswahl
// (abgewählt) bleibt der bisherige Verantwortliche.
let savedOwnerId = 0
const saver = useDirectSave(async () => {
  const id = parseInt(selected.value)
  if (!id || id === savedOwnerId) return
  const response = await store.updateTask(props.taskId, { OwnerID: id }, { silent: true })
  if (!response.success) throw new Error(response.error || 'Verantwortlicher konnte nicht geändert werden.')
  savedOwnerId = id
  emit('saved', response.data.task)
}, { delay: 800 })

function onSelect(id) {
  if (parseInt(id)) saver.schedule()
}

async function done() {
  if (await saver.flush()) close()
}

defineExpose({ open, close })
</script>
