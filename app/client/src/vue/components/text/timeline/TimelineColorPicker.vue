<template>
  <div class="timeline-colors" role="radiogroup" :aria-label="label">
    <button
      v-if="withLayer"
      type="button"
      class="timeline-colors_swatch timeline-colors_swatch--inherit"
      :class="[`timeline-color--${layerColor}`, { 'is-selected': modelValue === LAYER_COLOR }]"
      role="radio"
      :aria-checked="modelValue === LAYER_COLOR"
      title="Wie die Ebene"
      aria-label="Wie die Ebene"
      @click="$emit('update:modelValue', LAYER_COLOR)"
    />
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
import { TIMELINE_COLORS, LAYER_COLOR } from '@utils/timelineModel'

/** Farbwahl für Ebenen und Punkte eines Zeitablaufs (Board-Farben als Schlüssel) */
defineProps({
  modelValue: { type: String, default: 'default' },
  label: { type: String, default: 'Farbe' },
  // Punkte dürfen zusätzlich "wie die Ebene" sein
  withLayer: { type: Boolean, default: false },
  layerColor: { type: String, default: 'default' },
})
defineEmits(['update:modelValue'])
</script>
