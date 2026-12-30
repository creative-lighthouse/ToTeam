<template>
  <!-- Die Termine eines Events, chronologisch, als kompakte Karten wie auf dem Dashboard — darunter
       ihre Mahlzeiten; ein Klick auf den Termin meldet "open" (die Event-Seite zeigt dann den Termin-Dialog).
       Vergangene Termine liegen eingeklappt darüber, damit die Liste kurz bleibt. -->
  <div v-if="appointments.length" class="org-event-appointment-list">
    <AppDisclosure v-if="pastCards.length" :title="`Vergangene (${pastCards.length})`" class="org-event-appointment-list_past">
      <ul class="org-event-appointment-list_items">
        <li v-for="appt in pastCards" :key="appt.ID" class="org-event-appointment-list_item--past">
          <EventCard :event="appt" :date-display="formatDate(appt.DateStart, 'weekday')" compact hide-org-logo @click="(appt, el) => emit('open', appt, el)" />
          <EventMealsList :meals="appt.Meals ?? []" />
        </li>
      </ul>
    </AppDisclosure>

    <ul v-if="upcomingCards.length" class="org-event-appointment-list_items">
      <li v-for="appt in upcomingCards" :key="appt.ID">
        <EventCard :event="appt" :date-display="formatDate(appt.DateStart, 'weekday')" compact hide-org-logo @click="(appt, el) => emit('open', appt, el)" />
        <EventMealsList :meals="appt.Meals ?? []" />
      </li>
    </ul>
    <p v-else class="org-event-appointment-list_empty">Keine anstehenden Termine.</p>
  </div>
  <p v-else class="org-event-appointment-list_empty">Diesem Event sind noch keine Termine zugeordnet.</p>
</template>

<script setup>
import { computed } from 'vue'
import AppDisclosure from '@components/ui/AppDisclosure.vue'
import EventCard from '@components/calendar/EventCard.vue'
import EventMealsList from '@components/calendar/EventMealsList.vue'
import { formatDate, toIsoDate } from '@utils/format'

const props = defineProps({
  // aus GET /calendar/orgEvent/{id} (OrgEvent::appointmentsToApi())
  appointments: { type: Array, default: () => [] },
})

// (Termin, Karten-Element) — das Element, damit die Karte ins Modal morphen kann
const emit = defineEmits(['open'])

// EventCard erwartet die Rückmeldung als UserParticipation.Type (wie in der Kalender-API)
const cards = computed(() => props.appointments.map(appt => ({
  ...appt,
  UserParticipation: appt.UserResponse ? { Type: appt.UserResponse } : null,
})))

function isPast(appt) {
  return (appt.DateEnd || appt.DateStart) < toIsoDate()
}

const pastCards = computed(() => cards.value.filter(isPast))
const upcomingCards = computed(() => cards.value.filter(appt => !isPast(appt)))

</script>
