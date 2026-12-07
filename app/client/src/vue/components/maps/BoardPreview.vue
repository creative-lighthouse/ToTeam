<template>
  <!--
    Verkleinerte Ansicht eines Boards für die Kachel in der Übersicht: Punktraster
    wie auf der Arbeitsfläche, darauf Formen und Verbindungen in ihren Farben.
    Statt des Texts nur angedeutete Zeilen — lesbar wäre er in der Größe ohnehin
    nicht, und die Übersicht muss ihn so gar nicht erst laden.
  -->
  <div class="board-preview">
    <svg
      v-if="frame"
      class="board-preview_canvas"
      :viewBox="frame.viewBox"
      preserveAspectRatio="xMidYMid meet"
      aria-hidden="true"
    >
      <path
        v-for="line in lines"
        :key="line.id"
        :d="line.path"
        :stroke="line.stroke"
        :stroke-width="line.width"
        fill="none"
        stroke-linecap="round"
        stroke-linejoin="round"
      />
      <g v-for="shape in shapes" :key="shape.id" :transform="shape.transform">
        <component
          :is="shape.geometry.kind"
          v-bind="shape.geometry.attrs"
          :fill="shape.fill"
          :stroke="shape.geometry.stroke > 0 ? shape.stroke : 'none'"
          :stroke-width="shape.geometry.stroke"
          :stroke-dasharray="shape.geometry.dash"
        />
        <rect
          v-for="(bar, index) in shape.textBars"
          :key="index"
          v-bind="bar"
          class="board-preview_text"
        />
      </g>
    </svg>
    <ShapesIcon v-else class="board-preview_empty" :size="40" :stroke-width="1.5" aria-hidden="true" />
  </div>
</template>

<script setup>
import { computed } from 'vue'
import { ShapesIcon } from '@lucide/vue'
import { normalizeItem, itemBounds, shapeGeometry } from '@utils/boardItems'
import { normalizeConnection, connectionGeometry } from '@utils/boardConnections'

const props = defineProps({
  // `preview` aus GET /maps: { items, connections } — Items ohne Text, dafür `hasText`
  preview: { type: Object, default: null },
})

// Ungefähre Breite der Kachel in px: Striche werden mindestens so dick, dass sie
// verkleinert noch etwa einen Pixel breit sind
const TILE_WIDTH = 380
const PADDING = 40
// Ein einzelnes kleines Element soll nicht die ganze Kachel füllen
const MIN_FRAME = { width: 960, height: 540 }

const items = computed(() => (props.preview?.items ?? []).map(raw => ({ ...normalizeItem(raw), hasText: !!raw.hasText })))

const frame = computed(() => {
  if (!items.value.length) return null
  const bounds = items.value.map(itemBounds)
  let minX = Math.min(...bounds.map(b => b.x)) - PADDING
  let minY = Math.min(...bounds.map(b => b.y)) - PADDING
  let width = Math.max(...bounds.map(b => b.x + b.width)) + PADDING - minX
  let height = Math.max(...bounds.map(b => b.y + b.height)) + PADDING - minY
  if (width < MIN_FRAME.width) {
    minX -= (MIN_FRAME.width - width) / 2
    width = MIN_FRAME.width
  }
  if (height < MIN_FRAME.height) {
    minY -= (MIN_FRAME.height - height) / 2
    height = MIN_FRAME.height
  }
  return { viewBox: `${minX} ${minY} ${width} ${height}`, pixel: width / TILE_WIDTH }
})

const colorName = key => key.charAt(0).toUpperCase() + key.slice(1)

const shapes = computed(() => {
  const pixel = frame.value?.pixel ?? 1
  return items.value.map(item => {
    const name = colorName(item.color)
    const geometry = shapeGeometry({
      ...item,
      borderWidth: item.borderWidth > 0 ? Math.max(item.borderWidth, pixel) : 0,
    })
    return {
      id: item.id,
      transform: `translate(${item.x} ${item.y})${item.rotation ? ` rotate(${item.rotation} ${item.width / 2} ${item.height / 2})` : ''}`,
      geometry,
      // Bilder lädt die Übersicht nicht — eine graue Fläche deutet sie an
      fill: item.type === 'image' ? 'var(--ColorLightGray)' : `var(--Board${name})`,
      stroke: borderStroke(item, name),
      textBars: item.hasText ? textBars(item) : [],
    }
  })
})

// Eigene Rahmenfarbe wie auf dem Board (BORDER_COLORS), sonst der Ton der Füllung
function borderStroke(item, fillName) {
  if (item.borderColor === 'dark') return 'var(--ColorDarkGray)'
  if (item.borderColor && item.borderColor !== 'auto') return `var(--Board${colorName(item.borderColor)}Border)`
  return `var(--Board${fillName}Border)`
}

/** Zwei Zeilen als Platzhalter für den Text, ausgerichtet wie der Text selbst. */
function textBars(item) {
  const height = Math.max(4, Math.min(14, item.height * 0.08))
  const gap = height * 0.8
  const block = height * 2 + gap
  const padding = Math.min(item.width, item.height) * 0.15
  const top = item.alignY === 'top'
    ? padding
    : item.alignY === 'bottom' ? item.height - padding - block : (item.height - block) / 2
  return [0.6, 0.4].map((share, index) => {
    const width = (item.width - padding * 2) * share
    const x = item.alignX === 'left'
      ? padding
      : item.alignX === 'right' ? item.width - padding - width : (item.width - width) / 2
    return { x, y: top + index * (height + gap), width, height, rx: height / 2 }
  })
}

const lines = computed(() => {
  const pixel = frame.value?.pixel ?? 1
  const byId = new Map(items.value.map(item => [item.id, item]))
  return (props.preview?.connections ?? [])
    .map(normalizeConnection)
    .filter(connection => byId.has(connection.fromId) && byId.has(connection.toId))
    .map(connection => ({
      id: connection.id,
      path: connectionGeometry(connection, byId.get(connection.fromId), byId.get(connection.toId)).path,
      stroke: connection.color === 'default' ? 'var(--ColorDarkGray)' : `var(--Board${colorName(connection.color)}Border)`,
      width: Math.max(connection.borderWidth, pixel * 1.5),
    }))
})
</script>
