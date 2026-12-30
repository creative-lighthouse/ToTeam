<template>
  <div class="section section--TicketPublicPage">
    <div class="section_content">
      <AppState v-if="loading" kind="loading">Lade Ticket…</AppState>
      <AppState v-else-if="error" kind="error">{{ error }}</AppState>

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
            <TicketPriceGroups v-if="booking.PriceGroups" :groups="booking.PriceGroups" />
            <ul v-else class="ticket-public_seats">
              <li v-for="seat in booking.SeatGroups ?? booking.Seats" :key="seat">{{ seat }}</li>
            </ul>
            <p v-if="booking.TotalPrice" class="ticket-public_pay-hint">Bezahlt wird nicht online, sondern direkt beim Veranstalter.</p>

            <p v-if="booking.Show?.Info" class="ticket-public_info">{{ booking.Show.Info }}</p>
          </div>
        </article>

        <!-- Sitzplan mit den eigenen Plätzen; alle anderen ausgegraut (frei heller als belegt), live -->
        <section v-if="planOpen" class="ticket-public_plan-card" aria-label="Sitzplan">
          <p v-if="planError" class="app-modal_error" role="alert">{{ planError }}</p>
          <p v-else-if="!planData" class="ticket-public_label">Lade Sitzplan…</p>
          <template v-else>
            <SeatingViewer
              class="ticket-public_plan"
              :items="planData.plan.items"
              :walls="planData.plan.walls"
              :images="planData.plan.images"
              :seat-states="planStates"
              :seat-classes="seatClassColors(planData.plan)"
              :clickable-states="[]"
              aria-label="Sitzplan mit deinen Plätzen"
              @image-error="loadPlan"
            />
            <ul class="ticket-booking_legend" aria-label="Legende">
              <li><span class="ticket-booking_swatch ticket-booking_swatch--own" /> {{ ownCount === 1 ? 'dein Platz' : 'deine Plätze' }}</li>
              <li><span class="ticket-booking_swatch ticket-booking_swatch--muted-free" /> noch frei</li>
              <li><span class="ticket-booking_swatch ticket-booking_swatch--taken" /> von anderen gebucht</li>
            </ul>
          </template>
        </section>

        <div class="ticket-public_actions">
          <AppButton v-if="!cancelled && booking.SeatIDs?.length" variant="secondary" @click="togglePlan">
            {{ planOpen ? 'Sitzplan ausblenden' : 'Sitzplan anzeigen' }}
          </AppButton>
          <AppButton v-if="booking.CanCancel" variant="danger" :disabled="cancelling" @click="cancel">
            {{ cancelling ? 'Wird storniert…' : 'Buchung stornieren' }}
          </AppButton>
        </div>
        <p v-if="actionError" class="app-modal_error" role="alert">{{ actionError }}</p>
        <TicketPoweredBy class="ticket-public_powered" />
      </template>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, nextTick, onMounted, onUnmounted } from 'vue'
import { useRoute } from 'vue-router'
import QRCode from 'qrcode'
import { usePageHeaderStore } from '@stores/pageHeader'
import { useTicketsStore } from '@stores/tickets'
import AppButton from '@components/ui/AppButton.vue'
import SeatingViewer from '@components/seating/SeatingViewer.vue'
import TicketPoweredBy from '@components/tickets/TicketPoweredBy.vue'
import TicketPriceGroups from '@components/tickets/TicketPriceGroups.vue'
import { seatClassColors } from '@utils/priceClasses'
import { formatAddress } from '@utils/orgEvents'
import { confirmDialog } from '@utils/confirm'
import AppState from '@components/ui/AppState.vue'

const route = useRoute()
const store = useTicketsStore()
usePageHeaderStore().setHeader('Dein Ticket', '')

const loading = ref(true)
const error = ref(null)
const booking = ref(null)
const cancelling = ref(false)
const actionError = ref(null)
const qrCanvas = ref(null)
const planOpen = ref(false)
const planData = ref(null)
const planError = ref(null)
let planTimer = null
let polling = false

// Belegung live nachziehen, solange der Plan offen ist
const PLAN_LIVE_MS = 4000

const ownCount = computed(() => planData.value?.own.length ?? 0)
const planStates = computed(() => {
  const states = {}
  for (const item of planData.value?.plan.items ?? []) {
    if (item.type === 'seat') states[item.id] = 'muted-free'
  }
  planData.value?.taken.forEach(id => { states[id] = 'muted-taken' })
  planData.value?.own.forEach(id => { states[id] = 'own' })
  return states
})

async function loadPlan() {
  planError.value = null
  try {
    planData.value = await store.fetchTicketPlan(route.params.token)
  } catch (e) {
    planError.value = e.message
  }
}

async function pollPlan() {
  if (document.hidden || polling || !planData.value) return
  polling = true
  try {
    const data = await store.fetchTicketPlan(route.params.token, planData.value.fingerprint)
    if (!data.unchanged) planData.value = { ...planData.value, ...data }
  } catch {
    // Beim nächsten Mal wieder
  } finally {
    polling = false
  }
}

function togglePlan() {
  planOpen.value = !planOpen.value
  clearInterval(planTimer)
  if (!planOpen.value) return
  if (!planData.value) loadPlan()
  planTimer = setInterval(pollPlan, PLAN_LIVE_MS)
  nextTick(() => document.querySelector('.ticket-public_plan-card')?.scrollIntoView({ behavior: 'smooth', block: 'nearest' }))
}

onUnmounted(() => clearInterval(planTimer))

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
  if (!await confirmDialog({ title: `Buchung wirklich stornieren?`, text: `Damit gibst du ${seats} wieder frei.`, confirmLabel: 'Stornieren', danger: true })) return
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
