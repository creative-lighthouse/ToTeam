<template>
  <div class="section section--SeatingPlanView" :class="{ 'is-embedded': embedded }">
    <div class="seating-view_toolbar">
      <!-- Eingebettet (Notizen-Totem): Titel steht in der Seite -->
      <label v-if="!embedded" class="seating-view_title">
        <span class="sr-only">Titel des Sitzplans</span>
        <input v-if="plan?.canEdit" v-model="title" maxlength="255" @input="onTitleInput" />
        <strong v-else>{{ title }}</strong>
      </label>
      <span v-if="plan" class="seating-view_count" :title="`${seatCount} buchbare Plätze`">
        <ArmchairIcon :size="16" aria-hidden="true" /> {{ seatCount }}
      </span>
      <div class="seating-view_actions">
        <AppButton
          v-if="plan?.event"
          variant="secondary"
          size="small"
          :to="{ name: 'EventBookings', params: { segment: plan.event.URLSegment } }"
        >Vorstellungen & Buchungen</AppButton>
        <AppButton
          v-if="plan"
          variant="secondary"
          size="small"
          :title="plan.event ? 'Kopie in ein anderes Event oder als Vorlage in die Organisation' : 'Kopie für ein Event anlegen'"
          @click="copyModal?.open()"
        >{{ plan.event ? 'Kopieren' : 'Für Event kopieren' }}</AppButton>
        <AppButton v-if="plan?.canEdit" class="seating-view_add" variant="primary" size="small" @click="createFromPalette({ key: 'seat-square' })">+ Sitz</AppButton>
      </div>
    </div>

    <div v-if="loading" class="seating-view_message">Lade Sitzplan…</div>
    <div v-else-if="error" class="seating-view_message seating-view_message--error">
      <p>{{ error }}</p>
      <AppButton v-if="!embedded" to="/notes" variant="primary">Zur Übersicht</AppButton>
    </div>
    <template v-else>
      <SeatingSidebar
        v-if="plan?.canEdit"
        :tool="tool"
        :has-images="imageItems.length > 0"
        :images-locked="settings.lockImages"
        @create="createFromPalette"
        @tool="setTool"
        @image="requestImage"
        @toggle-lock="toggleImageLock"
      />
      <input
        ref="fileInput"
        type="file"
        class="sr-only"
        :accept="ACCEPT_ATTRIBUTE"
        tabindex="-1"
        aria-hidden="true"
        @change="onFilesChosen"
      />
      <div
        ref="viewport"
        class="seating-viewport"
        :class="{
          'is-panning': panning,
          'is-wall-tool': tool === 'wall',
          'is-pan-tool': tool === 'pan' || spaceHeld || !plan?.canEdit,
          'is-file-over': fileOver,
          'is-images-locked': settings.lockImages,
          'is-editable': plan?.canEdit,
        }"
        :style="gridStyle"
        aria-label="Sitzplan. Ziehen auf freier Fläche wählt mehrere Elemente aus, die Mitteltaste, gedrückte Leertaste oder das Hand-Werkzeug verschieben die Ansicht, das Mausrad zoomt."
        @pointerdown="onPointerDown"
        @pointermove="onHover"
        @pointerleave="hoverWorld = null"
        @mousedown.capture="onMouseDownCapture"
        @dblclick="onDoubleClick"
        @wheel.prevent="onWheel"
        @dragover="onDragOver"
        @dragleave="onDragLeave"
        @drop="onDrop"
      >
        <svg class="seating-viewport_svg">
          <g :transform="`translate(${offset.x} ${offset.y}) scale(${zoom})`">
            <SeatingItemShape
              v-for="item in imageItems"
              :key="item.id"
              :item="item"
              :image-url="imageUrlFor(item)"
              :interactive="plan?.canEdit && !settings.lockImages"
              @image-error="refreshImages"
            />
            <g v-for="wall in walls" :key="wall.id" class="seating-wall-group" :class="{ 'is-selected': selection.has(wall.id) }">
              <path class="seating-wall" :d="wallPath(wall)" :stroke-width="wall.thickness" />
              <path
                v-if="plan?.canEdit"
                class="seating-wall-hit"
                :data-id="wall.id"
                :d="wallPath(wall)"
                :stroke-width="Math.max(wall.thickness, 14 / zoom)"
              />
            </g>
            <SeatingItemShape
              v-for="item in otherItems"
              :key="item.id"
              :item="item"
              :interactive="plan?.canEdit"
              :state="item.type === 'seat' && selection.has(item.id) ? 'selected' : ''"
            />

            <!-- Auswahl: Umrisse, bei einem Element die Griffe -->
            <g class="seating-selection">
              <rect
                v-for="outline in selectionOutlines"
                :key="outline.id"
                class="seating-selection_outline"
                :x="-outline.width / 2 - 3 / zoom"
                :y="-outline.height / 2 - 3 / zoom"
                :width="outline.width + 6 / zoom"
                :height="outline.height + 6 / zoom"
                :transform="outline.transform"
                :stroke-width="1.5 / zoom"
                :stroke-dasharray="`${5 / zoom} ${4 / zoom}`"
              />
              <g v-if="handleItem" :transform="itemTransform(handleItem)">
                <line
                  class="seating-selection_stem"
                  x1="0"
                  :y1="-handleItem.height / 2"
                  x2="0"
                  :y2="-handleItem.height / 2 - ROTATE_OFFSET / zoom"
                  :stroke-width="1.5 / zoom"
                />
                <circle
                  class="seating-selection_rotate"
                  data-handle="rotate"
                  cx="0"
                  :cy="-handleItem.height / 2 - ROTATE_OFFSET / zoom"
                  :r="HANDLE_SIZE / zoom"
                  :stroke-width="1.5 / zoom"
                />
                <rect
                  v-for="handle in HANDLES"
                  :key="handle.key"
                  class="seating-selection_handle"
                  :class="`seating-selection_handle--${handle.key}`"
                  :data-handle="handle.key"
                  :x="handle.x * handleItem.width / 2 - HANDLE_SIZE / zoom"
                  :y="handle.y * handleItem.height / 2 - HANDLE_SIZE / zoom"
                  :width="(HANDLE_SIZE * 2) / zoom"
                  :height="(HANDLE_SIZE * 2) / zoom"
                  :stroke-width="1.5 / zoom"
                />
              </g>
              <template v-if="handleWall">
                <circle
                  v-for="(point, index) in handleWall.points"
                  :key="index"
                  class="seating-selection_vertex"
                  :data-handle="`v:${index}`"
                  :cx="point[0]"
                  :cy="point[1]"
                  :r="(HANDLE_SIZE + 1) / zoom"
                  :stroke-width="1.5 / zoom"
                />
              </template>
            </g>

            <!-- Wand, die gerade gezeichnet wird -->
            <g v-if="wallDraft" class="seating-wall-draft">
              <path class="seating-wall" :d="wallDraftPath" :stroke-width="wallThickness" />
              <circle v-for="(point, index) in wallDraft.points" :key="index" :cx="point[0]" :cy="point[1]" :r="4 / zoom" />
            </g>
            <circle v-else-if="tool === 'wall' && hoverWorld" class="seating-wall-cursor" :cx="snapPoint(hoverWorld)[0]" :cy="snapPoint(hoverWorld)[1]" :r="4 / zoom" />

            <rect
              v-if="marquee"
              class="seating-marquee"
              :x="Math.min(marquee.x1, marquee.x2)"
              :y="Math.min(marquee.y1, marquee.y2)"
              :width="Math.abs(marquee.x2 - marquee.x1)"
              :height="Math.abs(marquee.y2 - marquee.y1)"
              :stroke-width="1 / zoom"
            />
          </g>
        </svg>

        <p v-if="tool === 'wall'" class="seating-view_tool-hint" role="status">
          {{ wallDraft ? 'Klicken setzt den nächsten Punkt · Doppelklick oder Enter beendet · Esc bricht ab · Umschalt = gerade' : 'Klicke, um eine Wand zu beginnen · Esc beendet das Werkzeug' }}
          <button v-if="wallDraft" type="button" @pointerdown.stop @click="finishWall">Fertig</button>
        </p>

        <BoardViewControls
          :state="saveState"
          :error-message="saveError"
          :show-save="!embedded"
          :zoom="zoom"
          :can-edit="Boolean(plan?.canEdit)"
          @zoom="changeZoom"
          @fit="fitToContent"
        />
        <SeatingToolbar
          v-if="toolbarVisible"
          :items="selectedItems"
          :walls="selectedWalls"
          :position="toolbarPosition"
          @update="patchSelection"
          @update-walls="patchWalls"
          @generate="openGenerate"
          @rotate="rotateSelection"
          @duplicate="duplicateSelection"
          @arrange="arrangeSelection"
          @delete="removeSelection"
          @lock-images="toggleImageLock(true)"
        />
        <p v-if="fileOver" class="seating-view_drop-hint" aria-hidden="true">Grundriss hier ablegen</p>
        <p v-if="notice" class="seating-view_notice" role="status">{{ notice }}</p>
      </div>
      <SeatingGenerateModal ref="generateModal" @apply="applyGenerate" />
      <SeatingPlanCopyModal
        v-if="plan"
        ref="copyModal"
        :plan="{ id: plan.id, title, eventId: plan.event?.ID ?? null }"
        @created="onCopied"
      />
      <BoardImageStorageModal ref="storageModal" :storage="imageStorage" @configured="onStorageConfigured" />
    </template>
  </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, onUnmounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ArmchairIcon } from '@lucide/vue'
import { usePageHeaderStore } from '@stores/pageHeader'
import { apiGet, apiPost, apiPostForm, clearCacheForEndpoint } from '@utils/api'
import AppButton from '@components/ui/AppButton.vue'
import BoardViewControls from '@components/board/BoardViewControls.vue'
import BoardImageStorageModal from '@components/board/BoardImageStorageModal.vue'
import SeatingItemShape from '@components/seating/SeatingItemShape.vue'
import SeatingSidebar from '@components/seating/SeatingSidebar.vue'
import SeatingToolbar from '@components/seating/SeatingToolbar.vue'
import SeatingGenerateModal from '@components/seating/SeatingGenerateModal.vue'
import SeatingPlanCopyModal from '@components/seating/SeatingPlanCopyModal.vue'
import { mergeCollection } from '@utils/boardSync'
import { reorderItems, zOrderShortcut } from '@utils/zOrder'
import { imageFilesFrom, isFileDrag, prepareBoardImage } from '@utils/boardImages'
import { ACCEPT_ATTRIBUTE } from '@utils/photoUpload'
import { newItemId, normalizeAngle, rotateVector } from '@utils/boardItems'
import {
  GRID,
  DEFAULT_WALL_THICKNESS,
  clampSize,
  contentBounds,
  createImageItem,
  createItem,
  generateSeatBlock,
  generateTableSeats,
  itemBounds,
  itemCenter,
  itemTransform,
  nextSeatNumber,
  normalizeItem,
  normalizeWall,
  renumberSeats,
  snap,
  wallBounds,
  wallPath,
} from '@utils/seatingItems'

const HANDLE_SIZE = 5
const ROTATE_OFFSET = 26
const ROTATION_STEP = 15
const HANDLES = [
  { key: 'nw', x: -1, y: -1 }, { key: 'n', x: 0, y: -1 }, { key: 'ne', x: 1, y: -1 },
  { key: 'e', x: 1, y: 0 }, { key: 'se', x: 1, y: 1 }, { key: 's', x: 0, y: 1 },
  { key: 'sw', x: -1, y: 1 }, { key: 'w', x: -1, y: 0 },
]
const BOTTOM_INSET = 96
const FIT_PADDING = 56
const MOVE_THRESHOLD = 4
const HISTORY_LIMIT = 60
const NOTICE_MS = 7000
const IMAGE_REFRESH_MS = 60000

const props = defineProps({
  // Eingebettet in eine Seite des Notizen-Totems (TextSeatingPage): Plan-ID statt Route,
  // bearbeiten nur im Bearbeiten-Modus der Seite
  mapId: { type: [Number, String], default: null },
  embedded: { type: Boolean, default: false },
  editable: { type: Boolean, default: true },
})

const route = useRoute()
const router = useRouter()
if (!props.embedded) usePageHeaderStore().setHeader('Sitzplan', '')
// Recht laut Server; eingebettet zusätzlich nur im Bearbeiten-Modus
let serverCanEdit = false
// Eingebettet: Speicherstand an die Seite melden (TextSaveStatus)
const emit = defineEmits(['save-state'])

const viewport = ref(null)
const plan = ref(null)
const title = ref('')
const items = ref([])
const walls = ref([])
const settings = ref({ lockImages: false })
const loading = ref(true)
const error = ref(null)
const saveState = ref('idle')
const saveError = ref('')
const zoom = ref(1)
const offset = ref({ x: 0, y: 0 })
const panning = ref(false)
// 'select' (Linksziehen = Auswahlkasten) | 'pan' (Linksziehen = Ansicht verschieben) | 'wall'
const tool = ref('select')
// Gedrückte Leertaste verschiebt wie das Hand-Werkzeug, solange sie gehalten wird
const spaceHeld = ref(false)
const selection = ref(new Set())
const wallDraft = ref(null)
const wallThickness = ref(DEFAULT_WALL_THICKNESS)
const marquee = ref(null)
const hoverWorld = ref(null)
const generateModal = ref(null)
const copyModal = ref(null)
const notice = ref('')
let noticeTimer = null

// Bilder (Bunny-Speicher der Organisation, wie auf dem Whiteboard)
const fileInput = ref(null)
const storageModal = ref(null)
const boardImages = ref({})
const imageStorage = ref(null)
const uploadingIds = ref(new Set())
const localImageUrls = new Map()
const fileOver = ref(false)
let imagesRefreshedAt = 0

// Speichern & Abgleich
let version = 0
const pendingIds = new Set()
const deletedIds = new Set()
// Stapelfolge lokal geändert — bis das gespeichert ist, gewinnt beim Abgleich die eigene Reihenfolge
let orderVersion = 0
let savedOrderVersion = 0
let titleDirty = false
let settingsDirty = false
let saveTimer = null
let saveQueued = false
let lastOrphanCount = 0

// Rückgängig
const history = []
const future = []
let lastHistoryTag = null
let lastHistoryAt = 0

// Zwischenablage innerhalb des Editors (Strg+C / Strg+V)
let clipboard = null
let pointerAction = null

// ── Abgeleitetes ───────────────────────────────────────────────────────────

const itemsById = computed(() => new Map(items.value.map(item => [item.id, item])))
const wallsById = computed(() => new Map(walls.value.map(wall => [wall.id, wall])))
const imageItems = computed(() => items.value.filter(item => item.type === 'image'))
const otherItems = computed(() => items.value.filter(item => item.type !== 'image'))
const seatCount = computed(() => items.value.filter(item => item.type === 'seat').length)
const selectedItems = computed(() => items.value.filter(item => selection.value.has(item.id)))
const selectedWalls = computed(() => walls.value.filter(wall => selection.value.has(wall.id)))

const handleItem = computed(() =>
  plan.value?.canEdit && selectedItems.value.length === 1 && !selectedWalls.value.length
    ? selectedItems.value[0]
    : null
)
const handleWall = computed(() =>
  plan.value?.canEdit && selectedWalls.value.length === 1 && !selectedItems.value.length ? selectedWalls.value[0] : null
)

const selectionOutlines = computed(() =>
  selectedItems.value.length > 1 || selectedWalls.value.length
    ? selectedItems.value.map(item => ({ id: item.id, width: item.width, height: item.height, transform: itemTransform(item) }))
    : []
)

const toolbarVisible = computed(() =>
  plan.value?.canEdit && tool.value === 'select' && selection.value.size > 0 && !panning.value && !marquee.value
)

const toolbarPosition = computed(() => {
  const bounds = contentBounds(selectedItems.value, selectedWalls.value)
  if (!bounds) return null
  const top = offset.value.y + bounds.minY * zoom.value
  const below = top < 90
  return {
    left: `${offset.value.x + bounds.centerX * zoom.value}px`,
    top: `${below ? offset.value.y + bounds.maxY * zoom.value + 16 : top - (handleItem.value ? ROTATE_OFFSET + 22 : 16)}px`,
    transform: `translate(-50%, ${below ? '0' : '-100%'})`,
  }
})

const gridStyle = computed(() => ({
  backgroundSize: `${GRID * 2 * zoom.value}px ${GRID * 2 * zoom.value}px`,
  backgroundPosition: `${offset.value.x}px ${offset.value.y}px`,
}))

const wallDraftPath = computed(() => {
  const draft = wallDraft.value
  if (!draft) return ''
  const points = [...draft.points]
  if (hoverWorld.value) points.push(snapPoint(hoverWorld.value, draft.points[draft.points.length - 1], hoverShift))
  return wallPath({ points })
})

// ── Ansicht ────────────────────────────────────────────────────────────────

function clampZoom(value) {
  return Math.max(0.05, Math.min(4, value))
}

function screenToWorld(clientX, clientY) {
  const rect = viewport.value.getBoundingClientRect()
  return { x: (clientX - rect.left - offset.value.x) / zoom.value, y: (clientY - rect.top - offset.value.y) / zoom.value }
}

function visibleRect() {
  const rect = viewport.value?.getBoundingClientRect()
  if (!rect) return null
  const rail = viewport.value.parentElement?.querySelector('.seating-sidebar .board-sidebar_rail')?.getBoundingClientRect()
  const left = rail?.width ? Math.max(0, rail.right - rect.left + 12) : 0
  const width = Math.max(rect.width - left, 120)
  const height = Math.max(rect.height - BOTTOM_INSET, 120)
  return { left, width, height, centerX: left + width / 2, centerY: height / 2 }
}

function viewportCenterWorld() {
  const view = visibleRect()
  if (!view) return { x: 0, y: 0 }
  return { x: (view.centerX - offset.value.x) / zoom.value, y: (view.centerY - offset.value.y) / zoom.value }
}

function centerOn(x, y) {
  const view = visibleRect()
  if (!view) return
  offset.value = { x: view.centerX - x * zoom.value, y: view.centerY - y * zoom.value }
}

function fitToContent() {
  const view = visibleRect()
  const bounds = contentBounds(items.value, walls.value)
  if (!view) return
  if (!bounds) {
    zoom.value = 1
    centerOn(0, 0)
    return
  }
  zoom.value = clampZoom(Math.min(
    (view.width - FIT_PADDING * 2) / Math.max(bounds.width, 1),
    (view.height - FIT_PADDING * 2) / Math.max(bounds.height, 1),
    1.5
  ))
  centerOn(bounds.centerX, bounds.centerY)
}

function zoomAt(screenX, screenY, factor) {
  const worldX = (screenX - offset.value.x) / zoom.value
  const worldY = (screenY - offset.value.y) / zoom.value
  zoom.value = clampZoom(zoom.value * factor)
  offset.value = { x: screenX - worldX * zoom.value, y: screenY - worldY * zoom.value }
}

function changeZoom(factor) {
  const view = visibleRect()
  if (view) zoomAt(view.centerX, view.centerY, factor)
}

// Wie auf dem Whiteboard: Mausrad und Pinch zoomen, Trackpad-Wischen verschiebt
function onWheel(event) {
  const pinch = event.ctrlKey || event.metaKey
  const mouseWheel = event.deltaMode !== 0 || (event.deltaX === 0 && Number.isInteger(event.deltaY) && Math.abs(event.deltaY) >= 40)
  if (pinch || (!event.shiftKey && mouseWheel)) {
    const rect = viewport.value.getBoundingClientRect()
    const delta = event.deltaMode === 1 ? event.deltaY * 40 : event.deltaY
    zoomAt(event.clientX - rect.left, event.clientY - rect.top, Math.exp(-delta * (pinch ? 0.01 : 0.0015)))
    return
  }
  offset.value = { x: offset.value.x - event.deltaX, y: offset.value.y - event.deltaY }
}

function onMouseDownCapture(event) {
  if (event.button === 1) event.preventDefault()
}

// ── Zeigeraktionen ─────────────────────────────────────────────────────────

let hoverShift = false

function onHover(event) {
  hoverShift = event.shiftKey
  if (tool.value === 'wall') hoverWorld.value = screenToWorld(event.clientX, event.clientY)
}

function beginPointerAction(action) {
  pointerAction = action
  window.addEventListener('pointermove', onPointerMove)
  window.addEventListener('pointerup', endPointerAction, { once: true })
}

function startPan(event, extra = {}) {
  panning.value = true
  beginPointerAction({ kind: 'pan', x: event.clientX, y: event.clientY, startX: event.clientX, startY: event.clientY, moved: false, ...extra })
}

function targetId(event) {
  const element = event.target.closest?.('.seating-item.is-interactive, .seating-wall-hit')
  return element?.dataset?.id ?? null
}

function onPointerDown(event) {
  if (event.target.closest('.seating-toolbar, .board-controls, .seating-view_tool-hint')) return
  // Mitteltaste verschiebt immer, auch über Elementen
  if (event.button === 1) {
    event.preventDefault()
    startPan(event, { middle: true })
    return
  }
  if (event.button !== 0) return
  const canEdit = Boolean(plan.value?.canEdit)
  const world = screenToWorld(event.clientX, event.clientY)

  if (tool.value === 'wall' && canEdit) {
    // Ziehen verschiebt die Ansicht, ein Klick setzt einen Punkt (in endPointerAction)
    startPan(event, { wallClick: true, shift: event.shiftKey })
    return
  }

  const handle = event.target.closest?.('[data-handle]')?.dataset?.handle
  if (handle && canEdit) {
    startHandle(handle, event, world)
    return
  }

  // Verschieben mit links: Hand-Werkzeug, gedrückte Leertaste, Finger (sonst käme man
  // auf Touchgeräten nicht mehr durch den Plan) und wer nur ansieht
  if (!canEdit || tool.value === 'pan' || spaceHeld.value || event.pointerType === 'touch') {
    startPan(event)
    return
  }

  const id = targetId(event)
  if (id) {
    if (event.shiftKey || event.ctrlKey || event.metaKey) {
      const next = new Set(selection.value)
      if (next.has(id)) next.delete(id)
      else next.add(id)
      selection.value = next
      return
    }
    const alreadySelected = selection.value.has(id)
    if (!alreadySelected) selection.value = new Set([id])
    startMove(world, alreadySelected ? id : null)
    return
  }

  // Leere Fläche: Auswahlkasten. Mit Umschalt/Strg kommt er zur Auswahl hinzu,
  // sonst ersetzt er sie (ein bloßer Klick hebt die Auswahl auf)
  const additive = event.shiftKey || event.ctrlKey || event.metaKey
  marquee.value = { x1: world.x, y1: world.y, x2: world.x, y2: world.y }
  beginPointerAction({ kind: 'marquee', base: additive ? new Set(selection.value) : new Set() })
  if (!additive) selection.value = new Set()
}

function startMove(world, clickedSelectedId) {
  const startItems = selectedItems.value.map(item => ({ item, x: item.x, y: item.y }))
  const startWalls = selectedWalls.value.map(wall => ({ wall, points: wall.points.map(p => [...p]) }))
  beginPointerAction({ kind: 'move', startWorld: world, startItems, startWalls, moved: false, clickedSelectedId })
}

function startHandle(handle, event, world) {
  if (handle === 'rotate' && handleItem.value) {
    const item = handleItem.value
    const center = itemCenter(item)
    beginPointerAction({ kind: 'rotate', item, center, startRotation: item.rotation, startAngle: angleTo(center, world), moved: false })
  } else if (handle.startsWith('v:') && handleWall.value) {
    beginPointerAction({ kind: 'vertex', wall: handleWall.value, index: Number(handle.slice(2)), moved: false })
  } else if (handleItem.value) {
    const item = handleItem.value
    beginPointerAction({
      kind: 'resize',
      item,
      handle,
      start: { x: item.x, y: item.y, width: item.width, height: item.height, rotation: item.rotation },
      startWorld: world,
      moved: false,
    })
  }
  event.preventDefault()
}

function angleTo(center, world) {
  return (Math.atan2(world.y - center.y, world.x - center.x) * 180) / Math.PI
}

function onPointerMove(event) {
  const action = pointerAction
  if (!action) return
  if (action.kind === 'pan') {
    const dx = event.clientX - action.x
    const dy = event.clientY - action.y
    action.x = event.clientX
    action.y = event.clientY
    if (Math.hypot(event.clientX - action.startX, event.clientY - action.startY) > MOVE_THRESHOLD) action.moved = true
    if (action.moved) offset.value = { x: offset.value.x + dx, y: offset.value.y + dy }
    return
  }

  const world = screenToWorld(event.clientX, event.clientY)
  if (action.kind === 'marquee') {
    marquee.value = { ...marquee.value, x2: world.x, y2: world.y }
    return
  }
  if (!action.moved) {
    if (action.startWorld && Math.hypot(world.x - action.startWorld.x, world.y - action.startWorld.y) * zoom.value < MOVE_THRESHOLD) return
    action.moved = true
    pushHistory()
  }

  if (action.kind === 'move') {
    applyMove(action, world, event.altKey)
  } else if (action.kind === 'resize') {
    applyResize(action, world, event.altKey)
    pendingIds.add(action.item.id)
  } else if (action.kind === 'rotate') {
    const rotation = normalizeAngle(action.startRotation + angleTo(action.center, world) - action.startAngle)
    action.item.rotation = event.altKey ? rotation : normalizeAngle(Math.round(rotation / ROTATION_STEP) * ROTATION_STEP)
    pendingIds.add(action.item.id)
  } else if (action.kind === 'vertex') {
    const point = event.altKey ? [world.x, world.y] : [snap(world.x), snap(world.y)]
    action.wall.points.splice(action.index, 1, point)
    pendingIds.add(action.wall.id)
  }
  saveState.value = 'pending'
}

/** Alles Ausgewählte verschieben; eingerastet wird die erste Ecke des ersten Elements */
function applyMove(action, world, free) {
  let dx = world.x - action.startWorld.x
  let dy = world.y - action.startWorld.y
  if (!free) {
    const anchor = action.startItems[0]
      ? { x: action.startItems[0].x, y: action.startItems[0].y }
      : action.startWalls[0] ? { x: action.startWalls[0].points[0][0], y: action.startWalls[0].points[0][1] } : null
    if (anchor) {
      dx = snap(anchor.x + dx) - anchor.x
      dy = snap(anchor.y + dy) - anchor.y
    }
  }
  action.startItems.forEach(({ item, x, y }) => {
    item.x = x + dx
    item.y = y + dy
    pendingIds.add(item.id)
  })
  action.startWalls.forEach(({ wall, points }) => {
    wall.points = points.map(([px, py]) => [px + dx, py + dy])
    pendingIds.add(wall.id)
  })
}

/**
 * Größe ändern — gerechnet im Eigensystem des (ggf. gedrehten) Elements, die
 * gegenüberliegende Ecke bleibt stehen (wie auf dem Whiteboard). Runde Sitze und
 * runde Tische bleiben rund.
 */
function applyResize(action, world, free) {
  const { start, item, handle } = action
  const local = rotateVector(world.x - action.startWorld.x, world.y - action.startWorld.y, -(start.rotation || 0))
  const signX = handle.includes('w') ? -1 : handle.includes('e') ? 1 : 0
  const signY = handle.includes('n') ? -1 : handle.includes('s') ? 1 : 0
  let width = start.width + signX * local.x
  let height = start.height + signY * local.y
  if (!free) {
    if (signX) width = snap(width)
    if (signY) height = snap(height)
  }
  width = signX ? clampSize(width) : start.width
  height = signY ? clampSize(height) : start.height
  if (item.shape === 'round') {
    const size = signX && signY ? Math.max(width, height) : signX ? width : height
    width = size
    height = size
  }
  // Festgehalten wird der Punkt gegenüber dem Griff (bei Kantengriffen die Mitte der Gegenkante)
  const startCenter = { x: start.x + start.width / 2, y: start.y + start.height / 2 }
  const before = rotateVector((-signX * start.width) / 2, (-signY * start.height) / 2, start.rotation || 0)
  const after = rotateVector((-signX * width) / 2, (-signY * height) / 2, start.rotation || 0)
  const centerX = startCenter.x + before.x - after.x
  const centerY = startCenter.y + before.y - after.y
  item.width = width
  item.height = height
  item.x = centerX - width / 2
  item.y = centerY - height / 2
}

function endPointerAction(event) {
  const action = pointerAction
  pointerAction = null
  panning.value = false
  window.removeEventListener('pointermove', onPointerMove)
  if (!action) return

  if (action.kind === 'pan') {
    if (action.wallClick && !action.moved) addWallPoint(screenToWorld(event.clientX, event.clientY), event.shiftKey)
    else if (!action.moved && !action.middle && !action.wallClick) selection.value = new Set()
    return
  }
  if (action.kind === 'marquee') {
    finishMarquee(action.base)
    return
  }
  if (action.kind === 'move' && !action.moved && action.clickedSelectedId) {
    // Klick (ohne Ziehen) auf ein Element einer Mehrfachauswahl: nur noch dieses
    selection.value = new Set([action.clickedSelectedId])
    return
  }
  if (action.moved) scheduleSave()
}

function finishMarquee(base) {
  const box = marquee.value
  marquee.value = null
  if (!box) return
  selection.value = new Set(base)
  const minX = Math.min(box.x1, box.x2)
  const maxX = Math.max(box.x1, box.x2)
  const minY = Math.min(box.y1, box.y2)
  const maxY = Math.max(box.y1, box.y2)
  if (maxX - minX < 2 && maxY - minY < 2) return
  const intersects = b => b.minX <= maxX && b.maxX >= minX && b.minY <= maxY && b.maxY >= minY
  const next = new Set(base)
  items.value.forEach(item => {
    if (item.type === 'image' && settings.value.lockImages) return
    if (intersects(itemBounds(item))) next.add(item.id)
  })
  walls.value.forEach(wall => { if (intersects(wallBounds(wall))) next.add(wall.id) })
  selection.value = next
}

// ── Wände ──────────────────────────────────────────────────────────────────

/** Punkt einrasten; mit Umschalt waagerecht/senkrecht zum vorigen Punkt */
function snapPoint(world, previous = null, straight = false) {
  let point = [snap(world.x), snap(world.y)]
  if (straight && previous) {
    const dx = Math.abs(point[0] - previous[0])
    const dy = Math.abs(point[1] - previous[1])
    point = dx >= dy ? [point[0], previous[1]] : [previous[0], point[1]]
  }
  return point
}

function addWallPoint(world, straight) {
  const draft = wallDraft.value
  const previous = draft?.points[draft.points.length - 1] ?? null
  const point = snapPoint(world, previous, straight)
  if (!draft) {
    wallDraft.value = { id: newItemId(), points: [point] }
    return
  }
  if (previous && previous[0] === point[0] && previous[1] === point[1]) return
  draft.points.push(point)
}

function finishWall() {
  const draft = wallDraft.value
  wallDraft.value = null
  if (!draft) return
  const points = draft.points.filter((p, i, all) => i === 0 || p[0] !== all[i - 1][0] || p[1] !== all[i - 1][1])
  if (points.length < 2) return
  pushHistory()
  walls.value = [...walls.value, { id: draft.id, points, thickness: wallThickness.value }]
  scheduleSave(draft.id)
}

function onDoubleClick() {
  if (tool.value === 'wall') finishWall()
}

function setTool(next) {
  if (tool.value === 'wall' && next !== 'wall') finishWall()
  tool.value = next
  hoverWorld.value = null
  if (next === 'wall') selection.value = new Set()
}

// ── Elemente ───────────────────────────────────────────────────────────────

function createFromPalette({ key, clientX, clientY }) {
  if (!plan.value?.canEdit || !viewport.value) return
  if (clientX !== undefined) {
    const rect = viewport.value.getBoundingClientRect()
    if (clientX < rect.left || clientX > rect.right || clientY < rect.top || clientY > rect.bottom) return
  }
  setTool('select')
  const center = clientX === undefined ? viewportCenterWorld() : screenToWorld(clientX, clientY)
  const item = createItem(key, center.x, center.y)
  if (item.type === 'seat') item.label = String(nextSeatNumber(items.value, ''))
  pushHistory()
  items.value = [...items.value, item]
  selection.value = new Set([item.id])
  scheduleSave(item.id)
}

function patchSelection(changes) {
  const target = selectedItems.value[0]
  if (!target) return
  pushHistory(`patch:${target.id}:${Object.keys(changes).join(',')}`)
  Object.assign(target, changes)
  scheduleSave(target.id)
}

function patchWalls(changes) {
  pushHistory(`walls:${Object.keys(changes).join(',')}`)
  selectedWalls.value.forEach(wall => {
    Object.assign(wall, changes)
    pendingIds.add(wall.id)
  })
  if (changes.thickness) wallThickness.value = changes.thickness
  scheduleSave()
}

/** Auswahl um ihre Mitte drehen */
function rotateSelection(degrees) {
  if (!selection.value.size) return
  pushHistory(`rotate:${[...selection.value].join(',')}`)
  if (selectedItems.value.length === 1 && !selectedWalls.value.length) {
    const item = selectedItems.value[0]
    item.rotation = normalizeAngle(item.rotation + degrees)
    scheduleSave(item.id)
    return
  }
  const bounds = contentBounds(selectedItems.value, selectedWalls.value)
  const center = { x: snap(bounds.centerX), y: snap(bounds.centerY) }
  const turn = (x, y) => {
    const p = rotateVector(x - center.x, y - center.y, degrees)
    return { x: center.x + p.x, y: center.y + p.y }
  }
  selectedItems.value.forEach(item => {
    const c = turn(item.x + item.width / 2, item.y + item.height / 2)
    item.x = c.x - item.width / 2
    item.y = c.y - item.height / 2
    item.rotation = normalizeAngle(item.rotation + degrees)
    pendingIds.add(item.id)
  })
  selectedWalls.value.forEach(wall => {
    wall.points = wall.points.map(([x, y]) => {
      const p = turn(x, y)
      return [p.x, p.y]
    })
    pendingIds.add(wall.id)
  })
  scheduleSave()
}

function copiesOf(sourceItems, sourceWalls, shift) {
  return {
    items: sourceItems.map(item => ({ ...item, id: newItemId(), x: item.x + shift, y: item.y + shift })),
    walls: sourceWalls.map(wall => ({ ...wall, id: newItemId(), points: wall.points.map(([x, y]) => [x + shift, y + shift]) })),
  }
}

function insertCopies(copy) {
  if (!copy.items.length && !copy.walls.length) return
  pushHistory()
  items.value = [...items.value, ...copy.items]
  walls.value = [...walls.value, ...copy.walls]
  ;[...copy.items, ...copy.walls].forEach(entry => pendingIds.add(entry.id))
  selection.value = new Set([...copy.items, ...copy.walls].map(entry => entry.id))
  scheduleSave()
}

function duplicateSelection() {
  insertCopies(copiesOf(selectedItems.value, selectedWalls.value, GRID * 2))
}

function copySelection() {
  if (!selection.value.size) return
  clipboard = {
    items: selectedItems.value.map(item => ({ ...item })),
    walls: selectedWalls.value.map(wall => ({ ...wall, points: wall.points.map(p => [...p]) })),
    pastes: 0,
  }
}

function pasteClipboard() {
  if (!clipboard) return
  clipboard.pastes += 1
  insertCopies(copiesOf(clipboard.items, clipboard.walls, GRID * 2 * clipboard.pastes))
}

function removeSelection() {
  if (!selection.value.size) return
  pushHistory()
  const ids = selection.value
  items.value = items.value.filter(item => !ids.has(item.id))
  walls.value = walls.value.filter(wall => !ids.has(wall.id))
  ids.forEach(markDeleted)
  selection.value = new Set()
  scheduleSave()
}

/**
 * Auswahl in der Stapelfolge verschieben. Grundriss-Bilder liegen immer unter
 * allem anderen (eigene Schicht beim Zeichnen) — sie werden nur untereinander
 * umsortiert, Sitze, Tische und Beschriftungen ebenso. Wände haben keine Reihenfolge.
 */
function arrangeSelection(action) {
  if (!selectedItems.value.length) return
  const ids = new Set(selectedItems.value.map(item => item.id))
  const next = reorderItems(items.value, ids, action, item => (item.type === 'image' ? 'image' : 'other'))
  if (!next) return
  pushHistory()
  items.value = next
  orderVersion += 1
  ids.forEach(id => pendingIds.add(id))
  scheduleSave()
}

function markDeleted(id) {
  pendingIds.delete(id)
  deletedIds.add(id)
}

function selectAll() {
  selection.value = new Set([
    ...items.value.filter(item => !(item.type === 'image' && settings.value.lockImages)).map(item => item.id),
    ...walls.value.map(wall => wall.id),
  ])
}

function nudge(dx, dy) {
  if (!selection.value.size) return
  pushHistory(`nudge:${[...selection.value].join(',')}`)
  selectedItems.value.forEach(item => {
    item.x += dx
    item.y += dy
    pendingIds.add(item.id)
  })
  selectedWalls.value.forEach(wall => {
    wall.points = wall.points.map(([x, y]) => [x + dx, y + dy])
    pendingIds.add(wall.id)
  })
  scheduleSave()
}

function toggleImageLock(force) {
  settings.value = { ...settings.value, lockImages: typeof force === 'boolean' ? force : !settings.value.lockImages }
  settingsDirty = true
  if (settings.value.lockImages) {
    const next = new Set(selection.value)
    imageItems.value.forEach(item => next.delete(item.id))
    selection.value = next
  }
  scheduleSave()
}

// ── Erzeugen ───────────────────────────────────────────────────────────────

function openGenerate(mode) {
  const first = selectedItems.value[0]
  generateModal.value?.open(mode, {
    row: first?.type === 'table' ? first.label : first?.row ?? '',
    shape: first?.shape,
  })
}

function applyGenerate(options) {
  if (options.mode === 'block') {
    const template = selectedItems.value.find(item => item.type === 'seat')
    if (!template) return
    pushHistory()
    const [first, ...rest] = generateSeatBlock(template, {
      rows: Math.max(1, Math.min(60, options.rows || 1)),
      perRow: Math.max(1, Math.min(100, options.perRow || 1)),
      gapX: options.gapX ?? 10,
      gapY: options.gapY ?? 30,
      startRow: options.startRow,
      startNumber: options.startNumber ?? 1,
      rightToLeft: options.rightToLeft,
    })
    Object.assign(template, first)
    items.value = [...items.value, ...rest]
    selection.value = new Set([template.id, ...rest.map(seat => seat.id)])
    ;[template, ...rest].forEach(seat => pendingIds.add(seat.id))
    scheduleSave()
    showNotice(`${rest.length + 1} Plätze angelegt.`)
  } else if (options.mode === 'table') {
    const table = selectedItems.value.find(item => item.type === 'table')
    if (!table) return
    pushHistory()
    if (options.replace) {
      const reach = { x: table.width / 2 + (options.gap ?? 8) + 60, y: table.height / 2 + (options.gap ?? 8) + 60 }
      const center = itemCenter(table)
      const near = items.value.filter(item => {
        if (item.type !== 'seat') return false
        const c = itemCenter(item)
        const local = rotateVector(c.x - center.x, c.y - center.y, -(table.rotation || 0))
        return Math.abs(local.x) <= reach.x && Math.abs(local.y) <= reach.y
      })
      near.forEach(seat => markDeleted(seat.id))
      const nearIds = new Set(near.map(seat => seat.id))
      items.value = items.value.filter(item => !nearIds.has(item.id))
    }
    const seats = generateTableSeats(table, {
      count: Math.max(1, Math.min(40, options.count || 1)),
      shape: options.shape,
      gap: options.gap ?? 8,
      row: options.row ?? table.label,
    })
    items.value = [...items.value, ...seats]
    seats.forEach(seat => pendingIds.add(seat.id))
    selection.value = new Set([table.id, ...seats.map(seat => seat.id)])
    scheduleSave()
  } else {
    const seats = selectedItems.value.filter(item => item.type === 'seat')
    pushHistory()
    renumberSeats(seats, {
      row: options.row?.trim() ? options.row.trim() : undefined,
      startNumber: options.startNumber ?? 1,
      rightToLeft: options.rightToLeft,
    })
    seats.forEach(seat => pendingIds.add(seat.id))
    scheduleSave()
  }
}

// ── Rückgängig ─────────────────────────────────────────────────────────────

function snapshot() {
  return JSON.stringify({ items: items.value, walls: walls.value })
}

/** Stand vor einer Änderung merken; gleiche `tag`s kurz hintereinander zählen als ein Schritt */
function pushHistory(tag = null) {
  const now = Date.now()
  if (tag && tag === lastHistoryTag && now - lastHistoryAt < 1200) {
    lastHistoryAt = now
    return
  }
  lastHistoryTag = tag
  lastHistoryAt = now
  history.push(snapshot())
  if (history.length > HISTORY_LIMIT) history.shift()
  future.length = 0
}

function restore(state) {
  const parsed = JSON.parse(state)
  const before = new Set([...items.value, ...walls.value].map(entry => entry.id))
  items.value = parsed.items.map(normalizeItem)
  walls.value = parsed.walls.map(normalizeWall)
  const after = new Set([...items.value, ...walls.value].map(entry => entry.id))
  after.forEach(id => { pendingIds.add(id); deletedIds.delete(id) })
  before.forEach(id => { if (!after.has(id)) markDeleted(id) })
  selection.value = new Set([...selection.value].filter(id => after.has(id)))
  // Der alte Stand kann auch eine andere Stapelfolge haben
  orderVersion += 1
  lastHistoryTag = null
  scheduleSave()
}

function undo() {
  if (!history.length) return
  future.push(snapshot())
  restore(history.pop())
}

function redo() {
  if (!future.length) return
  history.push(snapshot())
  restore(future.pop())
}

// ── Tastatur ───────────────────────────────────────────────────────────────

// Fenster verloren, während die Leertaste gedrückt war: keyup kommt dann nie an
function onWindowBlur() {
  spaceHeld.value = false
}

function onKeyup(event) {
  if (event.key === ' ') spaceHeld.value = false
}

function onKeydown(event) {
  if (!plan.value?.canEdit) return
  const tag = document.activeElement?.tagName
  if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || tag === 'BUTTON') {
    if (event.key === ' ') return
  }
  if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return
  if (document.querySelector('dialog[open]')) return
  const mod = event.ctrlKey || event.metaKey
  const key = event.key.toLowerCase()

  if (event.key === ' ') {
    event.preventDefault()
    spaceHeld.value = true
    return
  }

  if (tool.value === 'wall') {
    if (event.key === 'Enter') { event.preventDefault(); finishWall() }
    if (event.key === 'Escape') {
      event.preventDefault()
      if (wallDraft.value) finishWall()
      else setTool('select')
    }
    return
  }
  if (mod && key === 'z') { event.preventDefault(); event.shiftKey ? redo() : undo(); return }
  if (mod && key === 'y') { event.preventDefault(); redo(); return }
  if (mod && key === 'a') { event.preventDefault(); selectAll(); return }
  if (mod && key === 'c') { copySelection(); return }
  if (mod && key === 'v' && clipboard) { event.preventDefault(); pasteClipboard(); return }
  if (mod && key === 'd') { event.preventDefault(); duplicateSelection(); return }
  if (zOrderShortcut(event)) { event.preventDefault(); arrangeSelection(zOrderShortcut(event)); return }
  if (!mod && key === 'w') { setTool('wall'); return }
  if (!mod && key === 'h') { setTool('pan'); return }
  if (!mod && key === 'v') { setTool('select'); return }
  if (event.key === 'Escape') {
    if (tool.value === 'pan') setTool('select')
    else selection.value = new Set()
    return
  }
  if (!selection.value.size) return
  if (event.key === 'Delete' || event.key === 'Backspace') { event.preventDefault(); removeSelection(); return }
  if (!mod && key === 'r') { event.preventDefault(); rotateSelection(event.shiftKey ? -ROTATION_STEP : ROTATION_STEP); return }
  const step = event.shiftKey ? GRID * 5 : event.altKey ? 1 : GRID
  const arrows = { ArrowLeft: [-step, 0], ArrowRight: [step, 0], ArrowUp: [0, -step], ArrowDown: [0, step] }
  if (arrows[event.key]) {
    event.preventDefault()
    nudge(...arrows[event.key])
  }
}

// ── Bilder ─────────────────────────────────────────────────────────────────

function imageUrlFor(item) {
  return localImageUrls.get(item.id) ?? boardImages.value[item.imageId]?.url ?? null
}

function showNotice(message) {
  notice.value = message
  clearTimeout(noticeTimer)
  noticeTimer = setTimeout(() => { notice.value = '' }, NOTICE_MS)
}

function requestImage() {
  if (!imageStorage.value?.configured) {
    storageModal.value?.open()
    return
  }
  fileInput.value?.click()
}

function onFilesChosen(event) {
  const files = imageFilesFrom(event.target)
  event.target.value = ''
  addImages(files, viewportCenterWorld())
}

function onStorageConfigured() {
  imageStorage.value = { ...imageStorage.value, configured: true }
  showNotice('Bunny-Speicher verknüpft — jetzt kannst du einen Grundriss einfügen.')
}

async function addImages(files, center) {
  if (!plan.value?.canEdit || !files.length) return
  if (!imageStorage.value?.configured) {
    storageModal.value?.open()
    return
  }
  await Promise.all(files.map((file, index) => addImage(file, { x: center.x + index * GRID * 4, y: center.y + index * GRID * 4 })))
}

async function addImage(file, center) {
  let prepared
  try {
    prepared = await prepareBoardImage(file)
  } catch (e) {
    showNotice(`${file.name}: ${e.message}`)
    return
  }
  const item = createImageItem(center.x, center.y, prepared.width, prepared.height)
  localImageUrls.set(item.id, URL.createObjectURL(prepared.blob))
  uploadingIds.value = new Set([...uploadingIds.value, item.id])
  pendingIds.add(item.id)
  // Bilder liegen immer unter allem anderen
  items.value = [item, ...items.value]
  selection.value = new Set([item.id])

  const form = new FormData()
  form.append('file', prepared.blob, `grundriss.${prepared.blob.type.split('/')[1] || 'jpg'}`)
  let result
  try {
    result = await apiPostForm(`/maps/boardimage/${plan.value.id}`, form)
  } catch (e) {
    result = { success: false, error: e.message }
  }
  const nextUploading = new Set(uploadingIds.value)
  nextUploading.delete(item.id)
  uploadingIds.value = nextUploading

  const current = itemsById.value.get(item.id)
  if (!result?.success || !current) {
    const url = localImageUrls.get(item.id)
    if (url) URL.revokeObjectURL(url)
    localImageUrls.delete(item.id)
    pendingIds.delete(item.id)
    items.value = items.value.filter(entry => entry.id !== item.id)
    if (result?.needsStorage) {
      imageStorage.value = { ...imageStorage.value, configured: false }
      storageModal.value?.open()
    } else if (!result?.success) {
      showNotice(`Bild konnte nicht hochgeladen werden: ${result?.error || 'unbekannter Fehler'}`)
    }
    return
  }
  boardImages.value = { ...boardImages.value, [result.data.image.id]: result.data.image }
  current.imageId = result.data.image.id
  scheduleSave(current.id)
}

async function refreshImages() {
  if (!plan.value || Date.now() - imagesRefreshedAt < IMAGE_REFRESH_MS) return
  imagesRefreshedAt = Date.now()
  try {
    const result = await apiGet(`/maps/boardimages/${plan.value.id}`, false)
    if (result?.images) boardImages.value = { ...boardImages.value, ...result.images }
    if (result?.storage) imageStorage.value = result.storage
  } catch {
    // Beim nächsten Fehler erneut
  }
}

function onDragOver(event) {
  if (!plan.value?.canEdit || !isFileDrag(event)) return
  event.preventDefault()
  event.dataTransfer.dropEffect = 'copy'
  fileOver.value = true
}

function onDragLeave(event) {
  if (!viewport.value?.contains(event.relatedTarget)) fileOver.value = false
}

function onDrop(event) {
  if (!plan.value?.canEdit || !isFileDrag(event)) return
  event.preventDefault()
  fileOver.value = false
  const files = imageFilesFrom(event.dataTransfer)
  if (!files.length) {
    showNotice('Nur Bilder lassen sich auf den Plan ziehen.')
    return
  }
  addImages(files, screenToWorld(event.clientX, event.clientY))
}

function onPaste(event) {
  if (!plan.value?.canEdit) return
  const tag = document.activeElement?.tagName
  if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return
  const files = imageFilesFrom(event.clipboardData)
  if (!files.length) return
  event.preventDefault()
  addImages(files, viewportCenterWorld())
}

// ── Laden & Speichern ──────────────────────────────────────────────────────

function scheduleSave(changedId = null) {
  if (!plan.value?.canEdit) return
  if (changedId) pendingIds.add(changedId)
  saveState.value = 'pending'
  clearTimeout(saveTimer)
  saveTimer = setTimeout(savePlan, 700)
}

function isUnsaved(item) {
  return uploadingIds.value.has(item.id)
}

function postPlan() {
  return apiPost(`/maps/saveseating/${plan.value.id}`, {
    title: title.value,
    items: items.value.filter(item => !isUnsaved(item)),
    walls: walls.value,
    settings: settings.value,
    version,
  })
}

async function savePlan() {
  clearTimeout(saveTimer)
  saveTimer = null
  if (!plan.value?.canEdit) return
  if (saveState.value === 'saving') {
    saveQueued = true
    return
  }
  saveState.value = 'saving'
  const sentOrderVersion = orderVersion
  try {
    let result = await postPlan()
    if (result?.conflict) {
      applyRemote(result)
      result = await postPlan()
    }
    if (!result?.success) throw new Error(result?.error || 'Sitzplan konnte nicht gespeichert werden.')
    version = Number(result.data?.version ?? version)
    savedOrderVersion = sentOrderVersion
    pendingIds.clear()
    deletedIds.clear()
    items.value.forEach(item => { if (isUnsaved(item)) pendingIds.add(item.id) })
    titleDirty = false
    settingsDirty = false
    saveState.value = 'idle'
    saveError.value = ''
    const orphaned = result.data?.orphanedSeats ?? []
    if (orphaned.length && orphaned.length !== lastOrphanCount) {
      showNotice(`Achtung: Für ${orphaned.length === 1 ? 'einen gelöschten Platz' : `${orphaned.length} gelöschte Plätze`} gibt es Buchungen (${orphaned.slice(0, 3).join(', ')}${orphaned.length > 3 ? ' …' : ''}). Mit Strg+Z holst du sie zurück.`)
    }
    lastOrphanCount = orphaned.length
    clearCacheForEndpoint('/maps').catch(() => {})
  } catch (e) {
    saveState.value = 'error'
    saveError.value = e.message
  } finally {
    if (saveQueued) {
      saveQueued = false
      savePlan()
    }
  }
}

function onTitleInput() {
  titleDirty = true
  scheduleSave()
}

/** Stand eines anderen Speicherns einmischen (pro Element, wie auf dem Whiteboard) */
function applyRemote(payload) {
  version = Number(payload.version ?? version)
  if (payload.images) boardImages.value = { ...boardImages.value, ...payload.images }
  if (Array.isArray(payload.items)) {
    items.value = mergeCollection(items.value, payload.items.map(normalizeItem), pendingIds, deletedIds, orderVersion !== savedOrderVersion)
  }
  if (Array.isArray(payload.walls)) walls.value = mergeCollection(walls.value, payload.walls.map(normalizeWall), pendingIds, deletedIds)
  if (!settingsDirty && payload.settings) settings.value = { ...settings.value, ...payload.settings }
  if (!titleDirty && typeof payload.title === 'string') title.value = payload.title
  const known = new Set([...items.value, ...walls.value].map(entry => entry.id))
  selection.value = new Set([...selection.value].filter(id => known.has(id)))
}

// Kopie angelegt: erst eigene Änderungen sichern, dann die Kopie öffnen
async function onCopied({ seatingId, droppedImages }) {
  if (saveTimer !== null) await savePlan()
  router.push({ name: 'SeatingPlan', params: { id: seatingId }, query: droppedImages ? { droppedImages } : {} })
}

async function loadPlan() {
  loading.value = true
  error.value = null
  try {
    const result = await apiGet(`/maps/view/${props.mapId ?? route.params.id}`, false)
    if (!result?.map) throw new Error(result?.error || 'Sitzplan nicht gefunden.')
    if (result.map.type !== 'seating') throw new Error('Das angeforderte Element ist kein Sitzplan.')
    serverCanEdit = !!result.map.canEdit
    plan.value = { ...result.map, canEdit: serverCanEdit && props.editable }
    title.value = result.map.title || ''
    version = Number(result.map.boardVersion ?? 0)
    items.value = (result.map.seatingItems || []).map(normalizeItem)
    walls.value = (result.map.seatingWalls || []).map(normalizeWall)
    settings.value = { lockImages: false, ...(result.map.seatingSettings || {}) }
    boardImages.value = result.map.boardImages || {}
    imageStorage.value = result.map.imageStorage || null
    if (!props.embedded) usePageHeaderStore().setHeader('Sitzplan', result.map.event?.Title ?? 'Vorlage')
    // Frisch kopiert, aber Grundriss-Bilder fehlen (kein Bunny-Speicher im Ziel)
    const dropped = Number(route.query.droppedImages ?? 0)
    if (dropped) {
      showNotice(dropped === 1
        ? 'Das Grundriss-Bild konnte nicht mitkopiert werden — für diese Organisation ist kein Bunny-Speicher eingerichtet.'
        : `${dropped} Grundriss-Bilder konnten nicht mitkopiert werden — für diese Organisation ist kein Bunny-Speicher eingerichtet.`)
      router.replace({ query: {} })
    }
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
    requestAnimationFrame(fitToContent)
  }
}

watch([saveState, saveError], ([state, message]) => emit('save-state', { state, error: message }), { immediate: true })

watch(() => props.editable, editable => {
  if (!plan.value) return
  if (!editable) {
    if (saveTimer !== null) savePlan()
    selection.value = new Set()
    tool.value = 'select'
  }
  plan.value.canEdit = serverCanEdit && editable
})

onMounted(() => {
  document.addEventListener('keydown', onKeydown)
  document.addEventListener('keyup', onKeyup)
  window.addEventListener('blur', onWindowBlur)
  document.addEventListener('paste', onPaste)
  loadPlan()
})

onUnmounted(() => {
  if (saveTimer !== null) savePlan()
  document.removeEventListener('keydown', onKeydown)
  document.removeEventListener('keyup', onKeyup)
  window.removeEventListener('blur', onWindowBlur)
  document.removeEventListener('paste', onPaste)
  window.removeEventListener('pointermove', onPointerMove)
  window.removeEventListener('pointerup', endPointerAction)
  clearTimeout(noticeTimer)
  localImageUrls.forEach(url => URL.revokeObjectURL(url))
})
</script>
