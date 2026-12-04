<template>
  <div class="section section--BoardView">
    <!-- Kein eigener Zurück-Knopf: dafür gibt es den app-weiten in der Kopfzeile -->
    <div class="board-view_toolbar">
      <label class="board-view_title">
        <span class="sr-only">Board-Titel</span>
        <input v-if="board?.canEdit" v-model="title" maxlength="255" @input="onTitleInput" />
        <strong v-else>{{ title }}</strong>
      </label>
      <div class="board-view_actions">
        <BoardPresenceBar
          :people="presence"
          :cursors-visible="showCursors"
          @toggle-cursors="toggleCursors"
        />
        <AppButton
          v-if="board?.canEdit"
          class="board-view_add"
          variant="primary"
          @click="createFromSidebar({ type: DEFAULT_TYPE })"
        >+ Karte</AppButton>
      </div>
    </div>

    <div v-if="loading" class="board-view_message">Lade Board…</div>
    <div v-else-if="error" class="board-view_message board-view_message--error">
      <p>{{ error }}</p>
      <AppButton to="/map" variant="primary">Zur Übersicht</AppButton>
    </div>
    <template v-else>
      <BoardSidebar v-if="board?.canEdit" @create="createFromSidebar" />
      <div
        ref="viewport"
        class="board-viewport"
        :class="{ 'is-editable': board?.canEdit, 'is-panning': panning, 'is-connecting': Boolean(connectDraft) }"
        :style="gridStyle"
        aria-label="Whiteboard. Mit Ziehen oder Scrollen navigieren."
        @pointerdown="startPan"
        @pointermove="trackCursor"
        @pointerleave="clearCursor"
        @wheel="onWheel"
      >
        <div class="board-stage" :style="stageStyle">
          <BoardConnections
            :connections="connections"
            :items-by-id="itemsById"
            :selected-id="selectedConnection?.id ?? null"
            :can-edit="Boolean(board?.canEdit)"
            :zoom="zoom"
            @select="selectConnection"
            @segment="startSegmentDrag"
          />
          <BoardItem
            v-for="item in items"
            :key="item.id"
            :item="item"
            :selected="item.id === selectedItem?.id"
            :editing="item.id === editingId"
            :can-edit="Boolean(board?.canEdit)"
            :zoom="zoom"
            :connect-target="item.id === connectDraft?.targetId"
            @select="selectItem(item.id)"
            @drag="startMove(item, $event)"
            @resize="startResize(item, $event)"
            @rotate="startRotate(item, $event)"
            @connect="startConnect(item, $event)"
            @edit-start="startEditing(item)"
            @edit-end="stopEditing"
            @text="onText(item, $event)"
          />
        </div>
        <svg v-if="connectDraft" class="board-connect-preview" aria-hidden="true">
          <path :d="connectPreviewPath" />
        </svg>
        <BoardCursors v-if="showCursors" :cursors="remoteCursors" :offset="offset" :zoom="zoom" />
        <BoardViewControls
          :state="saveState"
          :error-message="saveError"
          :zoom="zoom"
          :can-edit="Boolean(board?.canEdit)"
          @zoom="changeZoom"
          @fit="fitToContent"
        />
        <BoardItemToolbar
          v-if="toolbar"
          :item="toolbar.model"
          :kind="toolbar.kind"
          :position="toolbarStyle"
          @update="patchTarget($event)"
          @duplicate="duplicateItem(toolbar.model)"
          @reset-routing="patchTarget({ offset: null, offsetAxis: null })"
          @delete="removeSelection"
        />
      </div>
    </template>
  </div>
</template>

<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { useRoute } from 'vue-router'
import { usePageHeaderStore } from '@stores/pageHeader'
import { apiGet, apiPost } from '@utils/api'
import AppButton from '@components/ui/AppButton.vue'
import BoardConnections from '@components/board/BoardConnections.vue'
import BoardCursors from '@components/board/BoardCursors.vue'
import BoardPresenceBar from '@components/board/BoardPresenceBar.vue'
import BoardItem from '@components/board/BoardItem.vue'
import BoardItemToolbar from '@components/board/BoardItemToolbar.vue'
import BoardSidebar from '@components/board/BoardSidebar.vue'
import BoardViewControls from '@components/board/BoardViewControls.vue'
import { mergeCollection } from '@utils/boardSync'
import {
  GRID,
  DEFAULT_TYPE,
  clampSize,
  createItem,
  itemBounds,
  newItemId,
  normalizeAngle,
  normalizeItem,
  rotateVector,
  snapToGrid,
} from '@utils/boardItems'
import {
  anchorPoint,
  connectionGeometry,
  connectionStyle,
  createConnection,
  nearestSide,
  normalizeConnection,
} from '@utils/boardConnections'

// Drehen rastet wie Verschieben und Größenändern ein: 24 Stufen à 15°, darunter
// alle geraden Winkel (45°, 90°, …). Alt dreht stufenlos.
const ROTATION_STEP = 15
const DEFAULT_ORIGIN = 4000 // Mittelpunkt leerer Boards (historisch, hält alte Boards zentriert)
// Unten verdecken Menüband und die Leiste unten rechts die Zeichenfläche — beim
// Zentrieren und Einpassen wird dieser Streifen deshalb nicht mitgerechnet
const BOTTOM_INSET = 96
const FIT_PADDING = 56
const CONNECTION_STYLE_KEY = 'toteam_board_connection'
const CURSORS_KEY = 'toteam_board_cursors'
// Abfrage-Takt: dicht, solange jemand mit dem Zeiger auf dem Board ist, sonst
// gemächlich. Im Hintergrund wird gar nicht abgefragt.
const SYNC_ACTIVE_MS = 700
const SYNC_IDLE_MS = 2500

const route = useRoute()
usePageHeaderStore().setHeader('Whiteboard', '')

const viewport = ref(null)
const board = ref(null)
const title = ref('')
const items = ref([])
const connections = ref([])
// { kind: 'item' | 'connection', id } — Elemente und Verbindungen teilen sich die Auswahl
const selection = ref(null)
const editingId = ref(null)
// Gerade gezogene, noch nicht bestehende Verbindung
const connectDraft = ref(null)
const lastConnectionStyle = ref(null)

// ── Gemeinsames Arbeiten ───────────────────────────────────────────────────
const presence = ref([])
const showCursors = ref(true)
const boardVersion = ref(0)
// IDs, die lokal seit dem letzten erfolgreichen Speichern angefasst bzw.
// gelöscht wurden — sie gewinnen beim Zusammenführen gegen den Serverstand
const pendingIds = new Set()
const deletedIds = new Set()
let titleDirty = false
let cursorWorld = null
let syncTimer = null
let syncing = false
const loading = ref(true)
const error = ref(null)
// idle | pending | saving | error — Anzeige in BoardViewControls
const saveState = ref('idle')
const saveError = ref('')
const zoom = ref(1)
const offset = ref({ x: 0, y: 0 })
const panning = ref(false)

let pointerAction = null
let saveTimer = null
let saveQueued = false

const stageStyle = computed(() => ({
  transform: `translate(${offset.value.x}px, ${offset.value.y}px) scale(${zoom.value})`,
}))

// Das Punktraster liegt als Hintergrundmuster auf der Zeichenfläche und muss
// deshalb von Hand mitgeführt werden: Ursprung = Verschiebung der Bühne,
// Abstand = Rasterweite mal Zoom. So liegen die Punkte immer auf denselben
// Weltkoordinaten, auf die Verschieben und Größenändern einrasten.
const gridStyle = computed(() => ({
  backgroundSize: `${GRID * zoom.value}px ${GRID * zoom.value}px`,
  backgroundPosition: `${offset.value.x}px ${offset.value.y}px`,
}))

const itemsById = computed(() => Object.fromEntries(items.value.map(item => [item.id, item])))

const remoteCursors = computed(() =>
  presence.value
    .filter(person => person.cursor)
    .map(person => ({ memberId: person.memberId, name: person.name, ...person.cursor }))
)

const selectedItem = computed(() =>
  selection.value?.kind === 'item' ? items.value.find(item => item.id === selection.value.id) ?? null : null
)
const selectedConnection = computed(() =>
  selection.value?.kind === 'connection'
    ? connections.value.find(connection => connection.id === selection.value.id) ?? null
    : null
)

// Beim Schreiben würde die Werkzeugleiste nur im Weg stehen
const toolbar = computed(() => {
  if (!board.value?.canEdit || editingId.value) return null
  if (selectedItem.value) return { kind: 'item', model: selectedItem.value }
  if (selectedConnection.value) return { kind: 'connection', model: selectedConnection.value }
  return null
})

const toolbarStyle = computed(() => {
  const target = toolbar.value
  if (!target) return null
  let centerX
  let top
  let bottom
  if (target.kind === 'item') {
    const bounds = itemBounds(target.model)
    centerX = bounds.centerX
    top = bounds.y
    bottom = bounds.y + bounds.height
  } else {
    const geometry = connectionGeometryOf(target.model)
    if (!geometry) return null
    centerX = geometry.midpoint.x
    top = geometry.midpoint.y
    bottom = geometry.midpoint.y
  }
  const screenTop = offset.value.y + top * zoom.value
  // Zu dicht am oberen Rand: Leiste unter das Ziel klappen
  const below = screenTop < 76
  return {
    left: `${offset.value.x + centerX * zoom.value}px`,
    top: `${below ? offset.value.y + bottom * zoom.value + 14 : screenTop - 14}px`,
    transform: `translate(-50%, ${below ? '0' : '-100%'})`,
  }
})

function connectionGeometryOf(connection) {
  const from = itemsById.value[connection.fromId]
  const to = itemsById.value[connection.toId]
  if (!from || !to) return null
  return connectionGeometry(connection, from, to)
}

/**
 * Zuletzt benutzte Einstellungen einer Verbindung. Eine neue übernimmt sie,
 * damit man Farbe, Linienart, Form und Pfeile nicht jedes Mal neu setzt; pro
 * Gerät gemerkt, weil es eine Vorliebe ist und keine Eigenschaft des Boards.
 */
function readConnectionStyle() {
  try {
    const stored = localStorage.getItem(CONNECTION_STYLE_KEY)
    if (stored) return connectionStyle(JSON.parse(stored))
  } catch {
    // Kein oder kaputter Speicher — dann eben die Vorgaben
  }
  return connectionStyle({})
}

function rememberConnectionStyle(connection) {
  lastConnectionStyle.value = connectionStyle(connection)
  try {
    localStorage.setItem(CONNECTION_STYLE_KEY, JSON.stringify(lastConnectionStyle.value))
  } catch {
    // Gilt dann nur für diese Sitzung
  }
}

const connectPreviewPath = computed(() => {
  const draft = connectDraft.value
  if (!draft) return ''
  const start = worldToScreen(draft.anchor)
  const end = worldToScreen(draft.pointer)
  return `M ${start.x} ${start.y} L ${end.x} ${end.y}`
})

// ── Ansicht ────────────────────────────────────────────────────────────────

function clampZoom(value) {
  return Math.max(0.2, Math.min(2.5, value))
}

function screenToWorld(clientX, clientY) {
  const rect = viewport.value.getBoundingClientRect()
  return {
    x: (clientX - rect.left - offset.value.x) / zoom.value,
    y: (clientY - rect.top - offset.value.y) / zoom.value,
  }
}

function worldToScreen(point) {
  return { x: offset.value.x + point.x * zoom.value, y: offset.value.y + point.y * zoom.value }
}

/** Sichtbarer Teil der Zeichenfläche — ohne den Streifen hinter dem Menüband. */
function visibleRect() {
  const rect = viewport.value?.getBoundingClientRect()
  if (!rect) return null
  return { width: rect.width, height: Math.max(rect.height - BOTTOM_INSET, 120) }
}

function viewportCenterWorld() {
  const view = visibleRect()
  if (!view) return { x: DEFAULT_ORIGIN, y: DEFAULT_ORIGIN }
  return {
    x: (view.width / 2 - offset.value.x) / zoom.value,
    y: (view.height / 2 - offset.value.y) / zoom.value,
  }
}

/** Umgebendes Rechteck aller Elemente und Verbindungen in Weltkoordinaten. */
function contentBounds() {
  const points = []
  items.value.forEach(item => {
    const bounds = itemBounds(item)
    points.push({ x: bounds.x, y: bounds.y }, { x: bounds.x + bounds.width, y: bounds.y + bounds.height })
  })
  connections.value.forEach(connection => {
    const geometry = connectionGeometryOf(connection)
    if (geometry) points.push(...geometry.points)
  })
  if (!points.length) return null
  const xs = points.map(point => point.x)
  const ys = points.map(point => point.y)
  const [minX, minY] = [Math.min(...xs), Math.min(...ys)]
  const [maxX, maxY] = [Math.max(...xs), Math.max(...ys)]
  return {
    width: maxX - minX,
    height: maxY - minY,
    centerX: (minX + maxX) / 2,
    centerY: (minY + maxY) / 2,
  }
}

function centerOn(centerX, centerY) {
  const view = visibleRect()
  if (!view) return
  offset.value = {
    x: view.width / 2 - centerX * zoom.value,
    y: view.height / 2 - centerY * zoom.value,
  }
}

/** Zentriert auf den Inhalt — bei leeren Boards auf den Standard-Ursprung. */
function centerBoard() {
  const bounds = contentBounds()
  centerOn(bounds?.centerX ?? DEFAULT_ORIGIN, bounds?.centerY ?? DEFAULT_ORIGIN)
}

/** Herauszoomen, bis alles ins Bild passt. Vergrößert wird dabei nie über 100%. */
function fitToContent() {
  const view = visibleRect()
  if (!view) return
  const bounds = contentBounds()
  if (!bounds) {
    zoom.value = 1
    centerBoard()
    return
  }
  zoom.value = clampZoom(
    Math.min(
      (view.width - FIT_PADDING * 2) / Math.max(bounds.width, 1),
      (view.height - FIT_PADDING * 2) / Math.max(bounds.height, 1),
      1
    )
  )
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
  if (!view) return
  zoomAt(view.width / 2, view.height / 2, factor)
}

function onWheel(event) {
  if (event.target.closest('.board-item_input')) return
  event.preventDefault()
  if (event.ctrlKey || event.metaKey) {
    const rect = viewport.value.getBoundingClientRect()
    zoomAt(event.clientX - rect.left, event.clientY - rect.top, event.deltaY < 0 ? 1.08 : 0.92)
    return
  }
  offset.value = { x: offset.value.x - event.deltaX, y: offset.value.y - event.deltaY }
}

// ── Zeigeraktionen ─────────────────────────────────────────────────────────

function beginPointerAction(action) {
  pointerAction = action
  window.addEventListener('pointermove', onPointerMove)
  window.addEventListener('pointerup', endPointerAction, { once: true })
}

function startPan(event) {
  if (event.button !== 0) return
  stopEditing()
  panning.value = true
  beginPointerAction({ kind: 'pan', x: event.clientX, y: event.clientY, moved: false })
}

/** Bearbeitetes Element nach vorn holen — die Reihenfolge im Array ist die Stapelfolge. */
function bringToFront(item) {
  if (items.value[items.value.length - 1] === item) return
  items.value = [...items.value.filter(entry => entry !== item), item]
}

function startMove(item, event) {
  if (!board.value?.canEdit) return
  bringToFront(item)
  beginPointerAction({
    kind: 'move',
    item,
    start: { x: item.x, y: item.y },
    startWorld: screenToWorld(event.clientX, event.clientY),
  })
}

function startResize(item, { handle, event }) {
  if (!board.value?.canEdit) return
  bringToFront(item)
  beginPointerAction({
    kind: 'resize',
    item,
    handle,
    start: { x: item.x, y: item.y, width: item.width, height: item.height, rotation: item.rotation },
    startWorld: screenToWorld(event.clientX, event.clientY),
  })
}

function startRotate(item, event) {
  if (!board.value?.canEdit) return
  bringToFront(item)
  const center = { x: item.x + item.width / 2, y: item.y + item.height / 2 }
  const world = screenToWorld(event.clientX, event.clientY)
  beginPointerAction({
    kind: 'rotate',
    item,
    center,
    startRotation: item.rotation,
    startAngle: pointerAngle(center, world),
  })
}

function startConnect(item, { side, event }) {
  if (!board.value?.canEdit) return
  const anchor = anchorPoint(item, side)
  connectDraft.value = { fromId: item.id, fromSide: side, anchor, pointer: anchor, targetId: null }
  beginPointerAction({ kind: 'connect' })
  event.preventDefault()
}

/** Einen Zwischenabschnitt einer eckigen Verbindung seitlich verschieben. */
function startSegmentDrag({ connection, segment, event }) {
  if (!board.value?.canEdit) return
  beginPointerAction({ kind: 'segment', connection, axis: segment.axis })
  event.preventDefault()
}

function trackCursor(event) {
  if (!viewport.value) return
  cursorWorld = screenToWorld(event.clientX, event.clientY)
}

function clearCursor() {
  cursorWorld = null
}

function toggleCursors() {
  showCursors.value = !showCursors.value
  try {
    localStorage.setItem(CURSORS_KEY, showCursors.value ? 'on' : 'off')
  } catch {
    // Gilt dann nur für diese Sitzung
  }
}

function pointerAngle(center, world) {
  return (Math.atan2(world.y - center.y, world.x - center.x) * 180) / Math.PI
}

/** Element unter dem Zeiger — trifft dank der Trefferprüfung nur die sichtbare Form. */
function itemIdAt(clientX, clientY) {
  return document.elementFromPoint(clientX, clientY)?.closest?.('.board-item')?.dataset?.itemId ?? null
}

function onPointerMove(event) {
  if (!pointerAction) return
  if (pointerAction.kind === 'pan') {
    const dx = event.clientX - pointerAction.x
    const dy = event.clientY - pointerAction.y
    pointerAction.x = event.clientX
    pointerAction.y = event.clientY
    if (dx !== 0 || dy !== 0) pointerAction.moved = true
    offset.value = { x: offset.value.x + dx, y: offset.value.y + dy }
    return
  }

  const world = screenToWorld(event.clientX, event.clientY)
  if (pointerAction.kind === 'connect') {
    const hit = itemIdAt(event.clientX, event.clientY)
    connectDraft.value = {
      ...connectDraft.value,
      pointer: world,
      targetId: hit && hit !== connectDraft.value.fromId ? hit : null,
    }
    return
  }

  if (pointerAction.kind === 'segment') {
    const value = pointerAction.axis === 'x' ? world.x : world.y
    pointerAction.connection.offset = event.altKey ? value : snapToGrid(value)
    pointerAction.connection.offsetAxis = pointerAction.axis
    scheduleSave(pointerAction.connection.id)
    return
  }

  if (pointerAction.kind === 'move') {
    // Wie beim Größenändern aufs Punktraster einrasten, Alt setzt frei
    const nextX = pointerAction.start.x + (world.x - pointerAction.startWorld.x)
    const nextY = pointerAction.start.y + (world.y - pointerAction.startWorld.y)
    pointerAction.item.x = event.altKey ? nextX : snapToGrid(nextX)
    pointerAction.item.y = event.altKey ? nextY : snapToGrid(nextY)
  } else if (pointerAction.kind === 'resize') {
    applyResize(pointerAction, world, event.altKey)
  } else if (pointerAction.kind === 'rotate') {
    applyRotation(pointerAction, world, event.altKey)
  }
  scheduleSave(pointerAction.item?.id)
}

/**
 * Größe ändern — auch für gedrehte Elemente.
 *
 * Gerechnet wird im Eigensystem des Elements: die Zeigerbewegung wird um die
 * Drehung zurückgedreht, dann wachsen Breite/Höhe entlang der Griffrichtung.
 * Die gegenüberliegende Ecke (bzw. Kante) bleibt dabei im Raum stehen, deshalb
 * wird der Mittelpunkt am Ende aus ihr zurückgerechnet.
 *
 * Einrasten: Ohne Drehung rasten die bewegten Kanten direkt auf die Punkte des
 * Hintergrundrasters, mit Drehung (wo "waagerecht" nicht mehr waagerecht ist)
 * rastet stattdessen die Kantenlänge auf Rastervielfache. Alt hält frei.
 */
function applyResize(action, world, freeResize) {
  const start = action.start
  const rotation = start.rotation || 0
  const dxWorld = world.x - action.startWorld.x
  const dyWorld = world.y - action.startWorld.y
  // Bewegung in das (ungedrehte) Eigensystem des Elements drehen
  const local = rotateVector(dxWorld, dyWorld, -rotation)

  const signX = action.handle.includes('w') ? -1 : action.handle.includes('e') ? 1 : 0
  const signY = action.handle.includes('n') ? -1 : action.handle.includes('s') ? 1 : 0

  let width = start.width + signX * local.x
  let height = start.height + signY * local.y

  if (!freeResize) {
    if (!rotation) {
      // Kante direkt auf einen Rasterpunkt legen
      if (signX > 0) width = snapToGrid(start.x + width) - start.x
      else if (signX < 0) width = start.x + start.width - snapToGrid(start.x + start.width - width)
      if (signY > 0) height = snapToGrid(start.y + height) - start.y
      else if (signY < 0) height = start.y + start.height - snapToGrid(start.y + start.height - height)
    } else {
      if (signX) width = snapToGrid(width)
      if (signY) height = snapToGrid(height)
    }
  }

  width = signX ? clampSize(width) : start.width
  height = signY ? clampSize(height) : start.height

  // Der festgehaltene Punkt liegt dem Griff gegenüber; seine Weltposition
  // bleibt gleich, daraus folgt der neue Mittelpunkt.
  const startCenter = { x: start.x + start.width / 2, y: start.y + start.height / 2 }
  const anchorBefore = rotateVector((-signX * start.width) / 2, (-signY * start.height) / 2, rotation)
  const anchorAfter = rotateVector((-signX * width) / 2, (-signY * height) / 2, rotation)
  const centerX = startCenter.x + anchorBefore.x - anchorAfter.x
  const centerY = startCenter.y + anchorBefore.y - anchorAfter.y

  action.item.width = width
  action.item.height = height
  action.item.x = centerX - width / 2
  action.item.y = centerY - height / 2
}

function applyRotation(action, world, freeRotation) {
  const delta = pointerAngle(action.center, world) - action.startAngle
  const rotation = normalizeAngle(action.startRotation + delta)
  action.item.rotation = freeRotation
    ? rotation
    : normalizeAngle(Math.round(rotation / ROTATION_STEP) * ROTATION_STEP)
}

function endPointerAction(event) {
  if (pointerAction?.kind === 'connect') {
    finishConnect(event)
  } else if (pointerAction?.kind === 'pan') {
    // Klick ins Leere hebt die Auswahl auf — ein Schwenk nicht, und Schwenken
    // ändert nichts, was gespeichert werden müsste
    if (!pointerAction.moved) selection.value = null
  } else if (pointerAction) {
    scheduleSave(pointerAction.item?.id ?? pointerAction.connection?.id)
  }
  pointerAction = null
  panning.value = false
  window.removeEventListener('pointermove', onPointerMove)
}

function finishConnect(event) {
  const draft = connectDraft.value
  connectDraft.value = null
  if (!draft) return
  const targetId = itemIdAt(event.clientX, event.clientY)
  const target = targetId && targetId !== draft.fromId ? itemsById.value[targetId] : null
  // Außerhalb oder auf dem Ausgangselement losgelassen: nichts anlegen
  if (!target) return
  const drop = screenToWorld(event.clientX, event.clientY)
  const connection = createConnection(
    draft.fromId,
    draft.fromSide,
    target.id,
    nearestSide(target, drop),
    lastConnectionStyle.value
  )
  connections.value = [...connections.value, connection]
  selection.value = { kind: 'connection', id: connection.id }
  scheduleSave(connection.id)
}

// ── Elemente & Verbindungen ────────────────────────────────────────────────

function selectItem(id) {
  selection.value = { kind: 'item', id }
}

function selectConnection(id) {
  stopEditing()
  selection.value = { kind: 'connection', id }
}

function createFromSidebar({ type, clientX, clientY }) {
  if (!board.value?.canEdit || !viewport.value) return
  const rect = viewport.value.getBoundingClientRect()
  if (clientX !== undefined) {
    // Außerhalb der Zeichenfläche losgelassen (z.B. über der Leiste) — nichts anlegen
    const inside = clientX >= rect.left && clientX <= rect.right && clientY >= rect.top && clientY <= rect.bottom
    if (!inside) return
  }
  const center = clientX === undefined ? viewportCenterWorld() : screenToWorld(clientX, clientY)
  const item = createItem(type, center.x, center.y)
  items.value = [...items.value, item]
  selectItem(item.id)
  editingId.value = item.id
  scheduleSave(item.id)
}

/** Werkzeugleisten-Änderung auf das ausgewählte Element bzw. die Verbindung anwenden. */
function patchTarget(changes) {
  const target = toolbar.value
  if (!target) return
  Object.assign(target.model, changes)
  // Die zuletzt angefasste Verbindung gibt die Vorgabe für die nächste neue
  if (target.kind === 'connection') rememberConnectionStyle(target.model)
  scheduleSave(target.model.id)
}

function duplicateItem(item) {
  const copy = { ...item, id: newItemId(), x: item.x + GRID, y: item.y + GRID }
  items.value = [...items.value, copy]
  selectItem(copy.id)
  scheduleSave(copy.id)
}

function removeItem(id) {
  items.value = items.value.filter(item => item.id !== id)
  // Verbindungen hängen an den Elementen und verschwinden mit ihnen
  connections.value.forEach(entry => {
    if (entry.fromId === id || entry.toId === id) markDeleted(entry.id)
  })
  connections.value = connections.value.filter(entry => entry.fromId !== id && entry.toId !== id)
  markDeleted(id)
  if (selection.value?.kind === 'item' && selection.value.id === id) selection.value = null
  if (editingId.value === id) editingId.value = null
  scheduleSave()
}

function removeConnection(id) {
  connections.value = connections.value.filter(entry => entry.id !== id)
  markDeleted(id)
  if (selection.value?.kind === 'connection' && selection.value.id === id) selection.value = null
  scheduleSave()
}

function removeSelection() {
  if (selectedItem.value) removeItem(selectedItem.value.id)
  else if (selectedConnection.value) removeConnection(selectedConnection.value.id)
}

function onText(item, text) {
  item.text = text
  scheduleSave(item.id)
}

/** Lokal gelöscht: beim Abgleich darf der Serverstand es nicht zurückbringen. */
function markDeleted(id) {
  pendingIds.delete(id)
  deletedIds.add(id)
}

function startEditing(item) {
  selectItem(item.id)
  editingId.value = item.id
}

function stopEditing() {
  editingId.value = null
}

function onKeydown(event) {
  if (!board.value?.canEdit) return
  if (editingId.value) {
    if (event.key === 'Escape') stopEditing()
    return
  }
  const tag = document.activeElement?.tagName
  if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return
  if (!selection.value) return

  if (event.key === 'Escape') {
    selection.value = null
  } else if (event.key === 'Delete' || event.key === 'Backspace') {
    event.preventDefault()
    removeSelection()
  } else if (event.key === 'Enter' && selectedItem.value) {
    event.preventDefault()
    startEditing(selectedItem.value)
  } else if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'd' && selectedItem.value) {
    event.preventDefault()
    duplicateItem(selectedItem.value)
  }
}

// ── Laden & Speichern ──────────────────────────────────────────────────────

/** Vormerken, was lokal geändert wurde — damit es beim Abgleich nicht überschrieben wird. */
function scheduleSave(changedId = null) {
  if (!board.value?.canEdit) return
  if (changedId) pendingIds.add(changedId)
  saveState.value = 'pending'
  clearTimeout(saveTimer)
  saveTimer = setTimeout(saveBoard, 600)
}

async function saveBoard() {
  clearTimeout(saveTimer)
  saveTimer = null
  if (!board.value?.canEdit) return
  if (saveState.value === 'saving') {
    saveQueued = true
    return
  }
  saveState.value = 'saving'
  try {
    let result = await postBoard()
    // Jemand anders war schneller: dessen Stand einmischen und erneut schicken.
    // Nur ein Versuch — sonst könnten sich zwei Clients gegenseitig aufschaukeln.
    if (result?.conflict) {
      applyRemote(result)
      result = await postBoard()
    }
    if (!result?.success) throw new Error(result?.error || 'Board konnte nicht gespeichert werden.')
    boardVersion.value = Number(result.data?.version ?? boardVersion.value)
    pendingIds.clear()
    deletedIds.clear()
    titleDirty = false
    saveState.value = 'idle'
    saveError.value = ''
  } catch (e) {
    saveState.value = 'error'
    saveError.value = e.message
  } finally {
    if (saveQueued) {
      saveQueued = false
      saveBoard()
    }
  }
}

function postBoard() {
  return apiPost(`/maps/saveboard/${board.value.id}`, {
    title: title.value,
    items: items.value,
    connections: connections.value,
    version: boardVersion.value,
  })
}

function onTitleInput() {
  titleDirty = true
  scheduleSave()
}

/**
 * Fremden Stand übernehmen. Eigene, noch nicht gespeicherte Änderungen bleiben
 * erhalten (siehe utils/boardSync.js); Auswahl und Textbearbeitung werden
 * aufgehoben, wenn das betroffene Element inzwischen weg ist.
 */
function applyRemote(payload) {
  boardVersion.value = Number(payload.version ?? boardVersion.value)
  if (!Array.isArray(payload.items)) return

  items.value = mergeCollection(items.value, payload.items.map(normalizeItem), pendingIds, deletedIds)
  const known = new Set(items.value.map(item => item.id))
  connections.value = mergeCollection(
    connections.value,
    (payload.connections ?? []).map(normalizeConnection),
    pendingIds,
    deletedIds
  ).filter(entry => known.has(entry.fromId) && known.has(entry.toId))

  if (!titleDirty && typeof payload.title === 'string') title.value = payload.title
  if (editingId.value && !known.has(editingId.value)) editingId.value = null
  if (selection.value && !selectedItem.value && !selectedConnection.value) selection.value = null
}

/**
 * Ein Aufruf meldet die eigene Anwesenheit und holt die der anderen — und den
 * Board-Inhalt nur, wenn sich die Version geändert hat. Danach wird der
 * nächste Durchlauf eingeplant, statt mit einem festen Intervall zu arbeiten:
 * so können sich bei langsamer Verbindung keine Anfragen stapeln.
 */
async function syncBoard() {
  if (syncing || !board.value) return
  syncing = true
  try {
    const result = await apiPost(`/maps/boardsync/${board.value.id}`, {
      version: boardVersion.value,
      cursor: cursorWorld,
    })
    if (Array.isArray(result?.presence)) presence.value = result.presence
    // Während des Speicherns nichts einmischen — das Ergebnis kommt gleich zurück
    if (result && saveState.value !== 'saving') applyRemote(result)
  } catch {
    // Netz weg: beim nächsten Durchlauf erneut versuchen
  } finally {
    syncing = false
    scheduleSync()
  }
}

function scheduleSync() {
  clearTimeout(syncTimer)
  if (document.hidden || !board.value) return
  syncTimer = setTimeout(syncBoard, cursorWorld ? SYNC_ACTIVE_MS : SYNC_IDLE_MS)
}

function onVisibilityChange() {
  if (document.hidden) {
    clearTimeout(syncTimer)
    syncTimer = null
  } else {
    syncBoard()
  }
}

function readShowCursors() {
  try {
    return localStorage.getItem(CURSORS_KEY) !== 'off'
  } catch {
    return true
  }
}

async function loadBoard() {
  loading.value = true
  error.value = null
  try {
    const result = await apiGet(`/maps/view/${route.params.id}`, false)
    if (result.map?.type !== 'board') throw new Error('Das angeforderte Element ist kein Board.')
    board.value = result.map
    title.value = result.map.title || ''
    boardVersion.value = Number(result.map.boardVersion ?? 0)
    items.value = (result.map.boardItems || []).map(normalizeItem)
    const known = new Set(items.value.map(item => item.id))
    connections.value = (result.map.boardConnections || [])
      .map(normalizeConnection)
      .filter(entry => known.has(entry.fromId) && known.has(entry.toId))
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
    requestAnimationFrame(centerBoard)
  }
}

onMounted(async () => {
  lastConnectionStyle.value = readConnectionStyle()
  showCursors.value = readShowCursors()
  document.addEventListener('keydown', onKeydown)
  document.addEventListener('visibilitychange', onVisibilityChange)
  await loadBoard()
  if (board.value) scheduleSync()
})

onUnmounted(() => {
  if (saveTimer !== null) saveBoard()
  clearTimeout(syncTimer)
  // Abmelden, damit der eigene Zeiger bei den anderen sofort verschwindet
  if (board.value) apiPost(`/maps/boardsync/${board.value.id}`, { leave: true }).catch(() => {})
  document.removeEventListener('keydown', onKeydown)
  document.removeEventListener('visibilitychange', onVisibilityChange)
  window.removeEventListener('pointermove', onPointerMove)
  window.removeEventListener('pointerup', endPointerAction)
})
</script>
