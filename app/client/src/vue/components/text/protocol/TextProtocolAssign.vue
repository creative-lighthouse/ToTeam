<template>
  <div class="text-protocol-assign">
    <section class="text-protocol-assign_block">
      <h2 class="text-protocol-assign_title"><CalendarClockIcon :size="16" /> Termin</h2>

      <div v-if="data.Appointment" class="text-protocol-assign_current">
        <AppointmentLine :appointment="data.Appointment" />
        <AppButton size="small" variant="secondary" :disabled="busy" @click="assign(0)">Zuordnung lösen</AppButton>
      </div>

      <div class="text-protocol-assign_picker">
        <label class="text-protocol-assign_search">
          <SearchIcon :size="14" />
          <input v-model="query" type="search" placeholder="Termin suchen" aria-label="Termin suchen" />
        </label>
        <p v-if="loading" class="text-protocol-assign_hint">Lade Termine…</p>
        <p v-else-if="!appointments.length" class="text-protocol-assign_hint">Keine Termine gefunden.</p>
        <ul v-else class="text-protocol-assign_list">
          <li v-for="appointment in appointments" :key="appointment.ID">
            <button
              type="button"
              class="text-protocol-assign_option"
              :class="{ 'text-protocol-assign_option--active': appointment.ID === data.Appointment?.ID }"
              :disabled="busy"
              @click="assign(appointment.ID)"
            >
              <AppointmentLine :appointment="appointment" />
              <CheckIcon v-if="appointment.ID === data.Appointment?.ID" :size="16" />
            </button>
          </li>
        </ul>
      </div>
    </section>

    <section class="text-protocol-assign_block">
      <h2 class="text-protocol-assign_title"><CalendarDaysIcon :size="16" /> Datum der Sitzung</h2>
      <input
        type="date"
        class="text-protocol-assign_date"
        :value="data.ProtocolDate || ''"
        :disabled="busy"
        @change="saveDate($event.target.value)"
      />
    </section>

    <section class="text-protocol-assign_block">
      <h2 class="text-protocol-assign_title"><UsersIcon :size="16" /> Anwesende</h2>
      <p class="text-protocol-assign_hint">
        Die Anwesenheit ist nicht mit dem Kalender verknüpft: „Aus Zusagen übernehmen“ setzt sie einmalig nach den
        Zusagen des Termins, danach änderst du sie hier von Hand.
        <template v-if="data.SyncedAt"> Zuletzt übernommen: {{ formatDateTime(data.SyncedAt) }}.</template>
      </p>
      <AppButton size="small" :disabled="busy || !data.Appointment" @click="sync">
        <RefreshCwIcon :size="14" /> Aus Zusagen übernehmen
      </AppButton>

      <ul v-if="people.length" class="text-protocol-assign_people">
        <li v-for="person in people" :key="person.MemberID" class="text-protocol-assign_person">
          <label>
            <input type="checkbox" :checked="person.Present" :disabled="busy" @change="toggle(person, $event.target.checked)" />
            <img v-if="person.Avatar" :src="person.Avatar" alt="" class="text-protocol-assign_avatar" />
            <span class="text-protocol-assign_name">{{ person.Name }}</span>
            <span v-if="person.RsvpType" class="text-protocol-assign_rsvp" :class="`text-protocol-assign_rsvp--${person.RsvpType}`">
              {{ RSVP_LABELS[person.RsvpType] }}
            </span>
          </label>
        </li>
      </ul>
      <p v-else class="text-protocol-assign_hint">Noch niemand eingetragen.</p>
    </section>

    <p v-if="error" class="text-protocol-assign_error" role="alert">{{ error }}</p>
  </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, defineComponent, h } from 'vue'
import { CalendarClockIcon, CalendarDaysIcon, UsersIcon, SearchIcon, CheckIcon, RefreshCwIcon } from '@lucide/vue'
import { useTextStore } from '@stores/text'
import { useSkriptStore } from '@stores/skript'
import AppButton from '@components/ui/AppButton.vue'

const props = defineProps({
  page: { type: Object, required: true },
})

const RSVP_LABELS = { Accept: 'zugesagt', Maybe: 'vielleicht', Decline: 'abgesagt' }

const store = useTextStore()
const skriptStore = useSkriptStore()
const data = computed(() => props.page.TypeData || {})

const query = ref('')
const appointments = ref([])
const loading = ref(false)
const busy = ref(false)
const error = ref(null)
const orgMembers = ref([])

const dateFormat = new Intl.DateTimeFormat('de-DE', { weekday: 'short', day: '2-digit', month: '2-digit', year: 'numeric' })
const dateTimeFormat = new Intl.DateTimeFormat('de-DE', { dateStyle: 'medium', timeStyle: 'short' })
const formatDateTime = value => dateTimeFormat.format(new Date(value.replace(' ', 'T')))

// Eine Zeile "Titel · Datum, Uhrzeit · Event"
const AppointmentLine = defineComponent({
  props: { appointment: { type: Object, required: true } },
  setup(p) {
    return () => {
      const a = p.appointment
      const when = [dateFormat.format(new Date(`${a.DateStart}T12:00:00`)), a.TimeStart].filter(Boolean).join(', ')
      return h('span', { class: 'text-protocol-assign_appointment' }, [
        h('strong', a.Title),
        h('small', [when, a.EventTitle, a.Status === 'Cancelled' ? 'abgesagt' : null].filter(Boolean).join(' · ')),
      ])
    }
  },
})

// Eingetragene Personen plus alle übrigen Mitglieder (nicht anwesend), damit man jeden abhaken kann
const people = computed(() => {
  const rows = [...(data.value.Attendees || [])]
  const known = new Set(rows.map(r => r.MemberID))
  for (const m of orgMembers.value) {
    if (!known.has(m.ID)) rows.push({ MemberID: m.ID, Name: m.Name, Avatar: m.Avatar, Present: false, RsvpType: null })
  }
  return rows.sort((a, b) => (b.Present - a.Present) || a.Name.localeCompare(b.Name, 'de'))
})

let searchTimer = null
async function loadAppointments() {
  loading.value = true
  try {
    const response = await store.fetchProtocolAppointments(props.page.ID, query.value.trim())
    appointments.value = response.appointments || []
  } finally {
    loading.value = false
  }
}
watch(query, () => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(loadAppointments, 250)
})

async function run(promise) {
  busy.value = true
  error.value = null
  try {
    const response = await promise
    if (!response?.success) error.value = response?.error || 'Speichern fehlgeschlagen.'
    return response
  } finally {
    busy.value = false
  }
}

function assign(appointmentId) {
  return run(store.saveProtocol(props.page.ID, { AppointmentID: appointmentId }))
}

function saveDate(value) {
  return run(store.saveProtocol(props.page.ID, { ProtocolDate: value || null }))
}

async function sync() {
  if (data.value.Attendees?.length && !confirm('Anwesenheit neu aus den Zusagen übernehmen? Änderungen, die du hier von Hand gemacht hast, gehen dabei verloren.')) return
  await run(store.syncProtocol(props.page.ID))
}

function toggle(person, present) {
  return run(store.setAttendee(props.page.ID, person.MemberID, present))
}

onMounted(async () => {
  loadAppointments()
  if (props.page.Organization?.ID) {
    orgMembers.value = await skriptStore.fetchOrgMembers(props.page.Organization.ID)
  }
})
</script>
