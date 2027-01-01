<template>
  <svg
    class="timeline-tracks"
    :width="width"
    :height="height"
    :viewBox="`0 0 ${width} ${height}`"
    aria-hidden="true"
  >
    <!-- Breite, unsichtbare Linien ganz unten: so lassen sich die dünnen gut treffen -->
    <template v-if="editable">
      <polyline
        v-for="track in tracks"
        :key="`hit-${track.character.id}`"
        class="timeline-track_hit"
        :points="track.line"
        @click="onLineClick($event, track.character)"
      />
    </template>

    <g v-for="track in tracks" :key="track.character.id" :class="`timeline-color--${track.character.color}`">
      <polyline class="timeline-track_line" :points="track.line" :style="lineAttrs(track.character)" />
      <text
        v-if="track.label"
        class="timeline-track_name"
        :x="track.label.x"
        :y="track.label.y"
      >{{ track.character.title || 'Ohne Namen' }}</text>
      <template v-if="editable">
        <g v-for="handle in track.handles" :key="handle.index">
          <circle
            class="timeline-track_handle"
            :class="{ 'is-selected': isSelected(track.character, handle) }"
            :cx="handle.x"
            :cy="handle.y"
            r="6"
            tabindex="0"
            role="button"
            :aria-label="`${track.character.title || 'Charakter'}: Punkt bei ${formatTimelineTime(handle.time)}`"
            @pointerdown="$emit('handle-down', $event, track.character, handle.index)"
            @keydown="$emit('handle-keydown', $event, track.character, handle.index)"
          />
          <!-- Kleines X über dem gewählten Punkt: entfernen ohne Entf-Taste -->
          <g
            v-if="isSelected(track.character, handle)"
            class="timeline-track_remove"
            role="button"
            tabindex="0"
            :aria-label="`Punkt bei ${formatTimelineTime(handle.time)} entfernen`"
            @pointerdown.stop
            @click.stop="$emit('handle-remove', track.character, handle.index)"
            @keydown.enter.prevent="$emit('handle-remove', track.character, handle.index)"
            @keydown.space.prevent="$emit('handle-remove', track.character, handle.index)"
          >
            <circle :cx="handle.x + 11" :cy="handle.y - 11" r="7" />
            <path :d="`M${handle.x + 8} ${handle.y - 14} l6 6 M${handle.x + 14} ${handle.y - 14} l-6 6`" />
          </g>
        </g>
      </template>
    </g>
  </svg>
</template>

<script setup>
import { computed } from 'vue'
import { formatTimelineTime, lineAttrs, TRACK_GAP } from '@utils/timelineModel'

/**
 * Die Charakterlinien eines Zeitablaufs als eine SVG über allen Ebenen-Zeilen.
 * Die Wegpunkte sind die Stützpunkte: dazwischen läuft die Linie geradlinig
 * von Zeile zu Zeile (die Strecke ist der Übergang und so lang wie der
 * Zeitabstand), vor dem ersten und nach dem letzten waagerecht bis zum Rand.
 * Der Name steht ganz links über der Linie, bei 0:00.
 * Gezeichnet wird nur — bewegt wird in TextTimelinePage.
 */
const props = defineProps({
  characters: { type: Array, default: () => [] },
  // Ebenen-ID → Zeilennummer (von oben, 0-basiert)
  layerIndex: { type: Object, required: true },
  duration: { type: Number, required: true },
  pxPerSecond: { type: Number, required: true },
  // Zeilen können unterschiedlich hoch sein (gestapelte Punkte), darum beides
  rowTops: { type: Array, required: true },
  rowHeights: { type: Array, required: true },
  // Spuren der Verläufe je Ebene (trackLayout in utils/timelineModel.js)
  trackSlots: { type: Object, default: () => ({ counts: {}, slots: {} }) },
  editable: { type: Boolean, default: false },
  selected: { type: Object, default: null },
})
const emit = defineEmits(['handle-down', 'handle-keydown', 'handle-remove', 'line-click'])

function isSelected(character, handle) {
  return props.selected?.characterId === character.id && props.selected?.index === handle.index
}

/**
 * Klick auf eine Linie: welcher Charakter, zu welcher Zeit und in welcher
 * Zeile — die Entscheidung, was damit passiert, trifft TextTimelinePage.
 */
function onLineClick(event, character) {
  const rect = event.currentTarget.ownerSVGElement.getBoundingClientRect()
  const time = Math.max(0, (event.clientX - rect.left) / props.pxPerSecond)
  const y = event.clientY - rect.top
  let row = props.rowHeights.length - 1
  for (let index = 0; index < props.rowHeights.length; index++) {
    if (y < props.rowTops[index] + props.rowHeights[index]) {
      row = index
      break
    }
  }
  const layerId = Object.keys(props.layerIndex).find(id => props.layerIndex[id] === row)
  emit('line-click', character, Math.min(props.duration, time), layerId)
}

const width = computed(() => Math.max(1, Math.round(props.duration * props.pxPerSecond)))
const height = computed(() => Math.max(1, (props.rowTops.at(-1) ?? 0) + (props.rowHeights.at(-1) ?? 0)))

const x = time => Math.round(time * props.pxPerSecond)

// Abstand der untersten Spur vom unteren Rand der Zeile
const TRACK_BOTTOM = 12

/**
 * Senkrechte Lage eines Wegpunkts: unten in der Zeile (darüber stehen die
 * Beschriftungen der Punkte), jeder Verlauf in seiner eigenen Spur mit
 * `TRACK_GAP` Abstand — Spur 0 liegt oben. Die Zeile ist dafür hoch genug
 * (rowLayout in TextTimelinePage).
 */
function y(character, index) {
  const waypoint = character.waypoints[index]
  const row = props.layerIndex[waypoint.layerId]
  if (row === undefined || props.rowHeights[row] === undefined) return null
  const count = Math.max(1, props.trackSlots.counts[waypoint.layerId] ?? 1)
  // Während des Ziehens passt die (eingefrorene) Spur evtl. nicht zur neuen Ebene
  const slot = Math.min(props.trackSlots.slots[character.id]?.[index] ?? count - 1, count - 1)
  return props.rowTops[row] + props.rowHeights[row] - TRACK_BOTTOM - (count - 1 - slot) * TRACK_GAP
}

const tracks = computed(() => {
  const list = []
  props.characters.forEach((character) => {
    const points = []
    character.waypoints.forEach((waypoint, index) => {
      const top = y(character, index)
      if (top !== null) points.push([x(waypoint.time), top])
    })
    if (!points.length) return
    // Vor dem ersten und nach dem letzten Stützpunkt waagerecht bis zum Rand
    points.unshift([0, points[0][1]])
    points.push([width.value, points[points.length - 1][1]])

    list.push({
      character,
      line: points.map(([px, py]) => `${px},${py}`).join(' '),
      // Der Name ganz links, dort wo die Linie die Zeitmarke 0:00 trifft
      label: { x: 4, y: points[0][1] - 5 },
      handles: character.waypoints
        .map((waypoint, i) => {
          const top = y(character, i)
          return top === null ? null : { index: i, time: waypoint.time, x: x(waypoint.time), y: top }
        })
        .filter(Boolean),
    })
  })
  return list
})
</script>
