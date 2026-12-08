<template>
  <TextEditor
    ref="editor"
    :key="page.ID"
    :page="page"
    :editable="page.CanEdit && mode === 'edit'"
    class="text-document-page"
    @change="doc => $emit('change', doc)"
  />
</template>

<script setup>
import { ref } from 'vue'
import TextEditor from '@components/text/TextEditor.vue'

// Seitentyp "Dokument": freier Editor; bearbeitbar nur im Modus "Bearbeiten"
defineProps({
  page: { type: Object, required: true },
  mode: { type: String, default: 'view' },
})
defineEmits(['change'])

const editor = ref(null)

defineExpose({ setContent: doc => editor.value?.setContent(doc) })
</script>
