<template>
  <!-- Speicherstand jeder Seite, egal welchen Typs: unten links im Bearbeitungsbereich -->
  <p class="text-save-status no-print" :class="`text-save-status--${state}`" role="status" :title="title || undefined">
    <span class="text-save-status_dot" aria-hidden="true" />
    {{ label }}
  </p>
</template>

<script setup>
import { computed } from 'vue'

/**
 * Einheitliche Anzeige, wie eine Seite gespeichert wird (TextPageView):
 *  - live: Inhalt läuft synchron mit anderen (Echtzeit) — "Live"
 *  - auto: wird automatisch gespeichert — "Automatisch gespeichert"
 * dazu die Zwischenstände pending/saving/error/conflict/connecting/offline/denied.
 */
const LABELS = {
  live: 'Live',
  auto: 'Automatisch gespeichert',
  pending: 'Ungespeicherte Änderungen',
  saving: 'Speichert…',
  error: 'Speichern fehlgeschlagen',
  conflict: 'Konflikt',
  connecting: 'Verbinde…',
  offline: 'Offline – wird nachgeholt',
  denied: 'Kein Zugriff',
}

const props = defineProps({
  state: { type: String, default: 'auto' },
  // z.B. die Fehlermeldung, als Tooltip
  title: { type: String, default: '' },
})

const label = computed(() => LABELS[props.state] ?? LABELS.auto)
</script>
