<template>
  <!--
    Leiste unten rechts auf der Zeichenfläche: Speicherhinweis, Zoom und
    "Alles anzeigen". Sitzt über dem schwebenden Menüband, hinter dem das
    Board sonst durchläuft.
  -->
  <div class="board-controls" @pointerdown.stop @wheel.stop>
    <p v-if="canEdit && showSave" class="board-controls_save" :class="`board-controls_save--${state}`" role="status">
      <span class="board-controls_dot" aria-hidden="true" />
      {{ saveLabel }}
    </p>

    <div class="board-controls_group">
      <button type="button" aria-label="Verkleinern" title="Verkleinern" @click="$emit('zoom', 0.85)">−</button>
      <span class="board-controls_zoom">{{ Math.round(zoom * 100) }}%</span>
      <button type="button" aria-label="Vergrößern" title="Vergrößern" @click="$emit('zoom', 1.18)">+</button>
      <span class="board-controls_divider" aria-hidden="true" />
      <button type="button" aria-label="Alles anzeigen" title="Alles anzeigen" @click="$emit('fit')">
        <svg viewBox="0 0 20 20" aria-hidden="true">
          <path d="M3 7.5V4.5A1.5 1.5 0 0 1 4.5 3h3M17 7.5V4.5A1.5 1.5 0 0 0 15.5 3h-3M3 12.5v3A1.5 1.5 0 0 0 4.5 17h3M17 12.5v3a1.5 1.5 0 0 1-1.5 1.5h-3" />
        </svg>
      </button>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue'

const LABELS = {
  idle: 'Automatisch gespeichert',
  pending: 'Ungespeicherte Änderungen',
  saving: 'Speichert…',
  error: 'Speichern fehlgeschlagen',
}

const props = defineProps({
  // idle | pending | saving | error
  state: { type: String, default: 'idle' },
  errorMessage: { type: String, default: '' },
  zoom: { type: Number, default: 1 },
  canEdit: { type: Boolean, default: false },
  // Eingebettet im Text-Totem zeigt die Seite den Speicherstand (TextSaveStatus)
  showSave: { type: Boolean, default: true },
})

defineEmits(['zoom', 'fit'])

const saveLabel = computed(() =>
  props.state === 'error' && props.errorMessage
    ? `${LABELS.error}: ${props.errorMessage}`
    : LABELS[props.state] ?? LABELS.idle
)
</script>
