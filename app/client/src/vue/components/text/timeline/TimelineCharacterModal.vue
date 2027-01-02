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

      <!-- Wie die Linie des Verlaufs gezeichnet wird: jede Wahl zeigt ein Stück Linie in der Farbe -->
      <fieldset class="field field--3">
        <legend>Strichstärke</legend>
        <div class="timeline-line-options" :class="`timeline-color--${color}`" role="radiogroup" aria-label="Strichstärke">
          <button
            v-for="option in LINE_WIDTHS"
            :key="option.key"
            type="button"
            class="timeline-line-options_btn"
            :class="{ 'is-selected': lineWidth === option.key }"
            role="radio"
            :aria-checked="lineWidth === option.key"
            :aria-label="option.label"
            :title="option.label"
            @click="lineWidth = option.key"
          >
            <svg width="36" height="14" viewBox="0 0 36 14" aria-hidden="true">
              <line x1="3" y1="7" x2="33" y2="7" :style="lineAttrs({ lineWidth: option.key, lineStyle })" />
            </svg>
          </button>
        </div>
      </fieldset>

      <fieldset class="field field--3">
        <legend>Strichart</legend>
        <div class="timeline-line-options" :class="`timeline-color--${color}`" role="radiogroup" aria-label="Strichart">
          <button
            v-for="option in LINE_STYLES"
            :key="option.key"
            type="button"
            class="timeline-line-options_btn"
            :class="{ 'is-selected': lineStyle === option.key }"
            role="radio"
            :aria-checked="lineStyle === option.key"
            :aria-label="option.label"
            :title="option.label"
            @click="lineStyle = option.key"
          >
            <svg width="36" height="14" viewBox="0 0 36 14" aria-hidden="true">
              <line x1="3" y1="7" x2="33" y2="7" :style="lineAttrs({ lineWidth, lineStyle: option.key })" />
            </svg>
          </button>
        </div>
      </fieldset>

      <div v-if="!isNew" class="field timeline-character-modal_way">
        <label>{{ tracks.length > 1 ? 'Verläufe' : 'Verlauf' }}</label>
        <p v-if="!tracks.length" class="timeline-character-modal_empty">
          Noch kein Verlauf. Klicke im Zeitablauf in eine Zeile und wähle „Verlauf“, um eine Linie anzulegen.
        </p>
        <template v-for="(track, number) in tracks" :key="track.id">
          <div v-if="tracks.length > 1" class="timeline-character-modal_track">
            <span>Verlauf {{ number + 1 }}</span>
            <AppIconButton variant="danger" :aria-label="`Verlauf ${number + 1} löschen`" title="Verlauf löschen" @click="tracks.splice(number, 1)">
              <Trash2Icon :size="16" />
            </AppIconButton>
          </div>
          <ul class="timeline-character-modal_list">
            <li v-for="(waypoint, index) in track.waypoints" :key="index">
              <input
                :value="formatTimelineTime(waypoint.time)"
                type="text"
                inputmode="numeric"
                class="timeline-character-modal_time"
                :aria-label="`Zeit des ${index + 1}. Wegpunkts`"
                @change="setTime(waypoint, $event.target.value)"
              />
              <select v-model="waypoint.layerId" :aria-label="`Ebene des ${index + 1}. Wegpunkts`">
                <option v-for="layer in layers" :key="layer.id" :value="layer.id">{{ layer.title || 'Ohne Namen' }}</option>
              </select>
              <AppIconButton variant="danger" aria-label="Wegpunkt entfernen" @click="removeWaypoint(number, index)">
                <Trash2Icon :size="16" />
              </AppIconButton>
            </li>
          </ul>
        </template>
      </div>

      <p v-if="error" class="app-modal_error">{{ error }}</p>
    </div>

    <template #actions>
      <AppIconButton
        v-if="!isNew && !linked"
        variant="danger"
        class="timeline-modal_delete"
        aria-label="Charakter löschen"
        title="Löschen"
        @click="remove"
      >
        <Trash2Icon aria-hidden="true" />
      </AppIconButton>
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
import { formatTimelineTime, parseTimelineTime, lineAttrs, LINE_WIDTHS, LINE_STYLES } from '@utils/timelineModel'

/**
 * Einen Charakter anlegen oder ändern. Seine Linie entsteht normalerweise im
 * Klicken auf der Zeitachse (Eintrag „Verlauf“); hier lassen sich ihre Stützpunkte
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
const lineWidth = ref('normal')
const lineStyle = ref('solid')
const tracks = ref([])
const error = ref(null)

function open(character) {
  current.value = character
  isNew.value = !character.id
  linked.value = !!character.roleId
  title.value = character.title ?? ''
  color.value = character.color ?? 'default'
  lineWidth.value = character.lineWidth ?? 'normal'
  lineStyle.value = character.lineStyle ?? 'solid'
  tracks.value = copyTracks(character.tracks)
  error.value = null
  modal.value?.open()
  if (!linked.value) nextTick(() => titleInput.value?.focus())
}

function close() {
  modal.value?.close()
}

function copyTracks(list) {
  return (list ?? []).map(track => ({ id: track.id, waypoints: track.waypoints.map(waypoint => ({ ...waypoint })) }))
}

/** Der letzte Wegpunkt nimmt seinen Verlauf mit */
function removeWaypoint(number, index) {
  tracks.value[number].waypoints.splice(index, 1)
  if (!tracks.value[number].waypoints.length) tracks.value.splice(number, 1)
}

function setTime(waypoint, value) {
  const seconds = parseTimelineTime(value)
  if (seconds === null) {
    error.value = 'Bitte eine Zeit wie „2:30“ angeben.'
    return
  }
  error.value = null
  waypoint.time = Math.min(props.duration, Math.max(0, seconds))
}

function save() {
  emit('save', {
    ...current.value,
    title: title.value.trim(),
    color: color.value,
    lineWidth: lineWidth.value,
    lineStyle: lineStyle.value,
    tracks: copyTracks(tracks.value),
  })
  close()
}

function remove() {
  emit('remove', current.value)
  close()
}

defineExpose({ open })
</script>
