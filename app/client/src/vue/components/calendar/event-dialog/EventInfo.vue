<template>
  <div class="event-info">
    <p v-if="event.EventTitle"><strong>Event:</strong> {{ event.EventTitle }}</p>
    <p v-if="event.Type"><strong>Typ:</strong> {{ event.Type }}</p>
    <template v-if="isMultiDay(event)">
      <p><strong>Zeitraum:</strong> {{ formatEventRange(event, { long: true }) }}</p>
      <p v-if="event.AllDay"><strong>Ganztägig</strong></p>
    </template>
    <template v-else>
      <p><strong>Datum:</strong> {{ formatDate(event.DateStart, 'full') }}</p>
      <p v-if="event.TimeStart && event.TimeEnd">
        <strong>Zeit:</strong> {{ formatTime(event.TimeStart) }} - {{ formatTime(event.TimeEnd) }}
      </p>
      <p v-else>
        <strong>Ganztägig</strong>
      </p>
    </template>
    <p v-if="event.Location">
      <strong>Ort: </strong>
      <a
        :href="`https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(event.Location)}`"
        target="_blank"
        rel="noopener"
        class="location-link"
      >{{ event.Location }}</a>
    </p>
    <div v-if="event.Description" class="event-description">
      <strong>Beschreibung:</strong>
      <p class="event-description_text"><AppLinkifiedText :text="event.Description" /></p>
    </div>
  </div>
</template>

<script setup>
import AppLinkifiedText from '@components/ui/AppLinkifiedText.vue'
import { isMultiDay, formatEventRange } from '@utils/eventDates'
import { formatDate, formatTime } from '@utils/format'
defineProps({
  event: { type: Object, required: true }
})

</script>
