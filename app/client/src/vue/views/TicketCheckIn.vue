<template>
  <!--
    Einlasskontrolle einer Vorstellung. Mehrere Geräte gleichzeitig: jedes fragt alle
    zwei Sekunden nach dem Stand (GET tickets/checkin mit Fingerabdruck — ohne Änderung
    kommt fast nichts zurück). Plätze sind frei (grün), gebucht (blau, noch niemand da)
    oder besetzt (rot, abgehakt — mit oder ohne Buchung),
    rot = abgehakt (sitzt jemand). Antippen hakt ab bzw. nimmt zurück — auch ungebuchte
    Plätze (freie Platzwahl). Der Scanner lässt ein ganzes Ticket auf einmal ein.
  -->
  <div class="section section--TicketCheckInPage" :class="{ 'has-menu': authStore.isAuthenticated }">
    <div class="section_content">
      <AppState v-if="loading" kind="loading">Lade Einlasskontrolle…</AppState>
      <AppState v-else-if="error" kind="error">
        <p>{{ error }}</p>
        <template #actions>
          <AppButton :to="{ name: 'EventDetail', params: { segment: route.params.segment } }" variant="secondary">Zum Event</AppButton>
        </template>
      </AppState>

      <div v-else class="ticket-checkin_frame">
        <header class="ticket-checkin_head">
          <select
            v-if="shows.length > 1"
            class="input ticket-checkin_show"
            :value="selectedShowId"
            aria-label="Vorstellung"
            @change="selectShow(Number($event.target.value))"
          >
            <option v-for="show in shows" :key="show.ID" :value="show.ID">
              {{ show.DateLabel }}{{ show.Title ? ` · ${show.Title}` : '' }}
            </option>
          </select>
          <p v-else class="ticket-checkin_show-label">{{ shows[0]?.DateLabel }}</p>

          <div class="ticket-checkin_stats" role="status" aria-live="polite">
            <span class="ticket-checkin_stat ticket-checkin_stat--checked"><strong>{{ stats.checked }}</strong> besetzt</span>
            <span class="ticket-checkin_stat ticket-checkin_stat--booked"><strong>{{ stats.booked }}</strong> gebucht</span>
            <span class="ticket-checkin_stat ticket-checkin_stat--free"><strong>{{ stats.free }}</strong> frei</span>
            <span class="ticket-checkin_live" :class="{ 'is-offline': offline }" :title="offline ? 'Keine Verbindung — Änderungen anderer Geräte fehlen' : 'Live mit allen Geräten'">
              {{ offline ? 'offline' : 'live' }}
            </span>
          </div>
        </header>

        <AppTabNav v-model="tab" :tabs="tabs" label="Einlass" class="ticket-checkin_tabs" />

        <!-- Plan -->
        <template v-if="tab === 'plan'">
          <p v-if="!state?.plan" class="ticket-booking_hint">Die Vorstellung hat keinen Sitzplan.</p>
          <SeatingViewer
            v-else
            :key="selectedShowId"
            class="ticket-checkin_plan"
            :items="state.plan.items"
            :walls="state.plan.walls"
            :images="state.plan.images"
            :seat-states="seatStates"
            :seat-classes="seatClassColors(state.plan)"
            :clickable-states="['free', 'booked', 'checked']"
            :seat-hint="seatHint"
            aria-label="Sitzplan der Einlasskontrolle"
            @seat="toggleSeat"
            @image-error="loadState(true)"
          />
        </template>

        <!-- Liste der Buchungen -->
        <div v-else-if="tab === 'list'" class="ticket-checkin_list-card">
          <AppSearchBar v-model="search" class="ticket-checkin_search app-search-bar--framed" placeholder="Name, Buchungsnummer oder Platz" />
          <p v-if="!filteredBookings.length" class="ticket-booking_hint">Keine Buchungen{{ search ? ' gefunden' : '' }}.</p>
          <ul class="ticket-checkin_bookings">
            <li v-for="booking in filteredBookings" :key="booking.ID" class="ticket-checkin_booking" :class="`is-${bookingStatus(booking)}`">
              <div class="ticket-checkin_booking-text">
                <span class="ticket-checkin_booking-name">{{ booking.Name || (booking.Source === 'manual' ? 'Blockiert' : 'Ohne Namen') }}</span>
                <span class="ticket-checkin_booking-meta">{{ booking.Code }} · {{ booking.Seats.join(' · ') }}</span>
              </div>
              <AppButton
                size="small"
                :variant="bookingStatus(booking) === 'all' ? 'secondary' : 'primary'"
                @click="toggleBooking(booking)"
              >{{ bookingStatus(booking) === 'all' ? 'Zurücknehmen' : bookingStatus(booking) === 'some' ? 'Rest einlassen' : 'Einlassen' }}</AppButton>
            </li>
          </ul>
        </div>

        <!-- Scanner -->
        <div v-else class="ticket-checkin_scan-card">
          <TicketQrScanner ref="scanner" class="ticket-checkin_scanner" @scan="onScan" />
          <form class="ticket-checkin_code" @submit.prevent="onScan(manualCode)">
            <input v-model.trim="manualCode" class="input" type="text" placeholder="Buchungsnummer, z.B. K7MQ-4XPZ" autocapitalize="characters" autocomplete="off" />
            <AppButton type="submit" variant="primary" size="small" :disabled="!manualCode">Einlassen</AppButton>
          </form>
        </div>

      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { usePageHeaderStore } from '@stores/pageHeader'
import { useTicketsStore } from '@stores/tickets'
import { useAuthStore } from '@stores/auth'
import { useOrgEventsStore } from '@stores/orgEvents'
import AppButton from '@components/ui/AppButton.vue'
import AppSearchBar from '@components/ui/AppSearchBar.vue'
import AppTabNav from '@components/ui/AppTabNav.vue'
import SeatingViewer from '@components/seating/SeatingViewer.vue'
import TicketQrScanner from '@components/tickets/TicketQrScanner.vue'
import { seatDisplay } from '@utils/seatingItems'
import { groupSeatLabels } from '@utils/seatLabels'
import { toast } from '@utils/toast'
import { seatClassColors } from '@utils/priceClasses'
import { formatTime } from '@utils/format'
import AppState from '@components/ui/AppState.vue'

// Abgleich zwischen den Geräten
const LIVE_MS = 2000

const route = useRoute()
const router = useRouter()
const store = useTicketsStore()
const authStore = useAuthStore()
const orgEventsStore = useOrgEventsStore()
const pageHeader = usePageHeaderStore()
pageHeader.setHeader('Einlass', '')

const loading = ref(true)
const error = ref(null)
const shows = ref([])
const selectedShowId = ref(null)
const state = ref(null)
// Noch nicht bestätigte eigene Änderungen: Sitz-id → abgehakt ja/nein (überdecken den Serverstand)
const pending = ref({})
const tab = ref('plan')
const search = ref('')
const manualCode = ref('')
const offline = ref(false)
const scanner = ref(null)
let liveTimer = null
let polling = false

const tabs = [
  { id: 'plan', label: 'Sitzplan' },
  { id: 'list', label: 'Liste' },
  { id: 'scan', label: 'Scannen' },
]

const seats = computed(() => (state.value?.plan?.items ?? []).filter(item => item.type === 'seat'))
const seatsById = computed(() => new Map(seats.value.map(seat => [seat.id, seat])))
const bookingsById = computed(() => new Map((state.value?.bookings ?? []).map(booking => [booking.ID, booking])))

function isChecked(seatId) {
  if (seatId in pending.value) return pending.value[seatId]
  return Boolean(state.value?.checkedIn?.[seatId])
}

const seatStates = computed(() => {
  const states = {}
  const owners = state.value?.seatOwners ?? {}
  for (const seat of seats.value) {
    states[seat.id] = isChecked(seat.id) ? 'checked' : owners[seat.id] ? 'booked' : 'free'
  }
  return states
})

const stats = computed(() => {
  const result = { checked: 0, booked: 0, free: 0 }
  Object.values(seatStates.value).forEach(value => { result[value] += 1 })
  return result
})

const filteredBookings = computed(() => {
  const term = search.value.trim().toLowerCase()
  return (state.value?.bookings ?? []).filter(booking => !term
    || [booking.Name, booking.Code, booking.Code?.replace('-', ''), ...booking.Seats]
      .some(value => String(value ?? '').toLowerCase().includes(term)))
})

function seatName(seatId) {
  const seat = seatsById.value.get(seatId)
  return seat ? seatDisplay(seat.row, seat.label) : seatId
}

function seatHint(item) {
  const bookingId = state.value?.seatOwners?.[item.id]
  const booking = bookingId ? bookingsById.value.get(bookingId) : null
  const check = state.value?.checkedIn?.[item.id]
  const parts = []
  if (booking) parts.push(booking.Name || booking.Code)
  if (check) {
    const time = formatTime(check.At)
    const detail = [check.By && `von ${check.By}`, time && `um ${time}`].filter(Boolean).join(' ')
    parts.push(detail ? `besetzt (abgehakt ${detail})` : 'besetzt')
  }
  return parts.join(', ') || 'frei'
}

function bookingStatus(booking) {
  const checked = booking.SeatIDs.filter(id => isChecked(id)).length
  if (!booking.SeatIDs.length || !checked) return 'none'
  return checked === booking.SeatIDs.length ? 'all' : 'some'
}

/**
 * Rückmeldung als Toast (utils/toast.js). Einlass-Meldungen ersetzen einander nicht,
 * sie stapeln sich — so sieht man die letzten paar Aktionen. `undo` = { seatIds, checked }.
 */
function showNotice({ kind, title, text = '', undo = null }, duration) {
  const show = { ok: toast.success, info: toast.info, warning: toast.warning, error: toast.error }[kind] ?? toast.info
  show(title, {
    text,
    duration,
    action: undo ? { label: 'Rückgängig', onClick: () => setSeats(undo.seatIds, undo.checked) } : null,
  })
}

function applyState(next) {
  if (!next?.show || next.show.ID !== selectedShowId.value) return
  state.value = { ...state.value, ...next, plan: next.plan ?? state.value?.plan ?? null }
  shows.value = shows.value.map(show => (show.ID === next.show.ID ? { ...show, ...next.show } : show))
}

/** Abhaken/Zurücknehmen: sofort sichtbar, dann an den Server; bei Fehler zurück auf den Serverstand */
async function setSeats(seatIds, checked, { silent = false } = {}) {
  if (!seatIds.length) return
  const showId = selectedShowId.value
  pending.value = { ...pending.value, ...Object.fromEntries(seatIds.map(id => [id, checked])) }
  try {
    applyState(await store.setCheckIn(showId, seatIds, checked))
    offline.value = false
  } catch (e) {
    if (!silent) showNotice({ kind: 'error', title: 'Nicht gespeichert', text: e.message })
  } finally {
    const rest = { ...pending.value }
    seatIds.forEach(id => { if (rest[id] === checked) delete rest[id] })
    pending.value = rest
  }
}

function toggleSeat(seatId) {
  const checked = !isChecked(seatId)
  const label = groupSeatLabels([seatName(seatId)])[0]
  setSeats([seatId], checked)
  showNotice({
    kind: checked ? 'ok' : 'info',
    title: checked ? `${label} besetzt` : `${label} wieder ${state.value?.seatOwners?.[seatId] ? 'gebucht' : 'frei'}`,
    undo: { seatIds: [seatId], checked: !checked },
  }, 4000)
}

function toggleBooking(booking) {
  const checked = bookingStatus(booking) !== 'all'
  const seatIds = checked ? booking.SeatIDs.filter(id => !isChecked(id)) : booking.SeatIDs
  setSeats(seatIds, checked)
  showNotice({
    kind: checked ? 'ok' : 'info',
    title: checked ? `${booking.Name || booking.Code} eingelassen` : `${booking.Name || booking.Code} zurückgenommen`,
    text: booking.Seats.join(' · '),
    undo: { seatIds, checked: !checked },
  })
}

async function onScan(text) {
  if (!text || !selectedShowId.value) return
  manualCode.value = ''
  try {
    const result = await store.scanCheckIn(selectedShowId.value, text)
    applyState(result)
    const booking = result.booking
    const who = booking ? (booking.Name || booking.Code) : ''
    const seatsText = booking?.Seats?.join(' · ') ?? ''
    if (result.success) {
      const already = result.result === 'already'
      navigator.vibrate?.(already ? [80, 60, 80] : 120)
      showNotice({
        kind: already ? 'warning' : 'ok',
        title: already ? `${who}: schon eingelassen` : `${who} eingelassen`,
        text: seatsText,
        undo: already ? null : { seatIds: (booking.SeatIDs ?? []).filter(id => !result.alreadyCheckedIn.includes(id)), checked: false },
      }, 8000)
    } else {
      navigator.vibrate?.([200, 100, 200])
      scanner.value?.forget(text)
      showNotice({ kind: 'error', title: result.error || 'Ticket nicht gültig', text: who ? `${who} · ${seatsText}` : '' }, 8000)
    }
  } catch (e) {
    scanner.value?.forget(text)
    showNotice({ kind: 'error', title: 'Scan nicht verarbeitet', text: e.message })
  }
}

async function loadState(withPlan = false) {
  const showId = selectedShowId.value
  if (!showId) return
  try {
    const next = await store.fetchCheckIn(showId, { withPlan, fingerprint: withPlan ? '' : state.value?.fingerprint })
    offline.value = false
    if (!next.unchanged) applyState(next)
  } catch (e) {
    if (withPlan) error.value = e.message
    else offline.value = true
  }
}

async function poll() {
  if (document.hidden || polling || !state.value) return
  polling = true
  try {
    await loadState(false)
  } finally {
    polling = false
  }
}

async function selectShow(showId) {
  selectedShowId.value = showId
  state.value = null
  pending.value = {}
  router.replace({ query: { ...route.query, show: showId } })
  await loadState(true)
}

function onVisible() {
  if (!document.hidden) poll()
}

onMounted(async () => {
  try {
    const eventData = await orgEventsStore.fetchEvent(route.params.segment)
    if (!eventData.isInternal) throw new Error('Nur Mitglieder der Organisation können den Einlass kontrollieren.')
    pageHeader.setHeader('Einlass', eventData.event.Title)
    const overview = await store.fetchOverview(eventData.event.ID)
    if (!overview.CanCheckIn) {
      throw new Error('Dir fehlt das Recht „Einlasskontrolle“ in dieser Organisation.')
    }
    shows.value = overview.shows
    if (!shows.value.length) throw new Error('Für dieses Event gibt es keine Vorstellungen.')
    const requested = Number(route.query.show)
    // Ohne Angabe: die heutige bzw. nächste Vorstellung
    const preset = shows.value.find(show => show.ID === requested) ?? shows.value.find(show => !show.IsPast) ?? shows.value[shows.value.length - 1]
    await selectShow(preset.ID)
    liveTimer = setInterval(poll, LIVE_MS)
    document.addEventListener('visibilitychange', onVisible)
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
})

onUnmounted(() => {
  clearInterval(liveTimer)
  document.removeEventListener('visibilitychange', onVisible)
})
</script>
