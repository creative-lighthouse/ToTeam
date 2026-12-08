<template>
  <TextEditor
    ref="editor"
    :key="page.ID"
    :page="page"
    :editable="page.CanEdit"
    class="text-document-page"
    @change="doc => $emit('change', doc)"
  />
</template>

<script setup>
import { ref } from 'vue'
import TextEditor from '@components/text/TextEditor.vue'

// Seitentyp "Dokument": freier Editor, für Bearbeiter immer bearbeitbar (wie in Notion)
defineProps({
  page: { type: Object, required: true },
})
defineEmits(['change', 'before-mode-change'])

const editor = ref(null)

defineExpose({ setContent: doc => editor.value?.setContent(doc) })
</script>
