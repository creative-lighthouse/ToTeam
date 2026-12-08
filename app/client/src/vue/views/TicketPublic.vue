<template>
  <div class="section section--TicketPublicPage">
    <div class="section_content">
      <div v-if="loading" class="section_infobox"><p>Lade Ticket…</p></div>
      <div v-else-if="error" class="section_infobox error"><p>{{ error }}</p></div>

      <template v-else-if="booking">
        <p v-if="justBooked && !cancelled" class="ticket-public_success" role="status">
          <strong>Gebucht!</strong>
          {{ route.query.mail === '0'
            ? 'Die Bestätigungsmail konnte gerade nicht verschickt werden — speichere dir diese Seite oder notiere die Buchungsnummer.'
            : 'Die Tickets sind auch per E-Mail unterwegs.' }}
        </p>

        <article class="ticket-public_card" :class="{ 'is-cancelled': cancelled }">
          <img v-if="booking.Event?.ImageURL" :src="booking.Event.ImageURL" alt="" class="ticket-public_image" />
          <div class="ticket-public_body">
            <p class="ticket-public_org">{{ booking.Event?.OrganizationTitle }}</p>
            <h1 class="hl2 ticket-public_title">{{ booking.Event?.Title }}</h1>
            <p class="ticket-public_date">{{ booking.Show?.DateLabel }}<template v-if="booking.Show?.Title"> · {{ booking.Show.Title }}</template></p>
            <p v-if="address" class="ticket-public_address">{{ address }}</p>

            <p v-if="cancelled" class="ticket-public_cancelled">Diese Buchung ist storniert.</p>

            <div class="ticket-public_code-row">
              <canvas v-show="!cancelled" ref="qrCanvas" class="ticket-public_qr" aria-hidden="true" />
              <div>
                <p class="ticket-public_label">Buchungsnummer</p>
                <p class="ticket-public_code">{{ booking.Code }}</p>
                <p class="ticket-public_label">Auf den Namen</p>
                <p>{{ booking.Name }}</p>
              </div>
            </div>

            <p class="ticket-public_label">{{ booking.Seats.length === 1 ? 'Platz' : `${booking.Seats.length} Plätze` }}</p>
            <ul class="ticket-public_seats">
              <li v-for="seat in booking.Seats" :key="seat">{{ seat }}</li>
            </ul>

            <p v-if="booking.Show?.Info" class="ticket-public_info">{{ booking.Show.Info }}</p>
          </div>
        </article>

        <div class="ticket-public_actions">
          <AppButton v-if="booking.Event" variant="secondary" :to="{ name: 'EventDetail', params: { segment: booking.Event.URLSegment } }">Zum Event</AppButton>
          <AppButton v-if="booking.CanCancel" variant="danger" :disabled="cancelling" @click="cancel">
            {{ cancelling ? 'Wird storniert…' : 'Buchung stornieren' }}
          </AppButton>
        </div>
        <p v-if="actionError" class="app-modal_error" role="alert">{{ actionError }}</p>
      </template>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, nextTick, onMounted } from 'vue'
import { useRoute } from 'vue-router'
import QRCode from 'qrcode'
import { usePageHeaderStore } from '@stores/pageHeader'
import { useTicketsStore } from '@stores/tickets'
import AppButton from '@components/ui/AppButton.vue'
import { formatAddress } from '@utils/orgEvents'

const route = useRoute()
const store = useTicketsStore()
usePageHeaderStore().setHeader('Dein Ticket', '')

const loading = ref(true)
const error = ref(null)
const booking = ref(null)
const cancelling = ref(false)
const actionError = ref(null)
const qrCanvas = ref(null)

const justBooked = computed(() => route.query.new === '1')
const cancelled = computed(() => booking.value?.Status === 'cancelled')
const address = computed(() => (booking.value?.Event ? formatAddress(booking.value.Event) : ''))

async function drawQr() {
  await nextTick()
  if (!qrCanvas.value || !booking.value || cancelled.value) return
  // Der Code allein — am Einlass lässt er sich in der Buchungsverwaltung suchen
  QRCode.toCanvas(qrCanvas.value, booking.value.Code, { width: 132, margin: 1, color: { dark: '#000000', light: '#ffffff' } })
}

async function cancel() {
  const seats = booking.value.Seats.length === 1 ? 'deinen Platz' : `deine ${booking.value.Seats.length} Plätze`
  if (!confirm(`Buchung wirklich stornieren? Damit gibst du ${seats} wieder frei.`)) return
  cancelling.value = true
  actionError.value = null
  try {
    const data = await store.cancelTicket(route.params.token)
    booking.value = data.booking
  } catch (e) {
    actionError.value = e.message
  } finally {
    cancelling.value = false
  }
}

onMounted(async () => {
  try {
    booking.value = (await store.fetchTicket(route.params.token)).booking
    usePageHeaderStore().setHeader('Dein Ticket', booking.value.Event?.Title ?? '')
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
  drawQr()
})
</script>
