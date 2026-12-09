<template>
  <!--
    Sitzplan nur ansehen und Sitze antippen — auf der Buchungsseite und in der
    Buchungsverwaltung. Verschieben mit einem Finger/der Maus, Zoomen mit zwei
    Fingern, dem Mausrad oder den Knöpfen. Ein Tippen ohne Verschieben auf
    einen Sitz meldet `seat` mit dessen id; welche Sitze antippbar sind,
    bestimmt `clickableStates`.
    Mit `boxSelect` zieht ein Finger/die Maus stattdessen ein Auswahlrechteck auf
    (`select-box` mit den Sitz-ids darin); verschoben wird dann mit zwei Fingern,
    der mittleren Maustaste oder dem Mausrad mit Umschalt.
  -->
  <div
    ref="root"
    class="seating-viewer"
    :class="{ 'is-dragging': dragging }"
    @pointerdown="onPointerDown"
    @pointermove="onPointerMove"
    @pointerup="onPointerUp"
    @pointercancel="onPointerUp"
    @wheel.prevent="onWheel"
  >
    <svg class="seating-viewer_svg" role="img" :aria-label="ariaLabel">
      <g :transform="`translate(${offset.x} ${offset.y}) scale(${zoom})`">
        <SeatingItemShape
          v-for="item in imageItems"
          :key="item.id"
          :item="item"
          :image-url="images[item.imageId]?.url ?? null"
          @image-error="$emit('image-error')"
        />
        <path v-for="wall in walls" :key="wall.id" class="seating-wall" :d="wallPath(wall)" :stroke-width="wall.thickness" />
        <SeatingItemShape
          v-for="item in otherItems"
          :key="item.id"
          :item="item"
          :state="item.type === 'seat' ? (seatStates[item.id] ?? 'free') : ''"
          :interactive="item.type === 'seat' && clickableStates.includes(seatStates[item.id] ?? 'free')"
          :title="item.type === 'seat' ? seatTitle(item) : ''"
          :class-color="item.type === 'seat' ? (seatClasses[item.id] ?? '') : ''"
        />
      </g>
    </svg>

    <div
      v-if="box"
      class="seating-viewer_box"
      :style="{
        left: `${Math.min(box.start.x, box.end.x)}px`,
        top: `${Math.min(box.start.y, box.end.y)}px`,
        width: `${Math.abs(box.end.x - box.start.x)}px`,
        height: `${Math.abs(box.end.y - box.start.y)}px`,
      }"
    />

    <div class="seating-viewer_controls" @pointerdown.stop>
      <button type="button" aria-label="Verkleinern" title="Verkleinern" @click="zoomBy(0.8)">−</button>
      <button type="button" aria-label="Vergrößern" title="Vergrößern" @click="zoomBy(1.25)">+</button>
      <button type="button" aria-label="Alles anzeigen" title="Alles anzeigen" @click="fit">
        <svg viewBox="0 0 20 20" aria-hidden="true">
          <path d="M3 7.5V4.5A1.5 1.5 0 0 1 4.5 3h3M17 7.5V4.5A1.5 1.5 0 0 0 15.5 3h-3M3 12.5v3A1.5 1.5 0 0 0 4.5 17h3M17 12.5v3a1.5 1.5 0 0 1-1.5 1.5h-3" />
        </svg>
      </button>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, onMounted, onBeforeUnmount, watch, nextTick } from 'vue'
import SeatingItemShape from '@components/seating/SeatingItemShape.vue'
import { contentBounds, itemCenter, seatDisplay, wallPath } from '@utils/seatingItems'

const props = defineProps({
  items: { type: Array, default: () => [] },
  walls: { type: Array, default: () => [] },
  // imageId → { url }
  images: { type: Object, default: () => ({}) },
  // Sitz-id → Zustand (free, taken, selected, …); fehlt einer, ist er frei
  seatStates: { type: Object, default: () => ({}) },
  clickableStates: { type: Array, default: () => ['free', 'selected'] },
  // Zusatz im Tooltip eines Sitzes, z.B. der Name der Buchung
  seatHint: { type: Function, default: null },
  ariaLabel: { type: String, default: 'Sitzplan' },
  // Sitz-id → Farbschlüssel der Preisklasse (Rand des Sitzes)
  seatClasses: { type: Object, default: () => ({}) },
  // Ziehen = Auswahlrechteck statt Verschieben
  boxSelect: { type: Boolean, default: false },
})

const emit = defineEmits(['seat', 'image-error', 'select-box'])

const TAP_TOLERANCE = 6
const root = ref(null)
const zoom = ref(1)
const offset = ref({ x: 0, y: 0 })
const dragging = ref(false)
// Auswahlrechteck in Bildschirmkoordinaten des Viewers ({ start, end }) oder null
const box = ref(null)
// Hat die Person selbst navigiert, passt eine Größenänderung nicht mehr neu ein
let touchedView = false
const pointers = new Map()
let gesture = null
let resizeObserver = null

const imageItems = computed(() => props.items.filter(item => item.type === 'image'))
const otherItems = computed(() => props.items.filter(item => item.type !== 'image'))

function seatTitle(item) {
  const hint = props.seatHint?.(item)
  return hint ? `${seatDisplay(item.row, item.label)} — ${hint}` : seatDisplay(item.row, item.label)
}

function clampZoom(value) {
  return Math.max(0.05, Math.min(6, value))
}

function fit() {
  const rect = root.value?.getBoundingClientRect()
  const bounds = contentBounds(props.items, props.walls)
  if (!rect?.width || !bounds) return
  const padding = 24
  zoom.value = clampZoom(Math.min(
    (rect.width - padding * 2) / Math.max(bounds.width, 1),
    (rect.height - padding * 2) / Math.max(bounds.height, 1),
    2.5
  ))
  offset.value = {
    x: rect.width / 2 - bounds.centerX * zoom.value,
    y: rect.height / 2 - bounds.centerY * zoom.value,
  }
}

function zoomAt(screenX, screenY, factor) {
  const worldX = (screenX - offset.value.x) / zoom.value
  const worldY = (screenY - offset.value.y) / zoom.value
  zoom.value = clampZoom(zoom.value * factor)
  offset.value = { x: screenX - worldX * zoom.value, y: screenY - worldY * zoom.value }
}

function zoomBy(factor) {
  const rect = root.value.getBoundingClientRect()
  touchedView = true
  zoomAt(rect.width / 2, rect.height / 2, factor)
}

function onWheel(event) {
  const rect = root.value.getBoundingClientRect()
  const delta = event.deltaMode === 1 ? event.deltaY * 40 : event.deltaY
  touchedView = true
  if (event.shiftKey && !event.ctrlKey) {
    offset.value = { x: offset.value.x - (event.deltaX || delta), y: offset.value.y }
    return
  }
  zoomAt(event.clientX - rect.left, event.clientY - rect.top, Math.exp(-delta * (event.ctrlKey ? 0.01 : 0.0015)))
}

function localPoint(event) {
  const rect = root.value.getBoundingClientRect()
  return { x: event.clientX - rect.left, y: event.clientY - rect.top }
}

function onPointerDown(event) {
  if (event.button !== undefined && event.button > 1) return
  root.value.setPointerCapture?.(event.pointerId)
  pointers.set(event.pointerId, localPoint(event))
  if (pointers.size === 1) {
    const point = localPoint(event)
    gesture = {
      // Mittlere Maustaste verschiebt immer, auch im Auswahlmodus
      kind: props.boxSelect && event.button !== 1 ? 'box' : 'pan',
      start: point,
      last: point,
      moved: false,
      additive: event.shiftKey || event.ctrlKey || event.metaKey,
      seatId: event.target.closest?.('.seating-item--seat.is-interactive')?.dataset?.id ?? null,
    }
  } else if (pointers.size === 2) {
    const [a, b] = [...pointers.values()]
    box.value = null
    gesture = {
      kind: 'pinch',
      distance: Math.hypot(a.x - b.x, a.y - b.y),
      center: { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 },
      moved: true,
    }
  }
}

function onPointerMove(event) {
  if (!pointers.has(event.pointerId) || !gesture) return
  const point = localPoint(event)
  pointers.set(event.pointerId, point)

  if (gesture.kind === 'pinch' && pointers.size >= 2) {
    const [a, b] = [...pointers.values()]
    const distance = Math.hypot(a.x - b.x, a.y - b.y)
    const center = { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 }
    // Zwei Finger verschieben und zoomen zugleich
    offset.value = { x: offset.value.x + center.x - gesture.center.x, y: offset.value.y + center.y - gesture.center.y }
    if (gesture.distance > 0) zoomAt(center.x, center.y, distance / gesture.distance)
    gesture.distance = distance
    gesture.center = center
    touchedView = true
    return
  }
  if (!gesture.moved && Math.hypot(point.x - gesture.start.x, point.y - gesture.start.y) < TAP_TOLERANCE) return
  gesture.moved = true
  if (gesture.kind === 'box') {
    box.value = { start: gesture.start, end: point }
    return
  }
  if (gesture.kind !== 'pan') return
  dragging.value = true
  touchedView = true
  offset.value = { x: offset.value.x + point.x - gesture.last.x, y: offset.value.y + point.y - gesture.last.y }
  gesture.last = point
}

/** Sitze, deren Mitte im Auswahlrechteck liegt */
function seatsInBox(rect) {
  const toWorld = p => ({ x: (p.x - offset.value.x) / zoom.value, y: (p.y - offset.value.y) / zoom.value })
  const a = toWorld(rect.start)
  const b = toWorld(rect.end)
  const minX = Math.min(a.x, b.x)
  const maxX = Math.max(a.x, b.x)
  const minY = Math.min(a.y, b.y)
  const maxY = Math.max(a.y, b.y)
  return props.items
    .filter(item => item.type === 'seat')
    .filter((item) => {
      const c = itemCenter(item)
      return c.x >= minX && c.x <= maxX && c.y >= minY && c.y <= maxY
    })
    .map(item => item.id)
}

function onPointerUp(event) {
  const wasTap = gesture && (gesture.kind === 'pan' || gesture.kind === 'box') && !gesture.moved && event.type === 'pointerup'
  const seatId = gesture?.seatId
  if (gesture?.kind === 'box' && box.value && event.type === 'pointerup') {
    emit('select-box', { ids: seatsInBox(box.value), additive: gesture.additive })
  }
  box.value = null
  pointers.delete(event.pointerId)
  if (pointers.size === 0) {
    gesture = null
    dragging.value = false
  } else if (pointers.size === 1) {
    // Von zwei Fingern auf einen: weiter verschieben, aber kein Tippen mehr
    const [point] = [...pointers.values()]
    gesture = { kind: 'pan', start: point, last: point, moved: true, seatId: null }
  }
  if (wasTap && seatId) emit('seat', seatId)
}

// Beim ersten Inhalt (und bei neuer Vorstellung über :key) einpassen
watch(() => props.items.length, (count, before) => {
  if (count && !before) nextTick(fit)
})

onMounted(() => {
  nextTick(fit)
  resizeObserver = new ResizeObserver(() => { if (!touchedView) fit() })
  resizeObserver.observe(root.value)
})

onBeforeUnmount(() => resizeObserver?.disconnect())

defineExpose({ fit })
</script>
