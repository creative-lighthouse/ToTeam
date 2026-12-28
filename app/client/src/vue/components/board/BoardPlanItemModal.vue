<template>
  <!-- Marker oder Raum eines Boards: ansehen (Beschreibung, Raum, Fotos) oder bearbeiten.
       Änderungen gehen an Board.vue, das sie wie jede andere Änderung automatisch speichert. -->
  <AppModal ref="modal" class="board-plan-item-modal" :title="modalTitle" @close="close">
    <template v-if="item && !editing">
      <p v-if="item.description" class="board-plan-item-modal_description"><AppLinkifiedText :text="item.description" /></p>
      <p v-else class="board-plan-item-modal_empty">Keine Beschreibung vorhanden.</p>
      <p v-if="room" class="board-plan-item-modal_link">
        <button type="button" class="board-plan-item-modal_room" @click="openRoom">Raum „{{ room.Title }}“ ansehen →</button>
      </p>
      <p v-if="photosLink" class="board-plan-item-modal_link">
        <router-link :to="photosLink" @click="close">Fotos aus diesem Raum ansehen →</router-link>
      </p>
    </template>

    <form v-else-if="item" id="board-plan-item-form" class="modalform" @submit.prevent="submit">
      <label class="field" :class="{ 'field--4': isMarker }">
        {{ isMarker ? 'Titel' : 'Name des Raums *' }}
        <input
          v-model="form.text"
          type="text"
          maxlength="255"
          :placeholder="isMarker ? 'z.B. Eingang, Erste Hilfe' : 'z.B. Bühne, Kasse, Gruselgang'"
          :required="!isMarker"
          autofocus
        >
      </label>
      <label v-if="isMarker" class="field field--2">
        Text im Marker
        <input v-model="form.markerText" type="text" maxlength="4" :placeholder="markerPlaceholder" autocomplete="off">
      </label>
      <label v-if="isMarker && rooms.length" class="field">
        Raum
        <select v-model="form.roomId">
          <option :value="null">Kein Raum</option>
          <option v-for="entry in rooms" :key="entry.ID" :value="entry.ID">{{ entry.Title }}</option>
        </select>
        <span class="board-plan-item-modal_hint">Ein Raummarker verlinkt auf den Raum aus dem Inventar.</span>
      </label>
      <label class="field">
        Beschreibung
        <textarea v-model="form.description" rows="3" maxlength="2000" placeholder="Optional, z.B. Hinweise für Helfer…" />
      </label>
      <p v-if="!isMarker" class="field board-plan-item-modal_hint">Die Form änderst du direkt auf dem Board, indem du die Eckpunkte verschiebst.</p>
    </form>

    <template v-if="item && editing" #actions>
      <AppIconButton variant="danger" aria-label="Löschen" title="Löschen" @click="remove">
        <span class="icon-mask" :style="trashStyle" aria-hidden="true" />
      </AppIconButton>
      <AppButton type="submit" form="board-plan-item-form" variant="primary" :disabled="!isMarker && !form.text.trim()">Übernehmen</AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref, reactive, computed } from 'vue'
import AppButton from '@components/ui/AppButton.vue'
import AppIconButton from '@components/ui/AppIconButton.vue'
import AppModal from '@components/ui/AppModal.vue'
import AppLinkifiedText from '@components/ui/AppLinkifiedText.vue'
import actionTrash from '../../../../icons/actions/action_trash.svg'

const trashStyle = { maskImage: `url("${actionTrash}")`, WebkitMaskImage: `url("${actionTrash}")` }

const props = defineProps({
  // Räume der Organisation des Boards { ID, Title }
  rooms: { type: Array, default: () => [] },
  // Event des Boards { ID, OrganizationID } — dann führt ein Raum zu seinen Fotos
  photoContext: { type: Object, default: null },
})

// save: (item, changes) · delete: (item) · room: (roomId)
const emit = defineEmits(['save', 'delete', 'room'])

const modal = ref(null)
const item = ref(null)
const editing = ref(false)
const form = reactive({ text: '', markerText: '', description: '', roomId: null })

const isMarker = computed(() => item.value?.type === 'marker')
const room = computed(() => (isMarker.value && item.value.roomId ? props.rooms.find(entry => entry.ID === item.value.roomId) : null))
const markerPlaceholder = computed(() => {
  const chosen = props.rooms.find(entry => entry.ID === form.roomId)
  return chosen ? chosen.Title.slice(0, 1).toUpperCase() : ''
})

const modalTitle = computed(() => {
  if (!item.value) return ''
  if (editing.value) return isMarker.value ? 'Marker bearbeiten' : 'Raum bearbeiten'
  return item.value.text || room.value?.Title || (isMarker.value ? 'Marker' : 'Raum')
})

// Räume eines Event-Boards: die Fotos des Events, gefiltert auf diesen Raum
const photosLink = computed(() => {
  if (!props.photoContext || item.value?.type !== 'area' || !item.value.text) return null
  return {
    name: 'Photos',
    query: {
      organization: props.photoContext.OrganizationID,
      event: props.photoContext.ID,
      q: `raum:"${item.value.text.split('\n')[0]}"`,
    },
  }
})

/** @param {object} target Board-Element (marker | area) @param {{ edit?: boolean }} options */
function open(target, { edit = false } = {}) {
  item.value = target
  editing.value = edit
  form.text = target.text || ''
  form.markerText = target.markerText || ''
  form.description = target.description || ''
  form.roomId = target.roomId ?? null
  modal.value?.open()
}

// AppModal schließt sich nicht selbst (X, Esc melden nur `close`)
function close() {
  modal.value?.close()
  item.value = null
}

function submit() {
  const changes = { text: form.text.trim(), description: form.description.trim() }
  if (isMarker.value) {
    changes.markerText = form.markerText.trim().slice(0, 4)
    changes.roomId = form.roomId || null
    // Raummarker ohne eigenen Titel heißen wie der Raum
    if (!changes.text && changes.roomId) changes.text = props.rooms.find(entry => entry.ID === changes.roomId)?.Title || ''
  }
  emit('save', item.value, changes)
  close()
}

function remove() {
  emit('delete', item.value)
  close()
}

function openRoom() {
  const id = room.value?.ID
  close()
  if (id) emit('room', id)
}

defineExpose({ open, close })
</script>
