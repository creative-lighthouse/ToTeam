<template>
  <AppModal ref="modal" class="org-event-site-plan-create-modal" title="Board für das Event" @close="close">
    <form id="org-event-site-plan-create-form" class="modalform" @submit.prevent="submit">
      <AppSegmentedToggle v-if="modes.length > 1" v-model="mode" :options="modes" />

      <label v-if="mode === 'link'" class="field">
        Plan
        <select v-model="linkId" required>
          <option :value="null" disabled>— Plan der Organisation wählen —</option>
          <option v-for="plan in linkSources" :key="plan.ID" :value="plan.ID">{{ plan.Title }}</option>
        </select>
      </label>

      <label v-if="mode !== 'link'" class="field">
        Titel *
        <input v-model="title" type="text" required placeholder="z.B. Gelände Halloweenhaus" />
      </label>

      <p class="org-event-site-plan-create-modal_hint">
        {{ mode === 'link'
          ? 'Der Plan wird nicht kopiert: Das Event benutzt ihn mit, wie eine weitere Vorstellung denselben Sitzplan. Was nur für dieses Event gilt (Aufbau, Deko, ausgeliehene Objekte), kommt auf eigene Ebenen des Events.'
          : 'Ein leeres Board, das nur zu diesem Event gehört. Grundriss, Ebenen, Räume und Marker legst du danach an; „Verorten“ legt es auf die Umgebungskarte.' }}
      </p>

      <div v-if="error" class="app-modal_error">{{ error }}</div>
    </form>

    <template #actions>
      <AppButton variant="secondary" :disabled="saving" @click="close">Abbrechen</AppButton>
      <AppButton
        type="submit"
        form="org-event-site-plan-create-form"
        variant="primary"
        :disabled="saving || !valid"
      >
        {{ saving ? 'Einen Moment…' : mode === 'link' ? 'Verwenden' : 'Anlegen' }}
      </AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref, computed } from 'vue'
import { useOrgEventsStore } from '@stores/orgEvents'
import AppButton from '@components/ui/AppButton.vue'
import AppModal from '@components/ui/AppModal.vue'
import AppSegmentedToggle from '@components/ui/AppSegmentedToggle.vue'

const props = defineProps({
  eventId: { type: Number, required: true },
  // linkSources aus GET /maps/eventPlans/{id}: Boards der Organisation zum Mitbenutzen
  linkSources: { type: Array, default: () => [] },
})

// { mapId, ...neuer Stand } — die Event-Seite öffnet den neuen Plan im Bearbeiten-Modus
const emit = defineEmits(['created'])
const store = useOrgEventsStore()

const modes = computed(() => [
  props.linkSources.length && { value: 'link', label: 'Vorhandenen verwenden' },
  { value: 'new', label: 'Neues Board' },
].filter(Boolean))

const modal = ref(null)
const mode = ref('new')
const linkId = ref(null)
const title = ref('')
const saving = ref(false)
const error = ref(null)

const valid = computed(() => mode.value === 'link' ? !!linkId.value : !!title.value.trim())

function open() {
  mode.value = modes.value[0].value
  linkId.value = null
  title.value = ''
  error.value = null
  modal.value?.open()
}

function close() {
  modal.value?.close()
}

async function submit() {
  if (!valid.value) return
  saving.value = true
  error.value = null
  try {
    if (mode.value === 'link') {
      const result = await store.linkEventPlan(props.eventId, linkId.value)
      emit('created', { ...result, linked: true })
      close()
      return
    }
    // Grundriss-Bilder kommen im Board dazu (Bunny-Speicher der Organisation)
    const result = await store.createEventPlan(props.eventId, { Title: title.value.trim() })
    emit('created', result)
    close()
  } catch (e) {
    error.value = e.message
  } finally {
    saving.value = false
  }
}

defineExpose({ open, close })
</script>
