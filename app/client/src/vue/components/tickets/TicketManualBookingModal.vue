<template>
  <!--
    Plätze von Hand als besetzt markieren (z.B. Ehrengäste, Buchungen per Telefon).
    Name und E-Mail sind optional; mit E-Mail kann das Ticket direkt verschickt werden.
  -->
  <AppModal ref="modal" class="ticket-manual-booking-modal" title="Plätze als besetzt markieren" @close="close">
    <form id="ticket-manual-booking-form" class="modalform" @submit.prevent="submit">
      <p class="field ticket-manual-booking-modal_seats">{{ seatLabels.join(' · ') }}</p>
      <label class="field field--3">
        Name
        <input v-model.trim="form.name" type="text" maxlength="255" placeholder="optional" />
      </label>
      <label class="field field--3">
        E-Mail
        <input v-model.trim="form.email" type="email" maxlength="255" placeholder="optional" />
      </label>
      <label class="field">
        Interne Notiz
        <textarea v-model="form.note" rows="2" maxlength="2000" placeholder="z.B. reserviert für den Vorstand, telefonische Buchung …" />
      </label>
      <label v-if="form.email" class="field ticket-manual-booking-modal_check">
        <input v-model="form.sendEmail" type="checkbox" />
        Ticket an diese Adresse schicken
      </label>
      <div v-if="error" class="app-modal_error">{{ error }}</div>
    </form>

    <template #actions>
      <AppButton variant="secondary" :disabled="saving" @click="close">Abbrechen</AppButton>
      <AppButton type="submit" form="ticket-manual-booking-form" variant="primary" :disabled="saving">
        {{ saving ? 'Speichert…' : 'Als besetzt markieren' }}
      </AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref } from 'vue'
import { useTicketsStore } from '@stores/tickets'
import AppButton from '@components/ui/AppButton.vue'
import AppModal from '@components/ui/AppModal.vue'

// state = neuer Stand der Verwaltung (bookings/…); conflict = Plätze waren schon belegt
const emit = defineEmits(['saved', 'conflict'])
const store = useTicketsStore()

const modal = ref(null)
const showId = ref(null)
const seatIds = ref([])
const seatLabels = ref([])
const form = ref({})
const saving = ref(false)
const error = ref(null)

function open(show, seats) {
  showId.value = show
  seatIds.value = seats.map(seat => seat.id)
  seatLabels.value = seats.map(seat => seat.display)
  form.value = { name: '', email: '', note: '', sendEmail: true }
  error.value = null
  modal.value?.open()
}

function close() {
  modal.value?.close()
}

async function submit() {
  saving.value = true
  error.value = null
  try {
    const result = await store.manualBooking(showId.value, { seatIds: seatIds.value, ...form.value })
    if (result?.success) {
      emit('saved', result.data)
      close()
      return
    }
    if (result?.bookings) emit('conflict', result)
    error.value = result?.error || 'Konnte nicht gespeichert werden.'
  } catch (e) {
    error.value = e.message
  } finally {
    saving.value = false
  }
}

defineExpose({ open, close })
</script>
