<template>
  <div class="timeline-colors" role="radiogroup" :aria-label="label">
    <!-- Zwei Reihen: die blassen Board-Farben und darunter die satten -->
    <div v-for="(row, index) in TIMELINE_COLOR_ROWS" :key="index" class="timeline-colors_row">
      <button
        v-for="color in row"
        :key="color.key"
        type="button"
        class="timeline-colors_swatch"
        :class="[`timeline-color--${color.key}`, { 'is-selected': modelValue === color.key, 'is-vivid': index === 1 }]"
        role="radio"
        :aria-checked="modelValue === color.key"
        :title="color.label"
        :aria-label="color.label"
        @click="$emit('update:modelValue', color.key)"
      />
    </div>
  </div>
</template>

<script setup>
import { TIMELINE_COLOR_ROWS } from '@utils/timelineModel'

/** Farbwahl für Punkte und Charaktere eines Zeitablaufs (Board-Farben und satte Farben als Schlüssel) */
defineProps({
  modelValue: { type: String, default: 'default' },
  label: { type: String, default: 'Farbe' },
})
defineEmits(['update:modelValue'])
</script>
