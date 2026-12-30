<!--
  Schwebender Plus-Knopf unten rechts zum Anlegen — nur auf dem Handy (≤700px),
  auf größeren Bildschirmen gibt es dafür "+ Neu" neben der Suchleiste.
  Meist rendert ihn AppSearchBar (Prop `createLabel`); direkt nur auf Seiten ohne Suchleiste.

    <AppFab label="Buchung erfassen" @click="…" />
-->
<template>
  <Teleport to="body">
    <button type="button" class="app-fab" :aria-label="label" :title="label" @click="$emit('click', $event)">
      <PlusIcon :size="26" aria-hidden="true" />
    </button>
  </Teleport>
</template>

<script setup>
import { PlusIcon } from '@lucide/vue'

defineProps({
  // Was der Knopf anlegt, z. B. "Aufgabe anlegen" — Name für Screenreader und Tooltip
  label: { type: String, required: true },
})

defineEmits(['click'])
</script>
