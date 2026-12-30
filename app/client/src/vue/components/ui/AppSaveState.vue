<!--
  Kleine Statusanzeige fürs direkte Speichern (useDirectSave), links in der
  #actions-Leiste eines Modals: "Speichert…", "Gespeichert" oder der Fehler.
  Wird vorgelesen (role="status"), Fehler sofort (role="alert").
-->
<template>
  <span
    class="app-save-state"
    :class="`app-save-state--${state}`"
    :role="state === 'error' ? 'alert' : 'status'"
  >
    <template v-if="state === 'pending' || state === 'saving'">
      <LoaderCircleIcon class="app-save-state_spinner" :size="14" aria-hidden="true" />Speichert…
    </template>
    <template v-else-if="state === 'saved'">
      <CheckIcon :size="14" aria-hidden="true" />Gespeichert
    </template>
    <template v-else-if="state === 'error'">
      <CircleAlertIcon :size="14" aria-hidden="true" />{{ error || 'Speichern fehlgeschlagen.' }}
    </template>
    <template v-else-if="hint">{{ hint }}</template>
  </span>
</template>

<script setup>
import { CheckIcon, CircleAlertIcon, LoaderCircleIcon } from '@lucide/vue'

defineProps({
  state: { type: String, default: 'idle' },
  error: { type: String, default: null },
  // Text im Ruhezustand, z. B. "Änderungen werden sofort gespeichert"
  hint: { type: String, default: 'Änderungen werden sofort gespeichert' },
})
</script>
