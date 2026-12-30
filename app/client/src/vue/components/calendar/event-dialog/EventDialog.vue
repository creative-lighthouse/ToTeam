<template>
  <AppModal
    ref="modal"
    class="event-modal"
    :class="`event-modal--${event.Status}`"
    :menu="menu"
    @close="$emit('close')"
  >
    <template #header>
      <EventDialogHeader :event="event" />
    </template>

    <div class="dialog-infobox">
      <EventAdminSection
        :event="event"
        :can-manage-content="canManageContent"
        @edit-appointment="$emit('edit-appointment', event)"
      />

      <EventInfo :event="event" />

      <div v-if="event.ImageURL" class="event-image">
        <img :src="event.ImageURL" :alt="event.Title">
      </div>

      <EventParticipationForm
        :event="event"
        @participation-changed="$emit('participation-changed', ...arguments)"
        @time-changed="$emit('time-changed', ...arguments)"
        @notes-changed="$emit('notes-changed', ...arguments)"
        @ride-changed="$emit('ride-changed', ...arguments)"
        @show-status="({ text, type }) => showStatusMessage(text, type)"
      />

      <EventAgendaSection
        :event="event"
        :can-manage-content="canManageContent"
        @food-changed="$emit('food-changed', ...arguments)"
        @show-status="({ text, type }) => showStatusMessage(text, type)"
      />

      <EventRoleCastingSection :event="event" :can-manage-content="canManageContent" />

      <EventProtocolSection :key="event.ID" :event="event" />

      <EventParticipantsList :event="event" />
    </div>

    <Transition name="fade">
      <div v-if="statusMessage" :class="['status-message', `status-message--${statusMessage.type}`]">
        {{ statusMessage.text }}
      </div>
    </Transition>
  </AppModal>
</template>

<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { useOrganizationsStore } from '@stores/organizations'
import { useEventsStore } from '@stores/events'
import { confirmDialog } from '@utils/confirm'
import { toast } from '@utils/toast'
import AppModal from '@components/ui/AppModal.vue'
import EventDialogHeader from './EventDialogHeader.vue'
import EventInfo from './EventInfo.vue'
import EventParticipationForm from './EventParticipationForm.vue'
import EventAgendaSection from './EventAgendaSection.vue'
import EventRoleCastingSection from './EventRoleCastingSection.vue'
import EventProtocolSection from './EventProtocolSection.vue'
import EventParticipantsList from './EventParticipantsList.vue'
import EventAdminSection from './EventAdminSection.vue'

const props = defineProps({
  event: { type: Object, required: true }
})

const emit = defineEmits(['close', 'participation-changed', 'time-changed', 'notes-changed', 'ride-changed', 'food-changed', 'edit-appointment', 'reverted-to-poll'])

const orgsStore = useOrganizationsStore()
const eventsStore = useEventsStore()

// Selten gebraucht, daher im Drei-Punkte-Menü: aus einer Terminfindung festgelegt → zurückverwandeln
const menu = computed(() => [
  props.event.CanRevertToPoll && { label: 'Zurück in Terminfindung', onClick: revertToPoll, danger: true },
])

function plural(count, one, many) {
  return count === 1 ? one : `${count} ${many}`
}

async function revertToPoll() {
  const answers = (props.event.Participations ?? []).length
  const confirmed = await confirmDialog({
    title: 'Zurück in eine Terminfindung?',
    text: `„${props.event.Title}“ wird wieder zur Terminfindung mit allen Optionen und Stimmen von damals; der feste Termin wird gelöscht.`
      + (answers ? `\n\nDabei gehen ${plural(answers, 'eine Zu- oder Absage', 'Zu- und Absagen')} zu diesem Termin verloren.` : '')
      + '\n\nÄnderungen am Termin seit dem Festlegen (z. B. Uhrzeit oder Beschreibung) werden nicht übernommen.',
    confirmLabel: 'Zurückverwandeln',
    danger: true,
  })
  if (!confirmed) return
  try {
    await eventsStore.revertToPoll(props.event.ID)
    emit('reverted-to-poll')
  } catch (err) {
    toast.error('Zurückverwandeln nicht möglich', { text: err.message, duration: 8000 })
  }
}
const modal = ref(null)
const statusMessage = ref(null)

const canManageContent = computed(() => {
  const eventOrgIds = props.event.OrganizationIDs ?? []
  return orgsStore.organizations.some(o =>
    eventOrgIds.includes(o.ID) && o.Permissions?.includes('CALENDAR_MANAGE')
  )
})

function showStatusMessage(text, type = 'success') {
  statusMessage.value = { text, type }
  setTimeout(() => { statusMessage.value = null }, 3000)
}

onMounted(() => {
  modal.value?.open()
})

onUnmounted(() => {
  modal.value?.close()
})
</script>
