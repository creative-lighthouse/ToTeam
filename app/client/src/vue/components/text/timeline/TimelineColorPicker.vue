<template>
  <div class="timeline-colors" role="radiogroup" :aria-label="label">
    <button
      v-for="color in TIMELINE_COLORS"
      :key="color.key"
      type="button"
      class="timeline-colors_swatch"
      :class="[`timeline-color--${color.key}`, { 'is-selected': modelValue === color.key }]"
      role="radio"
      :aria-checked="modelValue === color.key"
      :title="color.label"
      :aria-label="color.label"
      @click="$emit('update:modelValue', color.key)"
    />
  </div>
</template>

<script setup>
import { TIMELINE_COLORS } from '@utils/timelineModel'

/** Farbwahl für Punkte und Charaktere eines Zeitablaufs (Board-Farben als Schlüssel) */
defineProps({
  modelValue: { type: String, default: 'default' },
  label: { type: String, default: 'Farbe' },
})
defineEmits(['update:modelValue'])
</script>
