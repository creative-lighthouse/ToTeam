<!--
  Einheitlicher Zustand einer Seite oder Liste: lädt, Fehler oder leer.

    <AppState v-if="loading" kind="loading">Lade Kassen…</AppState>
    <AppState v-else-if="error" kind="error" @retry="load">{{ error }}</AppState>
    <AppState v-else-if="!items.length">Noch keine Kassen.</AppState>

  Fehler zeigen "Erneut versuchen", sobald ein @retry-Listener da ist. Weitere
  Knöpfe oder Links (z. B. "Anmelden") kommen in den Slot #actions.
-->
<template>
  <div
    class="app-state"
    :class="`app-state--${kind}`"
    :role="kind === 'error' ? 'alert' : kind === 'loading' ? 'status' : null"
  >
    <span v-if="kind === 'loading'" class="app-state_spinner" aria-hidden="true" />
    <CircleAlertIcon v-else-if="kind === 'error'" class="app-state_icon" :size="22" aria-hidden="true" />
    <div class="app-state_text"><slot /></div>
    <div v-if="$slots.actions || (kind === 'error' && onRetry)" class="app-state_actions">
      <slot name="actions" />
      <AppButton v-if="kind === 'error' && onRetry" variant="primary" @click="onRetry()">Erneut versuchen</AppButton>
    </div>
  </div>
</template>

<script setup>
import { CircleAlertIcon } from '@lucide/vue'
import AppButton from '@components/ui/AppButton.vue'

defineProps({
  kind: { type: String, default: 'empty' }, // loading | error | empty
  // Nimmt @retry auf (als Prop, damit "Erneut versuchen" nur mit Listener erscheint)
  onRetry: { type: Function, default: null },
})
</script>
