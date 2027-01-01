<template>
  <div class="section section--TicketAdminPage">
    <div class="section_content">
      <AppState v-if="loading" kind="loading">Lade Buchungen…</AppState>
      <AppState v-else-if="error" kind="error">
        <p>{{ error }}</p>
        <template #actions>
          <AppButton :to="{ name: 'EventDetail', params: { segment: route.params.segment } }" variant="secondary">Zum Event</AppButton>
        </template>
      </AppState>

      <template v-else-if="overview">
        <div class="ticket-admin_bar">
          <AppButton :to="{ name: 'EventDetail', params: { segment: route.params.segment } }" variant="secondary" size="small">Zum Event</AppButton>
          <AppButton
            v-for="plan in overview.plans"
            :key="plan.ID"
            variant="secondary"
            size="small"
            :to="plan.PageHash ? `/notes/${plan.PageHash}` : { name: 'SeatingPlan', params: { id: plan.ID } }"
          >Sitzplan „{{ plan.Title }}“ bearbeiten</AppButton>
          <AppButton
            v-if="overview.plans.length"
            variant="primary"
            size="small"
            :aria-haspopup="overview.CanManagePlans ? 'menu' : undefined"
            :aria-label="overview.CanManagePlans ? 'Neu: Vorstellung oder Sitzplan anlegen' : 'Vorstellung anlegen'"
            @click="onCreate"
          >+ Neu</AppButton>
          <ContextMenu ref="createMenu" />
          <AppButton
            v-if="overview.shows.length && overview.CanCheckIn"
            variant="secondary"
            size="small"
            :to="{ name: 'EventCheckIn', params: { segment: route.params.segment }, query: selectedShowId ? { show: selectedShowId } : {} }"
          >Einlasskontrolle</AppButton>
        </div>

        <p v-if="!overview.IsPublic && overview.shows.length" class="ticket-admin_warning" role="status">
          Das Event ist nicht öffentlich: Gäste buchen nur über den Buchungslink („Buchungslink kopieren“),
          nicht über die Event-Seite.
          <button type="button" class="ticket-admin_link-reset" @click="resetLink">{{ linkReset ? 'Neuer Link erzeugt' : 'Neuen Link erzeugen' }}</button>
        </p>

        <AppState v-if="!overview.plans.length">
          <p>Für dieses Event gibt es noch keinen Sitzplan. Lege einen an oder kopiere einen vorbereiteten Saal, dann kannst du Vorstellungen dafür freigeben.</p>
          <template #actions>
            <AppButton v-if="overview.CanManagePlans" variant="primary" @click="seatingCreateModal?.open()">Sitzplan hinzufügen</AppButton>
          </template>
        </AppState>

        <AppState v-else-if="!overview.shows.length">
          <p>Noch keine Vorstellungen. Lege für jeden Termin, an dem Gäste Plätze buchen sollen, eine Vorstellung an.</p>
          <template #actions>
            <AppButton variant="primary" @click="showForm?.open()">+ Vorstellung</AppButton>
          </template>
        </AppState>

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
                <span class="ticket-admin_show-date" :title="show.DateLabel">{{ shortWhen(show) }}</span>
                <span class="ticket-admin_show-meta">
                  <span class="ticket-admin_show-status" :class="`is-${showStatus(show).key}`">{{ showStatus(show).label }}</span>
                  <template v-if="show.Title"> • {{ show.Title }}</template>
                  • {{ show.TakenCount }}/{{ show.SeatCount }} belegt
                </span>
              </button>
            </li>
          </ul>

          <template v-if="state">
            <div class="ticket-admin_layout">
              <section class="ticket-admin_plan-card">
                <!-- Kopf: Hinweis, rechts die Aktionen der Vorstellung -->
                <div class="ticket-admin_plan-head">
                  <p class="ticket-admin_hint ticket-admin_plan-hint">
                    Plätze antippen oder ein Rechteck darüber ziehen, um sie auszuwählen. Ein belegter Platz öffnet seine Buchung.
                    Verschieben mit zwei Fingern, mittlerer Maustaste oder Umschalt + Mausrad.
                  </p>
                  <div class="ticket-admin_plan-actions">
                    <AppIconButton
                      variant="neutral"
                      :aria-label="linkCopied ? 'Link kopiert' : 'Buchungslink kopieren'"
                      :title="linkCopied ? 'Link kopiert' : 'Buchungslink kopieren'"
                      @click="copyBookingLink"
                    >
                      <component :is="linkCopied ? CheckIcon : Share2Icon" class="icon-mask" aria-hidden="true" />
                    </AppIconButton>
                    <AppIconButton
                      variant="neutral"
                      :aria-label="state.show.BookingOpen ? 'Buchung schließen' : 'Buchung öffnen'"
                      :title="state.show.BookingOpen ? 'Buchung ist offen — schließen' : 'Buchung ist geschlossen — öffnen'"
                      :class="{ 'ticket-admin_toggle--closed': !state.show.BookingOpen }"
                      @click="toggleOpen"
                    >
                      <EyeIcon class="icon-mask" aria-hidden="true" />
                    </AppIconButton>
                    <AppIconButton
                      variant="neutral"
                      aria-label="Vorstellung bearbeiten"
                      title="Vorstellung bearbeiten"
                      @click="showForm?.open(state.show)"
                    >
                      <PencilIcon aria-hidden="true" />
                    </AppIconButton>
                  </div>
                </div>

                <SeatingViewer
                  v-if="state.plan"
                  :key="state.show.ID"
                  class="ticket-admin_plan"
                  :items="state.plan.items"
                  :walls="state.plan.walls"
                  :images="state.plan.images"
                  :seat-states="seatStates"
                  :seat-classes="seatClasses"
                  :clickable-states="['free', 'selected', 'taken', 'manual', 'highlight']"
                  :seat-hint="seatHint"
                  box-select
                  @seat="onSeat"
                  @select-box="onSelectBox"
                  @image-error="loadState"
                />
                <ul class="ticket-booking_legend" aria-label="Legende">
                  <li><span class="ticket-booking_swatch ticket-booking_swatch--free" /> frei</li>
                  <li><span class="ticket-booking_swatch ticket-booking_swatch--taken" /> online gebucht</li>
                  <li><span class="ticket-booking_swatch ticket-booking_swatch--manual" /> von Hand blockiert</li>
                  <li v-if="state.checkedInUnbooked?.length"><span class="ticket-booking_swatch ticket-booking_swatch--checked" /> am Einlass besetzt</li>
                  <li><span class="ticket-booking_swatch ticket-booking_swatch--selected" /> ausgewählt</li>
                </ul>

                <!-- Auswahl bearbeiten: Klasse/Bereich setzen, freie Plätze blockieren -->
                <div v-if="selectedSeatIds.length" class="ticket-admin_selection" role="status">
                  <span class="ticket-admin_selection-count">
                    {{ selectedSeatIds.length === 1 ? '1 Platz ausgewählt' : `${selectedSeatIds.length} Plätze ausgewählt` }}
                  </span>
                  <select
                    v-if="priceClasses.length"
                    class="input ticket-admin_class-select"
                    aria-label="Preisklasse / Bereich"
                    :value="selectionClass"
                    :disabled="assigning"
                    @change="assignClass(Number($event.target.value))"
                  >
                    <option v-if="selectionClass === ''" value="" disabled>Verschiedene Klassen</option>
                    <option v-for="entry in priceClasses" :key="entry.ID" :value="entry.ID">{{ entry.Title }}</option>
                    <option :value="0">Ohne Klasse/Bereich</option>
                  </select>
                  <AppButton
                    variant="primary"
                    size="small"
                    :disabled="!freeSelectedIds.length"
                    :title="freeSelectedIds.length ? '' : 'Nur freie Plätze lassen sich blockieren'"
                    @click="openManual"
                  >{{ freeSelectedIds.length && freeSelectedIds.length < selectedSeatIds.length ? `${freeSelectedIds.length} freie blockieren` : 'Blockieren' }}</AppButton>
                  <button type="button" class="ticket-admin_selection-close" aria-label="Auswahl aufheben" title="Auswahl aufheben" @click="selectedSeatIds = []">✕</button>
                </div>
                <p v-if="state.orphanedSeats.length" class="ticket-admin_warning">
                  {{ state.orphanedSeats.length === 1 ? 'Ein gebuchter Platz fehlt' : `${state.orphanedSeats.length} gebuchte Plätze fehlen` }}
                  im Sitzplan: {{ state.orphanedSeats.map(seat => seat.SeatLabel).join(', ') }}. Die Buchungen bestehen weiter.
                </p>
              </section>

              <div class="ticket-admin_side">
              <!-- Preisklassen des Events: auf einen Blick, Klick bearbeitet -->
              <section class="ticket-admin_list-card ticket-admin_classes-card">
                <div class="ticket-admin_list-head">
                  <h2 class="hl3">Preisklassen</h2>
                  <AppButton variant="secondary" size="small" @click="priceClassModal?.open(null, priceClasses.map(entry => entry.Color))" aria-label="Preisklasse anlegen">+ Neu</AppButton>
                </div>
                <p v-if="!priceClasses.length" class="ticket-admin_hint">
                  Noch keine. Mit Preisklassen (z.B. Parkett, Loge) siehst du und sehen Gäste, welcher Platz in welchem Bereich liegt — optional mit Preis.
                </p>
                <ul v-else class="ticket-admin_classes">
                  <li v-for="entry in priceClasses" :key="entry.ID">
                    <button type="button" class="ticket-admin_class" title="Bearbeiten" @click="priceClassModal?.open(entry)">
                      <span class="price-class-dot" :class="`has-class-${entry.Color}`" aria-hidden="true" />
                      <span class="ticket-admin_class-title">{{ entry.Title }}</span>
                      <span class="ticket-admin_class-meta">{{ classSeatCounts[entry.ID] ?? 0 }} Plätze</span>
                      <span class="ticket-admin_class-price">{{ entry.Price !== null ? formatCurrency(entry.Price) : 'ohne Preis' }}</span>
                    </button>
                  </li>
                </ul>
                <p v-if="priceClasses.length && unassignedCount" class="ticket-admin_hint">
                  {{ unassignedCount === 1 ? '1 Platz hat' : `${unassignedCount} Plätze haben` }} noch keine Preisklasse.
                </p>
              </section>

              <section class="ticket-admin_list-card">
                <div class="ticket-admin_list-head">
                  <h2 class="hl3">Buchungen ({{ activeBookings.length }})</h2>
                  <label class="ticket-admin_filter">
                    <input v-model="showCancelled" type="checkbox" /> stornierte zeigen
                  </label>
                </div>
                <AppSearchBar v-model="search" class="ticket-admin_search app-search-bar--framed" placeholder="Name, E-Mail, Buchungsnummer oder Platz" />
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
                      <span class="ticket-admin_booking-seats">{{ (booking.SeatGroups ?? booking.Seats).join(' · ') }}</span>
                      <span v-if="booking.Source === 'manual'" class="ticket-admin_booking-tag">von Hand</span>
                      <span v-if="booking.Status === 'cancelled'" class="ticket-admin_booking-tag">storniert</span>
                    </button>
                  </li>
                </ul>
              </section>
              </div>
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
    <TicketPriceClassModal
      v-if="event"
      ref="priceClassModal"
      :event-id="event.ID"
      @saved="onPriceClassesChanged"
      @deleted="onPriceClassesChanged"
    />
    <TicketManualBookingModal ref="manualModal" @saved="onManualSaved" @conflict="applyState" />
    <TicketBookingDetailModal ref="detailModal" @changed="applyState" @close="highlightedBookingId = null" />
  </div>
</template>

<script setup>
import { PencilIcon, EyeIcon, CheckIcon, Share2Icon } from '@lucide/vue'
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { toast } from '@utils/toast'
import { useRoute, useRouter } from 'vue-router'
import { usePageHeaderStore } from '@stores/pageHeader'
import { useTicketsStore } from '@stores/tickets'
import { useOrgEventsStore } from '@stores/orgEvents'
import OrgEventSeatingCreateModal from '@components/events/OrgEventSeatingCreateModal.vue'
import AppButton from '@components/ui/AppButton.vue'
import AppSearchBar from '@components/ui/AppSearchBar.vue'
import AppIconButton from '@components/ui/AppIconButton.vue'
import SeatingViewer from '@components/seating/SeatingViewer.vue'
import TicketShowFormModal from '@components/tickets/TicketShowFormModal.vue'
import TicketManualBookingModal from '@components/tickets/TicketManualBookingModal.vue'
import TicketBookingDetailModal from '@components/tickets/TicketBookingDetailModal.vue'
import TicketPriceClassModal from '@components/tickets/TicketPriceClassModal.vue'
import { seatClassColors } from '@utils/priceClasses'
import { seatDisplay } from '@utils/seatingItems'
import { confirmDialog } from '@utils/confirm'
import { formatCurrency } from '@utils/format'
import AppState from '@components/ui/AppState.vue'
import ContextMenu from '@components/ui/ContextMenu.vue'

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
const createMenu = ref(null)

/** "+ Neu": nur mit Sitzplan-Rechten gibt es eine Auswahl, sonst direkt eine Vorstellung */
function onCreate(event) {
  if (!overview.value?.CanManagePlans) {
    showForm.value?.open()
    return
  }
  createMenu.value?.open({ anchor: event.currentTarget }, [
    { label: 'Vorstellung', onClick: () => showForm.value?.open() },
    { label: 'Sitzplan', onClick: () => seatingCreateModal.value?.open() },
  ])
}
const manualModal = ref(null)
const detailModal = ref(null)
const priceClassModal = ref(null)

// ── Preisklassen ───────────────────────────────────────────────────────────
const assigning = ref(false)

const priceClasses = computed(() => state.value?.plan?.priceClasses ?? [])
const seatClasses = computed(() => seatClassColors(state.value?.plan))
const unassignedCount = computed(() => {
  const map = state.value?.plan?.seatClasses ?? {}
  let count = 0
  seatsById.value.forEach((_, id) => { if (!map[id]) count += 1 })
  return count
})
const classSeatCounts = computed(() => {
  const counts = {}
  const known = seatsById.value
  Object.entries(state.value?.plan?.seatClasses ?? {}).forEach(([seatId, classId]) => {
    if (known.has(seatId)) counts[classId] = (counts[classId] ?? 0) + 1
  })
  return counts
})
// Klasse der Auswahl fürs Dropdown: gemeinsame Klasse, 0 = keine, '' = gemischt
const selectionClass = computed(() => {
  const map = state.value?.plan?.seatClasses ?? {}
  const ids = new Set(selectedSeatIds.value.map(id => map[id] ?? 0))
  return ids.size === 1 ? [...ids][0] : ''
})
// Blockieren lassen sich nur freie Plätze der Auswahl
const freeSelectedIds = computed(() => {
  const owners = state.value?.seatOwners ?? {}
  const checked = new Set(state.value?.checkedInUnbooked ?? [])
  return selectedSeatIds.value.filter(id => !owners[id] && !checked.has(id))
})

/** Rechteck fügt zur Auswahl hinzu (auch belegte Plätze — für die Preisklasse) */
function onSelectBox({ ids }) {
  selectedSeatIds.value = [...new Set([...selectedSeatIds.value, ...ids])]
}

async function assignClass(classId) {
  if (!state.value?.plan || !selectedSeatIds.value.length) return
  assigning.value = true
  try {
    const result = await store.assignPriceClass(state.value.plan.id, selectedSeatIds.value, classId)
    state.value.plan = { ...state.value.plan, seatClasses: result.seatClasses, priceClasses: result.priceClasses }
  } catch (e) {
    toast.error('Nicht zugeordnet', { text: e.message })
  } finally {
    assigning.value = false
  }
}

/** Nach Anlegen/Bearbeiten/Löschen: Liste übernehmen, beim Löschen die Zuordnungen mit */
function onPriceClassesChanged(result) {
  if (!state.value?.plan) return
  let seatClassMap = state.value.plan.seatClasses ?? {}
  if (result.id) {
    seatClassMap = Object.fromEntries(Object.entries(seatClassMap).filter(([, classId]) => classId !== result.id))
  }
  state.value.plan = { ...state.value.plan, priceClasses: result.priceClasses, seatClasses: seatClassMap }
}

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
  // Am Einlass besetzt, ohne Buchung: nicht mehr wählbar
  ;(state.value?.checkedInUnbooked ?? []).forEach(id => { states[id] = 'checked' })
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


/** Kachel der Vorstellung: "01.01.26 19:00" */
function shortWhen(show) {
  if (!show.Date) return 'Ohne Datum'
  const [year, month, day] = show.Date.split('-')
  return `${day}.${month}.${year.slice(2)}${show.TimeStart ? ` ${show.TimeStart}` : ''}`
}

function showStatus(show) {
  if (show.IsPast) return { key: 'past', label: 'vorbei' }
  if (!show.BookingOpen) return { key: 'closed', label: 'geschlossen' }
  if (show.BookingAccess === 'members') return { key: 'open', label: 'nur Mitglieder' }
  if (show.IsBookable) return { key: 'open', label: 'buchbar' }
  return { key: 'open', label: 'per Link' }
}

/** Link zum Teilen: Mitglieder-Vorstellungen über die Event-Seite (mit Anmeldung), sonst öffentlich bzw. der geheime Link */
function bookingUrl(show) {
  const base = show.BookingAccess !== 'members' && !overview.value.IsPublic && overview.value.BookingLink
    ? overview.value.BookingLink
    : `/app/events/${route.params.segment}/tickets`
  return `${window.location.origin}${base}?show=${show.ID}`
}

const linkReset = ref(false)

async function resetLink() {
  if (!await confirmDialog({ title: 'Neuen Buchungslink erzeugen?', text: 'Der bisherige Link funktioniert dann nicht mehr.', confirmLabel: 'Neu erzeugen', danger: true })) return
  try {
    overview.value.BookingLink = await store.resetBookingLink(event.value.ID)
    linkReset.value = true
    setTimeout(() => { linkReset.value = false }, 3000)
  } catch (e) {
    toast.error('Neuer Link fehlgeschlagen', { text: e.message })
  }
}

function seatHint(item) {
  const bookingId = state.value?.seatOwners?.[item.id]
  const booking = bookingId ? bookingsById.value.get(bookingId) : null
  if (!booking) return state.value?.checkedInUnbooked?.includes(item.id) ? 'besetzt (Einlass, ohne Buchung)' : 'frei'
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
  const seats = freeSelectedIds.value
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
  // Die Auswahl bleibt (auch belegte Plätze, für die Preisklasse); blockiert werden nur freie
  // Zahlen in der Vorstellungsliste nachziehen
  overview.value.shows = overview.value.shows.map(show => (show.ID === next.show.ID ? next.show : show))
}

// Live: Belegung und Buchungen alle paar Sekunden nachziehen (nur bei Änderungen mit Inhalt)
const LIVE_MS = 4000
let liveTimer = null
let polling = false

async function pollState() {
  if (document.hidden || polling || !state.value?.fingerprint || !selectedShowId.value) return
  const showId = selectedShowId.value
  polling = true
  try {
    const next = await store.fetchBookings(showId, state.value.fingerprint)
    if (!next.unchanged && showId === selectedShowId.value) applyState(next)
  } catch {
    // Beim nächsten Mal wieder
  } finally {
    polling = false
  }
}

onUnmounted(() => clearInterval(liveTimer))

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
    const show = await store.saveShow(event.value.ID, state.value.show.ID, { bookingOpen: !state.value.show.BookingOpen }, { silent: true })
    toast.success(show.BookingOpen ? 'Buchung geöffnet' : 'Buchung geschlossen')
    onShowSaved(show)
  } catch (e) {
    toast.error('Konnte nicht gespeichert werden', { text: e.message })
  }
}

async function copyBookingLink() {
  const url = bookingUrl(state.value.show)
  try {
    await navigator.clipboard.writeText(url)
    linkCopied.value = true
    setTimeout(() => { linkCopied.value = false }, 2000)
  } catch {
    toast.error('Link konnte nicht kopiert werden', { text: url, duration: 0 })
  }
}

async function onShowSaved(show) {
  // Der Buchungslink entsteht mit der ersten Vorstellung
  if (!overview.value.BookingLink) {
    store.fetchOverview(event.value.ID).then(next => { overview.value.BookingLink = next.BookingLink }).catch(() => {})
  }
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
    liveTimer = setInterval(pollState, LIVE_MS)
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
})
</script>
