<template>
  <!--
    Öffentliche Buchung in Schritten, fürs Handy gebaut:
    1. Vorstellung wählen (entfällt, wenn es nur eine gibt)
    2. Plätze auf dem Sitzplan wählen — füllt den Bildschirm, nichts zu scrollen
    3. Name und E-Mail, dann verbindlich buchen
    Der Schritt steht in der URL (?show=…&step=seats|details), damit die Zurück-Taste
    des Browsers/Handys einen Schritt zurück geht. Die Belegung kommt live (alle paar
    Sekunden, nur bei Änderungen mit Inhalt).
  -->
  <div class="section section--TicketBookingPage" :class="[`is-step-${step}`, { 'has-menu': authStore.isAuthenticated }]">
    <div class="section_content">
      <AppState v-if="loading" kind="loading">Lade Buchung…</AppState>

      <AppState v-else-if="error" kind="error">
        <p>{{ error }}</p>
        <template #actions>
          <AppButton v-if="!authStore.isAuthenticated" :to="loginLink" variant="primary">Anmelden</AppButton>
          <AppButton v-if="route.params.segment" :to="{ name: 'EventDetail', params: { segment: route.params.segment } }" variant="secondary">Zum Event</AppButton>
        </template>
      </AppState>

      <template v-else-if="event">
        <!-- 1. Vorstellung -->
        <template v-if="step === 'shows'">
          <header class="ticket-booking_head">
            <AppOrgLogo
              v-if="event.OrganizationTitle"
              :src="event.OrganizationLogoURL"
              :alt="event.OrganizationTitle"
              :name="event.OrganizationTitle"
              :size="40"
            />
            <div>
              <p class="ticket-booking_org">{{ event.OrganizationTitle }}</p>
              <h1 class="hl2 ticket-booking_title">{{ event.Title }}</h1>
              <p v-if="address" class="ticket-booking_address">{{ address }}</p>
            </div>
          </header>

          <AppState v-if="!shows.length">
            <p>{{ membersOnlyHidden ? 'Buchen können hier nur Mitglieder — bitte melde dich an.' : 'Für dieses Event kann gerade nicht gebucht werden.' }}</p>
            <template #actions>
              <AppButton v-if="membersOnlyHidden && !authStore.isAuthenticated" :to="loginLink" variant="primary">Anmelden</AppButton>
              <AppButton v-if="eventLink" :to="eventLink" variant="secondary">Zum Event</AppButton>
            </template>
          </AppState>

          <section v-else class="ticket-booking_step">
            <h2 class="hl3">Welche Vorstellung möchtest du sehen?</h2>
            <ul class="ticket-booking_shows">
              <li v-for="show in shows" :key="show.ID">
                <button
                  type="button"
                  class="ticket-booking_show"
                  :class="{ 'is-active': show.ID === selectedShowId, 'is-sold-out': !show.FreeCount }"
                  :disabled="!show.FreeCount"
                  @click="chooseShow(show.ID)"
                >
                  <!-- Datum und Uhrzeit als Kachel: das Wichtigste auf einen Blick -->
                  <span class="ticket-booking_show-when" :aria-label="show.DateLabel">
                    <span class="ticket-booking_show-weekday">{{ showWhen(show).weekday }}</span>
                    <span class="ticket-booking_show-day">{{ showWhen(show).date }}</span>
                    <span v-if="showWhen(show).time" class="ticket-booking_show-time">{{ showWhen(show).time }}</span>
                  </span>
                  <span class="ticket-booking_show-info">
                    <span class="ticket-booking_show-title">{{ show.Title || 'Vorstellung' }}</span>
                    <span class="ticket-booking_show-free">
                      {{ show.FreeCount ? `${show.FreeCount} von ${show.SeatCount} Plätzen frei` : 'Ausgebucht' }}
                    </span>
                    <span v-if="show.SeatCount" class="ticket-booking_show-bar" aria-hidden="true">
                      <span :style="{ width: `${Math.round((show.SeatCount - show.FreeCount) / show.SeatCount * 100)}%` }" />
                    </span>
                    <span v-if="show.MembersOnly" class="ticket-booking_show-tag">nur Mitglieder</span>
                  </span>
                  <span v-if="show.FreeCount" class="ticket-booking_show-arrow" aria-hidden="true">›</span>
                </button>
              </li>
            </ul>
            <p v-if="membersOnlyHidden && !authStore.isAuthenticated" class="ticket-booking_hint">
              Weitere Vorstellungen sind nur für Mitglieder — <router-link :to="loginLink">anmelden</router-link>.
            </p>
          </section>
          <TicketPoweredBy />
        </template>

        <!-- 2. + 3. im festen Rahmen mit Leiste unten -->
        <div v-else class="ticket-booking_frame">
          <header class="ticket-booking_frame-head">
            <p class="ticket-booking_frame-event">{{ event.Title }}</p>
            <p class="ticket-booking_frame-show">
              {{ currentShow?.DateLabel }}<template v-if="currentShow?.Title"> · {{ currentShow.Title }}</template>
            </p>
          </header>

          <template v-if="step === 'seats'">
            <div v-if="!showData" class="ticket-booking_frame-body"><p class="ticket-booking_hint">Lade Sitzplan…</p></div>
            <template v-else>
              <p class="ticket-booking_hint ticket-booking_frame-hint">
                Tippe auf freie Plätze (höchstens {{ maxSeats }}). Zoomen mit zwei Fingern.
              </p>
              <SeatingViewer
                :key="showData.show.ID"
                class="ticket-booking_plan"
                :items="showData.plan.items"
                :walls="showData.plan.walls"
                :images="showData.plan.images"
                :seat-states="seatStates"
                :seat-classes="seatClasses"
                aria-label="Sitzplan mit freien und belegten Plätzen"
                @seat="toggleSeat"
                @image-error="loadShow"
              />
              <ul class="ticket-booking_legend" aria-label="Legende">
                <li><span class="ticket-booking_swatch ticket-booking_swatch--free" /> frei</li>
                <li><span class="ticket-booking_swatch ticket-booking_swatch--selected" /> deine Auswahl</li>
                <li><span class="ticket-booking_swatch ticket-booking_swatch--taken" /> belegt</li>
              </ul>
              <!-- Preisklassen: Farbe = Rand der Plätze -->
              <ul v-if="priceClasses.length" class="ticket-booking_legend ticket-booking_classes" aria-label="Preisklassen">
                <li v-for="entry in priceClasses" :key="entry.ID">
                  <span class="price-class-dot" :class="`has-class-${entry.Color}`" aria-hidden="true" />
                  {{ entry.Title }}<template v-if="entry.Price !== null"> · {{ formatCurrency(entry.Price) }}</template>
                </li>
              </ul>
              <p v-if="selectionSummary" class="ticket-booking_selection" role="status">{{ selectionSummary }}</p>
            </template>
          </template>

          <div v-else class="ticket-booking_frame-body">
            <p v-if="showData?.show.Info" class="ticket-booking_info">{{ showData.show.Info }}</p>
            <p class="ticket-booking_label">{{ selectedSeats.length === 1 ? 'Dein Platz' : `Deine ${selectedSeats.length} Plätze` }}</p>
            <TicketPriceGroups v-if="selectedPriceGroups" :groups="selectedPriceGroups" />
            <ul v-else class="ticket-booking_selected">
              <li v-for="label in selectedGroups" :key="label">{{ label }}</li>
            </ul>

            <form id="ticket-booking-form" class="modalform" @submit.prevent="submit">
              <label class="field field--3">
                Name *
                <input v-model.trim="form.name" type="text" autocomplete="name" maxlength="255" required />
              </label>
              <label class="field field--3">
                E-Mail *
                <input v-model.trim="form.email" type="email" autocomplete="email" maxlength="255" required />
              </label>
              <!-- Honigtopf gegen Bots: für Menschen unsichtbar -->
              <label class="ticket-booking_hp" aria-hidden="true">
                Website
                <input v-model="form.website" type="text" tabindex="-1" autocomplete="off" />
              </label>
              <p class="field ticket-booking_privacy">
                Wir schicken dir die Tickets an diese Adresse. Name und E-Mail sieht nur, wer bei
                {{ event.OrganizationTitle || 'der Organisation' }} die Buchungen verwaltet.
                {{ selectedTotal ? 'Bezahlt wird nicht online, sondern direkt beim Veranstalter.' : 'Die Tickets sind kostenlos.' }}
              </p>
            </form>
          </div>

          <div v-if="submitError" class="app-modal_error ticket-booking_error" role="alert">{{ submitError }}</div>

          <nav class="ticket-booking_bar" aria-label="Buchungsschritte">
            <AppButton
              v-if="step === 'details' || shows.length > 1"
              variant="secondary"
              class="ticket-booking_back"
              @click="goBack"
            >‹ {{ step === 'details' ? 'Plätze' : 'Vorstellung' }}</AppButton>
            <span v-else />
            <AppButton
              v-if="step === 'seats'"
              variant="primary"
              class="ticket-booking_next"
              :disabled="!selectedSeats.length"
              @click="goTo('details')"
            >{{ selectedSeats.length ? `${selectedSeats.length} ${selectedSeats.length === 1 ? 'Platz' : 'Plätze'} buchen` : 'Plätze wählen' }} ›</AppButton>
            <AppButton
              v-else
              type="submit"
              form="ticket-booking-form"
              variant="primary"
              class="ticket-booking_next"
              :disabled="!canSubmit"
            >{{ submitting ? 'Wird gebucht…' : 'Verbindlich buchen' }} ›</AppButton>
          </nav>
          <TicketPoweredBy v-if="!authStore.isAuthenticated" class="ticket-booking_powered" />
        </div>
      </template>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, onUnmounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { usePageHeaderStore } from '@stores/pageHeader'
import { useTicketsStore } from '@stores/tickets'
import { useAuthStore } from '@stores/auth'
import AppButton from '@components/ui/AppButton.vue'
import AppOrgLogo from '@components/ui/AppOrgLogo.vue'
import SeatingViewer from '@components/seating/SeatingViewer.vue'
import TicketPoweredBy from '@components/tickets/TicketPoweredBy.vue'
import TicketPriceGroups from '@components/tickets/TicketPriceGroups.vue'
import { groupSeatsByClass, seatClassColors, totalOf } from '@utils/priceClasses'
import { seatDisplay } from '@utils/seatingItems'
import { groupSeatLabels } from '@utils/seatLabels'
import { formatAddress } from '@utils/orgEvents'
import { formatCurrency, formatDate, formatTime } from '@utils/format'
import AppState from '@components/ui/AppState.vue'

// Live-Belegung: so oft wird nachgefragt; ohne Änderung antwortet der Server fast leer
const LIVE_MS = 3000
// Auf der Vorstellungsauswahl reichen die freien Plätze seltener
const SHOWS_MS = 15000

const route = useRoute()
const router = useRouter()
const store = useTicketsStore()
const authStore = useAuthStore()
// Über den geheimen Buchungslink (/app/book/:token) oder die Event-Seite (/app/events/:segment/tickets)
const linkToken = computed(() => route.params.token ?? null)
const eventKey = computed(() => route.params.token ?? route.params.segment)
const loginLink = computed(() => ({ name: 'Login', query: { redirect: route.fullPath } }))
const membersOnlyHidden = ref(false)
const pageHeader = usePageHeaderStore()
pageHeader.setHeader('Tickets', '')

const loading = ref(true)
const error = ref(null)
const event = ref(null)
const shows = ref([])
const showData = ref(null)
const selectedIds = ref([])
const form = ref({ name: '', email: '', website: '' })
const submitting = ref(false)
const submitError = ref(null)
let liveTimer = null
let showsTimer = null
let polling = false

const selectedShowId = computed(() => Number(route.query.show) || null)
const step = computed(() => {
  if (!selectedShowId.value) return 'shows'
  return route.query.step === 'details' && selectedIds.value.length ? 'details' : 'seats'
})
const currentShow = computed(() => showData.value?.show ?? shows.value.find(show => show.ID === selectedShowId.value) ?? null)
const address = computed(() => (event.value ? formatAddress(event.value) : ''))

/** Kachel der Vorstellung: "Sa", "01.01.26", "19:00–21:30 Uhr" */
function showWhen(show) {
  if (!show.Date) return { weekday: '', date: 'ohne Datum', time: '' }
  const time = show.TimeStart
    ? `${formatTime(show.TimeStart)}${show.TimeEnd ? `–${formatTime(show.TimeEnd)}` : ''} Uhr`
    : ''
  return {
    weekday: formatDate(show.Date, { weekday: 'short' }).replace('.', ''),
    date: formatDate(show.Date, 'short'),
    time,
  }
}
// Die Event-Seite nur verlinken, wenn man sie auch sehen kann
const eventLink = computed(() => {
  if (route.params.segment) return { name: 'EventDetail', params: { segment: route.params.segment } }
  return event.value?.IsPublic && event.value.URLSegment ? { name: 'EventDetail', params: { segment: event.value.URLSegment } } : null
})
const maxSeats = computed(() => showData.value?.show.MaxSeatsPerBooking ?? 10)
const takenSet = computed(() => new Set(showData.value?.taken ?? []))
const seatsById = computed(() => new Map((showData.value?.plan.items ?? []).filter(i => i.type === 'seat').map(i => [i.id, i])))
const selectedSeats = computed(() => selectedIds.value.map(id => seatsById.value.get(id)).filter(Boolean))
const selectedGroups = computed(() => groupSeatLabels(selectedSeats.value.map(seat => seatDisplay(seat.row, seat.label))))
// Preisklassen des Events (leer = keine) und die Auswahl danach gruppiert
const priceClasses = computed(() => showData.value?.plan.priceClasses ?? [])
const seatClasses = computed(() => seatClassColors(showData.value?.plan))
const selectedPriceGroups = computed(() => groupSeatsByClass(selectedSeats.value, showData.value?.plan))
const selectedTotal = computed(() => totalOf(selectedPriceGroups.value ?? []))
// Kurzfassung über der Leiste: "Parkett ×2 · Loge ×1 — 75,00 €"
const selectionSummary = computed(() => {
  const groups = selectedPriceGroups.value
  if (!groups?.length) return ''
  const parts = groups.map(group => `${group.Title ?? 'Weitere'} ×${group.Count}`).join(' · ')
  return selectedTotal.value !== null ? `${parts} — ${formatCurrency(selectedTotal.value)}` : parts
})

const seatStates = computed(() => {
  const states = {}
  takenSet.value.forEach(id => { states[id] = 'taken' })
  selectedIds.value.forEach(id => { states[id] = 'selected' })
  return states
})

const canSubmit = computed(() =>
  !submitting.value && selectedSeats.value.length > 0 && form.value.name && /\S+@\S+\.\S+/.test(form.value.email)
)

function toggleSeat(id) {
  submitError.value = null
  if (takenSet.value.has(id)) return
  if (selectedIds.value.includes(id)) {
    selectedIds.value = selectedIds.value.filter(entry => entry !== id)
    return
  }
  if (selectedIds.value.length >= maxSeats.value) {
    submitError.value = `Pro Buchung sind höchstens ${maxSeats.value} Plätze möglich.`
    return
  }
  selectedIds.value = [...selectedIds.value, id]
}

/** Schritt vor: neuer Eintrag im Verlauf, damit "Zurück" des Browsers funktioniert */
function goTo(nextStep, showId = selectedShowId.value) {
  submitError.value = null
  router.push({ query: { ...route.query, show: showId, step: nextStep } })
}

function chooseShow(showId) {
  if (showId !== selectedShowId.value) {
    selectedIds.value = []
    showData.value = null
  }
  goTo('seats', showId)
}

function goBack() {
  submitError.value = null
  // Kamen wir per Schritt hierher (vorige Seite = diese Buchungsseite), ist das ein Schritt
  // zurück im Verlauf; sonst (z.B. direkt über einen Link) ersetzen
  const back = window.history.state?.back
  if (back && router.resolve(back).name === route.name) {
    router.back()
    return
  }
  const query = { ...route.query }
  if (step.value === 'details') query.step = 'seats'
  else {
    delete query.show
    delete query.step
  }
  router.replace({ query })
}

function applyLive(data) {
  showData.value = { ...showData.value, taken: data.taken, show: data.show, fingerprint: data.fingerprint }
  shows.value = shows.value.map(show => (show.ID === data.show.ID ? { ...show, ...data.show } : show))
  const taken = new Set(data.taken)
  const lost = selectedIds.value.filter(id => taken.has(id))
  if (lost.length && !submitting.value) {
    selectedIds.value = selectedIds.value.filter(id => !taken.has(id))
    submitError.value = lost.length === 1
      ? 'Ein Platz deiner Auswahl wurde gerade von jemand anderem gebucht.'
      : 'Einige Plätze deiner Auswahl wurden gerade von jemand anderem gebucht.'
  }
}

async function loadShow() {
  const showId = selectedShowId.value
  if (!showId) return
  try {
    const data = await store.fetchShow(showId, linkToken.value)
    if (showId !== selectedShowId.value) return
    showData.value = data
    applyLive(data)
  } catch (e) {
    showData.value = null
    submitError.value = e.message
  }
}

async function pollLive() {
  if (document.hidden || polling || !selectedShowId.value || !showData.value || submitting.value) return
  polling = true
  try {
    const data = await store.pollShow(selectedShowId.value, showData.value.fingerprint, linkToken.value)
    if (!data.unchanged && data.show?.ID === selectedShowId.value) applyLive(data)
  } catch {
    // Beim nächsten Mal wieder
  } finally {
    polling = false
  }
}

async function refreshShows() {
  if (document.hidden || step.value !== 'shows') return
  try {
    const data = await store.fetchPublicEvent(eventKey.value)
    shows.value = data.shows
    membersOnlyHidden.value = data.membersOnlyHidden
  } catch {
    // Beim nächsten Mal wieder
  }
}

async function submit() {
  if (!canSubmit.value) return
  submitting.value = true
  submitError.value = null
  try {
    const result = await store.book(selectedShowId.value, {
      seatIds: selectedIds.value,
      name: form.value.name,
      email: form.value.email,
      website: form.value.website,
      link: linkToken.value,
    })
    if (result?.success) {
      router.push({ name: 'Ticket', params: { token: result.data.token }, query: { new: 1, mail: result.data.emailSent ? 1 : 0 } })
      return
    }
    if (Array.isArray(result?.taken)) {
      showData.value = { ...showData.value, taken: result.taken }
      selectedIds.value = selectedIds.value.filter(id => !result.taken.includes(id))
      // Ohne verbliebene Plätze zurück auf den Plan
      if (!selectedIds.value.length) goBack()
    }
    submitError.value = result?.error || 'Die Buchung hat nicht geklappt.'
  } catch (e) {
    submitError.value = e.message
  } finally {
    submitting.value = false
  }
}

// Vorstellung aus der URL laden (auch bei Zurück/Vor im Browser)
watch(selectedShowId, (showId, before) => {
  if (showId && showId !== before && !loading.value) {
    if (before) selectedIds.value = []
    showData.value = null
    loadShow()
  }
})

async function load() {
  loading.value = true
  error.value = null
  try {
    const data = await store.fetchPublicEvent(eventKey.value)
    event.value = data.event
    shows.value = data.shows
    membersOnlyHidden.value = data.membersOnlyHidden
    // Angemeldet: Name und E-Mail vorausfüllen
    const user = authStore.user
    if (user && !form.value.name) form.value.name = [user.FirstName, user.Surname].filter(Boolean).join(' ')
    if (user?.Email && !form.value.email) form.value.email = user.Email
    pageHeader.setHeader('Tickets', data.event.Title)
    const requested = shows.value.find(show => show.ID === selectedShowId.value && show.FreeCount)
    const available = shows.value.filter(show => show.FreeCount)
    if (requested) {
      // Ohne gewählte Plätze kann man nicht auf "Daten" landen
      if (route.query.step !== 'seats') await router.replace({ query: { ...route.query, step: 'seats' } })
    } else if (shows.value.length === 1 && available.length === 1) {
      // Nur eine Vorstellung: gleich zum Sitzplan
      await router.replace({ query: { ...route.query, show: available[0].ID, step: 'seats' } })
    } else if (route.query.show) {
      await router.replace({ query: {} })
    }
  } catch (e) {
    error.value = e.message === 'Event nicht gefunden'
      ? (linkToken.value ? 'Dieser Buchungslink ist ungültig oder abgelaufen.' : 'Dieses Event gibt es nicht oder es ist nicht öffentlich.')
      : e.message
  } finally {
    loading.value = false
  }
  if (selectedShowId.value) loadShow()
}

function onVisible() {
  if (!document.hidden) {
    pollLive()
    refreshShows()
  }
}

onMounted(() => {
  load()
  liveTimer = setInterval(pollLive, LIVE_MS)
  showsTimer = setInterval(refreshShows, SHOWS_MS)
  document.addEventListener('visibilitychange', onVisible)
})

onUnmounted(() => {
  clearInterval(liveTimer)
  clearInterval(showsTimer)
  document.removeEventListener('visibilitychange', onVisible)
})
</script>
