<template>
  <TextDocumentPage ref="inner" :page="page" :mode="mode" @change="doc => $emit('change', doc)" />
</template>

<script setup>
import { ref } from 'vue'
import TextDocumentPage from '@components/text/types/TextDocumentPage.vue'

// Seitentyp "Protokoll" (Datum, Termin, Anwesende, Beschlüsse) — folgt; bis dahin wie ein Dokument
defineProps({
  page: { type: Object, required: true },
  mode: { type: String, default: 'view' },
})
defineEmits(['change'])

const inner = ref(null)
defineExpose({ setContent: doc => inner.value?.setContent(doc) })
</script>
