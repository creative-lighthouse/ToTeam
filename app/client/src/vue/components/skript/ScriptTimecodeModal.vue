<template>
  <AppModal ref="modal" class="script-timecode-modal" :title="isNew ? 'Zeitmarke einfügen' : 'Zeitmarke ändern'" @close="close">
    <div class="modalform">
      <div class="field" :class="{ 'field--3': runs > 1 }">
        <label for="script-timecode-time">Zeit</label>
        <input
          id="script-timecode-time"
          ref="timeInput"
          v-model="time"
          type="text"
          inputmode="numeric"
          placeholder="1:30"
          aria-describedby="script-timecode-hint"
          @keydown.enter.prevent="save"
        />
      </div>
      <div v-if="runs > 1" class="field field--3">
        <label for="script-timecode-run">Durchlauf</label>
        <select id="script-timecode-run" v-model.number="run">
          <option :value="0">Alle</option>
          <option v-for="number in runs" :key="number" :value="number">{{ number }}</option>
        </select>
      </div>
      <p id="script-timecode-hint" class="script-timecode-modal_hint">
        Minuten:Sekunden ab Beginn des Zeitablaufs. Die Marke gilt für die Rolle dieses Absatzes: in ihrem
        Rollen-Player wird der Text ab hier bis zu ihrer nächsten Marke zu dieser Zeit gezeigt.<template v-if="runs > 1"> Mit einem Durchlauf gilt die Marke nur in diesem Durchlauf des Ablaufs.</template>
      </p>
      <p v-if="error" class="app-modal_error">{{ error }}</p>
    </div>
    <template #actions>
      <AppIconButton v-if="!isNew" variant="danger" class="timeline-modal_delete" aria-label="Zeitmarke löschen" title="Löschen" @click="remove">
        <Trash2Icon aria-hidden="true" />
      </AppIconButton>
      <AppButton variant="secondary" @click="close">Abbrechen</AppButton>
      <AppButton variant="primary" @click="save">{{ isNew ? 'Einfügen' : 'Speichern' }}</AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref, nextTick } from 'vue'
import { Trash2Icon } from '@lucide/vue'
import AppModal from '@components/ui/AppModal.vue'
import AppButton from '@components/ui/AppButton.vue'
import AppIconButton from '@components/ui/AppIconButton.vue'
import { formatTimelineTime, parseTimelineTime, MAX_DURATION } from '@utils/timelineModel'

/**
 * Zeitmarke eines Skripts einfügen oder ändern: Zeit und — wenn eine Rolle im
 * Zeitablauf mehrere Verläufe hat — für welchen Durchlauf sie gilt. Der Dialog
 * gibt nur die Werte zurück (`save` mit dem beim Öffnen übergebenen `target`).
 */
defineProps({
  // Höchste Zahl an Verläufen einer Rolle in den Zeitabläufen des Skripts
  runs: { type: Number, default: 0 },
})
const emit = defineEmits(['save', 'remove'])

const modal = ref(null)
const timeInput = ref(null)
const isNew = ref(true)
const time = ref('')
const run = ref(0)
const error = ref(null)
let target = null

function open(values = {}, forTarget = null) {
  target = forTarget
  isNew.value = forTarget === null
  time.value = values.time == null ? '' : formatTimelineTime(values.time)
  run.value = values.run ?? 0
  error.value = null
  modal.value?.open()
  nextTick(() => {
    timeInput.value?.focus()
    timeInput.value?.select()
  })
}

function close() {
  modal.value?.close()
}

function save() {
  const seconds = parseTimelineTime(time.value)
  if (seconds === null || seconds > MAX_DURATION) {
    error.value = 'Bitte eine Zeit wie „1:30“ angeben.'
    return
  }
  emit('save', { time: seconds, run: run.value }, target)
  close()
}

function remove() {
  emit('remove', target)
  close()
}

defineExpose({ open })
</script>
