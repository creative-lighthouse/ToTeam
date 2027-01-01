<template>
  <AppModal ref="modal" class="timeline-point-modal" :title="isNew ? 'Eintrag hinzufügen' : 'Punkt bearbeiten'" @close="close">
    <div class="modalform">
      <!-- Neuer Eintrag: Punkt (Effekt) oder Wegpunkt im Verlauf eines Charakters -->
      <div v-if="isNew" class="field timeline-point-modal_kind">
        <span class="timeline-tools" role="radiogroup" aria-label="Art des Eintrags">
          <button
            v-for="option in KINDS"
            :key="option.key"
            type="button"
            class="timeline-tools_btn"
            :class="{ 'is-active': kind === option.key }"
            role="radio"
            :aria-checked="kind === option.key"
            @click="kind = option.key"
          >
            <component :is="option.icon" :size="15" />
            <span>{{ option.label }}</span>
          </button>
        </span>
      </div>

      <div v-if="kind === 'track'" class="field">
        <label for="timeline-point-character">Charakter</label>
        <select v-if="characters.length" id="timeline-point-character" v-model="characterId">
          <option v-for="character in characters" :key="character.id" :value="character.id">{{ character.title || 'Ohne Namen' }}</option>
        </select>
        <p v-else class="timeline-point-modal_hint">
          Noch keine Charaktere — im Modus „Rollen“ legst du sie mit „+ Neu“ an.
        </p>
      </div>

      <div v-if="kind === 'point'" class="field">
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

      <div v-if="kind === 'point'" class="field">
        <label for="timeline-point-note">Notiz</label>
        <textarea id="timeline-point-note" v-model="note" rows="2" maxlength="500" placeholder="Optional" />
      </div>

      <fieldset v-if="kind === 'point'" class="field timeline-point-modal_colors">
        <legend>Farbe</legend>
        <TimelineColorPicker v-model="color" />
      </fieldset>

      <p v-if="error" class="app-modal_error">{{ error }}</p>
    </div>

    <template #actions>
      <AppIconButton
        v-if="!isNew"
        variant="danger"
        class="timeline-modal_delete"
        aria-label="Punkt löschen"
        title="Löschen"
        @click="remove"
      >
        <Trash2Icon aria-hidden="true" />
      </AppIconButton>
      <AppButton variant="secondary" @click="close">Abbrechen</AppButton>
      <AppButton variant="primary" :disabled="kind === 'track' && !characterId" @click="save">{{ isNew ? 'Hinzufügen' : 'Speichern' }}</AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref, computed, nextTick } from 'vue'
import AppModal from '@components/ui/AppModal.vue'
import { Trash2Icon, MilestoneIcon, WaypointsIcon } from '@lucide/vue'
import AppButton from '@components/ui/AppButton.vue'
import AppIconButton from '@components/ui/AppIconButton.vue'
import TimelineColorPicker from '@components/text/timeline/TimelineColorPicker.vue'
import { formatTimelineTime, parseTimelineTime, clockAt } from '@utils/timelineModel'

/**
 * Einen Punkt eines Zeitablaufs anlegen oder ändern. Beim Anlegen lässt sich oben
 * umschalten, ob es ein Punkt oder ein Wegpunkt im Verlauf eines Charakters wird
 * (`save-waypoint`); die zuletzt gewählte Art ist beim nächsten Mal vorgewählt.
 * Der Dialog gibt nur die Werte zurück — die Seite selbst ändert den Inhalt.
 */
const KINDS = [
  { key: 'point', label: 'Punkt', icon: MilestoneIcon },
  { key: 'track', label: 'Verlauf', icon: WaypointsIcon },
]

const props = defineProps({
  layers: { type: Array, default: () => [] },
  duration: { type: Number, default: 300 },
  startTime: { type: String, default: null },
  characters: { type: Array, default: () => [] },
})
const emit = defineEmits(['save', 'save-waypoint', 'remove'])

const modal = ref(null)
const titleInput = ref(null)
const current = ref(null)
const isNew = ref(false)
const title = ref('')
const time = ref('')
const note = ref('')
const layerId = ref('')
const color = ref('default')
const error = ref(null)
const kind = ref('point')
const characterId = ref(null)
// Zuletzt angelegte Art — wer gerade einen Verlauf legt, setzt meist mehrere Wegpunkte
let lastKind = 'point'

const seconds = computed(() => parseTimelineTime(time.value))
const clock = computed(() => (seconds.value === null ? null : clockAt(props.startTime, seconds.value)))

/**
 * @param point Punkt oder {layerId, time} für einen neuen
 * @param options.characterId gewählter Charakter — dann ist "Verlauf" für ihn vorgeschlagen
 */
function open(point, options = {}) {
  current.value = point
  isNew.value = !point.id
  title.value = point.title ?? ''
  time.value = formatTimelineTime(point.time ?? 0)
  note.value = point.note ?? ''
  layerId.value = point.layerId ?? props.layers[0]?.id ?? ''
  color.value = point.color ?? 'default'
  const known = id => props.characters.some(character => character.id === id)
  const preset = known(options.characterId) ? options.characterId : null
  kind.value = isNew.value && props.characters.length && (preset || lastKind === 'track') ? 'track' : 'point'
  characterId.value = preset ?? (known(characterId.value) ? characterId.value : props.characters[0]?.id ?? null)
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
  if (isNew.value) lastKind = kind.value
  if (kind.value === 'track') {
    if (!characterId.value) return
    emit('save-waypoint', { characterId: characterId.value, layerId: layerId.value, time: seconds.value })
    close()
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
