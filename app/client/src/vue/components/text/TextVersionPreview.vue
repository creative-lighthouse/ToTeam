<template>
  <component
    :is="typeComponent"
    :key="version.ID"
    :page="previewPage"
    mode="view"
    :collab="null"
  />
</template>

<script setup>
import { computed, provide, reactive, watch } from 'vue'
import TextDocumentPage from '@components/text/types/TextDocumentPage.vue'
import TextScriptPage from '@components/text/types/TextScriptPage.vue'
import TextSheetPage from '@components/text/types/TextSheetPage.vue'
import TextTimelinePage from '@components/text/types/TextTimelinePage.vue'
import TextNotebookPage from '@components/text/types/TextNotebookPage.vue'
import { diffSheetCells } from '@utils/textEditor/versionDiff'

/**
 * Eine ältere Version einer Text-Seite im Hauptbereich — derselbe Seitentyp wie
 * sonst, nur schreibgeschützt und mit hervorgehobenen Änderungen gegenüber der
 * Version davor (`previous`). Texte vergleicht der Editor selbst
 * (`textVersionDiff`, utils/textEditor/versionDiff.js), Tabellen zellenweise hier.
 */
const props = defineProps({
  page: { type: Object, required: true },
  version: { type: Object, required: true }, // mit Content
  previous: { type: Object, default: null }, // Content der Version davor (null = erste)
  images: { type: Object, default: () => ({}) },
  highlight: { type: Boolean, default: true },
})
const emit = defineEmits(['counts'])

const TYPE_COMPONENTS = {
  document: TextDocumentPage,
  script: TextScriptPage,
  sheet: TextSheetPage,
  timeline: TextTimelinePage,
  notebook: TextNotebookPage,
}
const typeComponent = computed(() => TYPE_COMPONENTS[props.page.Type] ?? TextDocumentPage)

const previewPage = computed(() => ({
  ...props.page,
  Title: props.version.Title,
  Content: props.version.Content,
  Images: props.images,
  CanEdit: false,
  CanEditUnlocked: false,
  Collab: null,
}))

const diff = reactive({
  previous: computed(() => props.previous),
  enabled: computed(() => props.highlight && !!props.previous),
  cells: computed(() => (props.page.Type === 'sheet' && props.previous ? diffSheetCells(props.previous, props.version.Content) : null)),
  counts: null, // vom Editor gesetzt: { inserted, deleted }
})
provide('textVersionDiff', diff)
// Die Vorschau hat keine Kommentare (die gehören zum aktuellen Stand)
provide('textComments', null)

watch(() => diff.counts, counts => emit('counts', counts), { immediate: true })
watch(() => diff.cells, cells => {
  if (cells) emit('counts', { cells: cells.size })
}, { immediate: true })
</script>
