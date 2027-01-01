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

    <!-- Nur bei verorteten Boards: Umgebungskarte und eigener Standort -->
    <div v-if="geo" class="board-controls_group">
      <button
        v-if="geo.basemap"
        type="button"
        :class="{ 'is-active': geo.basemapShown }"
        :aria-pressed="geo.basemapShown"
        aria-label="Umgebungskarte"
        title="Umgebungskarte ein-/ausblenden"
        @click="$emit('basemap')"
      >
        <MapIcon :size="18" :stroke-width="1.6" aria-hidden="true" />
      </button>
      <button
        type="button"
        :class="{ 'is-active': geo.locating, 'is-waiting': geo.locating && !geo.located }"
        :aria-pressed="geo.locating"
        aria-label="Mein Standort"
        :title="geo.locating ? 'Standort ausblenden' : 'Meinen Standort anzeigen'"
        @click="$emit('locate')"
      >
        <LocateFixedIcon v-if="geo.located" :size="18" :stroke-width="1.6" aria-hidden="true" />
        <LocateIcon v-else :size="18" :stroke-width="1.6" aria-hidden="true" />
      </button>
    </div>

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
import { LocateFixedIcon, LocateIcon, MapIcon } from '@lucide/vue'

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
  // Eingebettet im Notizen-Totem zeigt die Seite den Speicherstand (TextSaveStatus)
  showSave: { type: Boolean, default: true },
  // Verortetes Board: { basemap, basemapShown, locating, located } — sonst null
  geo: { type: Object, default: null },
})

defineEmits(['zoom', 'fit', 'basemap', 'locate'])

const saveLabel = computed(() =>
  props.state === 'error' && props.errorMessage
    ? `${LABELS.error}: ${props.errorMessage}`
    : LABELS[props.state] ?? LABELS.idle
)
</script>
