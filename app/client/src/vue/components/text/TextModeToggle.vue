<template>
  <div class="text-mode-toggle" role="group" aria-label="Ansicht">
    <button
      v-for="m in modes"
      :key="m.key"
      type="button"
      class="text-mode-toggle_btn"
      :class="{ 'text-mode-toggle_btn--active': modelValue === m.key }"
      :aria-pressed="modelValue === m.key"
      :title="m.label"
      @click="$emit('update:modelValue', m.key)"
    >
      <component :is="m.icon" :size="15" aria-hidden="true" />
      <span class="text-mode-toggle_label">{{ m.label }}</span>
    </button>
  </div>
</template>

<script setup>
// Einheitlicher Modus-Umschalter aller Seitentypen (Ansicht/Bearbeiten, beim Skript
// zusätzlich Fokus/Lernen/Rollen). modes: { key, label, icon }[]
defineProps({
  modes: { type: Array, required: true },
  modelValue: { type: String, required: true },
})
defineEmits(['update:modelValue'])
</script>
