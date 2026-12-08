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

    <AppModal ref="picker" class="text-notebook-events-modal" title="Events zuordnen" @close="picker?.close()">
      <p v-if="loadingEvents" class="text-protocol-assign_hint">Lade Events…</p>
      <p v-else-if="!allEvents.length" class="text-protocol-assign_hint">Die Organisation hat noch keine Events.</p>
      <ul v-else class="text-notebook-events-modal_list">
        <li v-for="event in allEvents" :key="event.ID">
          <label>
            <input v-model="selected" type="checkbox" :value="event.ID" />
            <span>{{ event.Title }}</span>
            <small v-if="event.DateStart">{{ formatDate(event.DateStart) }}</small>
          </label>
        </li>
      </ul>
      <p v-if="error" class="app-modal_error">{{ error }}</p>
      <template #actions>
        <AppButton variant="secondary" @click="picker?.close()">Abbrechen</AppButton>
        <AppButton :disabled="saving" @click="saveEvents">{{ saving ? 'Speichern…' : 'Speichern' }}</AppButton>
      </template>
    </AppModal>
  </div>
</template>

<script setup>
import { ref, computed } from 'vue'
import { CalendarRangeIcon, PencilIcon } from '@lucide/vue'
import { useTextStore } from '@stores/text'
import AppButton from '@components/ui/AppButton.vue'
import AppModal from '@components/ui/AppModal.vue'
import TextEditor from '@components/text/TextEditor.vue'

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
const saving = ref(false)
const error = ref(null)

const events = computed(() => props.page.TypeData?.Events || [])

const dateFormat = new Intl.DateTimeFormat('de-DE', { dateStyle: 'medium' })
const formatDate = value => dateFormat.format(new Date(`${value}T12:00:00`))

async function openPicker() {
  error.value = null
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

async function saveEvents() {
  saving.value = true
  error.value = null
  try {
    const response = await store.savePageEvents(props.page.ID, selected.value)
    if (!response.success) {
      error.value = response.error || 'Speichern fehlgeschlagen.'
      return
    }
    picker.value?.close()
  } finally {
    saving.value = false
  }
}

defineExpose({ setContent: doc => editor.value?.setContent(doc) })
</script>
