<template>
  <!--
    Elemente-Leiste des Sitzplan-Editors (nur Desktop): oben die Werkzeuge
    Auswählen/Verschieben, darunter Sitze und Tische — sie lassen
    sich auf die Zeichenfläche ziehen oder anklicken (dann in die Mitte).
    Darunter das Wand-Werkzeug (Umschalter), "Grundriss-Bild" und das
    Fixieren der Bilder. Optisch wie die Leiste des Whiteboards (BoardSidebar.scss).
  -->
  <aside class="board-sidebar seating-sidebar" aria-label="Elemente">
    <div class="board-sidebar_rail">
      <!-- Was Linksziehen auf der Fläche tut: Auswahlkasten oder Ansicht verschieben
           (die Mitteltaste und gedrückte Leertaste verschieben immer) -->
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
        v-for="entry in SEATING_PALETTE"
        :key="entry.key"
        type="button"
        class="board-sidebar_button"
        :title="`${entry.label} — ziehen oder klicken`"
        :aria-label="entry.label"
        @pointerdown="startDrag($event, entry.key)"
      >
        <SeatingPaletteIcon :entry-key="entry.key" :max="24" />
      </button>

      <span class="board-sidebar_divider" aria-hidden="true" />

      <button
        type="button"
        class="board-sidebar_button"
        :class="{ 'is-active': tool === 'wall' }"
        title="Wände zeichnen — klicken setzt Punkte, Doppelklick oder Enter beendet, Umschalt = gerade"
        aria-label="Wände zeichnen"
        :aria-pressed="tool === 'wall'"
        @click="$emit('tool', tool === 'wall' ? 'select' : 'wall')"
      >
        <PenLineIcon :size="20" :stroke-width="1.75" aria-hidden="true" />
      </button>

      <button
        type="button"
        class="board-sidebar_button"
        title="Grundriss-Bild in den Hintergrund legen — oder einfach auf den Plan ziehen"
        aria-label="Grundriss-Bild einfügen"
        @click="$emit('image')"
      >
        <ImageIcon :size="20" :stroke-width="1.75" aria-hidden="true" />
      </button>

      <button
        v-if="hasImages"
        type="button"
        class="board-sidebar_button"
        :class="{ 'is-active': imagesLocked }"
        :title="imagesLocked ? 'Bilder sind fixiert — klicken zum Lösen' : 'Bilder fixieren, damit sie beim Platzieren nicht verrutschen'"
        :aria-label="imagesLocked ? 'Bilder lösen' : 'Bilder fixieren'"
        :aria-pressed="imagesLocked"
        @click="$emit('toggle-lock')"
      >
        <component :is="imagesLocked ? LockIcon : LockOpenIcon" :size="20" :stroke-width="1.75" aria-hidden="true" />
      </button>
    </div>

    <Teleport to="body">
      <div
        v-if="dragging"
        class="board-sidebar_ghost"
        :style="{ left: `${dragging.x}px`, top: `${dragging.y}px` }"
        aria-hidden="true"
      >
        <SeatingPaletteIcon :entry-key="dragging.key" :max="48" />
      </div>
    </Teleport>
  </aside>
</template>

<script setup>
import { ref, onBeforeUnmount } from 'vue'
import { HandIcon, ImageIcon, LockIcon, LockOpenIcon, MousePointer2Icon, PenLineIcon } from '@lucide/vue'
import SeatingPaletteIcon from '@components/seating/SeatingPaletteIcon.vue'
import { SEATING_PALETTE } from '@utils/seatingItems'

defineProps({
  tool: { type: String, default: 'select' },
  hasImages: { type: Boolean, default: false },
  imagesLocked: { type: Boolean, default: false },
})

const emit = defineEmits(['create', 'tool', 'image', 'toggle-lock'])

const DRAG_THRESHOLD = 5
const dragging = ref(null)
let pending = null

function startDrag(event, key) {
  if (event.button !== undefined && event.button !== 0) return
  event.preventDefault()
  pending = { key, startX: event.clientX, startY: event.clientY }
  window.addEventListener('pointermove', onMove)
  window.addEventListener('pointerup', onUp)
  window.addEventListener('pointercancel', cleanUp)
}

function onMove(event) {
  if (!pending) return
  if (!dragging.value && Math.hypot(event.clientX - pending.startX, event.clientY - pending.startY) < DRAG_THRESHOLD) return
  dragging.value = { key: pending.key, x: event.clientX, y: event.clientY }
}

function onUp(event) {
  const wasDragging = Boolean(dragging.value)
  const key = pending?.key
  cleanUp()
  if (!key) return
  emit('create', wasDragging ? { key, clientX: event.clientX, clientY: event.clientY } : { key })
}

function cleanUp() {
  pending = null
  dragging.value = null
  window.removeEventListener('pointermove', onMove)
  window.removeEventListener('pointerup', onUp)
  window.removeEventListener('pointercancel', cleanUp)
}

onBeforeUnmount(cleanUp)
</script>
