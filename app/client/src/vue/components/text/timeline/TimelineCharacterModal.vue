<template>
  <AppModal ref="modal" class="timeline-character-modal" :title="isNew ? 'Charakter hinzufügen' : 'Charakter bearbeiten'" @close="close">
    <div class="modalform">
      <div class="field">
        <label for="timeline-character-title">Name</label>
        <input
          id="timeline-character-title"
          ref="titleInput"
          v-model="title"
          type="text"
          maxlength="120"
          placeholder="z.B. Kultanführer"
          :disabled="linked"
          :aria-describedby="linked ? 'timeline-character-role' : undefined"
          @keydown.enter.prevent="save"
        />
        <p v-if="linked" id="timeline-character-role" class="timeline-character-modal_hint">
          Eine Rolle aus {{ scriptTitle ? `„${scriptTitle}“` : 'dem zugeordneten Skript' }} — umbenannt und
          gelöscht wird sie dort.
        </p>
      </div>

      <fieldset class="field">
        <legend>Farbe</legend>
        <TimelineColorPicker v-model="color" />
      </fieldset>

      <div v-if="!isNew" class="field timeline-character-modal_way">
        <label>Weg</label>
        <p v-if="!waypoints.length" class="timeline-character-modal_empty">
          Noch kein Weg. Im Werkzeug „Verläufe“ legt ein Klick in eine Zeile die Linie des Charakters an.
        </p>
        <ul v-else class="timeline-character-modal_list">
          <li v-for="(waypoint, index) in waypoints" :key="index">
            <input
              :value="formatTimelineTime(waypoint.time)"
              type="text"
              inputmode="numeric"
              class="timeline-character-modal_time"
              :aria-label="`Zeit des ${index + 1}. Wegpunkts`"
              @change="setTime(index, $event.target.value)"
            />
            <select v-model="waypoint.layerId" :aria-label="`Ebene des ${index + 1}. Wegpunkts`">
              <option v-for="layer in layers" :key="layer.id" :value="layer.id">{{ layer.title || 'Ohne Namen' }}</option>
            </select>
            <AppIconButton variant="danger" aria-label="Wegpunkt entfernen" @click="waypoints.splice(index, 1)">
              <Trash2Icon :size="16" />
            </AppIconButton>
          </li>
        </ul>
      </div>

      <p v-if="error" class="app-modal_error">{{ error }}</p>
    </div>

    <template #actions>
      <AppButton v-if="!isNew && !linked" variant="danger" @click="remove">Löschen</AppButton>
      <AppButton variant="secondary" @click="close">Abbrechen</AppButton>
      <AppButton variant="primary" @click="save">{{ isNew ? 'Hinzufügen' : 'Speichern' }}</AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref, nextTick } from 'vue'
import { Trash2Icon } from '@lucide/vue'
import AppModal from '@components/ui/AppModal.vue'
import AppButton from '@components/ui/AppButton.vue'
import AppIconButton from '@components/ui/AppIconButton.vue'
import TimelineColorPicker from '@components/text/timeline/TimelineColorPicker.vue'
import { formatTimelineTime, parseTimelineTime } from '@utils/timelineModel'

/**
 * Einen Charakter anlegen oder ändern. Seine Linie entsteht normalerweise im
 * Werkzeug „Verläufe“ auf der Zeitachse; hier lassen sich ihre Stützpunkte
 * nachsehen, genau eintippen und wieder entfernen.
 */
const props = defineProps({
  layers: { type: Array, default: () => [] },
  duration: { type: Number, default: 300 },
  // Name des zugeordneten Skripts (dessen Rollen die Charaktere sind)
  scriptTitle: { type: String, default: '' },
})
const emit = defineEmits(['save', 'remove'])

const modal = ref(null)
const titleInput = ref(null)
const current = ref(null)
const isNew = ref(false)
// Charakter, der eine Rolle des Skripts ist: Name und Dasein kommen von dort
const linked = ref(false)
const title = ref('')
const color = ref('default')
const waypoints = ref([])
const error = ref(null)

function open(character) {
  current.value = character
  isNew.value = !character.id
  linked.value = !!character.roleId
  title.value = character.title ?? ''
  color.value = character.color ?? 'default'
  waypoints.value = (character.waypoints ?? []).map(waypoint => ({ ...waypoint }))
  error.value = null
  modal.value?.open()
  if (!linked.value) nextTick(() => titleInput.value?.focus())
}

function close() {
  modal.value?.close()
}

function setTime(index, value) {
  const seconds = parseTimelineTime(value)
  if (seconds === null) {
    error.value = 'Bitte eine Zeit wie „2:30“ angeben.'
    return
  }
  error.value = null
  waypoints.value[index].time = Math.min(props.duration, Math.max(0, seconds))
}

function save() {
  emit('save', {
    ...current.value,
    title: title.value.trim(),
    color: color.value,
    waypoints: waypoints.value.map(waypoint => ({ ...waypoint })),
  })
  close()
}

function remove() {
  emit('remove', current.value)
  close()
}

defineExpose({ open })
</script>
