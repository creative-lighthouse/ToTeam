<template>
  <!--
    Sitzplan kopieren — aus dem Editor heraus: eine Vorlage der Organisation
    (z.B. ein Saal) für ein Event, oder den Plan eines Events zurück als
    Vorlage in eine Organisation. Ziele wie beim Anlegen (GET /maps/managedorgs).
  -->
  <AppModal ref="modal" class="seating-plan-copy-modal" title="Sitzplan kopieren" @close="close">
    <form id="seating-plan-copy-form" class="modalform" @submit.prevent="submit">
      <AppState v-if="loading" kind="loading">Lade Events und Organisationen…</AppState>
      <AppState v-else-if="!events.length && !organizations.length">Du darfst in keinem Event und keiner Organisation Sitzpläne anlegen.</AppState>
      <template v-else>
        <label class="field">
          Kopieren nach *
          <select v-model="target" required>
            <option value="" disabled>Event oder Organisation wählen…</option>
            <optgroup v-if="events.length" label="Events">
              <option v-for="event in events" :key="`event-${event.id}`" :value="`event:${event.id}`">
                {{ event.title }} ({{ event.organizationTitle }})
              </option>
            </optgroup>
            <optgroup v-if="organizations.length" label="Als Vorlage in Organisation">
              <option v-for="org in organizations" :key="`org-${org.id}`" :value="`org:${org.id}`">{{ org.title }}</option>
            </optgroup>
          </select>
        </label>

        <label class="field">
          Titel *
          <input v-model="title" type="text" maxlength="255" required />
        </label>

        <p class="seating-plan-copy-modal_hint">
          Sitze, Tische, Wände und der Grundriss werden übernommen. Die Kopie ist danach unabhängig —
          Änderungen an ihr wirken sich nicht auf diesen Plan aus und umgekehrt.
        </p>
      </template>

      <div v-if="error" class="app-modal_error">{{ error }}</div>
    </form>

    <template #actions>
      <AppButton variant="secondary" :disabled="saving" @click="close">Abbrechen</AppButton>
      <AppButton type="submit" form="seating-plan-copy-form" variant="primary" :disabled="saving || !valid">
        {{ saving ? 'Wird kopiert…' : 'Kopieren' }}
      </AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref, computed } from 'vue'
import { apiGet } from '@utils/api'
import { useTicketsStore } from '@stores/tickets'
import AppButton from '@components/ui/AppButton.vue'
import AppModal from '@components/ui/AppModal.vue'
import AppState from '@components/ui/AppState.vue'

const props = defineProps({
  // { id, title, eventId } des Plans, der kopiert wird
  plan: { type: Object, required: true },
})

// { seatingId, droppedImages }
const emit = defineEmits(['created'])
const store = useTicketsStore()

const modal = ref(null)
const loading = ref(false)
const saving = ref(false)
const error = ref(null)
const events = ref([])
const organizations = ref([])
const target = ref('')
const title = ref('')

const valid = computed(() => !!target.value && !!title.value.trim())

async function loadTargets() {
  loading.value = true
  try {
    const data = await apiGet('/maps/managedorgs', false)
    // Das eigene Event des Plans hat ihn ja schon
    events.value = (data.events ?? []).filter(event => event.id !== props.plan.eventId)
    organizations.value = data.organizations ?? []
    if (events.value.length === 1 && !organizations.value.length) target.value = `event:${events.value[0].id}`
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
}

function open() {
  target.value = ''
  title.value = props.plan.title ?? ''
  error.value = null
  modal.value?.open()
  loadTargets()
}

function close() {
  modal.value?.close()
}

async function submit() {
  if (!valid.value) return
  saving.value = true
  error.value = null
  try {
    const [scope, id] = target.value.split(':')
    const result = await store.createSeatingPlan({
      title: title.value.trim(),
      sourceId: props.plan.id,
      ...(scope === 'event' ? { eventId: Number(id) } : { organizationId: Number(id) }),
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
