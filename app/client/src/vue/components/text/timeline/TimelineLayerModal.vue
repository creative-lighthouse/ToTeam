<template>
  <AppModal ref="modal" class="timeline-layer-modal" :title="isNew ? 'Ebene hinzufügen' : 'Ebene bearbeiten'" @close="close">
    <div class="modalform">
      <div class="field">
        <label for="timeline-layer-title">Name</label>
        <input
          id="timeline-layer-title"
          ref="titleInput"
          v-model="title"
          type="text"
          maxlength="120"
          placeholder="z.B. Eingang"
          @keydown.enter.prevent="save"
        />
      </div>

      <div v-if="rooms.length" class="field">
        <label for="timeline-layer-room">Raum</label>
        <select id="timeline-layer-room" v-model="roomId" @change="takeRoomTitle">
          <option :value="0">Kein Raum</option>
          <option v-for="room in rooms" :key="room.ID" :value="room.ID">{{ room.Title }}</option>
        </select>
      </div>

      <fieldset class="field">
        <legend>Farbe</legend>
        <TimelineColorPicker v-model="color" />
      </fieldset>
    </div>

    <template #actions>
      <AppButton v-if="!isNew" variant="danger" @click="remove">Löschen</AppButton>
      <AppButton variant="secondary" @click="close">Abbrechen</AppButton>
      <AppButton variant="primary" @click="save">{{ isNew ? 'Hinzufügen' : 'Speichern' }}</AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref, nextTick } from 'vue'
import AppModal from '@components/ui/AppModal.vue'
import AppButton from '@components/ui/AppButton.vue'
import TimelineColorPicker from '@components/text/timeline/TimelineColorPicker.vue'

/**
 * Eine Ebene eines Zeitablaufs anlegen oder ändern. Ebenen sind meist Räume —
 * ist einer verknüpft, übernimmt der Dialog dessen Namen, solange der Name noch
 * leer ist bzw. vom vorigen Raum stammt.
 */
const props = defineProps({
  rooms: { type: Array, default: () => [] },
})
const emit = defineEmits(['save', 'remove'])

const modal = ref(null)
const titleInput = ref(null)
const current = ref(null)
const isNew = ref(false)
const title = ref('')
const color = ref('default')
const roomId = ref(0)

function open(layer) {
  current.value = layer
  isNew.value = !layer.id
  title.value = layer.title ?? ''
  color.value = layer.color ?? 'default'
  roomId.value = layer.roomId ?? 0
  modal.value?.open()
  nextTick(() => titleInput.value?.focus())
}

function close() {
  modal.value?.close()
}

/** Namen des gewählten Raums übernehmen, wenn noch keiner von Hand eingetragen ist */
function takeRoomTitle() {
  const room = props.rooms.find(entry => entry.ID === roomId.value)
  const fromRoom = props.rooms.some(entry => entry.Title === title.value.trim())
  if (room && (!title.value.trim() || fromRoom)) title.value = room.Title
}

function save() {
  emit('save', { ...current.value, title: title.value.trim(), color: color.value, roomId: roomId.value })
  close()
}

function remove() {
  emit('remove', current.value)
  close()
}

defineExpose({ open })
</script>
