<template>
  <!--
    Alle Verbindungen des Boards in einer SVG-Ebene unter den Elementen. Das
    SVG spannt sich über das umgebende Rechteck aller Verbindungen und bekommt
    ein dazu passendes viewBox — so wird nichts skaliert und die Linien liegen
    exakt auf den Weltkoordinaten der Bühne.
  -->
  <svg
    v-if="box"
    class="board-connections"
    :style="{ left: `${box.x}px`, top: `${box.y}px`, width: `${box.width}px`, height: `${box.height}px` }"
    :viewBox="`${box.x} ${box.y} ${box.width} ${box.height}`"
  >
    <g
      v-for="entry in routed"
      :key="entry.connection.id"
      class="board-connection"
      :class="[
        `board-connection--color-${entry.connection.color}`,
        { 'is-selected': entry.connection.id === selectedId },
      ]"
    >
      <path
        v-if="entry.connection.id === selectedId"
        class="board-connection_halo"
        :d="entry.path"
        :stroke-width="entry.connection.borderWidth + 8 / zoom"
      />
      <path
        class="board-connection_line"
        :d="entry.path"
        :stroke-width="entry.connection.borderWidth"
        :stroke-dasharray="entry.dash"
      />
      <path v-if="entry.startArrow" class="board-connection_arrow" :d="entry.startArrow" />
      <path v-if="entry.endArrow" class="board-connection_arrow" :d="entry.endArrow" />

      <!-- Unsichtbare, breite Spur: eine 2px-Linie ließe sich sonst kaum treffen.
           Je Abschnitt eine, damit die inneren einzeln verschoben werden können. -->
      <path
        v-for="segment in entry.segments"
        :key="segment.index"
        class="board-connection_hit"
        :class="dragClass(entry.connection, segment)"
        :d="segment.path"
        :stroke-width="hitWidth(entry.connection)"
        @pointerdown.stop="onSegmentDown(entry.connection, segment, $event)"
      />
      <path
        v-if="!entry.segments.length"
        class="board-connection_hit"
        :d="entry.path"
        :stroke-width="hitWidth(entry.connection)"
        @pointerdown.stop="$emit('select', entry.connection.id)"
      />

      <!-- Griff auf verschiebbaren Abschnitten, damit sie auffindbar sind -->
      <circle
        v-for="segment in grips(entry)"
        :key="`grip-${segment.index}`"
        class="board-connection_grip"
        :cx="segment.midpoint.x"
        :cy="segment.midpoint.y"
        :r="5 / zoom"
        :stroke-width="2 / zoom"
      />
    </g>
  </svg>
</template>

<script setup>
import { computed } from 'vue'
import { borderDashArray } from '@utils/boardItems'
import { connectionGeometry } from '@utils/boardConnections'

const PADDING = 48 // Platz für Pfeilspitzen, Auswahl-Schimmer und dicke Linien

const props = defineProps({
  connections: { type: Array, default: () => [] },
  itemsById: { type: Object, default: () => ({}) },
  selectedId: { type: String, default: null },
  canEdit: { type: Boolean, default: false },
  zoom: { type: Number, default: 1 },
})

const emit = defineEmits(['select', 'segment'])

// Verbindungen zu gelöschten Elementen werden übersprungen statt gezeichnet
const routed = computed(() =>
  props.connections
    .map(connection => {
      const from = props.itemsById[connection.fromId]
      const to = props.itemsById[connection.toId]
      if (!from || !to) return null
      return {
        connection,
        ...connectionGeometry(connection, from, to),
        dash: borderDashArray(connection.borderStyle, connection.borderWidth),
      }
    })
    .filter(Boolean)
)

const box = computed(() => {
  const points = routed.value.flatMap(entry => entry.points)
  if (!points.length) return null
  const xs = points.map(point => point.x)
  const ys = points.map(point => point.y)
  const x = Math.min(...xs) - PADDING
  const y = Math.min(...ys) - PADDING
  return { x, y, width: Math.max(...xs) + PADDING - x, height: Math.max(...ys) + PADDING - y }
})

function hitWidth(connection) {
  return Math.max(connection.borderWidth + 6, 16 / props.zoom)
}

function dragClass(connection, segment) {
  if (!props.canEdit || !segment.draggable) return null
  return segment.axis === 'x' ? 'board-connection_hit--move-x' : 'board-connection_hit--move-y'
}

function grips(entry) {
  if (!props.canEdit || entry.connection.id !== props.selectedId) return []
  return entry.segments.filter(segment => segment.draggable)
}

function onSegmentDown(connection, segment, event) {
  emit('select', connection.id)
  if (props.canEdit && segment.draggable) emit('segment', { connection, segment, event })
}
</script>
