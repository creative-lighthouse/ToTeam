<!--
  Runder Download-Knopf für Fotos (Listenansicht, große Kacheln). `overlay` = halbtransparent
  dunkel, für die Platzierung direkt auf einem Bild.

    <PhotoDownloadButton :busy="…" overlay @click="…" />
-->
<template>
  <button
    type="button"
    class="photo-download-button"
    :class="{ 'photo-download-button--overlay': overlay }"
    :aria-label="busy ? 'Foto wird heruntergeladen…' : label"
    :title="busy ? 'Wird heruntergeladen…' : 'Herunterladen'"
    :disabled="busy"
  >
    <DownloadIcon :size="18" aria-hidden="true" />
  </button>
</template>

<script setup>
import { DownloadIcon } from '@lucide/vue'
defineProps({
  busy: { type: Boolean, default: false },
  overlay: { type: Boolean, default: false },
  // Für Screenreader, z.B. "Foto vom 30.10.2026 herunterladen"
  label: { type: String, default: 'Foto herunterladen' },
})
</script>
