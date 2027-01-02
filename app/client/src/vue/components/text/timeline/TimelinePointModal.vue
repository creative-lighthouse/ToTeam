<template>
  <AppModal ref="modal" class="timeline-point-modal" :title="isNew ? 'Eintrag hinzufügen' : 'Punkt bearbeiten'" @close="close">
    <div class="modalform">
      <!-- Neuer Eintrag: Punkt (Effekt), neuer Verlauf eines Charakters, Musik oder Bild -->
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
            @click="pickKind(option.key)"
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

      <!-- Musik oder Bild: die Datei landet im Bunny-Speicher der Organisation -->
      <AppFileUpload
        v-if="isMedia"
        :key="kind"
        v-model="file"
        :label="kind === 'audio' ? 'Audiodatei' : 'Bild'"
        :accept="kind === 'audio' ? AUDIO_ACCEPT : IMAGE_ACCEPT"
        :max-size="kind === 'audio' ? AUDIO_MAX_SIZE : IMAGE_MAX_SIZE"
        :disabled="saving"
        :hint="kind === 'audio' ? 'MP3, M4A, OGG, WAV oder FLAC, höchstens 50 MB.' : 'JPEG, PNG, WebP oder GIF, höchstens 15 MB.'"
      />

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

      <div v-if="kind === 'image'" class="field field--2">
        <label for="timeline-point-length">Dauer</label>
        <input id="timeline-point-length" v-model="length" type="text" inputmode="numeric" placeholder="0:30" :disabled="saving" />
      </div>

      <div v-if="kind === 'point'" class="field">
        <label for="timeline-point-note">Notiz</label>
        <textarea id="timeline-point-note" v-model="note" rows="2" maxlength="500" placeholder="Optional" />
      </div>

      <fieldset v-if="kind === 'point'" class="field timeline-point-modal_colors">
        <legend>Farbe</legend>
        <TimelineColorPicker v-model="color" />
      </fieldset>

      <!-- Hochladen: was gerade passiert und wie weit es ist (auf dem Handy dauert das) -->
      <div v-if="saving && status" class="field timeline-upload" role="status" aria-live="polite">
        <div
          class="timeline-upload_bar"
          :class="{ 'is-indeterminate': status.progress === null }"
          role="progressbar"
          aria-valuemin="0"
          aria-valuemax="100"
          :aria-valuenow="status.progress === null ? undefined : Math.round(status.progress * 100)"
          :aria-label="status.text"
        >
          <span class="timeline-upload_fill" :style="status.progress === null ? null : { width: `${Math.round(status.progress * 100)}%` }" />
        </div>
        <p class="timeline-upload_text">{{ status.text }}</p>
      </div>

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
      <AppButton variant="primary" :disabled="saving || (kind === 'track' && !characterId) || (isMedia && !file)" @click="save">
        {{ saving ? 'Lädt hoch…' : (isNew ? 'Hinzufügen' : 'Speichern') }}
      </AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref, computed, nextTick } from 'vue'
import AppModal from '@components/ui/AppModal.vue'
import { Trash2Icon, MilestoneIcon, WaypointsIcon, MusicIcon, ImageIcon } from '@lucide/vue'
import { AUDIO_ACCEPT, IMAGE_ACCEPT, AUDIO_MAX_SIZE, IMAGE_MAX_SIZE } from '@utils/timelineMedia'
import AppFileUpload from '@components/ui/AppFileUpload.vue'
import AppButton from '@components/ui/AppButton.vue'
import AppIconButton from '@components/ui/AppIconButton.vue'
import TimelineColorPicker from '@components/text/timeline/TimelineColorPicker.vue'
import { formatTimelineTime, parseTimelineTime, clockAt } from '@utils/timelineModel'

/**
 * Einen Punkt eines Zeitablaufs anlegen oder ändern. Beim Anlegen lässt sich oben
 * umschalten, ob es ein Punkt, ein neuer Verlauf eines Charakters
 * (`save-waypoint` — immer eine neue Linie, auch wenn er schon eine hat; weitere
 * Punkte setzt man auf der Linie selbst), Musik oder ein Bild wird; Punkt/Verlauf sind beim nächsten
 * Mal vorgewählt. Der Dialog gibt nur die Werte zurück — die Seite selbst ändert
 * den Inhalt. Musik und Bilder lädt die Seite hoch (`addClip`), der Dialog bleibt
 * so lange offen; ohne Bunny-Speicher meldet er `needs-storage` und schließt.
 */
const KINDS = [
  { key: 'point', label: 'Punkt', icon: MilestoneIcon },
  { key: 'track', label: 'Verlauf', icon: WaypointsIcon },
  { key: 'audio', label: 'Musik', icon: MusicIcon },
  { key: 'image', label: 'Bild', icon: ImageIcon },
]

const props = defineProps({
  layers: { type: Array, default: () => [] },
  duration: { type: Number, default: 300 },
  startTime: { type: String, default: null },
  characters: { type: Array, default: () => [] },
  // Hat die Organisation einen Bunny-Speicher? Sonst gibt es weder Musik noch Bilder
  storageReady: { type: Boolean, default: false },
  // async ({ kind, file, layerId, start, length, onStatus(text, anteil|null) }) → Fehlermeldung oder null
  addClip: { type: Function, default: null },
})
const emit = defineEmits(['save', 'save-waypoint', 'remove', 'needs-storage'])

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
const isMedia = computed(() => kind.value === 'audio' || kind.value === 'image')
const file = ref(null)
const length = ref('')
const saving = ref(false)
// Beim Hochladen: { text, progress } — progress 0…1 oder null, wenn die Dauer offen ist
const status = ref(null)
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
  file.value = null
  // Vorschlag für ein Bild: ein Zehntel des Ablaufs, mindestens 5 Sekunden
  length.value = formatTimelineTime(Math.max(5, Math.round(props.duration / 10)))
  saving.value = false
  error.value = null
  modal.value?.open()
  nextTick(() => titleInput.value?.focus())
}

function pickKind(key) {
  if ((key === 'audio' || key === 'image') && !props.storageReady) {
    // Ohne Speicher geht es nicht weiter: die Seite zeigt das Einrichten bzw. den Hinweis
    close()
    emit('needs-storage')
    return
  }
  kind.value = key
  file.value = null
  error.value = null
}

function close() {
  modal.value?.close()
}

async function save() {
  if (saving.value) return
  if (seconds.value === null) {
    error.value = 'Bitte einen Zeitpunkt wie „2:30“ angeben.'
    return
  }
  if (seconds.value > props.duration) {
    error.value = `Der Zeitpunkt liegt nach dem Ende (${formatTimelineTime(props.duration)}).`
    return
  }
  if (isMedia.value) {
    const span = kind.value === 'image' ? parseTimelineTime(length.value) : null
    if (kind.value === 'image' && (!span || span < 1)) {
      error.value = 'Bitte eine Dauer wie „0:30“ angeben.'
      return
    }
    if (!file.value || !props.addClip) return
    saving.value = true
    status.value = { text: 'Wird vorbereitet…', progress: null }
    error.value = null
    const failed = await props.addClip({
      kind: kind.value,
      file: file.value,
      layerId: layerId.value,
      start: seconds.value,
      length: span,
      onStatus: (text, progress = null) => (status.value = { text, progress }),
    })
    saving.value = false
    status.value = null
    if (failed) error.value = failed
    else close()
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
