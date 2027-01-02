<template>
  <svg
    ref="svgEl"
    class="timeline-tracks"
    :width="width"
    :height="height"
    :viewBox="`0 0 ${width} ${height}`"
    aria-hidden="true"
  >
    <!-- Breite, unsichtbare Linien ganz unten: so lassen sich die dünnen gut treffen -->
    <template v-if="editable">
      <polyline
        v-for="line in lines"
        :key="`hit-${line.id}`"
        v-context-menu.pointer="event => $emit('line-menu', event, line.character, line.track, place(event))"
        class="timeline-track_hit"
        :points="line.path"
        @click="$emit('line-click', line.character, line.track, place($event))"
      />
    </template>

    <g v-for="line in lines" :key="line.id" :class="`timeline-color--${line.character.color}`">
      <!-- Der gewählte Verlauf: ein heller Schein unter der Linie -->
      <polyline v-if="editable && activeTrackId === line.id" class="timeline-track_glow" :points="line.path" />
      <polyline class="timeline-track_line" :points="line.path" :style="lineAttrs(line.character)" />
      <!-- Bereiche: breite Balken über einer Strecke, waagerecht mit Beschriftung -->
      <!-- (aufeinanderfolgende Strecken als ein Zug, damit an den Knicken keine Lücke bleibt) -->
      <polyline v-for="(run, index) in line.areaRuns" :key="`run-${index}`" class="timeline-track_area" :points="run" />
      <template v-for="area in line.areas" :key="`area-${area.index}`">
        <text
          v-if="area.label"
          class="timeline-track_area-label"
          :x="(area.x1 + area.x2) / 2"
          :y="area.y1"
        >{{ area.label }}</text>
      </template>
      <!-- Play-Knopf vor dem Namen: öffnet den Rollen-Player für diesen Verlauf -->
      <g
        class="timeline-track_play"
        role="button"
        tabindex="0"
        :aria-label="`Verlauf von ${line.character.title || 'Ohne Namen'} abspielen`"
        @pointerdown.stop
        @click.stop="$emit('play', line.character, line.track)"
        @keydown.enter.prevent="$emit('play', line.character, line.track)"
        @keydown.space.prevent="$emit('play', line.character, line.track)"
      >
        <title>Verlauf abspielen</title>
        <circle :cx="line.label.x + 7" :cy="line.label.y - 4" r="7" />
        <path :d="`M${line.label.x + 5} ${line.label.y - 7.5} l5.5 3.5 l-5.5 3.5 Z`" />
      </g>
      <text
        class="timeline-track_name"
        :x="line.label.x + 18"
        :y="line.label.y"
      >{{ line.name }}</text>
      <template v-if="editable">
        <g v-for="handle in line.handles" :key="handle.index">
          <!-- Auf einem Bereich: weißer Ring, sonst ginge der Punkt im Balken unter -->
          <circle v-if="handle.onArea" class="timeline-track_handle-ring" :cx="handle.x" :cy="handle.y" r="9.5" />
          <circle
            class="timeline-track_handle"
            :class="{ 'is-selected': isSelected(line, handle) }"
            :cx="handle.x"
            :cy="handle.y"
            r="6"
            tabindex="0"
            role="button"
            :aria-label="`${line.character.title || 'Charakter'}: Punkt bei ${formatTimelineTime(handle.time)}`"
            @pointerdown="$emit('handle-down', $event, line.track, handle.index)"
            @keydown="$emit('handle-keydown', $event, line.track, handle.index)"
          />
          <!-- Beim Ziehen: die Zeit, an der der Punkt gerade liegt -->
          <g v-if="handle.waypoint === draggedWaypoint" class="timeline-track_drag-time">
            <rect :x="handle.x - 22" :y="handle.y - 31" width="44" height="18" rx="4" />
            <text :x="handle.x" :y="handle.y - 22">{{ formatTimelineTime(handle.time) }}</text>
          </g>
          <!-- Kleines X über dem gewählten Punkt: entfernen ohne Entf-Taste -->
          <g
            v-else-if="isSelected(line, handle)"
            class="timeline-track_remove"
            role="button"
            tabindex="0"
            :aria-label="`Punkt bei ${formatTimelineTime(handle.time)} entfernen`"
            @pointerdown.stop
            @click.stop="$emit('handle-remove', line.track, handle.index)"
            @keydown.enter.prevent="$emit('handle-remove', line.track, handle.index)"
            @keydown.space.prevent="$emit('handle-remove', line.track, handle.index)"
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
import { computed, ref } from 'vue'
import { formatTimelineTime, lineAttrs, trackLines, TRACK_GAP } from '@utils/timelineModel'
import { vContextMenu } from '@utils/contextMenu'

/**
 * Die Charakterlinien eines Zeitablaufs als eine SVG über allen Ebenen-Zeilen —
 * je Verlauf (`tracks`) eines Charakters eine Linie, alle in seiner Farbe.
 * Die Wegpunkte sind die Stützpunkte: dazwischen läuft die Linie geradlinig
 * von Zeile zu Zeile (die Strecke ist der Übergang und so lang wie der
 * Zeitabstand), vor dem ersten und nach dem letzten waagerecht bis zum Rand.
 * Der Name steht ganz links über der Linie, bei 0:00. Strecken mit `area` am
 * Anfangspunkt sind Bereiche: ein breiter Balken, waagerecht mit Beschriftung.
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
  // { trackId, index } des gewählten Wegpunkts
  selected: { type: Object, default: null },
  activeTrackId: { type: String, default: null },
  // Der Wegpunkt, der gerade gezogen wird (bekommt seine Zeit eingeblendet)
  draggedWaypoint: { type: Object, default: null },
})
defineEmits(['handle-down', 'handle-keydown', 'handle-remove', 'line-click', 'line-menu', 'play'])

const svgEl = ref(null)

function isSelected(line, handle) {
  return props.selected?.trackId === line.id && props.selected?.index === handle.index
}

/**
 * Wo auf der Linie geklickt wurde: Zeit und Zeile (Ebene) unter dem Zeiger —
 * was damit passiert, entscheidet TextTimelinePage.
 * @returns {{ time: number, layerId: string|undefined }}
 */
function place(event) {
  const rect = svgEl.value.getBoundingClientRect()
  const time = Math.max(0, (event.clientX - rect.left) / props.pxPerSecond)
  const top = event.clientY - rect.top
  let row = props.rowHeights.length - 1
  for (let index = 0; index < props.rowHeights.length; index++) {
    if (top < props.rowTops[index] + props.rowHeights[index]) {
      row = index
      break
    }
  }
  const layerId = Object.keys(props.layerIndex).find(id => props.layerIndex[id] === row)
  return { time: Math.min(props.duration, time), layerId }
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
function y(track, index) {
  const waypoint = track.waypoints[index]
  const row = props.layerIndex[waypoint.layerId]
  if (row === undefined || props.rowHeights[row] === undefined) return null
  const count = Math.max(1, props.trackSlots.counts[waypoint.layerId] ?? 1)
  // Während des Ziehens passt die (eingefrorene) Spur evtl. nicht zur neuen Ebene
  const slot = Math.min(props.trackSlots.slots[track.id]?.[index] ?? count - 1, count - 1)
  return props.rowTops[row] + props.rowHeights[row] - TRACK_BOTTOM - (count - 1 - slot) * TRACK_GAP
}

// Ungefähre Breite eines Zeichens der Bereichs-Beschriftung (10px, fett, Großbuchstaben)
const AREA_CHAR = 7

const lines = computed(() => {
  const list = []
  for (const { id, character, track } of trackLines(props.characters)) {
    const handles = track.waypoints
      .map((waypoint, index) => {
        const top = y(track, index)
        return top === null ? null : { index, time: waypoint.time, x: x(waypoint.time), y: top, waypoint }
      })
      .filter(Boolean)
    if (!handles.length) continue
    // Liegt der Punkt auf einem Balken (beginnt oder endet dort ein Bereich)?
    handles.forEach((handle, position) => {
      handle.onArea = !!(handle.waypoint.area || handles[position - 1]?.waypoint.area || (position === 0 && track.startArea))
    })
    // Vor dem ersten und nach dem letzten Stützpunkt waagerecht bis zum Rand
    const points = [[0, handles[0].y], ...handles.map(handle => [handle.x, handle.y]), [width.value, handles.at(-1).y]]

    const areas = []
    // Zusammenhängende Bereiche als ein Linienzug (Punktlisten)
    const runs = []
    let open = null
    // Bereich vom Beginn des Ablaufs bis zum ersten Wegpunkt (immer waagerecht)
    if (track.startArea && handles[0].x > 0) {
      const label = track.startLabel
      areas.push({ index: -1, x1: 0, y1: handles[0].y, x2: handles[0].x, y2: handles[0].y, label: label && handles[0].x >= label.length * AREA_CHAR + 10 ? label : '' })
      runs.push(open = [[0, handles[0].y], [handles[0].x, handles[0].y]])
    }
    handles.forEach((handle, position) => {
      if (!handle.waypoint.area) {
        open = null
        return
      }
      const next = handles[position + 1]
      const area = { index: handle.index, x1: handle.x, y1: handle.y, x2: next ? next.x : width.value, y2: next ? next.y : handle.y, label: '' }
      if (area.x2 <= area.x1) {
        open = null
        return
      }
      if (!open) runs.push(open = [[area.x1, area.y1]])
      open.push([area.x2, area.y2])
      // Beschriftet wird nur waagerecht, und nur wenn der Text hineinpasst
      const label = handle.waypoint.label
      if (label && area.y1 === area.y2 && area.x2 - area.x1 >= label.length * AREA_CHAR + 10) area.label = label
      areas.push(area)
    })

    // Mehrere Verläufe eines Charakters sind nummeriert ("Zuschauer 2")
    const number = character.tracks.indexOf(track) + 1
    list.push({
      id,
      character,
      track,
      name: (character.title || 'Ohne Namen') + (character.tracks.length > 1 ? ` ${number}` : ''),
      path: points.map(([px, py]) => `${px},${py}`).join(' '),
      // Der Name ganz links, dort wo die Linie die Zeitmarke 0:00 trifft
      // (über einem Bereich, der gleich links beginnt, etwas höher)
      label: { x: 4, y: points[0][1] - (areas.some(area => area.x1 < 110) ? 12 : 5) },
      handles,
      areas,
      areaRuns: runs.map(run => run.map(([px, py]) => `${px},${py}`).join(' ')),
    })
  }
  return list
})
</script>
