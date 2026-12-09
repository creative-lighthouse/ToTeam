<template>
  <AppModal
    ref="modal"
    class="ticket-show-form-modal"
    :title="show ? 'Vorstellung bearbeiten' : 'Neue Vorstellung'"
    :menu="show ? [{ label: 'Vorstellung löschen', onClick: remove, danger: true }] : []"
    @close="close"
  >
    <form id="ticket-show-form" class="modalform" @submit.prevent="submit">
      <label v-if="appointments.length && !show" class="field">
        Aus Termin übernehmen
        <select @change="takeAppointment($event.target.value)">
          <option value="">— Termin wählen (optional) —</option>
          <option v-for="appt in appointments" :key="appt.ID" :value="appt.ID">
            {{ formatDate(appt.DateStart) }}{{ appt.TimeStart ? `, ${appt.TimeStart.slice(0, 5)}` : '' }} · {{ appt.Title }}
          </option>
        </select>
      </label>

      <label class="field field--2">
        Datum *
        <input v-model="form.date" type="date" required />
      </label>
      <label class="field field--2">
        Beginn
        <input v-model="form.timeStart" type="time" />
      </label>
      <label class="field field--2">
        Ende
        <input v-model="form.timeEnd" type="time" />
      </label>

      <label class="field">
        Titel
        <input v-model="form.title" type="text" maxlength="255" placeholder="optional, z.B. Premiere oder Kindervorstellung" />
      </label>

      <label class="field field--4">
        Sitzplan *
        <select v-model="form.seatingPlanId" :disabled="lockPlan" required>
          <option :value="null" disabled>— Sitzplan wählen —</option>
          <option v-for="plan in plans" :key="plan.ID" :value="plan.ID">{{ plan.Title }} ({{ plan.SeatCount }} Plätze)</option>
        </select>
        <small v-if="lockPlan">Es gibt schon Buchungen — der Sitzplan lässt sich nicht mehr wechseln.</small>
      </label>
      <label class="field field--2">
        Max. Plätze je Buchung
        <input v-model.number="form.maxSeatsPerBooking" type="number" min="1" max="50" />
      </label>

      <label class="field">
        Hinweis für Gäste
        <textarea v-model="form.info" rows="2" maxlength="2000" placeholder="z.B. Einlass ab 18:30, freie Platzwahl innerhalb der Reihe …" />
      </label>

      <label class="field">
        Wer darf buchen?
        <select v-model="form.bookingAccess">
          <option value="all">Alle — über die Event-Seite (wenn öffentlich) oder den Buchungslink</option>
          <option value="members">Nur angemeldete Mitglieder der Organisation</option>
        </select>
      </label>

      <label class="field ticket-show-form-modal_check">
        <input v-model="form.bookingOpen" type="checkbox" :disabled="!form.seatingPlanId" />
        Buchung geöffnet
      </label>

      <div v-if="error" class="app-modal_error">{{ error }}</div>
    </form>

    <template #actions>
      <AppButton variant="secondary" :disabled="saving" @click="close">Abbrechen</AppButton>
      <AppButton type="submit" form="ticket-show-form" variant="primary" :disabled="saving || !form.date || !form.seatingPlanId">
        {{ saving ? 'Speichert…' : 'Speichern' }}
      </AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref, computed } from 'vue'
import { useTicketsStore } from '@stores/tickets'
import AppButton from '@components/ui/AppButton.vue'
import AppModal from '@components/ui/AppModal.vue'

const props = defineProps({
  eventId: { type: Number, required: true },
  // Sitzpläne des Events [{ ID, Title, SeatCount }]
  plans: { type: Array, default: () => [] },
  // Termine des Events als Vorlage für Datum und Uhrzeit
  appointments: { type: Array, default: () => [] },
})

const emit = defineEmits(['saved', 'deleted'])
const store = useTicketsStore()

const modal = ref(null)
const show = ref(null)
const form = ref({})
const saving = ref(false)
const error = ref(null)

const lockPlan = computed(() => !!show.value?.TakenCount)

function formatDate(date) {
  return new Intl.DateTimeFormat('de-DE', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(date))
}

function open(existing = null) {
  show.value = existing
  error.value = null
  form.value = existing
    ? {
        date: existing.Date ?? '',
        timeStart: existing.TimeStart ?? '',
        timeEnd: existing.TimeEnd ?? '',
        title: existing.Title ?? '',
        info: existing.Info ?? '',
        seatingPlanId: existing.SeatingPlanID,
        maxSeatsPerBooking: existing.MaxSeatsPerBooking,
        bookingOpen: existing.BookingOpen,
        bookingAccess: existing.BookingAccess ?? 'all',
      }
    : {
        date: '',
        timeStart: '',
        timeEnd: '',
        title: '',
        info: '',
        seatingPlanId: props.plans.length === 1 ? props.plans[0].ID : null,
        maxSeatsPerBooking: 10,
        bookingOpen: false,
        bookingAccess: 'all',
      }
  modal.value?.open()
}

function close() {
  modal.value?.close()
}

function takeAppointment(id) {
  const appt = props.appointments.find(entry => String(entry.ID) === String(id))
  if (!appt) return
  form.value.date = appt.DateStart
  form.value.timeStart = appt.AllDay ? '' : (appt.TimeStart ?? '').slice(0, 5)
  form.value.timeEnd = appt.AllDay ? '' : (appt.TimeEnd ?? '').slice(0, 5)
}

async function submit() {
  saving.value = true
  error.value = null
  try {
    const saved = await store.saveShow(props.eventId, show.value?.ID ?? null, form.value)
    emit('saved', saved)
    close()
  } catch (e) {
    error.value = e.message
  } finally {
    saving.value = false
  }
}

async function remove() {
  const count = show.value.BookingCount
  const warning = count ? `\n\nAuch ${count === 1 ? 'die eine Buchung' : `alle ${count} Buchungen`} werden gelöscht — die Gäste werden nicht benachrichtigt.` : ''
  if (!confirm(`Vorstellung „${show.value.DateLabel}“ löschen?${warning}`)) return
  try {
    await store.deleteShow(show.value.ID)
    emit('deleted', show.value.ID)
    close()
  } catch (e) {
    error.value = e.message
  }
}

defineExpose({ open, close })
</script>
