<!--
  Aufklappbereich mit Kopfzeile (Titel, optional eine Zusammenfassung daneben)
  und Pfeil rechts — derselbe für Geld-Budgets, Aufgaben-Gruppen, Lager, Skript-
  Rollen und den Feed. Die Kopfzeile ist ein Button mit aria-expanded; mit
  `heading-level` steckt er in einer Überschrift (h2–h4), wie im Akkordeon-Muster.

    <AppDisclosure v-model:open="open" :heading-level="3">
      <template #title>Budget</template>
      <template #summary>…</template>
      …Inhalt…
    </AppDisclosure>

  Für reinen Text reicht `title="…"` statt des Slots. Mit class="app-disclosure--card"
  ist er eine eigene weiße Karte mit Innenabstand (z. B. Archive unter einer Liste).
  Ohne v-model:open verwaltet er sich selbst (`default-open`). Nach dem Aufklappen
  ist der Inhalt nicht mehr abgeschnitten (Vorschlagslisten), dann kommt `opened`.
-->
<template>
  <div class="app-disclosure" :class="{ 'app-disclosure--open': isOpen, 'app-disclosure--expanded': expanded }">
    <component :is="headingLevel ? `h${headingLevel}` : 'div'" class="app-disclosure_heading">
      <button
        :id="`${uid}-toggle`"
        type="button"
        class="app-disclosure_toggle"
        :aria-expanded="isOpen"
        :aria-controls="`${uid}-content`"
        :disabled="disabled"
        @click="toggle"
      >
        <span class="app-disclosure_title"><slot name="title">{{ title }}</slot></span>
        <span v-if="$slots.summary" class="app-disclosure_summary"><slot name="summary" /></span>
        <ChevronDownIcon v-if="!disabled" class="app-disclosure_chevron" :size="18" aria-hidden="true" />
      </button>
    </component>

    <div
      :id="`${uid}-content`"
      class="app-disclosure_content"
      role="region"
      :aria-labelledby="`${uid}-toggle`"
      :inert="!isOpen"
      @transitionend.self="onTransitionEnd"
    >
      <div class="app-disclosure_inner">
        <div class="app-disclosure_body">
          <slot />
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, watch } from 'vue'
import { ChevronDownIcon } from '@lucide/vue'

const props = defineProps({
  // Für v-model:open — ohne Angabe verwaltet die Komponente den Zustand selbst
  open: { type: Boolean, default: undefined },
  defaultOpen: { type: Boolean, default: false },
  disabled: { type: Boolean, default: false },
  headingLevel: { type: Number, default: null },
  // Kurzform statt des title-Slots
  title: { type: String, default: '' },
})

const emit = defineEmits(['update:open', 'opened'])

const uid = `disclosure-${Math.random().toString(36).slice(2)}`
const internalOpen = ref(props.defaultOpen)
const isOpen = computed(() => props.open ?? internalOpen.value)
// Erst nach der Animation: Inhalt darf über den Rand ragen
const expanded = ref(isOpen.value)

function toggle() {
  internalOpen.value = !isOpen.value
  emit('update:open', internalOpen.value)
}

const reducedMotion = () => window.matchMedia?.('(prefers-reduced-motion: reduce)').matches

watch(isOpen, open => {
  if (!open) {
    expanded.value = false
  } else if (reducedMotion()) {
    expanded.value = true
    emit('opened')
  }
})

function onTransitionEnd() {
  if (isOpen.value && !expanded.value) {
    expanded.value = true
    emit('opened')
  }
}
</script>
