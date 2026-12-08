<template>
  <AppModal ref="modal" class="text-appointment-picker-modal" title="Termin verknüpfen" @close="close">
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
          :class="{ 'text-protocol-assign_option--active': appointment.ID === current?.ID }"
          :disabled="busy"
          @click="choose(appointment.ID)"
        >
          <span class="text-protocol-assign_appointment">
            <strong>{{ appointment.Title }}</strong>
            <small>{{ describe(appointment) }}</small>
          </span>
          <CheckIcon v-if="appointment.ID === current?.ID" :size="16" />
        </button>
      </li>
    </ul>
    <p v-if="error" class="app-modal_error">{{ error }}</p>

    <template #actions>
      <AppButton v-if="current" variant="danger" :disabled="busy" @click="unlink">Verknüpfung lösen</AppButton>
      <AppButton variant="secondary" @click="close">Abbrechen</AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref, computed, watch } from 'vue'
import { SearchIcon, CheckIcon } from '@lucide/vue'
import { useTextStore } from '@stores/text'
import AppModal from '@components/ui/AppModal.vue'
import AppButton from '@components/ui/AppButton.vue'

/**
 * Termin der Organisation mit einem Dokument verknüpfen (macht es zum
 * Protokoll) oder die Verknüpfung lösen (entfernt auch Datum und Anwesenheit).
 */
const props = defineProps({
  page: { type: Object, required: true },
})

const store = useTextStore()
const modal = ref(null)
const query = ref('')
const appointments = ref([])
const loading = ref(false)
const busy = ref(false)
const error = ref(null)

const current = computed(() => props.page.TypeData?.Protocol?.Appointment ?? null)

const dateFormat = new Intl.DateTimeFormat('de-DE', { weekday: 'short', day: '2-digit', month: '2-digit', year: 'numeric' })
function describe(a) {
  const when = [dateFormat.format(new Date(`${a.DateStart}T12:00:00`)), a.TimeStart].filter(Boolean).join(', ')
  return [when, a.EventTitle, a.Status === 'Cancelled' ? 'abgesagt' : null].filter(Boolean).join(' · ')
}

let searchTimer = null
async function load() {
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
  searchTimer = setTimeout(load, 250)
})

async function save(appointmentId) {
  busy.value = true
  error.value = null
  try {
    const response = await store.saveProtocol(props.page.ID, { AppointmentID: appointmentId })
    if (!response?.success) {
      error.value = response?.error || 'Speichern fehlgeschlagen.'
      return
    }
    close()
  } finally {
    busy.value = false
  }
}

function choose(id) {
  if (id === current.value?.ID) {
    close()
    return
  }
  save(id)
}

function unlink() {
  if (!confirm('Verknüpfung mit dem Termin lösen? Datum und Anwesenheit dieses Protokolls werden dabei entfernt.')) return
  save(0)
}

function open() {
  query.value = ''
  error.value = null
  modal.value?.open()
  load()
}

function close() {
  modal.value?.close()
}

defineExpose({ open, close })
</script>
