<!--
  Auswahlkästchen für Mehrfachauswahlen (Fotos, Buchungen der Kasse). Meldet beim
  Klick, ob Shift gedrückt war — dann wählt die Liste den ganzen Bereich bis zum zuletzt
  angeklickten Eintrag.

    <AppSelectCheckbox :checked="…" :label="…" overlay @toggle="({ shift }) => …" />
-->
<template>
  <label class="app-select-checkbox" :class="{ 'app-select-checkbox--overlay': overlay, 'app-select-checkbox--checked': checked }" :title="label">
    <input
      type="checkbox"
      class="app-select-checkbox_input"
      :checked="checked"
      :aria-label="label"
      @click="onClick"
    >
    <span class="app-select-checkbox_box" aria-hidden="true">
      <CheckIcon :size="16" :stroke-width="3" aria-hidden="true" />
    </span>
  </label>
</template>

<script setup>
import { CheckIcon } from '@lucide/vue'
defineProps({
  checked: { type: Boolean, default: false },
  label: { type: String, required: true },
  // Auf dem Bild (große Kacheln): mit dunklem Rand, damit es auf jedem Foto sichtbar ist
  overlay: { type: Boolean, default: false },
})

const emit = defineEmits(['toggle'])

function onClick(event) {
  // Der Zustand kommt von außen (checked), nicht vom Browser
  event.preventDefault()
  emit('toggle', { shift: event.shiftKey })
}
</script>
