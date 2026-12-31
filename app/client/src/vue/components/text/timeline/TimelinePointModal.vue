<template>
  <AppModal ref="modal" class="timeline-point-modal" :title="isNew ? 'Punkt hinzufügen' : 'Punkt bearbeiten'" @close="close">
    <div class="modalform">
      <div class="field">
        <label for="timeline-point-title">Titel</label>
        <input
          id="timeline-point-title"
          ref="titleInput"
          v-model="title"
          type="text"
          maxlength="120"
          placeholder="z.B. Wand umstellen"
          @keydown.enter.prevent="save"
        />
      </div>

      <div class="field field--2">
        <label for="timeline-point-time">Zeitpunkt</label>
        <input
          id="timeline-point-time"
          v-model="time"
          type="text"
          inputmode="numeric"
          placeholder="2:30"
          aria-describedby="timeline-point-time-hint"
          @keydown.enter.prevent="save"
        />
        <p id="timeline-point-time-hint" class="timeline-point-modal_hint">
          Minuten:Sekunden ab Beginn, höchstens {{ formatTimelineTime(duration) }}<template v-if="clock"> · {{ clock }} Uhr</template>
        </p>
      </div>

      <div class="field field--2">
        <label for="timeline-point-layer">Ebene</label>
        <select id="timeline-point-layer" v-model="layerId">
          <option v-for="layer in layers" :key="layer.id" :value="layer.id">{{ layer.title || 'Ohne Namen' }}</option>
        </select>
      </div>

      <div class="field">
        <label for="timeline-point-note">Notiz</label>
        <textarea id="timeline-point-note" v-model="note" rows="2" maxlength="500" placeholder="Optional" />
      </div>

      <fieldset class="field timeline-point-modal_colors">
        <legend>Farbe</legend>
        <TimelineColorPicker v-model="color" with-layer :layer-color="layerColor" />
      </fieldset>

      <p v-if="error" class="app-modal_error">{{ error }}</p>
    </div>

    <template #actions>
      <AppButton v-if="!isNew" variant="danger" @click="remove">Löschen</AppButton>
      <AppButton variant="secondary" @click="close">Abbrechen</AppButton>
      <AppButton variant="primary" @click="save">{{ isNew ? 'Hinzufügen' : 'Speichern' }}</AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref, computed, nextTick } from 'vue'
import AppModal from '@components/ui/AppModal.vue'
import AppButton from '@components/ui/AppButton.vue'
import TimelineColorPicker from '@components/text/timeline/TimelineColorPicker.vue'
import { formatTimelineTime, parseTimelineTime, clockAt, LAYER_COLOR } from '@utils/timelineModel'

/**
 * Einen Punkt eines Zeitablaufs anlegen oder ändern. Der Dialog gibt nur die
 * Werte zurück (`save`/`remove`) — die Seite selbst ändert den Inhalt.
 */
const props = defineProps({
  layers: { type: Array, default: () => [] },
  duration: { type: Number, default: 300 },
  startTime: { type: String, default: null },
})
const emit = defineEmits(['save', 'remove'])

const modal = ref(null)
const titleInput = ref(null)
const current = ref(null)
const isNew = ref(false)
const title = ref('')
const time = ref('')
const note = ref('')
const layerId = ref('')
const color = ref(LAYER_COLOR)
const error = ref(null)

const seconds = computed(() => parseTimelineTime(time.value))
const clock = computed(() => (seconds.value === null ? null : clockAt(props.startTime, seconds.value)))
const layerColor = computed(() => props.layers.find(layer => layer.id === layerId.value)?.color ?? 'default')

/** @param point Punkt oder {layerId, time} für einen neuen */
function open(point) {
  current.value = point
  isNew.value = !point.id
  title.value = point.title ?? ''
  time.value = formatTimelineTime(point.time ?? 0)
  note.value = point.note ?? ''
  layerId.value = point.layerId ?? props.layers[0]?.id ?? ''
  color.value = point.color ?? LAYER_COLOR
  error.value = null
  modal.value?.open()
  nextTick(() => titleInput.value?.focus())
}

function close() {
  modal.value?.close()
}

function save() {
  if (seconds.value === null) {
    error.value = 'Bitte einen Zeitpunkt wie „2:30“ angeben.'
    return
  }
  if (seconds.value > props.duration) {
    error.value = `Der Zeitpunkt liegt nach dem Ende (${formatTimelineTime(props.duration)}).`
    return
  }
  emit('save', {
    ...current.value,
    title: title.value.trim(),
    note: note.value.trim(),
    time: seconds.value,
    layerId: layerId.value,
    color: color.value,
  })
  close()
}

function remove() {
  emit('remove', current.value)
  close()
}

defineExpose({ open })
</script>
