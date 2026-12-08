<template>
  <AppModal ref="modal" class="org-event-seating-create-modal" title="Sitzplan hinzufügen" @close="close">
    <form id="org-event-seating-create-form" class="modalform" @submit.prevent="submit">
      <AppSegmentedToggle v-if="copySources.length" v-model="mode" :options="MODES" />

      <label v-if="mode === 'copy'" class="field">
        Vorlage
        <select v-model="sourceId" required @change="onSourceChange">
          <option :value="null" disabled>— Sitzplan wählen —</option>
          <optgroup v-for="group in groups" :key="group.label" :label="group.label">
            <option v-for="plan in group.plans" :key="plan.ID" :value="plan.ID">{{ plan.label }}</option>
          </optgroup>
        </select>
      </label>

      <label class="field">
        Titel *
        <input v-model="title" type="text" maxlength="255" required placeholder="z.B. Saal Gemeindehaus" />
      </label>

      <p class="org-event-seating-create-modal_hint">
        {{ mode === 'copy'
          ? 'Sitze, Tische, Wände und der Grundriss werden übernommen. Die Kopie gehört nur zu diesem Event – Änderungen daran wirken sich nicht auf die Vorlage aus.'
          : 'Der Sitzplan gehört nur zu diesem Event. Wiederverwendbare Säle legst du unter „Pläne & Boards“ für deine Organisation an und kopierst sie dann hierher.' }}
      </p>

      <div v-if="error" class="app-modal_error">{{ error }}</div>
    </form>

    <template #actions>
      <AppButton variant="secondary" :disabled="saving" @click="close">Abbrechen</AppButton>
      <AppButton type="submit" form="org-event-seating-create-form" variant="primary" :disabled="saving || !valid">
        {{ saving ? (mode === 'copy' ? 'Wird kopiert…' : 'Wird angelegt…') : (mode === 'copy' ? 'Kopieren' : 'Anlegen') }}
      </AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref, computed } from 'vue'
import { useTicketsStore } from '@stores/tickets'
import AppButton from '@components/ui/AppButton.vue'
import AppModal from '@components/ui/AppModal.vue'
import AppSegmentedToggle from '@components/ui/AppSegmentedToggle.vue'

const props = defineProps({
  eventId: { type: Number, required: true },
  // copySources aus GET /tickets/overview/{id}: Sitzpläne der eigenen Organisationen
  copySources: { type: Array, default: () => [] },
})

// { seatingId, droppedImages } — die Seite öffnet danach den Editor
const emit = defineEmits(['created'])
const store = useTicketsStore()

const MODES = [
  { value: 'copy', label: 'Kopie eines Sitzplans' },
  { value: 'new', label: 'Neu' },
]

const modal = ref(null)
const mode = ref('copy')
const sourceId = ref(null)
const title = ref('')
const saving = ref(false)
const error = ref(null)

// Vorlagen der Organisation zuerst ("Allgemein"), danach die Pläne anderer Events
const groups = computed(() => {
  const general = []
  const fromEvents = []
  for (const plan of props.copySources) {
    const seats = plan.SeatCount === 1 ? '1 Platz' : `${plan.SeatCount} Plätze`
    if (plan.EventTitle) fromEvents.push({ ...plan, label: `${plan.Title} – ${plan.EventTitle} (${seats})` })
    else general.push({ ...plan, label: `${plan.Title}${plan.OrganizationTitle ? ` – ${plan.OrganizationTitle}` : ''} (${seats})` })
  }
  return [
    general.length && { label: 'Vorlagen (Allgemein)', plans: general },
    fromEvents.length && { label: 'Aus anderen Events', plans: fromEvents },
  ].filter(Boolean)
})

const valid = computed(() => !!title.value.trim() && (mode.value === 'new' || !!sourceId.value))

// Titel der Vorlage übernehmen, solange noch keiner eingetragen ist
function onSourceChange() {
  const source = props.copySources.find(plan => plan.ID === sourceId.value)
  if (source && !title.value.trim()) title.value = source.Title
}

function open() {
  mode.value = props.copySources.length ? 'copy' : 'new'
  sourceId.value = null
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
    const result = await store.createSeatingPlan({
      title: title.value.trim(),
      eventId: props.eventId,
      ...(mode.value === 'copy' ? { sourceId: sourceId.value } : {}),
    })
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
