<template>
  <!--
    Kachel eines Lageplans oder Boards in der Übersicht (views/Map.vue, beide Tabs).
    Der Typ ist dreifach erkennbar: am Vorschaubild (Plan-Bild bzw. Board-Vorschau
    auf Punktraster), am Badge oben rechts und an der Meta-Zeile.
    Der Event-Tab hängt über den Slot `before-title` seine Event-Zeile ein.
  -->
  <router-link :to="to" class="map-list-tile" :class="`map-list-tile--${kind}`">
    <div class="map-list-tile_thumbnail">
      <BoardPreview v-if="isBoard" :preview="entry.preview" />
      <SeatingPreview v-else-if="isSeating" :preview="entry.seatingPreview" />
      <img v-else-if="entry.thumbnailUrl" :src="entry.thumbnailUrl" :alt="entry.title" class="map-list-tile_image" />
      <div v-else class="map-list-tile_placeholder">
        <MapIcon :size="40" :stroke-width="1.5" aria-hidden="true" />
      </div>

      <AppOrgLogo
        v-if="organizationTitle"
        :src="organizationLogoUrl"
        :alt="organizationTitle"
        :name="organizationTitle"
        :size="36"
        class="map-list-tile_org-logo"
      />

      <span class="map-list-tile_badge">
        <component :is="BADGES[kind].icon" :size="14" :stroke-width="2" aria-hidden="true" />
        {{ BADGES[kind].label }}
      </span>
    </div>

    <div class="map-list-tile_info">
      <slot name="before-title" />
      <h3 class="map-list-tile_title">{{ entry.title }}</h3>
      <p v-if="entry.shortText" class="map-list-tile_description">{{ entry.shortText }}</p>

      <div class="map-list-tile_meta">
        <span>{{ metaText }}</span>
        <ul
          v-if="activeMembers.length"
          class="map-list-tile_active"
          :title="activeTitle"
          :aria-label="activeTitle"
        >
          <li v-for="person in shownMembers" :key="person.memberId">
            <AppAvatar :src="person.avatarUrl" :alt="person.name" img-class="map-list-tile_avatar" :initials-length="1" />
          </li>
          <li v-if="activeMembers.length > MAX_AVATARS" class="map-list-tile_active-more">
            +{{ activeMembers.length - MAX_AVATARS }}
          </li>
        </ul>
      </div>
    </div>
  </router-link>
</template>

<script setup>
import { computed } from 'vue'
import { ArmchairIcon, MapIcon, ShapesIcon } from '@lucide/vue'
import AppOrgLogo from '@components/ui/AppOrgLogo.vue'
import AppAvatar from '@components/ui/AppAvatar.vue'
import BoardPreview from '@components/maps/BoardPreview.vue'
import SeatingPreview from '@components/maps/SeatingPreview.vue'

const MAX_AVATARS = 3

const props = defineProps({
  // Eintrag aus GET /maps (`maps` oder `eventPlans`) — mit `overviewDetails()` aus dem Controller
  entry: { type: Object, required: true },
  to: { type: [String, Object], required: true },
  organizationTitle: { type: String, default: null },
  organizationLogoUrl: { type: String, default: null },
  // Zusätzliche Teile der Meta-Zeile, z.B. "3 Objekte platziert" bei Event-Plänen
  extraMeta: { type: Array, default: () => [] },
})

const BADGES = {
  map: { label: 'Lageplan', icon: MapIcon },
  board: { label: 'Board', icon: ShapesIcon },
  seating: { label: 'Sitzplan', icon: ArmchairIcon },
}

const kind = computed(() => (BADGES[props.entry.type] ? props.entry.type : 'map'))
const isBoard = computed(() => kind.value === 'board')
const isSeating = computed(() => kind.value === 'seating')

const plural = (count, one, many) => `${count} ${count === 1 ? one : many}`

// "gerade eben", "vor 5 Min.", "vor 3 Std.", "vor 2 Tagen", danach das Datum
function relativeTime(iso) {
  const minutes = Math.floor((Date.now() - new Date(iso).getTime()) / 60000)
  if (minutes < 1) return 'gerade eben'
  if (minutes < 60) return `vor ${minutes} Min.`
  if (minutes < 60 * 24) return `vor ${Math.floor(minutes / 60)} Std.`
  const days = Math.floor(minutes / (60 * 24))
  if (days < 7) return days === 1 ? 'gestern' : `vor ${days} Tagen`
  return `am ${new Intl.DateTimeFormat('de-DE', { dateStyle: 'medium' }).format(new Date(iso))}`
}

const metaText = computed(() => {
  const entry = props.entry
  const parts = isSeating.value
    ? [
        entry.seatCount ? plural(entry.seatCount, 'Platz', 'Plätze') : 'Noch keine Plätze',
        entry.showCount ? plural(entry.showCount, 'Vorstellung', 'Vorstellungen') : null,
      ]
    : isBoard.value
    ? [
        entry.itemCount ? plural(entry.itemCount, 'Element', 'Elemente') : 'Noch leer',
        entry.editedAt ? `bearbeitet ${relativeTime(entry.editedAt)}` : null,
      ]
    : [
        plural(entry.layerCount ?? 0, 'Ebene', 'Ebenen'),
        plural(entry.markerCount ?? 0, 'Marker', 'Marker'),
      ]
  return [...parts, ...props.extraMeta].filter(Boolean).join(' · ')
})

const activeMembers = computed(() => props.entry.activeMembers ?? [])
const shownMembers = computed(() => activeMembers.value.slice(0, MAX_AVATARS))
const activeTitle = computed(() => {
  const names = activeMembers.value.map(person => person.name)
  return names.length === 1 ? `${names[0]} ist gerade im Board` : `${names.join(', ')} sind gerade im Board`
})
</script>
