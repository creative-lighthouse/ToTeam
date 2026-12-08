<template>
  <AppModal ref="modal" class="map-create-modal" title="Neuen Plan, ein Board oder einen Sitzplan erstellen" @close="close">
    <AppSegmentedToggle v-model="kind" label="Was möchtest du erstellen?" :options="KINDS" :disabled="saving" />

    <form v-if="kind" id="map-create-form" class="modalform" @submit.prevent="submit">
      <p v-if="loadingTargets" class="map-create-modal_status">Lade Organisationen und Events…</p>

      <template v-else-if="kind === 'map'">
        <p v-if="!organizations.length" class="map-create-modal_status">
          Du hast keine Organisation, für die du Lagepläne erstellen kannst.
        </p>
        <template v-else>
          <div class="field">
            <label>Organisation *</label>
            <OrganizationPicker v-model="form.organizationId" :orgs="organizations" />
          </div>

          <label class="field">
            Titel *
            <input v-model="form.title" type="text" required placeholder="z.B. Vereinsgelände" />
          </label>

          <label class="field">
            Beschreibung
            <textarea v-model="form.shortText" rows="3" placeholder="Kurze Beschreibung des Lageplans"></textarea>
          </label>

          <AppFileUpload
            v-model="backgroundImage"
            label="Hintergrundbild"
            accept="image/jpeg,image/png,image/webp"
            :max-size="10 * 1024 * 1024"
            button-label="Bild auswählen"
            change-label="Anderes Bild wählen"
            hint="JPG, PNG oder WebP, max. 10 MB"
          />

          <AppCollapse title="Koordinaten" subtitle="(optional)">
            <div class="modalform">
              <label class="field field--3">
                Oben links (Lat, Lng)
                <input v-model="form.coordinatesUpperLeft" type="text" placeholder="53.6371, 10.3829" />
              </label>
              <label class="field field--3">
                Oben rechts (Lat, Lng)
                <input v-model="form.coordinatesUpperRight" type="text" placeholder="53.6369, 10.3834" />
              </label>
              <label class="field field--3">
                Unten links (Lat, Lng)
                <input v-model="form.coordinatesLowerLeft" type="text" placeholder="53.6369, 10.3824" />
              </label>
              <label class="field field--3">
                Unten rechts (Lat, Lng)
                <input v-model="form.coordinatesLowerRight" type="text" placeholder="53.6365, 10.3829" />
              </label>
            </div>
          </AppCollapse>
        </template>
      </template>

      <template v-else>
        <p v-if="!organizations.length && !events.length" class="map-create-modal_status">
          Du hast keine Berechtigung, in einer Organisation oder einem Event {{ kind === 'seating' ? 'einen Sitzplan' : 'ein Board' }} anzulegen.
        </p>
        <template v-else>
          <label class="field">
            Ablageort *
            <select v-model="target" required>
              <option value="" disabled>Organisation oder Event wählen…</option>
              <optgroup v-if="organizations.length" label="Organisationen">
                <option v-for="org in organizations" :key="`org-${org.ID}`" :value="`org:${org.ID}`">{{ org.Title }}</option>
              </optgroup>
              <optgroup v-if="events.length" label="Events">
                <option v-for="event in events" :key="`event-${event.id}`" :value="`event:${event.id}`">
                  {{ event.title }} ({{ event.organizationTitle }})
                </option>
              </optgroup>
            </select>
          </label>

          <label class="field">
            Titel *
            <input
              v-model="form.title"
              type="text"
              maxlength="255"
              required
              :placeholder="kind === 'seating' ? 'z.B. Saal Gemeindehaus' : 'z.B. Ideen fürs Sommerfest'"
            />
          </label>

          <p v-if="kind === 'seating'" class="map-create-modal_status">
            {{ target.startsWith('event:')
              ? 'Auf dem Sitzplan legst du Sitze, Tische, Wände und einen Grundriss an. Danach legst du Vorstellungen an, für die Gäste ohne Konto Plätze buchen.'
              : 'Ein Sitzplan der Organisation ist eine Vorlage, z.B. ein Saal, den ihr öfter nutzt. Für ein Event fügst du ihn auf der Event-Seite als Kopie hinzu — gebucht wird auf der Kopie.' }}
          </p>
        </template>
      </template>

      <div v-if="error" class="field app-modal_error">{{ error }}</div>
    </form>

    <template #actions>
      <AppButton variant="secondary" :disabled="saving" @click="close">Abbrechen</AppButton>
      <AppButton
        v-if="kind"
        type="submit"
        form="map-create-form"
        variant="primary"
        :disabled="!valid"
      >
        {{ saving ? 'Wird erstellt…' : 'Erstellen' }}
      </AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref, computed } from 'vue'
import { apiGet, apiPost, apiPostForm, clearCacheForEndpoint } from '@utils/api'
import AppButton from '@components/ui/AppButton.vue'
import AppModal from '@components/ui/AppModal.vue'
import AppFileUpload from '@components/ui/AppFileUpload.vue'
import AppCollapse from '@components/ui/AppCollapse.vue'
import OrganizationPicker from '@components/ui/OrganizationPicker.vue'
import AppSegmentedToggle from '@components/ui/AppSegmentedToggle.vue'

const emit = defineEmits(['created'])

const modal = ref(null)
const kind = ref(null)
const organizations = ref([])
const events = ref([])
const loadingTargets = ref(false)
const saving = ref(false)
const error = ref(null)
const backgroundImage = ref(null)
const target = ref('')
const KINDS = [
  { value: 'map', label: 'Lageplan' },
  { value: 'board', label: 'Board' },
  { value: 'seating', label: 'Sitzplan' },
]

const defaultForm = () => ({
  title: '',
  shortText: '',
  organizationId: null,
  coordinatesUpperLeft: '',
  coordinatesUpperRight: '',
  coordinatesLowerLeft: '',
  coordinatesLowerRight: '',
})
const form = ref(defaultForm())

const valid = computed(() => {
  if (!kind.value || loadingTargets.value || saving.value || !form.value.title.trim()) return false
  if (kind.value === 'map') return !!form.value.organizationId
  return !!target.value
})

async function loadTargets() {
  loadingTargets.value = true
  try {
    const data = await apiGet('/maps/managedorgs', false)
    organizations.value = (data.organizations || []).map(o => ({ ID: o.id, Title: o.title, LogoURL: o.logoUrl }))
    events.value = data.events || []
    if (organizations.value.length === 1) form.value.organizationId = organizations.value[0].ID

    const boardTargets = [
      ...organizations.value.map(org => `org:${org.ID}`),
      ...events.value.map(event => `event:${event.id}`),
    ]
    if (boardTargets.length === 1) target.value = boardTargets[0]
  } catch (e) {
    error.value = e.message
  } finally {
    loadingTargets.value = false
  }
}

function open() {
  kind.value = null
  form.value = defaultForm()
  organizations.value = []
  events.value = []
  target.value = ''
  backgroundImage.value = null
  error.value = null
  saving.value = false
  modal.value?.open()
  loadTargets()
}

function close() {
  modal.value?.close()
}

async function submit() {
  if (!valid.value) return
  const creationKind = kind.value
  error.value = null
  saving.value = true
  try {
    const isBoard = creationKind === 'board'
    const isSeating = creationKind === 'seating'
    const [scope, targetId] = target.value.split(':')
    const result = isSeating
      ? await apiPost('/maps/createseating', {
          title: form.value.title.trim(),
          ...(scope === 'event' ? { eventId: Number(targetId) } : { organizationId: Number(targetId) }),
        })
      : isBoard
      ? await apiPost('/maps/createboard', {
          title: form.value.title.trim(),
          ...(scope === 'event' ? { eventId: Number(targetId) } : { organizationId: Number(targetId) }),
        })
      : await apiPost('/maps/createmap', { ...form.value, title: form.value.title.trim() })
    if (!result?.success) {
      error.value = result?.error || `${isSeating ? 'Sitzplan' : isBoard ? 'Board' : 'Lageplan'} konnte nicht erstellt werden.`
      return
    }

    const createdId = isSeating ? result.data.seatingId : isBoard ? result.data.boardId : result.data.mapId
    await clearCacheForEndpoint('/maps')

    if (creationKind === 'map' && backgroundImage.value) {
      const formData = new FormData()
      formData.append('image', backgroundImage.value)
      const upload = await apiPostForm(`/maps/uploadbackgroundimage/${createdId}`, formData)
      if (upload && upload.success === false) {
        console.warn('Hintergrundbild-Upload fehlgeschlagen:', upload.error)
      }
    }

    emit('created', createdId, creationKind)
    close()
  } catch (e) {
    error.value = e.message || 'Lageplan konnte nicht erstellt werden.'
  } finally {
    saving.value = false
  }
}

defineExpose({ open, close })
</script>
