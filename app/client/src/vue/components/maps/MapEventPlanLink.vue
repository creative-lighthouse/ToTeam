<template>
  <!-- Karte in der Übersicht (Tab "Events"): Lageplan oder Board eines Events -->
  <MapListTile
    :entry="entry"
    :to="entry.type === 'board' ? { name: 'Board', params: { id: entry.mapId } } : { name: 'MapDetail', params: { id: entry.mapId } }"
    :organization-title="entry.event.OrganizationTitle"
    :organization-logo-url="entry.event.OrganizationLogoURL"
    :extra-meta="extraMeta"
    class="map-event-plan-link"
  >
    <template #before-title>
      <p class="map-event-plan-link_event">
        <span class="map-event-plan-link_event-title">{{ entry.event.Title }}</span>
        <span v-if="dateLabel" class="map-event-plan-link_event-date">{{ dateLabel }}</span>
      </p>
    </template>
  </MapListTile>
</template>

<script setup>
import { computed } from 'vue'
import MapListTile from '@components/maps/MapListTile.vue'
import { formatOrgEventRange } from '@utils/orgEvents'

const props = defineProps({
  // Eintrag aus eventPlans von GET /maps: { mapId, title, type, thumbnailUrl, placedCount, event, … }
  entry: { type: Object, required: true },
})

const dateLabel = computed(() => (props.entry.event.RangeStart ? formatOrgEventRange(props.entry.event) : ''))

// Ausgeliehene Objekte gibt es nur auf Lageplänen
const extraMeta = computed(() => {
  const count = props.entry.placedCount
  if (props.entry.type === 'board' || !count) return []
  return [count === 1 ? '1 Objekt platziert' : `${count} Objekte platziert`]
})
</script>
