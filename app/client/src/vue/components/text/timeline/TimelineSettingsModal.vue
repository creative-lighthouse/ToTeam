<template>
  <AppModal ref="modal" class="timeline-settings-modal" title="Zeitablauf einstellen" @close="close">
    <div class="modalform">
      <div class="field field--2">
        <label for="timeline-duration">Dauer</label>
        <input
          id="timeline-duration"
          v-model="duration"
          type="text"
          inputmode="numeric"
          placeholder="5:00"
          aria-describedby="timeline-duration-hint"
          @keydown.enter.prevent="save"
        />
        <p id="timeline-duration-hint" class="timeline-settings-modal_hint">
          Minuten:Sekunden, 10 Sekunden bis 24 Stunden
        </p>
      </div>

      <div class="field field--2">
        <label for="timeline-start">Startzeit</label>
        <input id="timeline-start" v-model="startTime" type="time" aria-describedby="timeline-start-hint" />
        <p id="timeline-start-hint" class="timeline-settings-modal_hint">
          Optional. Wird nur angezeigt — die Punkte bleiben relativ zum Beginn.
        </p>
      </div>

      <div class="field field--2">
        <label for="timeline-start-note">Hinweis am Anfang</label>
        <input id="timeline-start-note" v-model="startNote" type="text" maxlength="120" placeholder="z.B. Nach erfolgter Freigabe" />
      </div>

      <div class="field field--2">
        <label for="timeline-end-note">Hinweis am Ende</label>
        <input id="timeline-end-note" v-model="endNote" type="text" maxlength="120" placeholder="z.B. Warte auf Freigabe" />
      </div>

      <p v-if="error" class="app-modal_error">{{ error }}</p>
    </div>

    <template #actions>
      <AppButton variant="secondary" @click="close">Abbrechen</AppButton>
      <AppButton variant="primary" @click="save">Speichern</AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref } from 'vue'
import AppModal from '@components/ui/AppModal.vue'
import AppButton from '@components/ui/AppButton.vue'
import { formatTimelineTime, parseTimelineTime, MIN_DURATION, MAX_DURATION } from '@utils/timelineModel'

/** Dauer, optionale Startzeit und die Hinweise unter START und ENDE eines Zeitablaufs */
const emit = defineEmits(['save'])

const modal = ref(null)
const duration = ref('')
const startTime = ref('')
const startNote = ref('')
const endNote = ref('')
const error = ref(null)

function open(timeline) {
  duration.value = formatTimelineTime(timeline.duration)
  startTime.value = timeline.startTime ?? ''
  startNote.value = timeline.startNote ?? ''
  endNote.value = timeline.endNote ?? ''
  error.value = null
  modal.value?.open()
}

function close() {
  modal.value?.close()
}

function save() {
  const seconds = parseTimelineTime(duration.value)
  if (seconds === null || seconds < MIN_DURATION || seconds > MAX_DURATION) {
    error.value = `Bitte eine Dauer zwischen ${formatTimelineTime(MIN_DURATION)} und 24:00:00 angeben.`
    return
  }
  emit('save', {
    duration: seconds,
    startTime: /^([01]\d|2[0-3]):([0-5]\d)$/.test(startTime.value) ? startTime.value : null,
    startNote: startNote.value.trim(),
    endNote: endNote.value.trim(),
  })
  close()
}

defineExpose({ open })
</script>
