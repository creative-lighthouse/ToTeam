<template>
  <div class="text-document-page">
    <!-- Mit Termin verknüpft = Protokoll: Leiste mit Datum, Termin, Anwesenheit -->
    <TextProtocolBar v-if="page.TypeData?.Protocol" :page="page" />
    <template v-else-if="page.CanEdit && mode === 'edit'">
      <button type="button" class="text-document-page_link-appointment" @click="picker?.open()">
        <CalendarPlusIcon :size="14" /> Termin verknüpfen (Protokoll)
      </button>
      <TextAppointmentPickerModal ref="picker" :page="page" />
    </template>

    <TextEditor
      ref="editor"
      :key="`${page.ID}-${collab?.generation ?? 'rest'}`"
      :page="page"
      :collab="collab"
      :editable="page.CanEdit && mode === 'edit'"
      @change="doc => $emit('change', doc)"
    />
  </div>
</template>

<script setup>
import { ref } from 'vue'
import { CalendarPlusIcon } from '@lucide/vue'
import TextEditor from '@components/text/TextEditor.vue'
import TextProtocolBar from '@components/text/protocol/TextProtocolBar.vue'
import TextAppointmentPickerModal from '@components/text/protocol/TextAppointmentPickerModal.vue'

// Seitentyp "Dokument": freier Editor (bearbeitbar im Modus "Bearbeiten"), optional
// mit einem Termin verknüpft — dann ein Protokoll (TypeData.Protocol)
defineProps({
  page: { type: Object, required: true },
  mode: { type: String, default: 'view' },
  // Echtzeit: { ydoc, provider, user, generation } oder null
  collab: { type: Object, default: null },
})
defineEmits(['change'])

const editor = ref(null)
const picker = ref(null)

defineExpose({ setContent: doc => editor.value?.setContent(doc) })
</script>
