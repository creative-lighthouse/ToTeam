<template>
  <div class="text-plan-page">
    <p v-if="!mapId" class="text-plan-page_missing">Zu dieser Seite gibt es keinen Plan mehr.</p>
    <component
      :is="editor"
      v-else
      :key="mapId"
      :map-id="mapId"
      embedded
      :editable="editable"
      @done="$emit('exit-edit')"
      @saved="$emit('refresh')"
      @save-state="value => $emit('save-state', value)"
    />
  </div>
</template>

<script setup>
import { computed, defineAsyncComponent } from 'vue'

/**
 * Plan-Seiten des Text-Totems (Lageplan, Board, Sitzplan): bettet den jeweiligen
 * Editor ein (views/MapDetail, Board, SeatingPlan mit `embedded`). Der Inhalt
 * liegt in einer Map (TextPage.Map) und wird über `api/v1/maps` gespeichert —
 * die Seite selbst hat keinen Text-Inhalt. Bearbeiten nur im Modus "edit".
 */
const props = defineProps({
  page: { type: Object, required: true },
  mode: { type: String, default: 'view' },
  // von TextPageView mitgegeben, hier ohne Bedeutung
  collab: { type: Object, default: null },
})
// save-state: { state, error } des eingebetteten Editors (Board, Sitzplan) für TextSaveStatus
defineEmits(['change', 'exit-edit', 'refresh', 'save-state'])

const EDITORS = {
  siteplan: defineAsyncComponent(() => import('@views/MapDetail.vue')),
  board: defineAsyncComponent(() => import('@views/Board.vue')),
  seating: defineAsyncComponent(() => import('@views/SeatingPlan.vue')),
}

const editor = computed(() => EDITORS[props.page.Type])
const mapId = computed(() => props.page.TypeData?.MapID ?? null)
const editable = computed(() => !!props.page.CanEdit && props.mode === 'edit')

// TextPageView ruft das bei Fremdänderungen auf — der Plan gleicht sich selbst ab
function setContent() {}
defineExpose({ setContent })
</script>
