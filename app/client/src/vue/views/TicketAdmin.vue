<template>
  <div class="section section--TicketAdminPage">
    <div class="section_content">
      <div v-if="loading" class="section_infobox"><p>Lade Buchungen…</p></div>
      <div v-else-if="error" class="section_infobox error">
        <p>{{ error }}</p>
        <AppButton :to="{ name: 'EventDetail', params: { segment: route.params.segment } }" variant="secondary">Zum Event</AppButton>
      </div>

      <template v-else-if="overview">
        <div class="ticket-admin_bar">
          <AppButton :to="{ name: 'EventDetail', params: { segment: route.params.segment } }" variant="secondary" size="small">Zum Event</AppButton>
          <AppButton
            v-for="plan in overview.plans"
            :key="plan.ID"
            variant="secondary"
            size="small"
            :to="{ name: 'SeatingPlan', params: { id: plan.ID } }"
          >Sitzplan „{{ plan.Title }}“ bearbeiten</AppButton>
          <AppButton v-if="overview.plans.length && overview.CanManagePlans" variant="secondary" size="small" @click="seatingCreateModal?.open()">+ Sitzplan</AppButton>
          <AppButton v-if="overview.plans.length" variant="primary" size="small" @click="showForm?.open()">+ Vorstellung</AppButton>
        </div>

        <p v-if="!overview.IsPublic" class="ticket-admin_warning" role="status">
          Das Event ist nicht öffentlich. Gäste können erst buchen, wenn du es auf der Event-Seite öffentlich stellst —
          von Hand eintragen kannst du trotzdem.
        </p>

        <div v-if="!overview.plans.length" class="section_infobox">
          <p>Für dieses Event gibt es noch keinen Sitzplan. Lege einen an oder kopiere einen vorbereiteten Saal, dann kannst du Vorstellungen dafür freigeben.</p>
          <AppButton v-if="overview.CanManagePlans" variant="primary" @click="seatingCreateModal?.open()">Sitzplan hinzufügen</AppButton>
        </div>

        <div v-else-if="!overview.shows.length" class="section_infobox">
          <p>Noch keine Vorstellungen. Lege für jeden Termin, an dem Gäste Plätze buchen sollen, eine Vorstellung an.</p>
          <AppButton variant="primary" @click="showForm?.open()">+ Vorstellung</AppButton>
        </div>

        <template v-else>
          <ul class="ticket-admin_shows" aria-label="Vorstellungen">
            <li v-for="show in overview.shows" :key="show.ID">
              <button
                type="button"
                class="ticket-admin_show"
                :class="{ 'is-active': show.ID === selectedShowId, 'is-past': show.IsPast }"
                :aria-pressed="show.ID === selectedShowId"
                @click="selectShow(show.ID)"
              >
                <span class="ticket-admin_show-date">{{ show.DateLabel }}</span>
                <span v-if="show.Title" class="ticket-admin_show-title">{{ show.Title }}</span>
                <span class="ticket-admin_show-stats">{{ show.TakenCount }} / {{ show.SeatCount }} belegt</span>
                <span class="ticket-admin_show-status" :class="`is-${showStatus(show).key}`">{{ showStatus(show).label }}</span>
              </button>
            </li>
          </ul>

          <template v-if="state">
            <div class="ticket-admin_layout">
              <section class="ticket-admin_plan-card">
                <div class="ticket-admin_plan-head">
                  <h2 class="hl3">{{ state.show.DateLabel }}</h2>
                  <div class="ticket-admin_plan-actions">
                    <AppButton variant="secondary" size="small" @click="copyBookingLink">{{ linkCopied ? 'Link kopiert' : 'Buchungslink kopieren' }}</AppButton>
                    <AppButton variant="secondary" size="small" @click="toggleOpen">{{ state.show.BookingOpen ? 'Buchung schließen' : 'Buchung öffnen' }}</AppButton>
                    <AppButton variant="secondary" size="small" @click="showForm?.open(state.show)">Bearbeiten</AppButton>
                  </div>
                </div>
                <p class="ticket-admin_hint">
                  Freie Plätze antippen, um sie auszuwählen und von Hand als besetzt zu markieren. Ein belegter Platz öffnet seine Buchung.
                </p>
                <SeatingViewer
                  v-if="state.plan"
                  :key="state.show.ID"
                  class="ticket-admin_plan"
                  :items="state.plan.items"
                  :walls="state.plan.walls"
                  :images="state.plan.images"
                  :seat-states="seatStates"
                  :clickable-states="['free', 'selected', 'taken', 'manual', 'highlight']"
                  :seat-hint="seatHint"
                  @seat="onSeat"
                  @image-error="loadState"
                />
                <ul class="ticket-booking_legend" aria-label="Legende">
                  <li><span class="ticket-booking_swatch ticket-booking_swatch--free" /> frei</li>
                  <li><span class="ticket-booking_swatch ticket-booking_swatch--taken" /> online gebucht</li>
                  <li><span class="ticket-booking_swatch ticket-booking_swatch--manual" /> von Hand blockiert</li>
                  <li><span class="ticket-booking_swatch ticket-booking_swatch--selected" /> ausgewählt</li>
                </ul>
                <div v-if="selectedSeatIds.length" class="ticket-admin_selection" role="status">
                  <span>{{ selectedSeatIds.length === 1 ? '1 Platz ausgewählt' : `${selectedSeatIds.length} Plätze ausgewählt` }}</span>
                  <AppButton variant="secondary" size="small" @click="selectedSeatIds = []">Auswahl aufheben</AppButton>
                  <AppButton variant="primary" size="small" @click="openManual">Als besetzt markieren</AppButton>
                </div>
                <p v-if="state.orphanedSeats.length" class="ticket-admin_warning">
                  {{ state.orphanedSeats.length === 1 ? 'Ein gebuchter Platz fehlt' : `${state.orphanedSeats.length} gebuchte Plätze fehlen` }}
                  im Sitzplan: {{ state.orphanedSeats.map(seat => seat.SeatLabel).join(', ') }}. Die Buchungen bestehen weiter.
                </p>
              </section>

              <section class="ticket-admin_list-card">
                <div class="ticket-admin_list-head">
                  <h2 class="hl3">Buchungen ({{ activeBookings.length }})</h2>
                  <label class="ticket-admin_filter">
                    <input v-model="showCancelled" type="checkbox" /> stornierte zeigen
                  </label>
                </div>
                <input v-model="search" class="input ticket-admin_search" type="search" placeholder="Name, E-Mail, Buchungsnummer oder Platz" />
                <p v-if="!filteredBookings.length" class="ticket-admin_hint">Keine Buchungen{{ search ? ' gefunden' : '' }}.</p>
                <ul class="ticket-admin_bookings">
                  <li v-for="booking in filteredBookings" :key="booking.ID">
                    <button
                      type="button"
                      class="ticket-admin_booking"
                      :class="{ 'is-cancelled': booking.Status === 'cancelled', 'is-active': booking.ID === highlightedBookingId }"
                      @click="openBooking(booking)"
                    >
                      <span class="ticket-admin_booking-name">{{ booking.Name || (booking.Source === 'manual' ? 'Blockiert' : 'Ohne Namen') }}</span>
                      <span class="ticket-admin_booking-code">{{ booking.Code }}</span>
                      <span class="ticket-admin_booking-seats">{{ booking.Seats.join(' · ') }}</span>
                      <span v-if="booking.Source === 'manual'" class="ticket-admin_booking-tag">von Hand</span>
                      <span v-if="booking.Status === 'cancelled'" class="ticket-admin_booking-tag">storniert</span>
                    </button>
                  </li>
                </ul>
              </section>
            </div>
          </template>
        </template>
      </template>
    </div>

    <TicketShowFormModal
      v-if="event"
      ref="showForm"
      :event-id="event.ID"
      :plans="overview?.plans ?? []"
      :appointments="appointments"
      @saved="onShowSaved"
      @deleted="onShowDeleted"
    />
    <OrgEventSeatingCreateModal
      v-if="event && overview?.CanManagePlans"
      ref="seatingCreateModal"
      :event-id="event.ID"
      :copy-sources="overview.copySources"
      @created="onSeatingCreated"
    />
    <TicketManualBookingModal ref="manualModal" @saved="onManualSaved" @conflict="applyState" />
    <TicketBookingDetailModal ref="detailModal" @changed="applyState" @close="highlightedBookingId = null" />
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { usePageHeaderStore } from '@stores/pageHeader'
import { useTicketsStore } from '@stores/tickets'
import { useOrgEventsStore } from '@stores/orgEvents'
import OrgEventSeatingCreateModal from '@components/events/OrgEventSeatingCreateModal.vue'
import AppButton from '@components/ui/AppButton.vue'
import SeatingViewer from '@components/seating/SeatingViewer.vue'
import TicketShowFormModal from '@components/tickets/TicketShowFormModal.vue'
import TicketManualBookingModal from '@components/tickets/TicketManualBookingModal.vue'
import TicketBookingDetailModal from '@components/tickets/TicketBookingDetailModal.vue'
import { seatDisplay } from '@utils/seatingItems'

const route = useRoute()
const router = useRouter()
const store = useTicketsStore()
const orgEventsStore = useOrgEventsStore()
const pageHeader = usePageHeaderStore()
pageHeader.setHeader('Buchungen', '')

const loading = ref(true)
const error = ref(null)
const event = ref(null)
const appointments = ref([])
const overview = ref(null)
const selectedShowId = ref(null)
// Stand der gewählten Vorstellung (GET tickets/bookings/{id})
const state = ref(null)
const selectedSeatIds = ref([])
const highlightedBookingId = ref(null)
const search = ref('')
const showCancelled = ref(false)
const linkCopied = ref(false)
const seatingCreateModal = ref(null)
const showForm = ref(null)
const manualModal = ref(null)
const detailModal = ref(null)

const bookingsById = computed(() => new Map((state.value?.bookings ?? []).map(booking => [booking.ID, booking])))
const seatsById = computed(() => new Map((state.value?.plan?.items ?? []).filter(i => i.type === 'seat').map(i => [i.id, i])))
const activeBookings = computed(() => (state.value?.bookings ?? []).filter(booking => booking.Status !== 'cancelled'))

const seatStates = computed(() => {
  const states = {}
  const owners = state.value?.seatOwners ?? {}
  Object.entries(owners).forEach(([seatId, bookingId]) => {
    if (bookingId === highlightedBookingId.value) states[seatId] = 'highlight'
    else states[seatId] = bookingsById.value.get(bookingId)?.Source === 'manual' ? 'manual' : 'taken'
  })
  selectedSeatIds.value.forEach(id => { states[id] = 'selected' })
  return states
})

const filteredBookings = computed(() => {
  const term = search.value.trim().toLowerCase()
  return (state.value?.bookings ?? [])
    .filter(booking => showCancelled.value || booking.Status !== 'cancelled')
    .filter(booking => !term || [booking.Name, booking.Email, booking.Code, booking.Note, ...booking.Seats]
      .some(value => String(value ?? '').toLowerCase().includes(term)))
})

function showStatus(show) {
  if (show.IsPast) return { key: 'past', label: 'vorbei' }
  if (show.IsBookable) return { key: 'open', label: 'buchbar' }
  return { key: 'closed', label: show.BookingOpen ? 'nicht öffentlich' : 'geschlossen' }
}

function seatHint(item) {
  const bookingId = state.value?.seatOwners?.[item.id]
  const booking = bookingId ? bookingsById.value.get(bookingId) : null
  if (!booking) return 'frei'
  return booking.Name || (booking.Source === 'manual' ? 'blockiert' : booking.Code)
}

function onSeat(seatId) {
  const bookingId = state.value?.seatOwners?.[seatId]
  if (bookingId) {
    const booking = bookingsById.value.get(bookingId)
    if (booking) openBooking(booking)
    return
  }
  selectedSeatIds.value = selectedSeatIds.value.includes(seatId)
    ? selectedSeatIds.value.filter(id => id !== seatId)
    : [...selectedSeatIds.value, seatId]
}

function openBooking(booking) {
  highlightedBookingId.value = booking.Status === 'cancelled' ? null : booking.ID
  detailModal.value?.open(booking)
}

function openManual() {
  const seats = selectedSeatIds.value
    .map(id => seatsById.value.get(id))
    .filter(Boolean)
    .map(seat => ({ id: seat.id, display: seatDisplay(seat.row, seat.label) }))
  manualModal.value?.open(selectedShowId.value, seats)
}

function applyState(next) {
  if (!next?.show) return
  state.value = {
    ...state.value,
    ...next,
    plan: next.plan ?? state.value?.plan,
  }
  // Vergebene Plätze fallen aus der Auswahl
  const owners = next.seatOwners ?? {}
  selectedSeatIds.value = selectedSeatIds.value.filter(id => !owners[id])
  // Zahlen in der Vorstellungsliste nachziehen
  overview.value.shows = overview.value.shows.map(show => (show.ID === next.show.ID ? next.show : show))
}

function onManualSaved(next) {
  selectedSeatIds.value = []
  applyState(next)
}

async function loadState() {
  if (!selectedShowId.value) return
  try {
    state.value = await store.fetchBookings(selectedShowId.value)
  } catch (e) {
    error.value = e.message
  }
}

async function selectShow(showId) {
  selectedShowId.value = showId
  selectedSeatIds.value = []
  highlightedBookingId.value = null
  state.value = null
  router.replace({ query: { ...route.query, show: showId } })
  await loadState()
}

async function toggleOpen() {
  try {
    const show = await store.saveShow(event.value.ID, state.value.show.ID, { bookingOpen: !state.value.show.BookingOpen })
    onShowSaved(show)
  } catch (e) {
    alert(e.message)
  }
}

async function copyBookingLink() {
  const url = `${window.location.origin}/app/events/${route.params.segment}/tickets?show=${selectedShowId.value}`
  try {
    await navigator.clipboard.writeText(url)
    linkCopied.value = true
    setTimeout(() => { linkCopied.value = false }, 2000)
  } catch {
    window.prompt('Buchungslink:', url)
  }
}

async function onShowSaved(show) {
  const exists = overview.value.shows.some(entry => entry.ID === show.ID)
  overview.value.shows = exists
    ? overview.value.shows.map(entry => (entry.ID === show.ID ? show : entry))
    : [...overview.value.shows, show].sort((a, b) => `${a.Date}${a.TimeStart}`.localeCompare(`${b.Date}${b.TimeStart}`))
  if (show.ID === selectedShowId.value) state.value = { ...state.value, show }
  else await selectShow(show.ID)
}

function onShowDeleted(showId) {
  overview.value.shows = overview.value.shows.filter(show => show.ID !== showId)
  if (selectedShowId.value === showId) {
    state.value = null
    selectedShowId.value = null
    if (overview.value.shows.length) selectShow(overview.value.shows[0].ID)
  }
}

function onSeatingCreated({ seatingId, droppedImages }) {
  router.push({ name: 'SeatingPlan', params: { id: seatingId }, query: droppedImages ? { droppedImages } : {} })
}

onMounted(async () => {
  try {
    const eventData = await orgEventsStore.fetchEvent(route.params.segment)
    if (!eventData.isInternal) throw new Error('Nur Mitglieder der Organisation können Buchungen verwalten.')
    event.value = eventData.event
    appointments.value = eventData.appointments ?? []
    pageHeader.setHeader('Buchungen', event.value.Title)
    overview.value = await store.fetchOverview(event.value.ID)
    if (!overview.value.CanManageBookings) {
      throw new Error('Dir fehlt das Recht „Vorstellungen & Ticketbuchungen verwalten“ in dieser Organisation.')
    }
    const requested = Number(route.query.show)
    const upcoming = overview.value.shows.find(show => !show.IsPast)
    const preset = overview.value.shows.find(show => show.ID === requested) ?? upcoming ?? overview.value.shows[0]
    if (preset) await selectShow(preset.ID)
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
})
</script>
