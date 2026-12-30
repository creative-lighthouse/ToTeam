<!--
  Suchleiste für Übersichtsseiten: Suchfeld, rechts daneben Icon-Buttons
  (abgerundete Quadrate in Höhe des Felds) und "+ Neu", optional eine zweite
  Zeile mit Filtern.

  Anlegen läuft immer über `create-label` + `@create`: auf dem Desktop "+ Neu"
  neben der Suche, auf dem Handy stattdessen der schwebende Plus-Knopf (AppFab).
  Gibt es mehrere Arten, öffnet der Handler eine Auswahl.

    <AppSearchBar v-model="search" placeholder="Links durchsuchen…" create-label="Link hinzufügen" @create="…">
      <template #actions>
        <AppIconButton variant="neutral" aria-label="…">…</AppIconButton>
      </template>
      <template #filters>
        <select>…</select>
      </template>
    </AppSearchBar>

  Selects/Inputs im filters-Slot bekommen automatisch denselben Look.
  Weitere Attribute (z. B. @keydown, autocomplete) landen am Eingabefeld, class
  und style an der Hülle; `loading` zeigt einen Spinner, `focus()` fokussiert.
  In Modals hat die Leiste keinen Außenabstand.
-->
<template>
  <div class="app-search-bar" :class="$attrs.class" :style="$attrs.style">
    <div class="app-search-bar_row">
      <div class="app-search-bar_field">
        <SearchIcon class="app-search-bar_icon" :size="16" aria-hidden="true" />
        <input
          ref="input"
          type="search"
          class="app-search-bar_input"
          :value="modelValue"
          :placeholder="placeholder"
          :aria-label="placeholder"
          v-bind="inputAttrs"
          @input="$emit('update:modelValue', $event.target.value)"
        />
        <span v-if="loading" class="app-search-bar_spinner" aria-hidden="true" />
      </div>
      <div v-if="$slots.actions || createLabel" class="app-search-bar_actions">
        <slot name="actions" />
        <AppButton
          v-if="createLabel"
          class="app-create-button"
          variant="primary"
          :aria-label="createLabel"
          :title="createLabel"
          @click="$emit('create', $event)"
        >+ Neu</AppButton>
      </div>
    </div>

    <div v-if="$slots.filters" class="app-search-bar_filters">
      <slot name="filters" />
    </div>

    <AppFab v-if="createLabel" :label="createLabel" @click="$emit('create', $event)" />
  </div>
</template>

<script setup>
import { SearchIcon } from '@lucide/vue'
import { computed, ref, useAttrs } from 'vue'
import AppButton from '@components/ui/AppButton.vue'
import AppFab from '@components/ui/AppFab.vue'

defineProps({
  modelValue: { type: String, default: '' },
  placeholder: { type: String, default: 'Suchen…' },
  // Was "+ Neu" anlegt (z. B. "Aufgabe anlegen"); ohne Wert kein Anlegen-Knopf
  createLabel: { type: String, default: '' },
  loading: { type: Boolean, default: false },
})

defineOptions({ inheritAttrs: false })
defineEmits(['update:modelValue', 'create'])

const attrs = useAttrs()
const inputAttrs = computed(() => {
  const { class: _class, style: _style, ...rest } = attrs
  return rest
})

const input = ref(null)
defineExpose({ focus: () => input.value?.focus(), select: () => input.value?.select() })
</script>
