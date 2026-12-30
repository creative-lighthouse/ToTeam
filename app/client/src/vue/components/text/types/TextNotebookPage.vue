<template>
  <div class="text-notebook-page">
    <!-- Zugeordnete Events (Notizbuch erscheint auf deren Event-Seite) -->
    <div v-if="events.length || page.CanEdit" class="text-notebook-page_events">
      <span class="text-notebook-page_label"><CalendarRangeIcon :size="14" /> Events</span>
      <router-link
        v-for="event in events"
        :key="event.ID"
        :to="{ name: 'EventDetail', params: { segment: event.URLSegment } }"
        class="text-notebook-page_event"
      >{{ event.Title }}</router-link>
      <span v-if="!events.length" class="text-notebook-page_none">keine</span>
      <button v-if="page.CanEdit" type="button" class="text-notebook-page_edit" @click="openPicker">
        <PencilIcon :size="13" /> {{ events.length ? 'Ändern' : 'Event zuordnen' }}
      </button>
    </div>

    <TextEditor
      ref="editor"
      :key="`${page.ID}-${collab?.generation ?? 'rest'}`"
      :page="page"
      :collab="collab"
      :editable="page.CanEdit && mode === 'edit'"
      placeholder="Worum geht es in diesem Notizbuch? Die Seiten darin stehen unten und in der Seitenleiste."
      @change="doc => $emit('change', doc)"
    />

    <AppModal ref="picker" class="text-notebook-events-modal" title="Events zuordnen" @close="saver.flush()">
      <AppState v-if="loadingEvents" kind="loading">Lade Events…</AppState>
      <AppState v-else-if="!allEvents.length">Die Organisation hat noch keine Events.</AppState>
      <AppChipSelect
        v-else
        v-model="selected"
        aria-label="Events"
        @update:model-value="saver.schedule()"
        :options="allEvents.map(event => ({ value: event.ID, label: event.DateStart ? `${event.Title} (${formatDate(event.DateStart)})` : event.Title }))"
      />
      <template #actions>
        <AppSaveState :state="saver.state.value" :error="saver.error.value" />
        <AppButton variant="primary" @click="closePicker">Fertig</AppButton>
      </template>
    </AppModal>
  </div>
</template>

<script setup>
import { ref, computed } from 'vue'
import { CalendarRangeIcon, PencilIcon } from '@lucide/vue'
import { useTextStore } from '@stores/text'
import AppButton from '@components/ui/AppButton.vue'
import AppState from '@components/ui/AppState.vue'
import AppChipSelect from '@components/ui/AppChipSelect.vue'
import AppModal from '@components/ui/AppModal.vue'
import AppSaveState from '@components/ui/AppSaveState.vue'
import { useDirectSave } from '@utils/useDirectSave'
import TextEditor from '@components/text/TextEditor.vue'
import { formatDate } from '@utils/format'

/**
 * Seitentyp "Notizbuch": funktioniert wie ein Dokument, enthält aber weitere
 * Seiten (Unterseiten) und lässt sich Events zuordnen.
 */
const props = defineProps({
  page: { type: Object, required: true },
  mode: { type: String, default: 'view' },
  collab: { type: Object, default: null },
})
defineEmits(['change'])

const store = useTextStore()
const editor = ref(null)
const picker = ref(null)
const allEvents = ref([])
const selected = ref([])
const loadingEvents = ref(false)

const events = computed(() => props.page.TypeData?.Events || [])

async function openPicker() {
  saver.reset()
  picker.value?.open()
  loadingEvents.value = true
  try {
    const response = await store.fetchPageEvents(props.page.ID)
    allEvents.value = response.events || []
    selected.value = response.selected || []
  } finally {
    loadingEvents.value = false
  }
}

// Jede Änderung wird direkt gespeichert
const saver = useDirectSave(async () => {
  const response = await store.savePageEvents(props.page.ID, selected.value)
  if (!response.success) throw new Error(response.error || 'Speichern fehlgeschlagen.')
})

async function closePicker() {
  if (await saver.flush()) picker.value?.close()
}

defineExpose({ setContent: doc => editor.value?.setContent(doc) })
</script>
