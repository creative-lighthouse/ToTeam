<template>
  <div class="text-timeline-page" :class="{ 'text-timeline-page--editable': editable }">
    <!-- Die Charaktere als Rollenliste — mit Skript dessen Rollen, wie auf der Skript-Seite -->
    <TimelineRolesView
      v-if="showRoles"
      :page="page"
      :characters="timeline.characters"
      :layers="timeline.layers"
      :editable="page.CanEdit"
      @changed="reloadPage"
      @link-script="scriptModal?.open()"
      @add-character="addCharacter"
      @edit-character="character => characterModal?.open(character)"
      @remove-character="removeCharacter"
    />

    <div v-show="!showRoles" class="timeline-main">
      <div class="timeline-bar">
        <p class="timeline-bar_meta">
          <ClockIcon :size="15" />
          <span>{{ formatTimelineTime(timeline.duration) }}</span>
          <span v-if="timeline.startTime" class="timeline-bar_clock">ab {{ timeline.startTime }} Uhr</span>
          <router-link
            v-if="script?.Hash"
            class="timeline-bar_script"
            :to="{ name: 'NotesPage', params: { hash: script.Hash } }"
            title="Die Charaktere sind die Rollen dieses Skripts"
          ><DramaIcon :size="14" />{{ script.Title }}</router-link>
          <span v-else-if="script" class="timeline-bar_script"><DramaIcon :size="14" />{{ script.Title }}</span>
        </p>
        <div class="timeline-bar_actions">
          <AppIconButton variant="ghost" aria-label="Kleiner darstellen" :disabled="!canZoomOut" @click="zoom(1 / 1.6)">
            <ZoomOutIcon :size="18" />
          </AppIconButton>
          <AppIconButton variant="ghost" aria-label="Größer darstellen" :disabled="!canZoomIn" @click="zoom(1.6)">
            <ZoomInIcon :size="18" />
          </AppIconButton>
          <AppIconButton variant="ghost" aria-label="An die Breite anpassen" :disabled="fit" @click="fitToWidth">
            <MaximizeIcon :size="18" />
          </AppIconButton>
          <template v-if="editable">
            <AppButton size="small" variant="secondary" @click="openSettings">Einstellungen</AppButton>
            <ContextMenu ref="layerMenu" />
          </template>
        </div>
      </div>

      <p v-if="editable" class="timeline-help">
        Klicke in eine Zeile, um dort einen Punkt oder einen Wegpunkt eines Verlaufs anzulegen. Ziehen mit
        gedrückter Alt-Taste geht ohne Raster. Strg und Mausrad zoomen.
      </p>
      <p v-else-if="!timeline.points.length && !timeline.characters.length" class="timeline-help">
        Noch nichts eingetragen. Im Modus „Bearbeiten“ lassen sich Ebenen, Punkte und Charaktere anlegen.
      </p>

      <div
        ref="scroller"
        class="timeline-scroll"
        @wheel="onWheel"
        @click="onBoardClick"
        @keydown.esc="clearSelection"
      >
        <div class="timeline-board" :style="boardStyle">
          <!-- Zeitachse -->
          <div class="timeline-axis">
            <div class="timeline-axis_head" />
            <div class="timeline-axis_track">
              <span
                v-for="tick in ticks"
                :key="tick.time"
                class="timeline-tick"
                :class="tick.edge ? `is-${tick.edge}` : null"
                :style="{ left: px(tick.time) }"
              >
                <span class="timeline-tick_label">{{ tick.label }}</span>
                <span v-if="tick.clock" class="timeline-tick_clock">{{ tick.clock }} Uhr</span>
                <span v-if="tick.note" class="timeline-tick_note">{{ tick.note }}</span>
                <span class="timeline-tick_mark" aria-hidden="true" />
              </span>
            </div>
          </div>

          <!-- Eine Zeile je Ebene, darüber die Charakterlinien -->
          <div class="timeline-rows">
            <div
              v-for="(layer, index) in timeline.layers"
            :key="layer.id"
            class="timeline-row"
            :class="{
              'is-drop-above': dropHint(layer.id) === 'above',
              'is-drop-below': dropHint(layer.id) === 'below',
              'is-stacked': rowLayout.lanes[index] > 1,
            }"
            :style="{ '--TimelineRowHeight': `${rowLayout.heights[index]}px` }"
            :data-drop-zone="`layer-${layer.id}`"
          >
            <div
              class="timeline-row_head"
              @pointerdown="editable && layerDrag.start($event, layer.id)"
              v-context-menu.pointer="editable && editingLayerId !== layer.id ? (event => openLayerMenu(event, layer)) : null"
            >
              <span
                v-if="editable"
                class="timeline-row_grip"
                data-drag-handle
                role="button"
                tabindex="0"
                :aria-label="`${layer.title || 'Ebene'} verschieben`"
                @keydown.up.prevent="moveLayer(index, -1)"
                @keydown.down.prevent="moveLayer(index, 1)"
              ><GripVerticalIcon :size="15" /></span>
              <!-- Der Name wird direkt in der Zeile geändert: Klick → Eingabefeld -->
              <span v-if="editingLayerId === layer.id" class="timeline-row_title">
                <input
                  :ref="setTitleInput"
                  v-model="editingTitle"
                  class="timeline-row_input"
                  type="text"
                  maxlength="120"
                  placeholder="Name der Ebene"
                  aria-label="Name der Ebene"
                  @keydown.enter.prevent="commitLayerTitle"
                  @keydown.esc.stop.prevent="cancelLayerTitle"
                  @blur="commitLayerTitle"
                />
              </span>
              <button
                v-else-if="editable"
                type="button"
                class="timeline-row_title timeline-row_title--button"
                title="Klicken zum Umbenennen, Rechtsklick oder langes Drücken für mehr"
                @click="startLayerTitle(layer)"
              >
                <span>{{ layer.title || 'Ohne Namen' }}</span>
                <small v-if="roomName(layer)">{{ roomName(layer) }}</small>
              </button>
              <span v-else class="timeline-row_title">
                <span>{{ layer.title || 'Ohne Namen' }}</span>
                <small v-if="roomName(layer)">{{ roomName(layer) }}</small>
              </span>
            </div>

            <div
              class="timeline-row_track"
              :data-layer-id="layer.id"
              @click="onTrackClick($event, layer)"
            >
              <div
                v-for="entry in pointsByLayer[layer.id].entries"
                :key="entry.point.id"
                class="timeline-point"
                :class="[
                  `timeline-color--${entry.point.color}`,
                  { 'is-dragging': drag?.point === entry.point, 'is-hovered': hovered?.point === entry.point },
                ]"
                :style="pointStyle(entry, index)"
              >
                <!-- Gezogen, überfahren und angeklickt (→ bearbeiten) wird nur die Linie. Die
                     Beschriftung lässt im Bearbeiten-Modus Klicks zur Zeile durch, damit man
                     dicht neben einem Punkt einen neuen anlegen kann; per Tastatur (Enter)
                     öffnet sie weiter den Dialog. -->
                <span
                  class="timeline-point_grip"
                  :class="{ 'is-grabbable': editable }"
                  role="presentation"
                  @pointerdown="onPointPointerDown($event, entry.point)"
                  @pointerenter="showTooltip($event, entry.point)"
                  @pointerleave="hideTooltip(entry.point)"
                ><span class="timeline-point_line" /></span>
                <button
                  type="button"
                  class="timeline-point_label"
                  :aria-label="pointTitle(entry.point)"
                  @click.stop="onPointClick(entry.point)"
                  @keydown="onPointKeydown($event, entry.point)"
                  @focus="showTooltip($event, entry.point)"
                  @blur="hideTooltip(entry.point)"
                >
                  <span class="timeline-point_title">{{ entry.point.title || 'Ohne Titel' }}</span>
                  <span class="timeline-point_time">{{ formatTimelineTime(entry.point.time) }}</span>
                  <span v-if="entry.point.note" class="timeline-point_note">{{ entry.point.note }}</span>
                </button>
              </div>
            </div>
          </div>

          <!-- Rest der Fläche: die Namensspalte läuft weiter, darin "+ Ebene" -->
          <div class="timeline-rows_foot">
            <div class="timeline-rows_foot-head">
              <button v-if="editable" type="button" class="timeline-rows_add" @click="addLayer">
                <PlusIcon :size="15" />
                <span>Ebene</span>
              </button>
            </div>
          </div>

          <!-- Die senkrechten Zeitlinien: über alle Zeilen bis zum unteren Rand -->
          <div class="timeline-rows_grid" aria-hidden="true" />

          <TimelineTracks
            v-if="timeline.characters.length"
            class="timeline-rows_tracks"
            :class="{ 'is-dragging': !!drag }"
            :characters="timeline.characters"
            :layer-index="layerIndex"
            :duration="timeline.duration"
            :px-per-second="pxPerSecond"
            :row-tops="rowLayout.tops"
            :row-heights="rowLayout.heights"
            :track-slots="trackSlots"
            :editable="editable"
            :selected="selectedWaypoint"
            @handle-down="onWaypointPointerDown"
            @handle-keydown="onWaypointKeydown"
            @handle-remove="removeWaypoint"
            @line-click="onTrackLineClick"
          />
          </div>
        </div>
      </div>
    </div>

    <!-- Kleiner Hinweis am Zeiger: die Beschriftung auf der Spur ist oft abgeschnitten -->
    <Teleport to="body">
      <div v-if="hovered" class="timeline-tooltip" :style="{ left: `${hovered.x}px`, top: `${hovered.y}px` }" role="tooltip">
        <strong>{{ hovered.point.title || 'Ohne Titel' }}</strong>
        <span class="timeline-tooltip_time">
          {{ formatTimelineTime(hovered.point.time) }}
          <template v-if="clockAt(timeline.startTime, hovered.point.time)">
            · {{ clockAt(timeline.startTime, hovered.point.time) }} Uhr
          </template>
          · {{ layerTitle(hovered.point.layerId) }}
        </span>
        <span v-if="hovered.point.note" class="timeline-tooltip_note">{{ hovered.point.note }}</span>
      </div>
    </Teleport>

    <TimelinePointModal
      ref="pointModal"
      :layers="timeline.layers"
      :duration="timeline.duration"
      :start-time="timeline.startTime"
      :characters="timeline.characters"
      @save-waypoint="saveWaypoint"
      @save="savePoint"
      @remove="removePoint"
    />
    <TimelineLayerModal ref="layerModal" :rooms="rooms" @save="saveLayer" />
    <TimelineCharacterModal
      ref="characterModal"
      :layers="timeline.layers"
      :duration="timeline.duration"
      :script-title="script?.Title ?? ''"
      @save="saveCharacter"
      @remove="removeCharacter"
    />
    <TimelineScriptModal ref="scriptModal" :page="page" />
    <TimelineSettingsModal ref="settingsModal" @save="saveSettings" />
  </div>
</template>

<script setup>
import { ref, reactive, computed, watch, onMounted, onBeforeUnmount, nextTick } from 'vue'
import { ClockIcon, ZoomInIcon, ZoomOutIcon, MaximizeIcon, GripVerticalIcon, PencilIcon, PlusIcon, Trash2Icon, DoorOpenIcon, DramaIcon } from '@lucide/vue'
import AppButton from '@components/ui/AppButton.vue'
import AppIconButton from '@components/ui/AppIconButton.vue'
import ContextMenu from '@components/ui/ContextMenu.vue'
import TimelinePointModal from '@components/text/timeline/TimelinePointModal.vue'
import TimelineLayerModal from '@components/text/timeline/TimelineLayerModal.vue'
import TimelineCharacterModal from '@components/text/timeline/TimelineCharacterModal.vue'
import TimelineTracks from '@components/text/timeline/TimelineTracks.vue'
import TimelineSettingsModal from '@components/text/timeline/TimelineSettingsModal.vue'
import TimelineScriptModal from '@components/text/timeline/TimelineScriptModal.vue'
import TimelineRolesView from '@components/text/timeline/TimelineRolesView.vue'
import { useTextStore } from '@stores/text'
import { usePointerDrag } from '@utils/pointerDrag'
import { vContextMenu } from '@utils/contextMenu'
import { confirmDialog } from '@utils/confirm'
import { toast } from '@utils/toast'
import {
  normalizeTimeline,
  cleanWaypoints,
  formatTimelineTime,
  clockAt,
  tickStep,
  snapTime,
  snapStep,
  timelineId,
  trackLayout,
  TRACK_GAP,
  nextLayerColor,
  MAX_LAYERS,
  MAX_POINTS,
  MAX_CHARACTERS,
} from '@utils/timelineModel'

/**
 * Seitentyp "Zeitablauf": waagerecht die Zeit (0 bis zur festgelegten Dauer),
 * untereinander die Ebenen (z.B. Räume), darin Punkte in der Zeit (Effekte).
 * Jede Änderung geht als komplettes JSON an `change` (Autosave in TextPageView).
 * Zum Datenformat und zu den geplanten Erweiterungen siehe docs/plan-zeitablauf.md.
 */
const props = defineProps({
  page: { type: Object, required: true },
  mode: { type: String, default: 'view' },
  // Zeitabläufe laufen (noch) nicht live über Yjs — nur Anwesenheit (in TextPageView)
  collab: { type: Object, default: null },
})
const emit = defineEmits(['change'])

const MIN_PX_PER_SECOND = 0.01
const MAX_PX_PER_SECOND = 40
// Nur als Rückfall, solange nichts gerendert ist — die Breite steht im CSS
const HEAD_WIDTH = 250

const timeline = reactive(normalizeTimeline(props.page.Content))
const activeCharacterId = ref(null)
const selectedWaypoint = ref(null)
const rooms = computed(() => props.page.TypeData?.Rooms ?? [])
// Zugeordnetes Skript: seine Rollen sind die Charaktere (TimelineType)
const script = computed(() => props.page.TypeData?.Script ?? null)
// Ansicht "Rollen": die Charaktere als Liste (mit Skript dessen Rollen)
const showRoles = computed(() => props.mode === 'roles')
// Nach einer Rollenänderung die Seite samt Inhalt neu laden — der Server
// gleicht die Charaktere mit den Rollen des Skripts ab
const textStore = useTextStore()
const reloadPage = () => textStore.reloadPage(props.page.Hash)
const editable = computed(() => props.page.CanEdit && props.mode === 'edit')

const scroller = ref(null)
const pointModal = ref(null)
const layerModal = ref(null)
const characterModal = ref(null)
const settingsModal = ref(null)
const scriptModal = ref(null)
const layerMenu = ref(null)

// ── Maßstab ───────────────────────────────────────────────────────────
const pxPerSecond = ref(1)
const fit = ref(true)
let viewportWidth = 900

function headWidth() {
  return scroller.value?.querySelector('.timeline-row_head')?.offsetWidth || HEAD_WIDTH
}

/** Breite, die für die Spuren zur Verfügung steht (ohne die Namensspalte) */
function trackViewport() {
  const width = scroller.value?.clientWidth ?? viewportWidth
  return Math.max(200, width - headWidth() - 24)
}

function fitToWidth() {
  fit.value = true
  pxPerSecond.value = clampScale(trackViewport() / timeline.duration)
}

function clampScale(value) {
  return Math.min(MAX_PX_PER_SECOND, Math.max(MIN_PX_PER_SECOND, value))
}

/**
 * Vergrößern/Verkleinern, wobei die Zeit unter `clientX` stehen bleibt (ohne
 * Angabe: die Mitte der sichtbaren Fläche).
 */
function zoom(factor, clientX = null) {
  const element = scroller.value
  fit.value = false
  if (!element) {
    pxPerSecond.value = clampScale(pxPerSecond.value * factor)
    return
  }
  const rect = element.getBoundingClientRect()
  const head = headWidth()
  const anchor = clientX ?? rect.left + (rect.width + head) / 2
  const offset = anchor - rect.left
  const time = (element.scrollLeft + offset - head) / pxPerSecond.value

  pxPerSecond.value = clampScale(pxPerSecond.value * factor)
  nextTick(() => {
    element.scrollLeft = Math.max(0, time * pxPerSecond.value + head - offset)
  })
}

/** Strg/Cmd + Mausrad (und die Geste auf dem Trackpad) zoomen */
function onWheel(event) {
  if (!event.ctrlKey && !event.metaKey) return
  event.preventDefault()
  zoom(Math.exp(-event.deltaY / 180), event.clientX)
}

const canZoomIn = computed(() => pxPerSecond.value < MAX_PX_PER_SECOND)
const canZoomOut = computed(() => pxPerSecond.value > MIN_PX_PER_SECOND)

const trackWidth = computed(() => Math.round(timeline.duration * pxPerSecond.value))
const boardStyle = computed(() => ({
  '--TimelineTrackWidth': `${trackWidth.value}px`,
  '--TimelineRowHeight': `${rowHeight.value}px`,
  '--TimelineGridStep': `${Math.max(2, tickStep(pxPerSecond.value) * pxPerSecond.value)}px`,
}))

// So viel Platz braucht eine Beschriftung mindestens, sonst kommt der Punkt
// eine Spur tiefer; so viele Spuren passen in die normale Zeilenhöhe
const MIN_LABEL_WIDTH = 64
const LANES_PER_ROW = 3

// Höhe der Zeitachse (CSS) — davon hängt ab, wie hoch die Zeilen werden dürfen
const AXIS_HEIGHT = 59
// Mindesthöhe der Zeile mit "+ Ebene" unter den Ebenen (CSS)
const FOOT_HEIGHT = 44
// Nicht flacher als drei gut lesbare Spuren (je 20px) — mit vielen Ebenen wird
// lieber senkrecht gescrollt, als dass gestapelte Punkte ineinanderlaufen
const MIN_ROW_HEIGHT = 60
const MAX_ROW_HEIGHT = 72
const rowHeight = ref(64)

/** Zeilen so hoch machen, dass möglichst alle Ebenen auf die Fläche passen */
function updateRowHeight() {
  const available = (scroller.value?.clientHeight ?? 420) - AXIS_HEIGHT - (editable.value ? FOOT_HEIGHT : 0)
  const perRow = Math.floor(available / Math.max(1, timeline.layers.length))
  rowHeight.value = Math.max(MIN_ROW_HEIGHT, Math.min(MAX_ROW_HEIGHT, perRow))
}

const px = seconds => `${Math.round(seconds * pxPerSecond.value)}px`

let observer = null
onMounted(() => {
  if (typeof ResizeObserver !== 'undefined' && scroller.value) {
    observer = new ResizeObserver(() => {
      viewportWidth = scroller.value?.clientWidth ?? viewportWidth
      updateRowHeight()
      if (fit.value) pxPerSecond.value = clampScale(trackViewport() / timeline.duration)
    })
    observer.observe(scroller.value)
  }
  nextTick(() => {
    updateRowHeight()
    fitToWidth()
  })
})

watch(() => [timeline.layers.length, editable.value], updateRowHeight)

onBeforeUnmount(() => {
  observer?.disconnect()
  stopDrag()
})

watch(() => timeline.duration, () => {
  if (fit.value) fitToWidth()
})

// ── Achse ─────────────────────────────────────────────────────────────
const ticks = computed(() => {
  const step = tickStep(pxPerSecond.value)
  const list = []
  for (let time = 0; time < timeline.duration; time += step) {
    list.push(makeTick(time))
  }
  // Das Ende bekommt immer einen Strich; einen zu dicht davor lassen wir weg
  const last = list[list.length - 1]
  if (last && (timeline.duration - last.time) * pxPerSecond.value < 40 && last.time > 0) list.pop()
  list.push(makeTick(timeline.duration))
  return list
})

function makeTick(time) {
  const edge = time === 0 ? 'start' : time === timeline.duration ? 'end' : null
  return {
    time,
    edge,
    label: time === 0 ? 'Start' : time === timeline.duration ? 'Ende' : formatTimelineTime(time),
    clock: clockAt(timeline.startTime, time),
    note: time === 0 ? timeline.startNote : time === timeline.duration ? timeline.endNote : '',
  }
}

// ── Punkte je Ebene ───────────────────────────────────────────────────
/**
 * Punkte nach Ebene, je Punkt mit `lane` = Spur innerhalb der Zeile und
 * `space` = Platz bis zum nächsten Punkt derselben Spur; so breit darf seine
 * Beschriftung höchstens werden, danach wird sie abgeschnitten.
 *
 * Wer näher als `MIN_LABEL_WIDTH` an einem schon gesetzten Punkt liegt, käme
 * auf dessen Beschriftung zu liegen und rutscht deshalb eine Spur tiefer
 * (immer die oberste freie). Beim Hineinzoomen rücken die Punkte auseinander
 * und die Spuren fallen von selbst wieder zusammen.
 */
const pointsByLayer = computed(() => {
  const groups = {}
  for (const layer of timeline.layers) groups[layer.id] = { entries: [], lanes: 1 }
  const byLayer = {}
  for (const point of timeline.points) (byLayer[point.layerId] ??= []).push(point)

  for (const layer of timeline.layers) {
    const sorted = [...(byLayer[layer.id] ?? [])].sort((a, b) => a.time - b.time)
    const lastInLane = [] // je Spur die Zeit ihres letzten Punkts
    const entries = sorted.map(point => {
      let lane = lastInLane.findIndex(time => (point.time - time) * pxPerSecond.value >= MIN_LABEL_WIDTH)
      if (lane < 0) lane = lastInLane.length
      lastInLane[lane] = point.time
      return { point, lane, space: 0 }
    })
    // Von hinten: Platz bis zum nächsten Punkt derselben Spur (am Ende der Rand der Tafel)
    const nextInLane = []
    for (let index = entries.length - 1; index >= 0; index--) {
      const { point, lane } = entries[index]
      const until = nextInLane[lane] ?? timeline.duration
      entries[index].space = Math.max(40, (until - point.time) * pxPerSecond.value - 6)
      nextInLane[lane] = point.time
    }
    groups[layer.id] = { entries, lanes: Math.max(1, lastInLane.length) }
  }
  return groups
})

/**
 * Spuren der Verläufe je Ebene (trackLayout). Während ein Wegpunkt gezogen wird,
 * bleibt die Aufteilung stehen: sonst änderten die Zeilen unter dem Zeiger ihre
 * Höhe und die Ebene darunter spränge hin und her.
 */
let frozenTrackSlots = null
const trackSlots = computed(() => {
  if (drag.value?.waypoint && frozenTrackSlots) return frozenTrackSlots
  frozenTrackSlots = trackLayout(timeline.layers, timeline.characters, timeline.duration)
  return frozenTrackSlots
})

/**
 * Höhe und Lage jeder Zeile: `LANES_PER_ROW` Spuren passen in die normale
 * Höhe, darüber hinaus wächst die Zeile mit. `tops` sind die Abstände von
 * oben — danach richten sich die Charakterlinien (TimelineTracks).
 */
const rowLayout = computed(() => {
  const laneHeight = rowHeight.value / LANES_PER_ROW
  const lanes = timeline.layers.map(layer => pointsByLayer.value[layer.id]?.lanes ?? 1)
  // Platz für die Punkte — darunter kommt je weiterem Verlauf in der Ebene eine Spur dazu
  const pointHeights = lanes.map(count => (count > LANES_PER_ROW ? Math.round(count * laneHeight) : rowHeight.value))
  const heights = pointHeights.map((height, index) => {
    const tracks = trackSlots.value.counts[timeline.layers[index].id] ?? 0
    return height + Math.max(0, tracks - 1) * TRACK_GAP
  })
  const tops = []
  let total = 0
  for (const height of heights) {
    tops.push(total)
    total += height
  }
  return { lanes, pointHeights, heights, tops, total }
})

/** Lage eines Punkts: waagerecht die Zeit, senkrecht seine Spur */
function pointStyle(entry, rowIndex) {
  const height = rowLayout.value.pointHeights[rowIndex] / rowLayout.value.lanes[rowIndex]
  return {
    left: px(entry.point.time),
    top: `${Math.round(entry.lane * height)}px`,
    height: `${Math.round(height)}px`,
    '--TimelineLabelWidth': `${entry.space}px`,
  }
}

const layerIndex = computed(() => Object.fromEntries(timeline.layers.map((layer, index) => [layer.id, index])))

function layerTitle(layerId) {
  return timeline.layers.find(layer => layer.id === layerId)?.title || 'Ohne Namen'
}

function pointTitle(point) {
  const parts = [point.title || 'Ohne Titel', formatTimelineTime(point.time)]
  if (point.note) parts.push(point.note)
  return parts.join(' · ')
}

// ── Hinweis am Zeiger ─────────────────────────────────────────────────
const hovered = ref(null)

function showTooltip(event, point) {
  const rect = event.currentTarget.closest('.timeline-point')?.getBoundingClientRect()
  if (!rect) return
  hovered.value = { point, x: Math.round(rect.left), y: Math.round(rect.top - 8) }
}

function hideTooltip(point) {
  if (hovered.value?.point === point) hovered.value = null
}

function roomName(layer) {
  const room = rooms.value.find(entry => entry.ID === layer.roomId)
  return room && room.Title !== layer.title ? room.Title : ''
}

// ── Ändern ────────────────────────────────────────────────────────────
function emitChange() {
  timeline.points.sort((a, b) => a.time - b.time)
  emit('change', JSON.parse(JSON.stringify({
    type: 'timeline',
    duration: timeline.duration,
    startTime: timeline.startTime,
    startNote: timeline.startNote,
    endNote: timeline.endNote,
    layers: timeline.layers.map(({ id, title, roomId }) => ({ id, title, roomId })),
    points: timeline.points.map(({ id, layerId, time, title, note, color }) => ({ id, layerId, time, title, note, color })),
    characters: timeline.characters.map(({ id, title, color, lineWidth, lineStyle, roleId, waypoints }) => ({
      id,
      title,
      color,
      lineWidth,
      lineStyle,
      roleId,
      waypoints: waypoints.map(({ time, layerId }) => ({ time, layerId })),
    })),
  })))
}

function openSettings() {
  settingsModal.value?.open(timeline)
}

function saveSettings(values) {
  Object.assign(timeline, values)
  for (const point of timeline.points) point.time = Math.min(point.time, timeline.duration)
  if (fit.value) fitToWidth()
  emitChange()
}

/** Neue Ebene ans Ende — der Name steht gleich zum Überschreiben bereit */
function addLayer() {
  if (timeline.layers.length >= MAX_LAYERS) {
    toast.info(`Mehr als ${MAX_LAYERS} Ebenen gehen nicht.`, { key: 'timeline-limit' })
    return
  }
  commitLayerTitle()
  const layer = {
    id: timelineId('l', timeline.layers.map(entry => entry.id)),
    title: `Ebene ${timeline.layers.length + 1}`,
    roomId: 0,
  }
  timeline.layers.push(layer)
  emitChange()
  startLayerTitle(layer)
}

/** Aus dem Dialog (Raum zuordnen) */
function saveLayer(values) {
  const existing = timeline.layers.find(layer => layer.id === values.id)
  if (!existing) return
  Object.assign(existing, { title: values.title, roomId: values.roomId })
  emitChange()
}

// ── Name einer Ebene direkt in der Zeile ändern ───────────────────────
const editingLayerId = ref(null)
const editingTitle = ref('')
let titleInput = null

function setTitleInput(element) {
  titleInput = element
}

function startLayerTitle(layer) {
  if (!editable.value) return
  editingLayerId.value = layer.id
  editingTitle.value = layer.title
  nextTick(() => {
    titleInput?.focus()
    titleInput?.select()
    titleInput?.scrollIntoView({ block: 'nearest', inline: 'nearest' })
  })
}

function commitLayerTitle() {
  const layer = timeline.layers.find(entry => entry.id === editingLayerId.value)
  editingLayerId.value = null
  if (!layer) return
  const title = editingTitle.value.trim()
  if (title === layer.title) return
  layer.title = title
  emitChange()
}

function cancelLayerTitle() {
  editingLayerId.value = null
}

/** Rechtsklick, langes Drücken oder Kontextmenü-Taste auf einer Ebene (v-context-menu) */
function openLayerMenu(event, layer) {
  layerMenu.value?.open(event, [
    { label: 'Umbenennen', icon: PencilIcon, onClick: () => startLayerTitle(layer) },
    rooms.value.length && { label: 'Raum zuordnen…', icon: DoorOpenIcon, onClick: () => layerModal.value?.open(layer) },
    { label: 'Löschen', icon: Trash2Icon, danger: true, onClick: () => removeLayer(layer) },
  ].filter(Boolean))
}

/**
 * Ebene löschen: ihre Punkte und die Wegpunkte der Verläufe in dieser Ebene
 * gehen mit. Ein Verlauf, der auch durch andere Ebenen führt, bleibt mit seinen
 * übrigen Wegpunkten stehen; lag er nur hier, verschwindet seine Linie (der
 * Charakter selbst bleibt — er kann die Rolle eines Skripts sein).
 */
async function removeLayer(layer) {
  const points = timeline.points.filter(point => point.layerId === layer.id).length
  const affected = timeline.characters.filter(character => character.waypoints.some(point => point.layerId === layer.id))
  const lost = affected.filter(character => character.waypoints.every(point => point.layerId === layer.id))
  const names = list => list.map(character => `„${character.title || 'Ohne Namen'}“`).join(', ')

  const lines = []
  if (points) lines.push(`${points} ${points === 1 ? 'Punkt wird' : 'Punkte werden'} mit gelöscht.`)
  if (affected.length > lost.length) {
    const kept = affected.filter(character => !lost.includes(character))
    lines.push(`${kept.length === 1 ? 'Der Verlauf von' : 'Die Verläufe von'} ${names(kept)} ${kept.length === 1 ? 'verliert' : 'verlieren'} die Wegpunkte in dieser Ebene und ${kept.length === 1 ? 'bleibt' : 'bleiben'} sonst bestehen.`)
  }
  if (lost.length) {
    lines.push(`${lost.length === 1 ? 'Der Verlauf von' : 'Die Verläufe von'} ${names(lost)} ${lost.length === 1 ? 'liegt' : 'liegen'} nur in dieser Ebene und ${lost.length === 1 ? 'wird' : 'werden'} ganz gelöscht.`)
  }

  const ok = await confirmDialog({
    title: `Ebene „${layer.title || 'Ohne Namen'}“ löschen?`,
    text: lines.join('\n\n'),
    confirmLabel: 'Löschen',
    danger: true,
  })
  if (!ok) return
  if (editingLayerId.value === layer.id) editingLayerId.value = null
  timeline.points = timeline.points.filter(point => point.layerId !== layer.id)
  timeline.layers = timeline.layers.filter(entry => entry.id !== layer.id)
  if (!timeline.layers.length) {
    timeline.layers.push({ id: timelineId('l'), title: 'Ebene 1', roomId: 0 })
  }
  if (selectedWaypoint.value) selectedWaypoint.value = null
  tidyWaypoints()
  emitChange()
}

/** Wege auf die vorhandenen Ebenen eindampfen (nach dem Löschen einer Ebene) */
function tidyWaypoints() {
  const ids = new Set(timeline.layers.map(layer => layer.id))
  for (const character of timeline.characters) {
    character.waypoints = cleanWaypoints(character.waypoints, ids, timeline.duration)
  }
}

function moveLayer(index, direction) {
  const target = index + direction
  if (target < 0 || target >= timeline.layers.length) return
  const [layer] = timeline.layers.splice(index, 1)
  timeline.layers.splice(target, 0, layer)
  emitChange()
}

function savePoint(values) {
  const existing = timeline.points.find(point => point.id === values.id)
  if (existing) {
    Object.assign(existing, values)
  } else {
    if (timeline.points.length >= MAX_POINTS) {
      toast.info(`Mehr als ${MAX_POINTS} Punkte gehen nicht.`, { key: 'timeline-limit' })
      return
    }
    timeline.points.push({ ...values, id: timelineId('p', timeline.points.map(point => point.id)) })
  }
  emitChange()
}

// ── Charaktere ────────────────────────────────────────────────────────
function addCharacter() {
  if (timeline.characters.length >= MAX_CHARACTERS) {
    toast.info(`Mehr als ${MAX_CHARACTERS} Charaktere gehen nicht.`, { key: 'timeline-limit' })
    return
  }
  characterModal.value?.open({ title: '', color: nextLayerColor(timeline.characters), lineWidth: 'normal', lineStyle: 'solid', waypoints: [] })
}

function saveCharacter(values) {
  const existing = timeline.characters.find(character => character.id === values.id)
  if (existing) {
    Object.assign(existing, values)
  } else {
    const id = timelineId('c', timeline.characters.map(character => character.id))
    timeline.characters.push({ ...values, id })
    // Gleich gewählt: der nächste Klick in eine Zeile schlägt einen Wegpunkt für ihn vor
    activeCharacterId.value = id
  }
  tidyWaypoints()
  emitChange()
}

function removeCharacter(character) {
  timeline.characters = timeline.characters.filter(entry => entry.id !== character.id)
  if (activeCharacterId.value === character.id) activeCharacterId.value = null
  selectedWaypoint.value = null
  emitChange()
}

/**
 * Klick im Werkzeug „Verläufe": ein neuer Stützpunkt der Linie des gewählten
 * Charakters, in der angeklickten Ebene. Der erste legt die Linie dorthin —
 * sie läuft dann von ganz links bis ganz rechts. Ein Klick auf die Linie
 * selbst setzt einen Punkt, der sie bis dahin dort hält (gleiche Ebene
 * hintereinander bleibt stehen); zwischen zwei Punkten verschiedener Ebenen
 * läuft sie schräg, und diese Strecke ist der Übergang.
 */
function setWaypoint(layerId, time, characterId = activeCharacterId.value) {
  const character = timeline.characters.find(entry => entry.id === characterId)
  if (!character) {
    toast.info(
      timeline.characters.length
        ? 'Wähle zuerst einen Charakter — klicke seine Linie an.'
        : 'Lege zuerst einen Charakter an.',
      { key: 'timeline-character' }
    )
    return
  }

  character.waypoints = cleanWaypoints(
    [...character.waypoints, { time, layerId }],
    new Set(timeline.layers.map(layer => layer.id)),
    timeline.duration
  )
  // Der neue Punkt wird meist gleich verschoben — also schon auswählen
  const index = character.waypoints.findIndex(point => point.time === time && point.layerId === layerId)
  if (index >= 0) selectedWaypoint.value = { characterId: character.id, index }
  emitChange()
}

/** Aus dem Dialog: Wegpunkt für den gewählten Charakter (der damit auch gewählt ist) */
function saveWaypoint({ characterId, layerId, time }) {
  activeCharacterId.value = characterId
  setWaypoint(layerId, time, characterId)
}

function removePoint(point) {
  timeline.points = timeline.points.filter(entry => entry.id !== point.id)
  emitChange()
}

// ── Anlegen, Ziehen ───────────────────────────────────────────────────
function timeAt(event, element) {
  const rect = element.getBoundingClientRect()
  const seconds = (event.clientX - rect.left) / pxPerSecond.value
  return Math.min(timeline.duration, Math.max(0, seconds))
}

function onTrackClick(event, layer) {
  // Nach dem Ziehen landet der Klick auf der Spur — der zählt nicht
  if (justDragged || !editable.value) return
  const time = snapTime(timeAt(event, event.currentTarget), pxPerSecond.value, event.altKey)

  // Ein Dialog für beides: Punkt oder Wegpunkt eines Verlaufs. Ist ein Charakter
  // gewählt (Linie oder Chip angeklickt), ist der Wegpunkt für ihn vorgeschlagen.
  pointModal.value?.open(
    { layerId: layer.id, time, title: '', note: '', color: 'default' },
    { characterId: activeCharacterId.value }
  )
}

/** Klick neben alle Punkte und Linien (Achse, Namensspalte, Fläche darunter): nichts mehr gewählt */
function onBoardClick(event) {
  if (event.target.closest('.timeline-row_track, .timeline-tracks')) return
  clearSelection()
}

function clearSelection() {
  selectedWaypoint.value = null
  activeCharacterId.value = null
}

function onPointClick(point) {
  if (editable.value) pointModal.value?.open(point)
}

const drag = ref(null)
let justDragged = false

function onPointPointerDown(event, point) {
  if (!editable.value || (event.button !== undefined && event.button !== 0)) return
  event.stopPropagation()
  // Kein Markieren und kein natives Ziehen: ist auf der Seite Text markiert, zöge der
  // Browser sonst die Markierung und bräche unser Ziehen mit pointercancel ab
  event.preventDefault()
  drag.value = {
    point,
    startX: event.clientX,
    startY: event.clientY,
    startTime: point.time,
    startLayer: point.layerId,
    moved: false,
  }
  window.addEventListener('pointermove', onPointerMove)
  window.addEventListener('pointerup', onPointerUp)
  window.addEventListener('pointercancel', cancelDrag)
}

function onPointerMove(event) {
  const state = drag.value
  if (!state) return
  if (!state.moved && Math.abs(event.clientX - state.startX) < 4 && Math.abs(event.clientY - state.startY) < 4) return
  state.moved = true
  event.preventDefault()
  const target = state.point ?? state.waypoint
  const seconds = state.startTime + (event.clientX - state.startX) / pxPerSecond.value
  target.time = Math.min(timeline.duration, Math.max(0, snapTime(seconds, pxPerSecond.value, event.altKey)))
  // Senkrecht in eine andere Ebene ziehen (das Gezogene nimmt keine Zeiger an)
  const row = document.elementFromPoint(event.clientX, event.clientY)?.closest('[data-layer-id]')
  if (row?.dataset.layerId) target.layerId = row.dataset.layerId
}

function onPointerUp() {
  const state = drag.value
  stopDrag()
  if (!state) return
  // Der folgende Klick landet auf der Spur — der soll dort nichts anlegen
  justDragged = true
  setTimeout(() => (justDragged = false))

  if (!state.moved) {
    // Nur angetippt: beim Punkt wie ein Klick auf die Beschriftung
    if (state.point) onPointClick(state.point)
    return
  }
  const target = state.point ?? state.waypoint
  if (target.time === state.startTime && target.layerId === state.startLayer) return
  if (state.waypoint) tidyWaypoints()
  emitChange()
}

function cancelDrag() {
  const state = drag.value
  stopDrag()
  if (!state?.moved) return
  const target = state.point ?? state.waypoint
  target.time = state.startTime
  target.layerId = state.startLayer
}

function stopDrag() {
  drag.value = null
  window.removeEventListener('pointermove', onPointerMove)
  window.removeEventListener('pointerup', onPointerUp)
  window.removeEventListener('pointercancel', cancelDrag)
}

// ── Wegpunkte ziehen ──────────────────────────────────────────────────
function onWaypointPointerDown(event, character, index) {
  if (!editable.value || (event.button !== undefined && event.button !== 0)) return
  event.stopPropagation()
  event.preventDefault()
  event.currentTarget.focus?.()
  selectedWaypoint.value = { characterId: character.id, index }
  activeCharacterId.value = character.id
  const waypoint = character.waypoints[index]
  drag.value = {
    waypoint,
    character,
    startX: event.clientX,
    startY: event.clientY,
    startTime: waypoint.time,
    startLayer: waypoint.layerId,
    moved: false,
  }
  window.addEventListener('pointermove', onPointerMove)
  window.addEventListener('pointerup', onPointerUp)
  window.addEventListener('pointercancel', cancelDrag)
}

/**
 * Klick auf eine Linie: gehört sie einem anderen Charakter, wird der gewählt
 * (ohne oben am Chip anzufangen); gehört sie dem gewählten, kommt dort ein
 * neuer Punkt dazu.
 */
function onTrackLineClick(character, time, layerId) {
  if (!editable.value) return
  if (activeCharacterId.value !== character.id) {
    activeCharacterId.value = character.id
    selectedWaypoint.value = null
    return
  }
  if (!layerId) return
  setWaypoint(layerId, snapTime(time, pxPerSecond.value))
}

function removeWaypoint(character, index) {
  if (!editable.value) return
  character.waypoints.splice(index, 1)
  selectedWaypoint.value = null
  emitChange()
}

function onWaypointKeydown(event, character, index) {
  if (!editable.value) return
  if (event.key === 'Delete' || event.key === 'Backspace') {
    event.preventDefault()
    removeWaypoint(character, index)
    return
  }
  const step = snapStep(pxPerSecond.value)
  if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
    event.preventDefault()
    const waypoint = character.waypoints[index]
    waypoint.time = Math.min(timeline.duration, Math.max(0, waypoint.time + (event.key === 'ArrowLeft' ? -step : step)))
    tidyWaypoints()
    emitChange()
  }
}

function onPointKeydown(event, point) {
  if (!editable.value) return
  const step = snapStep(pxPerSecond.value)
  if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
    event.preventDefault()
    const next = point.time + (event.key === 'ArrowLeft' ? -step : step)
    point.time = Math.min(timeline.duration, Math.max(0, next))
    emitChange()
  } else if (event.key === 'Delete' || event.key === 'Backspace') {
    event.preventDefault()
    removePoint(point)
  }
}

// ── Ebenen umsortieren (Ziehen am Griff) ──────────────────────────────
const layerDrag = usePointerDrag({
  onDrop: (layerId, zoneId, ratio) => {
    const targetId = String(zoneId).replace(/^layer-/, '')
    if (targetId === layerId) return
    const from = timeline.layers.findIndex(layer => layer.id === layerId)
    const target = timeline.layers.findIndex(layer => layer.id === targetId)
    if (from < 0 || target < 0) return
    const [layer] = timeline.layers.splice(from, 1)
    const base = timeline.layers.findIndex(entry => entry.id === targetId)
    timeline.layers.splice(ratio < 0.5 ? base : base + 1, 0, layer)
    emitChange()
  },
})

function dropHint(layerId) {
  if (!layerDrag.dragging.value || layerDrag.dragging.value === layerId) return null
  if (layerDrag.overZone.value !== `layer-${layerId}`) return null
  return layerDrag.overRatio.value < 0.5 ? 'above' : 'below'
}

// Inhalt von außen (Version wiederhergestellt, Konflikt aufgelöst)
watch(() => props.page.Content, content => {
  if (drag.value) return
  const next = normalizeTimeline(content)
  if (JSON.stringify(next) === JSON.stringify({ ...timeline })) return
  Object.assign(timeline, next)
  if (fit.value) fitToWidth()
})
</script>
