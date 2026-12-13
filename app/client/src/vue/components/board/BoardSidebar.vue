<template>
  <!--
    Elemente-Leiste (nur Desktop, siehe BoardSidebar.scss): eine schmale,
    schwebende Icon-Leiste. Textkarte und Haftnotiz lassen sich direkt auf die
    Zeichenfläche ziehen — oder anklicken, dann landet das Element in der
    Bildschirmmitte. "Formen" klappt daneben eine zweite Spalte mit allen
    Formen auf, "Bild" meldet nur die Absicht (Board.vue prüft den Speicher
    und öffnet die Dateiauswahl). Gezogen wird mit Pointer-Events, damit es
    auch auf Stift- und Touch-Geräten funktioniert.
  -->
  <aside ref="root" class="board-sidebar" aria-label="Elemente">
    <div class="board-sidebar_rail">
      <!-- Was Linksziehen auf freier Fläche tut: Auswahlkasten oder Ansicht verschieben
           (Mitteltaste und gedrückte Leertaste verschieben immer) — wie im Sitzplan -->
      <button
        type="button"
        class="board-sidebar_button"
        :class="{ 'is-active': tool === 'select' }"
        title="Auswählen (V) — Ziehen auf freier Fläche zieht einen Auswahlkasten"
        aria-label="Auswählen"
        :aria-pressed="tool === 'select'"
        @click="$emit('tool', 'select')"
      >
        <MousePointer2Icon :size="20" :stroke-width="1.75" aria-hidden="true" />
      </button>
      <button
        type="button"
        class="board-sidebar_button"
        :class="{ 'is-active': tool === 'pan' }"
        title="Ansicht verschieben (H) — sonst mit der Mitteltaste oder gedrückter Leertaste"
        aria-label="Ansicht verschieben"
        :aria-pressed="tool === 'pan'"
        @click="$emit('tool', tool === 'pan' ? 'select' : 'pan')"
      >
        <HandIcon :size="20" :stroke-width="1.75" aria-hidden="true" />
      </button>

      <span class="board-sidebar_divider" aria-hidden="true" />

      <button
        v-for="entry in MAIN_ENTRIES"
        :key="entry.key"
        type="button"
        class="board-sidebar_button"
        :title="`${entry.label} — ziehen oder klicken`"
        :aria-label="entry.label"
        @pointerdown="startDrag($event, entry.key)"
      >
        <component :is="entry.icon" :size="20" :stroke-width="1.75" aria-hidden="true" />
      </button>

      <button
        type="button"
        class="board-sidebar_button"
        :class="{ 'is-active': shapesOpen }"
        title="Formen"
        aria-label="Formen"
        :aria-expanded="shapesOpen"
        aria-controls="board-sidebar-shapes"
        @click="shapesOpen = !shapesOpen"
      >
        <ShapesIcon :size="20" :stroke-width="1.75" aria-hidden="true" />
      </button>

      <span class="board-sidebar_divider" aria-hidden="true" />

      <button
        type="button"
        class="board-sidebar_button"
        title="Bild einfügen — oder einfach aufs Board ziehen bzw. mit Strg+V einfügen"
        aria-label="Bild einfügen"
        @click="openImage"
      >
        <ImageIcon :size="20" :stroke-width="1.75" aria-hidden="true" />
      </button>
    </div>

    <div
      v-if="shapesOpen"
      id="board-sidebar-shapes"
      class="board-sidebar_flyout"
      role="group"
      aria-label="Formen"
    >
      <p class="board-sidebar_hint">Ziehen oder klicken</p>
      <div class="board-sidebar_shapes">
        <button
          v-for="type in SHAPE_TYPES"
          :key="type.key"
          type="button"
          class="board-sidebar_shape"
          :title="type.hint"
          @pointerdown="startDrag($event, type.key)"
        >
          <BoardShapeIcon :type-key="type.key" :max="40" />
          <span class="board-sidebar_label">{{ type.label }}</span>
        </button>
      </div>
    </div>

    <Teleport to="body">
      <div
        v-if="dragging"
        class="board-sidebar_ghost"
        :style="{ left: `${dragging.x}px`, top: `${dragging.y}px` }"
        aria-hidden="true"
      >
        <BoardShapeIcon :type-key="dragging.type" :max="64" />
      </div>
    </Teleport>
  </aside>
</template>

<script setup>
import { ref, onMounted, onBeforeUnmount } from 'vue'
import { HandIcon, ImageIcon, MousePointer2Icon, ShapesIcon, StickyNoteIcon, TypeIcon } from '@lucide/vue'
import BoardShapeIcon from '@components/board/BoardShapeIcon.vue'
import { BOARD_ITEM_TYPES } from '@utils/boardItems'

const DRAG_THRESHOLD = 5 // px, bevor aus einem Klick ein Ziehen wird

const ICONS = { text: TypeIcon, sticky: StickyNoteIcon }
const MAIN_ENTRIES = BOARD_ITEM_TYPES
  .filter(type => type.group === 'main')
  .map(type => ({ key: type.key, label: type.label, icon: ICONS[type.key] }))
const SHAPE_TYPES = BOARD_ITEM_TYPES.filter(type => type.group === 'shape')

defineProps({
  // 'select' | 'pan' (Board.vue)
  tool: { type: String, default: 'select' },
})
const emit = defineEmits(['create', 'image', 'tool'])

const root = ref(null)
const shapesOpen = ref(false)
const dragging = ref(null)

let pending = null

function startDrag(event, typeKey) {
  if (event.button !== undefined && event.button !== 0) return
  event.preventDefault()
  pending = { type: typeKey, startX: event.clientX, startY: event.clientY }
  window.addEventListener('pointermove', onMove)
  window.addEventListener('pointerup', onUp)
  window.addEventListener('pointercancel', cancel)
}

function onMove(event) {
  if (!pending) return
  if (!dragging.value) {
    const moved = Math.hypot(event.clientX - pending.startX, event.clientY - pending.startY)
    if (moved < DRAG_THRESHOLD) return
  }
  dragging.value = { type: pending.type, x: event.clientX, y: event.clientY }
}

function onUp(event) {
  const wasDragging = Boolean(dragging.value)
  const type = pending?.type
  cleanUp()
  if (!type) return
  // Eine Form ist gewählt — der Ausklapper hat seinen Zweck erfüllt
  shapesOpen.value = false
  // Ohne Ziehen zählt es als Klick — Board.vue setzt das Element dann in die Mitte
  emit('create', wasDragging ? { type, clientX: event.clientX, clientY: event.clientY } : { type })
}

function openImage() {
  shapesOpen.value = false
  emit('image')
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

// Klick daneben oder Esc schließt den Ausklapper
function onDocumentPointerDown(event) {
  if (shapesOpen.value && !root.value?.contains(event.target)) shapesOpen.value = false
}

function onKeydown(event) {
  if (event.key === 'Escape' && shapesOpen.value) shapesOpen.value = false
}

onMounted(() => {
  document.addEventListener('pointerdown', onDocumentPointerDown)
  document.addEventListener('keydown', onKeydown)
})

onBeforeUnmount(() => {
  cleanUp()
  document.removeEventListener('pointerdown', onDocumentPointerDown)
  document.removeEventListener('keydown', onKeydown)
})
</script>
