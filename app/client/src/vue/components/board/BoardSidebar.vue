<template>
  <!--
    Elemente-Leiste (nur Desktop, siehe BoardSidebar.scss). Ein Eintrag lässt
    sich auf die Zeichenfläche ziehen — oder anklicken, dann landet das neue
    Element in der Bildschirmmitte. Gezogen wird mit Pointer-Events, damit es
    auch auf Stift- und Touch-Geräten funktioniert.
  -->
  <aside class="board-sidebar" aria-label="Elemente">
    <p class="board-sidebar_hint">Ziehen oder klicken</p>
    <button
      v-for="type in BOARD_ITEM_TYPES"
      :key="type.key"
      type="button"
      class="board-sidebar_entry"
      :title="type.hint"
      @pointerdown="startDrag($event, type)"
    >
      <span class="board-type-preview" :class="`board-type-preview--${type.key}`" aria-hidden="true">
        <i v-for="line in previewLines(type)" :key="line" />
      </span>
      <span class="board-sidebar_label">{{ type.label }}</span>
    </button>

    <Teleport to="body">
      <div
        v-if="dragging"
        class="board-sidebar_ghost"
        :style="{ left: `${dragging.x}px`, top: `${dragging.y}px` }"
        aria-hidden="true"
      >
        <span class="board-type-preview" :class="`board-type-preview--${dragging.type.key}`">
          <i v-for="line in previewLines(dragging.type)" :key="line" />
        </span>
      </div>
    </Teleport>
  </aside>
</template>

<script setup>
import { ref, onBeforeUnmount } from 'vue'
import { BOARD_ITEM_TYPES } from '@utils/boardItems'

const DRAG_THRESHOLD = 5 // px, bevor aus einem Klick ein Ziehen wird

const emit = defineEmits(['create'])

const dragging = ref(null)

let pending = null

function previewLines(type) {
  return type.key === 'text' ? [1, 2, 3] : type.key === 'sticky' ? [1, 2] : []
}

function startDrag(event, type) {
  if (event.button !== undefined && event.button !== 0) return
  event.preventDefault()
  pending = { type, startX: event.clientX, startY: event.clientY }
  window.addEventListener('pointermove', onMove)
  window.addEventListener('pointerup', onUp)
  window.addEventListener('pointercancel', cancel)
}

function onMove(event) {
  if (!pending) return
  if (!dragging.value) {
    const moved = Math.hypot(event.clientX - pending.startX, event.clientY - pending.startY)
    if (moved < DRAG_THRESHOLD) return
    dragging.value = { type: pending.type, x: event.clientX, y: event.clientY }
    return
  }
  dragging.value = { ...dragging.value, x: event.clientX, y: event.clientY }
}

function onUp(event) {
  const wasDragging = Boolean(dragging.value)
  const type = pending?.type
  cleanUp()
  if (!type) return
  // Ohne Ziehen zählt es als Klick — Board.vue setzt das Element dann in die Mitte
  emit('create', wasDragging ? { type: type.key, clientX: event.clientX, clientY: event.clientY } : { type: type.key })
}

function cancel() {
  cleanUp()
}

function cleanUp() {
  pending = null
  dragging.value = null
  window.removeEventListener('pointermove', onMove)
  window.removeEventListener('pointerup', onUp)
  window.removeEventListener('pointercancel', cancel)
}

onBeforeUnmount(cleanUp)
</script>
