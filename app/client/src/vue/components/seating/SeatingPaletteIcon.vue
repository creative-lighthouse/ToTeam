<template>
  <!-- Vorschau eines Eintrags der Elemente-Leiste — gezeichnet wie im Plan selbst -->
  <svg class="seating-palette-icon" :width="box.width" :height="box.height" :viewBox="viewBox" aria-hidden="true">
    <SeatingItemShape :item="item" :show-labels="false" />
  </svg>
</template>

<script setup>
import { computed } from 'vue'
import SeatingItemShape from '@components/seating/SeatingItemShape.vue'
import { normalizeItem, paletteEntry } from '@utils/seatingItems'

const props = defineProps({
  entryKey: { type: String, required: true },
  max: { type: Number, default: 28 },
})

const item = computed(() => {
  const entry = paletteEntry(props.entryKey)
  return normalizeItem({ type: entry.type, ...entry.defaults, label: '', x: 0, y: 0 })
})

const box = computed(() => {
  const { width, height } = item.value
  const scale = props.max / Math.max(width, height)
  return { width: Math.round(width * scale), height: Math.round(height * scale) }
})

const viewBox = computed(() => {
  const { width, height } = item.value
  const pad = Math.max(width, height) * 0.06
  return `${-pad} ${-pad} ${width + pad * 2} ${height + pad * 2}`
})
</script>
