<template>
  <!--
    Verkleinerte Ansicht eines Sitzplans für die Kachel in der Übersicht und die
    Karte auf der Event-Seite: Wände, Tische und Sitze, ohne Beschriftungen und
    ohne Grundriss-Bild (die Vorschau aus SeatingPlanContent::preview() lässt sie weg).
  -->
  <div class="seating-preview">
    <svg v-if="frame" class="seating-preview_canvas" :viewBox="frame" preserveAspectRatio="xMidYMid meet" aria-hidden="true">
      <path v-for="wall in walls" :key="wall.id" class="seating-wall" :d="wallPath(wall)" :stroke-width="wall.thickness" />
      <SeatingItemShape v-for="item in items" :key="item.id" :item="item" :show-labels="false" />
    </svg>
    <ArmchairIcon v-else class="seating-preview_empty" :size="40" :stroke-width="1.5" aria-hidden="true" />
  </div>
</template>

<script setup>
import { computed } from 'vue'
import { ArmchairIcon } from '@lucide/vue'
import SeatingItemShape from '@components/seating/SeatingItemShape.vue'
import { contentBounds, normalizeItem, normalizeWall, wallPath } from '@utils/seatingItems'

const props = defineProps({
  // { items, walls } aus GET /maps (seatingPreview) bzw. tickets/overview (Preview)
  preview: { type: Object, default: null },
})

const items = computed(() => (props.preview?.items ?? []).map(normalizeItem))
const walls = computed(() => (props.preview?.walls ?? []).map(normalizeWall))

const frame = computed(() => {
  const bounds = contentBounds(items.value, walls.value)
  if (!bounds) return null
  const pad = Math.max(bounds.width, bounds.height) * 0.06 + 10
  return `${bounds.minX - pad} ${bounds.minY - pad} ${bounds.width + pad * 2} ${bounds.height + pad * 2}`
})
</script>
