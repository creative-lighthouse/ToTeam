<template>
  <div v-if="hasHistory || canManageContent" class="event-manage-actions">
    <AppIconButton v-if="hasHistory" variant="neutral" aria-label="Verlauf anzeigen" title="Verlauf anzeigen" @click="historyModal?.open()">
      <HistoryIcon class="icon-mask" aria-hidden="true" />
    </AppIconButton>
    <AppIconButton v-if="canManageContent" variant="primary" aria-label="Termin bearbeiten" title="Termin bearbeiten" @click="$emit('edit-appointment', event)">
      <PencilIcon aria-hidden="true" />
    </AppIconButton>

    <HistoryModal
      v-if="hasHistory"
      ref="historyModal"
      :endpoint="`/calendar/appointmentHistory/${event.ID}`"
      created-label="hat den Termin erstellt"
    />
  </div>
</template>

<script setup>
import { HistoryIcon, PencilIcon } from '@lucide/vue'
import { ref, computed } from 'vue'
import AppIconButton from '@components/ui/AppIconButton.vue'
import HistoryModal from '@components/history/HistoryModal.vue'

const props = defineProps({
  event: { type: Object, required: true },
  canManageContent: { type: Boolean, required: true }
})

defineEmits(['edit-appointment'])

const historyModal = ref(null)
// Terminfindungs-Optionen laufen mit negativer ID als Pseudo-Events durch den Kalender
// und haben keinen eigenen Verlauf
const hasHistory = computed(() => props.event.ID > 0)
</script>
