<template>
  <!-- Nordpfeil und Maßstab eines verorteten Boards (unten links), für die Mitte der Ansicht -->
  <div v-if="state" class="board-geo-indicators" aria-hidden="true">
    <span class="board-geo-indicators_north" :style="{ transform: `rotate(${state.north}deg)` }" title="Norden">
      <svg viewBox="0 0 24 24">
        <path class="is-north" d="M12 2 L17 12 L7 12 Z" />
        <path d="M12 22 L17 12 L7 12 Z" />
      </svg>
      <span class="board-geo-indicators_n" :style="{ transform: `rotate(${-state.north}deg)` }">N</span>
    </span>
    <span v-if="state.scale" class="board-geo-indicators_scale">
      <span class="board-geo-indicators_bar" :style="{ width: `${state.scale.pixels}px` }" />
      {{ state.scale.label }}
    </span>
  </div>
</template>

<script setup>
import { computed } from 'vue'
import { scaleBar } from '@utils/boardGeo'

const props = defineProps({
  transform: { type: Object, required: true },
  offset: { type: Object, required: true },
  zoom: { type: Number, required: true },
  width: { type: Number, required: true },
  height: { type: Number, required: true },
})

const state = computed(() => {
  const { transform, offset, zoom, width, height } = props
  if (!width || !height) return null
  const center = { x: (width / 2 - offset.x) / zoom, y: (height / 2 - offset.y) / zoom }
  const geo = transform.toGeo(center.x, center.y)
  if (!Number.isFinite(geo.lat)) return null
  // Ein Stück nach Norden gehen und schauen, wohin das auf dem Bildschirm zeigt
  const north = transform.toWorld(geo.lat + 0.0005, geo.lng)
  const angle = (Math.atan2(north.x - center.x, -(north.y - center.y)) * 180) / Math.PI
  return {
    north: angle,
    scale: scaleBar(transform.metersPerUnit(center.x, center.y) / zoom),
  }
})
</script>
