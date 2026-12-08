<template>
  <div class="text-protocol-page">
    <TextProtocolAssign v-if="mode === 'assign'" :page="page" />

    <template v-else>
      <TextProtocolSummary :page="page" @assign="$emit('request-mode', 'assign')" />
      <TextDocumentPage ref="inner" :page="page" :mode="mode" @change="doc => $emit('change', doc)" />
    </template>
  </div>
</template>

<script setup>
import { ref } from 'vue'
import TextDocumentPage from '@components/text/types/TextDocumentPage.vue'
import TextProtocolSummary from '@components/text/protocol/TextProtocolSummary.vue'
import TextProtocolAssign from '@components/text/protocol/TextProtocolAssign.vue'

/**
 * Seitentyp "Protokoll": oben Datum, Termin und Anwesende (Übersicht), darunter
 * der Text mit Beschlüssen (Slash-Menü "Beschluss"). Im Modus "Zuordnung" wird
 * der Termin gewählt und die Anwesenheit gepflegt.
 */
defineProps({
  page: { type: Object, required: true },
  mode: { type: String, default: 'view' },
})
defineEmits(['change', 'request-mode'])

const inner = ref(null)
defineExpose({ setContent: doc => inner.value?.setContent(doc) })
</script>
