<template>
  <div class="section section--TicketBookingPage">
    <div class="section_content">
      <div v-if="loading" class="section_infobox"><p>Lade Buchung…</p></div>

      <div v-else-if="error" class="section_infobox error">
        <p>{{ error }}</p>
        <AppButton :to="{ name: 'EventDetail', params: { segment: route.params.segment } }" variant="secondary">Zum Event</AppButton>
      </div>

      <template v-else-if="event">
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

        <div v-if="!shows.length" class="section_infobox">
          <p>Für dieses Event kann gerade nicht gebucht werden.</p>
          <AppButton :to="{ name: 'EventDetail', params: { segment: route.params.segment } }" variant="secondary">Zum Event</AppButton>
        </div>

        <template v-else>
          <!-- 1. Vorstellung -->
          <section class="ticket-booking_step">
            <h2 class="hl3">{{ shows.length > 1 ? '1. Vorstellung wählen' : 'Vorstellung' }}</h2>
            <ul class="ticket-booking_shows">
              <li v-for="show in shows" :key="show.ID">
                <button
                  type="button"
                  class="ticket-booking_show"
                  :class="{ 'is-active': show.ID === selectedShowId, 'is-sold-out': !show.FreeCount }"
                  :disabled="!show.FreeCount"
                  :aria-pressed="show.ID === selectedShowId"
                  @click="selectShow(show.ID)"
                >
                  <span class="ticket-booking_show-date">{{ show.DateLabel }}</span>
                  <span v-if="show.Title" class="ticket-booking_show-title">{{ show.Title }}</span>
                  <span class="ticket-booking_show-free">
                    {{ show.FreeCount ? `${show.FreeCount} von ${show.SeatCount} Plätzen frei` : 'Ausgebucht' }}
                  </span>
                </button>
              </li>
            </ul>
          </section>

          <!-- 2. Plätze -->
          <section v-if="showData" class="ticket-booking_step">
            <h2 class="hl3">{{ shows.length > 1 ? '2. Plätze wählen' : 'Plätze wählen' }}</h2>
            <p v-if="showData.show.Info" class="ticket-booking_info">{{ showData.show.Info }}</p>
            <p class="ticket-booking_hint">
              Tippe auf freie Plätze, um sie auszuwählen — höchstens {{ maxSeats }} pro Buchung.
              Mit zwei Fingern oder dem Mausrad zoomst du.
            </p>
            <SeatingViewer
              :key="showData.show.ID"
              class="ticket-booking_plan"
              :items="showData.plan.items"
              :walls="showData.plan.walls"
              :images="showData.plan.images"
              :seat-states="seatStates"
              aria-label="Sitzplan mit freien und belegten Plätzen"
              @seat="toggleSeat"
              @image-error="reloadShow"
            />
            <ul class="ticket-booking_legend" aria-label="Legende">
              <li><span class="ticket-booking_swatch ticket-booking_swatch--free" /> frei</li>
              <li><span class="ticket-booking_swatch ticket-booking_swatch--selected" /> deine Auswahl</li>
              <li><span class="ticket-booking_swatch ticket-booking_swatch--taken" /> belegt</li>
            </ul>
          </section>

          <!-- 3. Daten -->
          <section v-if="showData" class="ticket-booking_step ticket-booking_summary">
            <h2 class="hl3">{{ shows.length > 1 ? '3. Buchen' : 'Buchen' }}</h2>
            <p v-if="!selectedSeats.length" class="ticket-booking_hint">Noch keine Plätze ausgewählt.</p>
            <ul v-else class="ticket-booking_selected">
              <li v-for="seat in selectedSeats" :key="seat.id">
                {{ seatDisplay(seat.row, seat.label) }}
                <button type="button" class="ticket-booking_remove" :aria-label="`${seatDisplay(seat.row, seat.label)} entfernen`" @click="toggleSeat(seat.id)">✕</button>
              </li>
            </ul>

            <form class="modalform" @submit.prevent="submit">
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
                {{ event.OrganizationTitle || 'der Organisation' }} die Buchungen verwaltet. Die Tickets sind kostenlos.
              </p>
              <div v-if="submitError" class="app-modal_error" role="alert">{{ submitError }}</div>
              <div class="field">
                <AppButton type="submit" variant="primary" :disabled="!canSubmit">
                  {{ submitting ? 'Wird gebucht…' : selectedSeats.length > 1 ? `${selectedSeats.length} Plätze verbindlich buchen` : 'Platz verbindlich buchen' }}
                </AppButton>
              </div>
            </form>
          </section>
        </template>
      </template>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { usePageHeaderStore } from '@stores/pageHeader'
import { useTicketsStore } from '@stores/tickets'
import AppButton from '@components/ui/AppButton.vue'
import AppOrgLogo from '@components/ui/AppOrgLogo.vue'
import SeatingViewer from '@components/seating/SeatingViewer.vue'
import { seatDisplay } from '@utils/seatingItems'
import { formatAddress } from '@utils/orgEvents'

// Belegung regelmäßig auffrischen, damit man selten in einen gerade vergebenen Platz läuft
const REFRESH_MS = 30000

const route = useRoute()
const router = useRouter()
const store = useTicketsStore()
const pageHeader = usePageHeaderStore()
pageHeader.setHeader('Tickets', '')

const loading = ref(true)
const error = ref(null)
const event = ref(null)
const shows = ref([])
const selectedShowId = ref(null)
const showData = ref(null)
const selectedIds = ref([])
const form = ref({ name: '', email: '', website: '' })
const submitting = ref(false)
const submitError = ref(null)
let refreshTimer = null

const address = computed(() => (event.value ? formatAddress(event.value) : ''))
const maxSeats = computed(() => showData.value?.show.MaxSeatsPerBooking ?? 10)
const takenSet = computed(() => new Set(showData.value?.taken ?? []))
const seatsById = computed(() => new Map((showData.value?.plan.items ?? []).filter(i => i.type === 'seat').map(i => [i.id, i])))
const selectedSeats = computed(() => selectedIds.value.map(id => seatsById.value.get(id)).filter(Boolean))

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

async function selectShow(showId) {
  if (selectedShowId.value === showId && showData.value) return
  selectedShowId.value = showId
  selectedIds.value = []
  submitError.value = null
  router.replace({ query: { ...route.query, show: showId } })
  await reloadShow()
}

async function reloadShow() {
  if (!selectedShowId.value) return
  try {
    const data = await store.fetchShow(selectedShowId.value)
    showData.value = data
    // Inzwischen vergebene Plätze aus der eigenen Auswahl nehmen
    const taken = new Set(data.taken)
    selectedIds.value = selectedIds.value.filter(id => !taken.has(id))
  } catch (e) {
    showData.value = null
    submitError.value = e.message
  }
}

async function refreshTaken() {
  if (document.hidden || !selectedShowId.value || submitting.value) return
  try {
    const data = await store.fetchShow(selectedShowId.value)
    showData.value = { ...showData.value, taken: data.taken, show: data.show }
    const taken = new Set(data.taken)
    const lost = selectedIds.value.filter(id => taken.has(id))
    if (lost.length) {
      selectedIds.value = selectedIds.value.filter(id => !taken.has(id))
      submitError.value = 'Ein Platz deiner Auswahl wurde gerade von jemand anderem gebucht.'
    }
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
    })
    if (result?.success) {
      router.push({ name: 'Ticket', params: { token: result.data.token }, query: { new: 1, mail: result.data.emailSent ? 1 : 0 } })
      return
    }
    if (Array.isArray(result?.taken)) {
      showData.value = { ...showData.value, taken: result.taken }
      selectedIds.value = selectedIds.value.filter(id => !result.taken.includes(id))
    }
    submitError.value = result?.error || 'Die Buchung hat nicht geklappt.'
  } catch (e) {
    submitError.value = e.message
  } finally {
    submitting.value = false
  }
}

async function load() {
  loading.value = true
  error.value = null
  try {
    const data = await store.fetchPublicEvent(route.params.segment)
    event.value = data.event
    shows.value = data.shows
    pageHeader.setHeader('Tickets', data.event.Title)
    const requested = Number(route.query.show)
    const preset = shows.value.find(show => show.ID === requested && show.FreeCount)
      ?? (shows.value.filter(show => show.FreeCount).length === 1 ? shows.value.find(show => show.FreeCount) : null)
    if (preset) await selectShow(preset.ID)
  } catch (e) {
    error.value = e.message === 'Event nicht gefunden' ? 'Dieses Event gibt es nicht oder es ist nicht öffentlich.' : e.message
  } finally {
    loading.value = false
  }
}

onMounted(() => {
  load()
  refreshTimer = setInterval(refreshTaken, REFRESH_MS)
})

onUnmounted(() => clearInterval(refreshTimer))
</script>
