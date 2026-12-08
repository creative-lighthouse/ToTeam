<template>
  <section class="text-protocol-summary" aria-label="Protokoll">
    <dl class="text-protocol-summary_facts">
      <div class="text-protocol-summary_fact">
        <dt><CalendarDaysIcon :size="14" /> Datum</dt>
        <dd>
          <input
            v-if="editingDate"
            ref="dateInput"
            type="date"
            class="text-protocol-assign_date"
            :value="protocol.ProtocolDate || ''"
            @change="saveDate($event.target.value)"
            @blur="editingDate = false"
          />
          <button v-else-if="canEdit" type="button" class="text-protocol-summary_count" title="Datum ändern" @click="startDate">
            {{ protocol.ProtocolDate ? formatDate(protocol.ProtocolDate) : 'Datum setzen' }}
          </button>
          <span v-else>{{ protocol.ProtocolDate ? formatDate(protocol.ProtocolDate) : '—' }}</span>
        </dd>
      </div>
      <div class="text-protocol-summary_fact">
        <dt><CalendarClockIcon :size="14" /> Termin</dt>
        <dd>
          <button v-if="canEdit" type="button" class="text-protocol-summary_count" title="Anderen Termin wählen" @click="pickerModal?.open()">
            {{ protocol.Appointment.Title }}
          </button>
          <span v-else>{{ protocol.Appointment.Title }}</span>
        </dd>
      </div>
      <div class="text-protocol-summary_fact">
        <dt><UsersIcon :size="14" /> Anwesend</dt>
        <dd>
          <button type="button" class="text-protocol-summary_count" title="Anwesenheit anzeigen" @click="attendanceModal?.open()">
            {{ protocol.Attendees?.length ? `${protocol.PresentCount} von ${protocol.Attendees.length}` : (canEdit ? 'eintragen' : '—') }}
          </button>
        </dd>
      </div>
    </dl>

    <router-link :to="appointmentLink" class="text-protocol-summary_link">
      <ExternalLinkIcon :size="14" /> Zum Termin
    </router-link>

    <TextProtocolAttendanceModal ref="attendanceModal" :page="page" />
    <TextAppointmentPickerModal v-if="canEdit" ref="pickerModal" :page="page" />
  </section>
</template>

<script setup>
import { ref, computed, nextTick } from 'vue'
import { CalendarDaysIcon, CalendarClockIcon, UsersIcon, ExternalLinkIcon } from '@lucide/vue'
import { useTextStore } from '@stores/text'
import TextProtocolAttendanceModal from '@components/text/protocol/TextProtocolAttendanceModal.vue'
import TextAppointmentPickerModal from '@components/text/protocol/TextAppointmentPickerModal.vue'

/**
 * Protokoll-Leiste eines Dokuments mit verknüpftem Termin: Datum, Termin und
 * Anwesenheit — für Bearbeiter anklickbar (Datum ändern, anderen Termin
 * wählen, Anwesenheit pflegen), darunter der Weg zum Termin im Kalender.
 */
const props = defineProps({
  page: { type: Object, required: true },
})

const store = useTextStore()
const attendanceModal = ref(null)
const pickerModal = ref(null)
const dateInput = ref(null)
const editingDate = ref(false)

const protocol = computed(() => props.page.TypeData.Protocol)
const canEdit = computed(() => !!props.page.CanEdit)

const appointmentLink = computed(() => ({
  name: 'Calendar',
  query: { date: protocol.value.Appointment.DateStart, eventID: protocol.value.Appointment.ID },
}))

const dateFormat = new Intl.DateTimeFormat('de-DE', { weekday: 'short', day: '2-digit', month: '2-digit', year: 'numeric' })
function formatDate(value) {
  return dateFormat.format(new Date(`${value}T12:00:00`))
}

async function startDate() {
  editingDate.value = true
  await nextTick()
  dateInput.value?.focus()
  dateInput.value?.showPicker?.()
}

async function saveDate(value) {
  editingDate.value = false
  const response = await store.saveProtocol(props.page.ID, { ProtocolDate: value || null })
  if (!response?.success) alert('Fehler: ' + (response?.error || 'Datum konnte nicht gespeichert werden.'))
}

defineExpose({ openPicker: () => pickerModal.value?.open() })
</script>
