<template>
  <section class="text-protocol-summary" aria-label="Sitzung">
    <dl class="text-protocol-summary_facts">
      <div class="text-protocol-summary_fact">
        <dt><CalendarDaysIcon :size="14" /> Datum</dt>
        <dd>{{ data.ProtocolDate ? formatDate(data.ProtocolDate) : '—' }}</dd>
      </div>
      <div class="text-protocol-summary_fact">
        <dt><CalendarClockIcon :size="14" /> Termin</dt>
        <dd>
          <router-link v-if="data.Appointment" :to="appointmentLink" class="text-protocol-summary_appointment">
            {{ data.Appointment.Title }}
          </router-link>
          <span v-else>Kein Termin zugeordnet</span>
        </dd>
      </div>
      <div class="text-protocol-summary_fact">
        <dt><UsersIcon :size="14" /> Anwesend</dt>
        <dd>{{ data.Attendees?.length ? `${data.PresentCount} von ${data.Attendees.length}` : '—' }}</dd>
      </div>
    </dl>

    <ul v-if="present.length" class="text-protocol-summary_people">
      <li v-for="person in present" :key="person.MemberID" class="text-protocol-summary_person" :title="person.Name">
        <img v-if="person.Avatar" :src="person.Avatar" alt="" class="text-protocol-summary_avatar" />
        <span>{{ person.Name }}</span>
      </li>
    </ul>

    <button
      v-if="page.CanEdit && (!data.Appointment || !data.Attendees?.length)"
      type="button"
      class="text-protocol-summary_cta"
      @click="$emit('assign')"
    >
      <LinkIcon :size="14" />
      {{ data.Appointment ? 'Anwesenheit eintragen' : 'Termin zuordnen' }}
    </button>
  </section>
</template>

<script setup>
import { computed } from 'vue'
import { CalendarDaysIcon, CalendarClockIcon, UsersIcon, LinkIcon } from '@lucide/vue'

const props = defineProps({
  page: { type: Object, required: true },
})
defineEmits(['assign'])

const data = computed(() => props.page.TypeData || {})
const present = computed(() => (data.value.Attendees || []).filter(a => a.Present))

const appointmentLink = computed(() => ({
  name: 'Calendar',
  query: { date: data.value.Appointment.DateStart, eventID: data.value.Appointment.ID },
}))

const dateFormat = new Intl.DateTimeFormat('de-DE', { weekday: 'short', day: '2-digit', month: '2-digit', year: 'numeric' })
function formatDate(value) {
  return dateFormat.format(new Date(`${value}T12:00:00`))
}
</script>
