<!--
  Icon-Umschalter zwischen Ansichten einer Seite (Liste, Kacheln, Kanban …),
  z. B. in der Filterzeile der AppSearchBar:

    <AppViewToggle
      v-model="viewMode"
      :options="[
        { value: 'list', label: 'Listenansicht', icon: 'list' },
        { value: 'cards', label: 'Kartenansicht', icon: 'grid' },
      ]"
    />

  Icons: list, grid, grid-small (feinere Kacheln), kanban, table. Für Werte in Formularen AppSegmentedToggle nehmen.
-->
<template>
  <div class="app-view-toggle" role="group" aria-label="Ansicht">
    <button
      v-for="opt in options"
      :key="opt.value"
      type="button"
      class="app-view-toggle_btn"
      :class="{ 'app-view-toggle_btn--active': opt.value === modelValue }"
      :aria-pressed="opt.value === modelValue"
      :title="opt.label"
      :aria-label="opt.label"
      @click="$emit('update:modelValue', opt.value)"
    >
      <component :is="ICONS[opt.icon] ?? ListIcon" :size="16" aria-hidden="true" />
    </button>
  </div>
</template>

<script setup>
import { ListIcon, LayoutGridIcon, Grid3x3Icon, SquareKanbanIcon, TableIcon } from '@lucide/vue'
defineProps({
  modelValue: { type: String, default: null },
  // [{ value, label, icon }]
  options: { type: Array, required: true },
})

defineEmits(['update:modelValue'])

// opt.icon: list | grid | grid-small | kanban | table
const ICONS = { list: ListIcon, grid: LayoutGridIcon, 'grid-small': Grid3x3Icon, kanban: SquareKanbanIcon, table: TableIcon }
</script>
