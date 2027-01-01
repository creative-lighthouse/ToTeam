<template>
  <div class="section section--BoardView" :class="{ 'is-embedded': embedded }">
    <!-- Kein eigener Zurück-Knopf: dafür gibt es den app-weiten in der Kopfzeile -->
    <div class="board-view_toolbar">
      <!-- Eingebettet (Notizen-Totem): Titel steht in der Seite -->
      <label v-if="!embedded" class="board-view_title">
        <span class="sr-only">Board-Titel</span>
        <input v-if="canEditBase" v-model="title" maxlength="255" @input="onTitleInput" />
        <strong v-else>{{ title }}</strong>
      </label>
      <div class="board-view_actions">
        <!-- Event-Kontext: Grundplan oder ein Event, das den Plan benutzt -->
        <label v-if="linkedEvents.length" class="board-view_context">
          <CalendarDaysIcon :size="15" aria-hidden="true" />
          <span class="sr-only">Ansicht</span>
          <select :value="contextEventId ?? 0" @change="setContext(Number($event.target.value) || null)">
            <option :value="0">Grundplan</option>
            <option v-for="entry in linkedEvents" :key="entry.ID" :value="entry.ID">{{ entry.Title }}</option>
          </select>
        </label>
        <AppButton
          v-if="contextManage && !editable"
          class="board-view_event-edit"
          :variant="eventEditing ? 'primary' : 'secondary'"
          @click="toggleEventEditing"
        >{{ eventEditing ? 'Fertig' : serverCanEditRef ? 'Bearbeiten' : 'Event-Ebenen bearbeiten' }}</AppButton>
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
      <AppButton v-if="!embedded" to="/notes" variant="primary">Zur Übersicht</AppButton>
    </div>
    <template v-else>
      <BoardSidebar v-if="board?.canEdit" :can-geo="canEditBase" :tool="tool" @create="createFromSidebar" @image="requestImage" @tool="setTool" />
      <input
        ref="fileInput"
        type="file"
        class="sr-only"
        multiple
        :accept="ACCEPT_ATTRIBUTE"
        tabindex="-1"
        aria-hidden="true"
        @change="onFilesChosen"
      />
      <div
        ref="viewport"
        class="board-viewport"
        :class="{
          'is-editable': board?.canEdit,
          'is-pan-tool': tool === 'pan' || spaceHeld || !board?.canEdit,
          'is-area-tool': tool === 'area' && board?.canEdit,
          'is-geo-tool': tool === 'geo' && canEditBase,
          'has-basemap': basemapVisible,
          'is-panning': panning,
          'is-connecting': Boolean(connectDraft),
          'is-file-over': fileOver,
        }"
        :style="gridStyle"
        aria-label="Whiteboard. Ziehen auf freier Fläche wählt aus (Werkzeug Verschieben, Leertaste oder Mitteltaste: Ansicht verschieben), mit dem Mausrad zoomen."
        @pointerdown.capture="onPointerDownCapture"
        @mousedown.capture="onMouseDownCapture"
        @pointerdown="startPan"
        @pointermove="trackCursor"
        @pointerleave="clearCursor"
        @wheel="onWheel"
        @dragover="onDragOver"
        @dragleave="onDragLeave"
        @drop="onDrop"
      >
        <!-- Umgebungskarte unter verorteten Boards -->
        <BoardGeoBasemap
          v-if="basemapVisible"
          :config="tiles"
          :transform="geoTransform"
          :offset="offset"
          :zoom="zoom"
          :width="viewportSize.width"
          :height="viewportSize.height"
        />
        <div class="board-stage" :style="stageStyle">
          <BoardConnections
            :connections="visibleConnections"
            :items-by-id="itemsById"
            :selected-id="selectedConnection?.id ?? null"
            :can-edit="Boolean(board?.canEdit)"
            :zoom="zoom"
            @select="selectConnection"
            @segment="startSegmentDrag"
          />
          <BoardItem
            v-for="item in renderedItems"
            :key="item.id"
            :item="item"
            :locked="lockedLayerIds.has(item.layerId)"
            :layer-color="layerColorOf(item)"
            :room-title="roomTitleOf(item)"
            :selected="item.id === selectedItem?.id"
            :grouped="groupIds.has(item.id)"
            :editing="item.id === editingId"
            :can-edit="Boolean(board?.canEdit)"
            :zoom="item.id === selectedItem?.id ? zoom : 1"
            :connect-target="item.id === connectDraft?.targetId"
            :image-url="item.type === 'image' ? imageUrlFor(item) : null"
            :uploading="uploadingIds.has(item.id)"
            :cropping="item.id === croppingId"
            @select="onItemSelect(item.id, $event)"
            @drag="startMove(item, $event)"
            @resize="startResize(item, $event)"
            @rotate="startRotate(item, $event)"
            @connect="startConnect(item, $event)"
            @edit-start="startEditing(item)"
            @edit-end="stopEditing"
            @text="onText(item, $event)"
            @image-error="refreshImages"
            @crop-start="startCropping(item)"
            @crop-pan="startCropPan(item, $event)"
            @crop-resize="startCropResize(item, $event)"
            @vertex="startVertexDrag(item, $event)"
            @vertex-insert="insertVertex(item, $event)"
            @vertex-remove="removeVertex(item, $event)"
          />
          <!-- Ausgeliehene Objekte des Events: virtuelle Ebene "Objekte", immer obenauf -->
          <template v-if="eventLayerVisible">
            <BoardEventItem
              v-for="entry in placedEventItems"
              :key="entry.item.ItemID"
              :item="entry.item"
              :x="entry.x"
              :y="entry.y"
              :zoom="zoom"
              :editable="Boolean(board?.canEdit)"
              @grab="startEventItemDrag(entry, $event)"
            />
          </template>
        </div>
        <!-- Verorten: Passpunkte im Plan (ziehbar) -->
        <template v-if="tool === 'geo' && canEditBase">
          <button
            v-for="handle in geoPointHandles"
            :key="handle.id"
            type="button"
            class="board-geo-point"
            :class="{ 'is-active': handle.id === geoActiveId, 'is-draft': handle.draft }"
            :style="{ left: `${handle.screen.x}px`, top: `${handle.screen.y}px` }"
            :aria-label="`Passpunkt ${handle.label}`"
            @pointerdown.stop.prevent="startGeoPointDrag(handle, $event)"
          >{{ handle.label }}</button>
        </template>
        <!-- Eigener Standort auf verorteten Boards -->
        <div v-if="myPositionScreen" class="board-geo-position" :style="myPositionScreen.style" aria-label="Dein Standort">
          <span class="board-geo-position_accuracy" :style="myPositionScreen.accuracyStyle" />
          <span class="board-geo-position_dot" />
        </div>
        <BoardGeoIndicators
          v-if="geoTransform"
          :transform="geoTransform"
          :offset="offset"
          :zoom="zoom"
          :width="viewportSize.width"
          :height="viewportSize.height"
        />
        <!-- Auswahlkasten (Werkzeug "Auswählen", Ziehen auf freier Fläche) -->
        <div v-if="marquee" class="board-marquee" :style="marqueeStyle" aria-hidden="true" />
        <!-- Raum zeichnen: gesetzte Eckpunkte und die Linie zum Zeiger -->
        <svg v-if="areaDraft" class="board-area-draft" aria-hidden="true">
          <polyline :points="areaDraftLine" />
          <circle
            v-for="(point, index) in areaDraftScreenPoints"
            :key="index"
            :cx="point.x"
            :cy="point.y"
            :r="index === 0 && areaDraft.points.length >= 3 ? 7 : 4"
            :class="{ 'is-first': index === 0 }"
          />
        </svg>
        <div v-if="tool === 'area' && board?.canEdit" class="board-area-bar" role="status" @pointerdown.stop>
          <span>{{ areaDraft?.points.length ? `${areaDraft.points.length} Eckpunkte — ersten Punkt anklicken oder Enter` : 'Raum zeichnen: Eckpunkte nacheinander anklicken' }}</span>
          <button v-if="areaDraft?.points.length" type="button" @click="undoAreaPoint">Zurück</button>
          <button type="button" @click="cancelArea">Abbrechen</button>
          <button v-if="(areaDraft?.points.length ?? 0) >= 3" type="button" class="is-primary" @click="finishArea">Fertig</button>
        </div>
        <svg v-if="connectDraft" class="board-connect-preview" aria-hidden="true">
          <path :d="connectPreviewPath" />
        </svg>
        <BoardCursors v-if="showCursors" :cursors="remoteCursors" :offset="offset" :zoom="zoom" />
        <BoardViewControls
          :state="saveState"
          :error-message="saveError"
          :show-save="!embedded"
          :zoom="zoom"
          :can-edit="Boolean(board?.canEdit)"
          :geo="geoControls"
          @zoom="changeZoom"
          @fit="fitToContent"
          @basemap="toggleBasemap"
          @locate="toggleLocate"
        />
        <BoardItemToolbar
          v-if="toolbar"
          :item="toolbar.model"
          :kind="toolbar.kind"
          :position="toolbarStyle"
          :cropping="Boolean(croppingId) && toolbar.model.id === croppingId"
          :layer-color="toolbar.kind === 'item' ? layerColorOf(toolbar.model) : null"
          @details="openPlanItem(toolbar.model, true)"
          @crop-start="startCropping(toolbar.model)"
          @crop-zoom="zoomCropBy(toolbar.model, $event)"
          @crop-reset="resetCrop(toolbar.model)"
          @crop-done="stopCropping"
          @update="patchTarget($event)"
          @duplicate="duplicateItem(toolbar.model)"
          @arrange="arrangeSelection"
          @reset-routing="patchTarget({ offset: null, offsetAxis: null })"
          @delete="removeSelection"
        />
        <p v-if="fileOver" class="board-view_drop-hint" aria-hidden="true">Bilder hier ablegen</p>
        <p v-if="notice" class="board-view_notice" role="status">{{ notice }}</p>
        <div v-if="showLegacyImageHint" class="board-view_legacy" role="note">
          <span>
            {{ legacyImageCount === 1 ? 'Ein Bild' : `${legacyImageCount} Bilder` }} aus dem alten Lageplan
            {{ legacyImageCount === 1 ? 'liegt' : 'liegen' }} noch auf dem ToTeam-Server. Mit eigenem Bunny-Speicher
            der Organisation werden sie automatisch dorthin verschoben.
          </span>
          <button type="button" class="board-view_legacy-action" @click="storageModal?.open()">Speicher einrichten</button>
        </div>
      </div>
      <BoardGeoPanel
        v-if="tool === 'geo' && canEditBase"
        :points="geo.points"
        :mode="geo.mode"
        :transform="geoTransform"
        :draft="geoDraft"
        :active-id="geoActiveId"
        :tiles="tiles"
        :hint="geoHint"
        :opacity="geoOpacity"
        @close="setTool('select')"
        @select="id => (geoActiveId = id)"
        @locate="locateGeoPoint"
        @remove="removeGeoPoint"
        @mode="setGeoMode"
        @opacity="value => (geoOpacity = value)"
        @clear="clearGeo"
      />
      <BoardImageStorageModal ref="storageModal" :storage="imageStorage" @configured="onStorageConfigured" />
      <BoardPlanItemModal
        ref="planItemModal"
        :rooms="rooms"
        :photo-context="boardEvent ? { ID: boardEvent.ID, OrganizationID: board?.organizationId } : null"
        @save="savePlanItem"
        @delete="item => removeItem(item.id)"
        @room="id => roomModal?.open(id)"
      />
      <OrgEventItemEditModal
        v-if="boardEvent"
        ref="eventItemModal"
        :event-id="boardEvent.ID"
        :plans="eventPlans"
        :readonly="!board?.canEdit"
        @saved="items => (eventItems = items)"
      />
      <RoomDetailModal ref="roomModal" />
    </template>
  </div>
</template>

<script setup>
import { ref, reactive, computed, watch, inject, onMounted, onUnmounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { CalendarDaysIcon } from '@lucide/vue'
import { usePageHeaderStore } from '@stores/pageHeader'
import { apiGet, apiPost, apiPostForm } from '@utils/api'
import AppButton from '@components/ui/AppButton.vue'
import BoardConnections from '@components/board/BoardConnections.vue'
import BoardCursors from '@components/board/BoardCursors.vue'
import BoardPresenceBar from '@components/board/BoardPresenceBar.vue'
import BoardItem from '@components/board/BoardItem.vue'
import BoardItemToolbar from '@components/board/BoardItemToolbar.vue'
import BoardSidebar from '@components/board/BoardSidebar.vue'
import BoardViewControls from '@components/board/BoardViewControls.vue'
import BoardImageStorageModal from '@components/board/BoardImageStorageModal.vue'
import BoardEventItem from '@components/board/BoardEventItem.vue'
import BoardPlanItemModal from '@components/board/BoardPlanItemModal.vue'
import OrgEventItemEditModal from '@components/events/OrgEventItemEditModal.vue'
import RoomDetailModal from '@components/rooms/RoomDetailModal.vue'
import BoardGeoBasemap from '@components/board/BoardGeoBasemap.vue'
import BoardGeoIndicators from '@components/board/BoardGeoIndicators.vue'
import BoardGeoPanel from '@components/board/BoardGeoPanel.vue'
import { MAX_GEO_POINTS, createGeoTransform, emptyGeo, geoInsideTiles, newGeoPointId, normalizeGeo } from '@utils/boardGeo'
import { useOrgEventsStore } from '@stores/orgEvents'
import { mergeCollection } from '@utils/boardSync'
import {
  MAX_LAYERS,
  assignLayers,
  createLayer,
  isLayerVisible,
  layersInContext,
  normalizeLayers,
  readVisibility,
  sortByLayer,
  writeVisibility,
} from '@utils/boardLayers'
import { reorderItems, zOrderShortcut } from '@utils/zOrder'
import { imageFilesFrom, isFileDrag, prepareBoardImage } from '@utils/boardImages'
import { ACCEPT_ATTRIBUTE } from '@utils/photoUpload'
import {
  GRID,
  DEFAULT_TYPE,
  MAX_SIZE,
  MIN_CROP,
  MIN_SIZE,
  FULL_CROP,
  clampSize,
  createAreaItem,
  createImageItem,
  createItem,
  fitAreaToLocalPoints,
  itemBounds,
  newItemId,
  normalizeAngle,
  normalizeCrop,
  normalizeItem,
  rotateVector,
  snapToGrid,
  zoomCrop,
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
// Abstand zwischen Elemente-Leiste und dem, was beim Zentrieren rechts davon liegt
const SIDEBAR_GAP = 12
// Zoomgeschwindigkeit je Pixel Raddrehung — ein Mausrad-Rastschritt (~100px)
// zoomt um gut 15 %, Pinch-Gesten liefern viel kleinere Werte
const WHEEL_ZOOM_SPEED = 0.0015
const PINCH_ZOOM_SPEED = 0.01
const WHEEL_LINE_PX = 40
const FIT_PADDING = 56
const CONNECTION_STYLE_KEY = 'toteam_board_connection'
const CURSORS_KEY = 'toteam_board_cursors'
// Abfrage-Takt: dicht, solange jemand mit dem Zeiger auf dem Board ist, sonst
// gemächlich. Im Hintergrund wird gar nicht abgefragt.
const SYNC_ACTIVE_MS = 700
const SYNC_IDLE_MS = 2500
// Abgelaufene Bild-Links frühestens nach dieser Pause neu holen
const IMAGE_REFRESH_MS = 60000
const NOTICE_MS = 6000

const props = defineProps({
  // Eingebettet in eine Seite des Notizen-Totems (TextBoardPage): Plan-ID statt Route,
  // bearbeiten nur im Bearbeiten-Modus der Seite
  mapId: { type: [Number, String], default: null },
  embedded: { type: Boolean, default: false },
  editable: { type: Boolean, default: true },
})

const route = useRoute()
const router = useRouter()
if (!props.embedded) usePageHeaderStore().setHeader('Whiteboard', '')
// Recht laut Server; eingebettet zusätzlich nur im Bearbeiten-Modus
let serverCanEdit = false
// Dasselbe reaktiv (für canEditBase/canEditEvent)
const serverCanEditRef = ref(false)
// Eingebettet: Speicherstand an die Seite melden (TextSaveStatus)
const emit = defineEmits(['save-state'])

const viewport = ref(null)
const board = ref(null)
const title = ref('')
const items = ref([])
const connections = ref([])
// Ebenen (utils/boardLayers.js): Reihenfolge = Stapelfolge, erste = unten
const layers = ref(normalizeLayers([]))
// Neue Elemente landen auf dieser Ebene
const activeLayerId = ref(layers.value[0].id)
// Eigene Sichtbarkeit je Ebene (pro Gerät und Board) — überstimmt `hidden` des Boards
const layerVisibility = ref({})

// ── Plan-Elemente ──────────────────────────────────────────────────────────
// Räume der Organisation (Raummarker), Event des Boards und dessen ausgeliehene Objekte
const rooms = ref([])
const boardEvent = ref(null)
// Events, die das Board benutzen (eigenes + verknüpfte), mit CanManage
const linkedEvents = ref([])
// Bearbeiten nur der Event-Ebenen, ohne Bearbeiten-Modus der Seite (Event-Verwalter)
const eventEditing = ref(false)
const eventPlans = ref([])
const eventItems = ref([])
// Objekt, das gerade gezogen wird: { [ItemID]: { x, y } } bis die Position gespeichert ist
const eventItemDrafts = ref({})
// Sichtbarkeit der virtuellen Ebene "Objekte" — wie die anderen pro Gerät
const EVENT_LAYER_KEY = '__event-items'
// Raum, der gerade gezeichnet wird: { points: [{x, y}], pointer: {x, y} | null } in Weltkoordinaten
const areaDraft = ref(null)
const planItemModal = ref(null)
const eventItemModal = ref(null)
const roomModal = ref(null)
const orgEventsStore = useOrgEventsStore()
// { kind: 'item' | 'connection', id } — Elemente und Verbindungen teilen sich die Auswahl
// ── Verortung (BoardContent.geo, utils/boardGeo.js) ───────────────────────
const BASEMAP_KEY = 'toteam_board_basemap'
const geo = ref(emptyGeo())
// Lokale Änderung der Verortung, die noch nicht gespeichert ist (wie orderVersion)
let geoVersion = 0
let savedGeoVersion = 0
// Im Plan gesetzter Passpunkt, dem noch der Ort auf der Karte fehlt
const geoDraft = ref(null)
const geoActiveId = ref(null)
// Deckkraft des Boards über der Karte, solange "Verorten" offen ist
const geoOpacity = ref(0.6)
// Kartendaten (mit BBox) und bekannter Ort zum Start (Event-Adresse)
const tiles = ref(null)
const geoHint = ref(null)
const basemapPreferred = ref(readBasemapPreference())
const viewportSize = ref({ width: 0, height: 0 })
const locating = ref(false)
const myPosition = ref(null)
let geoWatchId = null
let viewportObserver = null

const selection = ref(null)
// Mehrfachauswahl (ab zwei Elementen; ein einzelnes steht in `selection`)
const groupIds = ref(new Set())
// 'select': Linksziehen auf freier Fläche zieht einen Auswahlkasten, 'pan': verschiebt
// die Ansicht. Mitteltaste und gedrückte Leertaste verschieben immer (wie im Sitzplan).
const tool = ref('select')
const spaceHeld = ref(false)
// Auswahlkasten in Weltkoordinaten { x1, y1, x2, y2 }
const marquee = ref(null)
const editingId = ref(null)
// Bild, dessen Ausschnitt gerade bearbeitet wird
const croppingId = ref(null)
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
// Stapelfolge lokal geändert ("nach vorne"/"nach hinten"): zählt hoch, bis ein
// Speichern mit diesem Stand durch ist — solange gewinnt beim Abgleich die eigene Reihenfolge
let orderVersion = 0
let savedOrderVersion = 0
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

// ── Bilder ─────────────────────────────────────────────────────────────────
// Die Dateien liegen im Bunny-Speicher der Organisation; Elemente verweisen
// per imageId darauf, die (signierten, ablaufenden) Links kommen vom Server.
const fileInput = ref(null)
const storageModal = ref(null)
const boardImages = ref({})
const imageStorage = ref(null)
// Bilder migrierter Lagepläne, die noch lokal liegen (MoveLegacyBoardImagesJob verschiebt sie)
const legacyImageCount = ref(0)
const showLegacyImageHint = computed(() => legacyImageCount.value > 0 && canEditBase.value
  && imageStorage.value && !imageStorage.value.configured)
// Elemente, deren Bild noch hochlädt: lokal sichtbar, aber noch nicht gespeichert
const uploadingIds = ref(new Set())
// Lokale Vorschau (Object-URL) je Element — vermeidet ein Flackern nach dem Hochladen
const localImageUrls = new Map()
const fileOver = ref(false)
const notice = ref('')
let noticeTimer = null
let imagesRefreshedAt = 0

let pointerAction = null
let saveTimer = null
let saveQueued = false

const marqueeStyle = computed(() => {
  const box = marquee.value
  if (!box) return null
  return {
    left: `${Math.min(box.x1, box.x2) * zoom.value + offset.value.x}px`,
    top: `${Math.min(box.y1, box.y2) * zoom.value + offset.value.y}px`,
    width: `${Math.abs(box.x2 - box.x1) * zoom.value}px`,
    height: `${Math.abs(box.y2 - box.y1) * zoom.value}px`,
  }
})

const stageStyle = computed(() => ({
  transform: `translate(${offset.value.x}px, ${offset.value.y}px) scale(${zoom.value})`,
  // Gegenskalierung für Elemente in konstanter Bildschirmgröße (Marker, Objekte)
  '--BoardInverseZoom': 1 / zoom.value,
  // Beim Verorten scheint die Karte durch das Board
  opacity: tool.value === 'geo' && basemapVisible.value ? geoOpacity.value : null,
}))

const geoTransform = computed(() => createGeoTransform(geo.value))
// Umgebungskarte möglich: verortet, Kartendaten vorhanden und der Plan liegt darin
const basemapAvailable = computed(() => Boolean(geoTransform.value && tiles.value && geoInsideTiles(geo.value, tiles.value)))
// Beim Verorten immer als Vorschau, sonst nach Wunsch (gemerkt pro Gerät)
const basemapVisible = computed(() => basemapAvailable.value && (basemapPreferred.value || tool.value === 'geo'))
const geoControls = computed(() => geoTransform.value
  ? { basemap: basemapAvailable.value, basemapShown: basemapVisible.value, locating: locating.value, located: Boolean(myPosition.value) }
  : null)

const geoPointHandles = computed(() => {
  const handles = geo.value.points.map((point, index) => ({ id: point.id, label: String(index + 1), point, draft: false, screen: worldToScreen(point) }))
  if (geoDraft.value) {
    handles.push({ id: geoDraft.value.id, label: String(handles.length + 1), point: geoDraft.value, draft: true, screen: worldToScreen(geoDraft.value) })
  }
  return handles
})

const myPositionScreen = computed(() => {
  const position = myPosition.value
  const transform = geoTransform.value
  if (!position || !transform) return null
  const world = transform.toWorld(position.lat, position.lng)
  const screen = worldToScreen(world)
  const radius = Math.min(2000, (position.accuracy / transform.metersPerUnit(world.x, world.y)) * zoom.value)
  return {
    style: { left: `${screen.x}px`, top: `${screen.y}px` },
    accuracyStyle: { width: `${radius * 2}px`, height: `${radius * 2}px` },
  }
})

// Das Punktraster liegt als Hintergrundmuster auf der Zeichenfläche und muss
// deshalb von Hand mitgeführt werden: Ursprung = Verschiebung der Bühne,
// Abstand = Rasterweite mal Zoom. So liegen die Punkte immer auf denselben
// Weltkoordinaten, auf die Verschieben und Größenändern einrasten.
const gridStyle = computed(() => ({
  backgroundSize: `${GRID * zoom.value}px ${GRID * zoom.value}px`,
  backgroundPosition: `${offset.value.x}px ${offset.value.y}px`,
}))

const itemsById = computed(() => Object.fromEntries(items.value.map(item => [item.id, item])))

// ── Ebenen ─────────────────────────────────────────────────────────────────
// ── Event-Kontext ──────────────────────────────────────────────────────────
// Gewähltes Event (Ansicht "Grundplan" = null); seine Ebenen liegen über dem Grundplan
const contextEventId = computed(() => boardEvent.value?.ID ?? null)
const contextEvent = computed(() => linkedEvents.value.find(entry => entry.ID === contextEventId.value) ?? null)
const contextManage = computed(() => Boolean(contextEvent.value?.CanManage))
const editable = computed(() => Boolean(props.editable))
// Grundplan (und Titel, Verortung) nur mit Rechten am Plan, Event-Ebenen auch als Event-Verwalter
const canEditBase = computed(() => Boolean(board.value?.canEdit) && serverCanEditRef.value)
const canEditEvent = computed(() => Boolean(board.value?.canEdit) && Boolean(contextEventId.value) && (serverCanEditRef.value || contextManage.value))
const contextLayers = computed(() => layersInContext(layers.value, contextEventId.value))

function canEditLayer(layer) {
  return layer?.eventId ? canEditEvent.value : canEditBase.value
}

const visibleLayerIds = computed(() =>
  new Set(contextLayers.value.filter(layer => isLayerVisible(layer, layerVisibility.value)).map(layer => layer.id))
)
// Gesperrt: von der Ebene her oder weil man sie nicht bearbeiten darf
const lockedLayerIds = computed(() => new Set(
  contextLayers.value.filter(layer => layer.locked || (board.value?.canEdit && !canEditLayer(layer))).map(layer => layer.id)
))
// Gezeichnet wird nach Ebene, innerhalb der Ebene in der Reihenfolge von `items`
const renderedItems = computed(() =>
  sortByLayer(items.value.filter(item => visibleLayerIds.value.has(item.layerId)), contextLayers.value)
)
// Verbindungen folgen ihren Elementen: sichtbar, wenn beide Enden es sind
const visibleConnections = computed(() =>
  connections.value.filter(entry =>
    visibleLayerIds.value.has(itemsById.value[entry.fromId]?.layerId) &&
    visibleLayerIds.value.has(itemsById.value[entry.toId]?.layerId)
  )
)

function layerColorOf(item) {
  return layers.value.find(layer => layer.id === item.layerId)?.color ?? null
}

function roomTitleOf(item) {
  if (item.type !== 'marker' || !item.roomId) return null
  return rooms.value.find(room => room.ID === item.roomId)?.Title ?? null
}

const eventLayerVisible = computed(() => layerVisibility.value[EVENT_LAYER_KEY] !== false)

// Objekte, die auf diesem Board stehen, mit ihrer Position (beim Ziehen der Entwurf)
const placedEventItems = computed(() => {
  if (!board.value) return []
  return eventItems.value
    .filter(item => item.MapID === board.value.id && item.Position)
    .map(item => {
      const draft = eventItemDrafts.value[item.ItemID]
      const [x, y] = draft ? [draft.x, draft.y] : item.Position.split(',').map(Number)
      return { item, x, y }
    })
    .filter(entry => Number.isFinite(entry.x) && Number.isFinite(entry.y))
})

const areaDraftScreenPoints = computed(() => (areaDraft.value?.points ?? []).map(worldToScreen))
const areaDraftLine = computed(() => {
  const points = [...areaDraftScreenPoints.value]
  if (areaDraft.value?.pointer) points.push(worldToScreen(areaDraft.value.pointer))
  return points.map(point => `${point.x},${point.y}`).join(' ')
})

/** Auswählbar = auf einer sichtbaren, nicht gesperrten Ebene */
function isSelectable(item) {
  return visibleLayerIds.value.has(item.layerId) && !lockedLayerIds.value.has(item.layerId)
}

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
  if (target.kind === 'item' && target.model.type === 'marker') {
    // Die Nadel ist auf dem Bildschirm immer gleich groß — die Leiste sitzt über ihr
    centerX = target.model.x + target.model.width / 2
    bottom = target.model.y + target.model.height
    top = bottom - 48 / zoom.value
  } else if (target.kind === 'item') {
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

/**
 * Rechter Rand der Elemente-Leiste, gemessen ab der Zeichenfläche — 0, wenn
 * sie nicht da ist (schmale Geräte, nur Leserechte). Gemessen statt fest
 * eingetragen, damit es mit der Leiste mitgeht.
 */
function sidebarInset(viewportRect) {
  const rail = viewport.value?.parentElement?.querySelector('.board-sidebar_rail')
  const railRect = rail?.getBoundingClientRect()
  if (!railRect?.width) return 0
  return Math.max(0, railRect.right - viewportRect.left + SIDEBAR_GAP)
}

/**
 * Sichtbarer Teil der Zeichenfläche — ohne den Streifen hinter dem Menüband
 * unten und ohne den hinter der Elemente-Leiste links. `centerX`/`centerY`
 * ist die Mitte dieses Teils in Bildschirmkoordinaten der Zeichenfläche.
 */
function visibleRect() {
  const rect = viewport.value?.getBoundingClientRect()
  if (!rect) return null
  const left = sidebarInset(rect)
  const width = Math.max(rect.width - left, 120)
  const height = Math.max(rect.height - BOTTOM_INSET, 120)
  return { left, width, height, centerX: left + width / 2, centerY: height / 2 }
}

function viewportCenterWorld() {
  const view = visibleRect()
  if (!view) return { x: DEFAULT_ORIGIN, y: DEFAULT_ORIGIN }
  return {
    x: (view.centerX - offset.value.x) / zoom.value,
    y: (view.centerY - offset.value.y) / zoom.value,
  }
}

/** Umgebendes Rechteck aller Elemente und Verbindungen in Weltkoordinaten. */
function contentBounds() {
  const points = []
  renderedItems.value.forEach(item => {
    const bounds = itemBounds(item)
    points.push({ x: bounds.x, y: bounds.y }, { x: bounds.x + bounds.width, y: bounds.y + bounds.height })
  })
  visibleConnections.value.forEach(connection => {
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
    x: view.centerX - centerX * zoom.value,
    y: view.centerY - centerY * zoom.value,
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
  zoomAt(view.centerX, view.centerY, factor)
}

function onWheel(event) {
  if (event.target.closest('.board-item_input')) return
  event.preventDefault()
  // Über dem Bild, das gerade zugeschnitten wird, zoomt das Rad in den Ausschnitt
  const croppingItem = croppingId.value ? itemsById.value[croppingId.value] : null
  if (croppingItem && event.target.closest('.board-item')?.dataset?.itemId === croppingItem.id) {
    zoomCropBy(croppingItem, event.deltaY < 0 ? 1.1 : 1 / 1.1)
    return
  }
  // Mausrad und Pinch (Strg, so melden Browser die Trackpad-Geste) zoomen am
  // Zeiger; Wischen mit zwei Fingern auf dem Trackpad und Umschalt+Rad schieben
  const pinch = event.ctrlKey || event.metaKey
  if (pinch || (!event.shiftKey && isMouseWheel(event))) {
    const rect = viewport.value.getBoundingClientRect()
    const delta = event.deltaMode === 1 ? event.deltaY * WHEEL_LINE_PX : event.deltaY
    zoomAt(event.clientX - rect.left, event.clientY - rect.top, Math.exp(-delta * (pinch ? PINCH_ZOOM_SPEED : WHEEL_ZOOM_SPEED)))
    return
  }
  offset.value = { x: offset.value.x - event.deltaX, y: offset.value.y - event.deltaY }
}

/**
 * Mausrad oder Trackpad? Browser verraten es nicht direkt. Ein Mausrad
 * meldet zeilenweise (Firefox) oder ganze, große Rastschritte ohne
 * Seitwärtsanteil; ein Trackpad viele kleine, oft krumme Werte in beide
 * Richtungen. Eine Faustregel, wie sie auch andere Whiteboards nutzen.
 */
function isMouseWheel(event) {
  if (event.deltaMode !== 0) return true
  return event.deltaX === 0 && Number.isInteger(event.deltaY) && Math.abs(event.deltaY) >= 40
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
  stopCropping()
  // Auswahlkasten nur mit Bearbeitungsrecht, Werkzeug "Auswählen" und Maus/Stift —
  // ein Finger verschiebt auf Touch-Geräten immer die Ansicht
  if (board.value?.canEdit && tool.value === 'select' && !spaceHeld.value && event.pointerType !== 'touch') {
    const world = screenToWorld(event.clientX, event.clientY)
    const additive = event.shiftKey || event.ctrlKey || event.metaKey
    marquee.value = { x1: world.x, y1: world.y, x2: world.x, y2: world.y }
    beginPointerAction({ kind: 'marquee', base: additive ? new Set(selectedIds()) : new Set() })
    return
  }
  panning.value = true
  // Raum zeichnen: ein Klick (ohne Ziehen) setzt einen Eckpunkt, Ziehen verschiebt die Ansicht
  const toolClick = board.value?.canEdit && ['area', 'geo'].includes(tool.value) ? tool.value : null
  beginPointerAction({ kind: 'pan', x: event.clientX, y: event.clientY, moved: false, toolClick, startX: event.clientX, startY: event.clientY })
}

/**
 * Mitteltaste verschiebt die Ansicht — überall, auch über Elementen, Griffen
 * und Verbindungen. Deshalb in der Capture-Phase, bevor die Elemente das
 * Ereignis für sich nehmen. Auswahl, Schreiben und Zuschneiden bleiben dabei.
 */
function onPointerDownCapture(event) {
  // Zweiter Finger: Pinch-Zoom statt allem anderen (siehe trackTouchStart)
  if (trackTouchStart(event)) return
  // Mitteltaste immer; links mit Werkzeug "Verschieben" oder gedrückter Leertaste
  // auch über Elementen (die sonst das Ereignis für sich nähmen)
  // Ohne Bearbeitungsrecht verschiebt Linksziehen überall die Ansicht — auch über
  // einem Plan-Bild, das die ganze Fläche füllt; ein Klick öffnet Marker, Räume, Objekte
  const viewer = !board.value?.canEdit
  // Raum zeichnen: Klicks setzen Eckpunkte — auch über Elementen wie dem Plan-Bild
  // Ebenso beim Verorten: ein Klick setzt einen Passpunkt
  const clickTool = !viewer && ['area', 'geo'].includes(tool.value) && !spaceHeld.value ? tool.value : null
  if (clickTool === 'geo' && !canEditBase.value) return
  const leftPans = event.button === 0 && (viewer || clickTool || tool.value === 'pan' || spaceHeld.value)
  if ((event.button !== 1 && !leftPans) || pointerAction) return
  if (event.target.closest('.board-item-toolbar, .board-controls, .board-area-bar, .board-geo-point')) return
  event.preventDefault()
  event.stopPropagation()
  panning.value = true
  beginPointerAction({
    kind: 'pan',
    x: event.clientX,
    y: event.clientY,
    moved: false,
    middle: event.button === 1,
    viewerTarget: viewer ? event.target : null,
    toolClick: event.button === 0 ? clickTool : null,
    startX: event.clientX,
    startY: event.clientY,
  })
}

// ── Touch: Pinch-Zoom und Doppeltippen ────────────────────────────────────
// Ein Finger: wie die Maus (verschieben, antippen öffnet bzw. wählt aus). Kommt ein
// zweiter dazu, wird die laufende Aktion abgebrochen und mit beiden gezoomt und
// verschoben; danach passiert nichts mehr, bis alle Finger weg sind (kein Ruck).
const touches = new Map()
let pinch = null
let touchesBlocked = false
let lastTap = null

/** Liefert true, wenn das Ereignis als Teil einer Zwei-Finger-Geste verbraucht wurde. */
function trackTouchStart(event) {
  if (event.pointerType !== 'touch') return false
  if (!touches.size) {
    window.addEventListener('pointermove', onTouchMove)
    window.addEventListener('pointerup', onTouchEnd)
    window.addEventListener('pointercancel', onTouchEnd)
  }
  touches.set(event.pointerId, { x: event.clientX, y: event.clientY })
  if (touches.size < 2 && !touchesBlocked) return false
  event.preventDefault()
  event.stopPropagation()
  if (touches.size === 2 && !pinch) startPinch()
  return true
}

function touchCenter() {
  const [a, b] = [...touches.values()]
  const rect = viewport.value.getBoundingClientRect()
  return {
    x: (a.x + b.x) / 2 - rect.left,
    y: (a.y + b.y) / 2 - rect.top,
    distance: Math.max(1, Math.hypot(a.x - b.x, a.y - b.y)),
  }
}

function startPinch() {
  abortPointerAction()
  touchesBlocked = true
  lastTap = null
  const center = touchCenter()
  pinch = { center, zoom: zoom.value, offset: { ...offset.value } }
}

function onTouchMove(event) {
  if (!touches.has(event.pointerId)) return
  touches.set(event.pointerId, { x: event.clientX, y: event.clientY })
  if (!pinch || touches.size < 2) return
  const now = touchCenter()
  const start = pinch.center
  // Der Weltpunkt unter der Mitte der Finger bleibt unter der Mitte der Finger
  const worldX = (start.x - pinch.offset.x) / pinch.zoom
  const worldY = (start.y - pinch.offset.y) / pinch.zoom
  zoom.value = clampZoom(pinch.zoom * (now.distance / start.distance))
  offset.value = { x: now.x - worldX * zoom.value, y: now.y - worldY * zoom.value }
}

function onTouchEnd(event) {
  if (!touches.delete(event.pointerId)) return
  if (touches.size < 2) pinch = null
  if (!touches.size) {
    touchesBlocked = false
    window.removeEventListener('pointermove', onTouchMove)
    window.removeEventListener('pointerup', onTouchEnd)
    window.removeEventListener('pointercancel', onTouchEnd)
  }
}

function isDoubleTap(event) {
  const now = Date.now()
  const previous = lastTap
  lastTap = { time: now, x: event.clientX, y: event.clientY }
  if (!previous || now - previous.time > 320 || Math.hypot(event.clientX - previous.x, event.clientY - previous.y) > 30) return false
  lastTap = null
  return true
}

/**
 * Laufende Zeigeraktion abbrechen (zweiter Finger kam dazu): ohne Klick-Folgen; was
 * schon verschoben wurde, bleibt und wird gespeichert, Entwürfe fallen weg.
 */
function abortPointerAction() {
  const action = pointerAction
  if (!action) return
  if (action.kind === 'marquee') marquee.value = null
  else if (action.kind === 'connect') connectDraft.value = null
  else if (action.kind === 'event-item') {
    const drafts = { ...eventItemDrafts.value }
    delete drafts[action.entry.item.ItemID]
    eventItemDrafts.value = drafts
  } else if (action.kind === 'geo-point') {
    if (action.moved && !action.handle.draft) changedGeo()
  } else if (action.kind === 'move-group') {
    if (action.moved) action.starts.forEach((_, id) => scheduleSave(id))
  } else if (action.kind !== 'pan') {
    scheduleSave(action.item?.id ?? action.connection?.id)
  }
  pointerAction = null
  panning.value = false
  window.removeEventListener('pointermove', onPointerMove)
  window.removeEventListener('pointerup', endPointerAction)
}

// Ohne das startet Windows beim Mittelklick den Autoscroll-Modus
function onMouseDownCapture(event) {
  if (event.button === 1) event.preventDefault()
}

function startMove(item, event) {
  if (!board.value?.canEdit) return
  // Element einer Mehrfachauswahl: alle zusammen verschieben
  if (groupIds.value.has(item.id)) {
    const group = items.value.filter(entry => groupIds.value.has(entry.id))
    beginPointerAction({
      kind: 'move-group',
      item,
      clickedId: item.id,
      moved: false,
      starts: new Map(group.map(entry => [entry.id, { x: entry.x, y: entry.y }])),
      startWorld: screenToWorld(event.clientX, event.clientY),
    })
    return
  }
  beginPointerAction({
    kind: 'move',
    item,
    start: { x: item.x, y: item.y },
    startWorld: screenToWorld(event.clientX, event.clientY),
  })
}

function startResize(item, { handle, event }) {
  if (!board.value?.canEdit) return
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
  if (areaDraft.value) areaDraft.value.pointer = event.altKey ? cursorWorld : snapPoint(cursorWorld)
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
    // Ein leicht verwackelter Klick bleibt ein Klick (Eckpunkt setzen, Marker öffnen)
    const startX = pointerAction.startX ?? event.clientX
    const startY = pointerAction.startY ?? event.clientY
    const slop = event.pointerType === 'touch' ? 10 : 4
    if (Math.hypot(event.clientX - startX, event.clientY - startY) > slop) pointerAction.moved = true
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

  if (pointerAction.kind === 'marquee') {
    marquee.value = { ...marquee.value, x2: world.x, y2: world.y }
    return
  }
  if (pointerAction.kind === 'geo-point') {
    const action = pointerAction
    if (Math.hypot(event.clientX - action.startX, event.clientY - action.startY) > 3) action.moved = true
    if (action.moved) {
      action.handle.point.x = action.start.x + (world.x - action.startWorld.x)
      action.handle.point.y = action.start.y + (world.y - action.startWorld.y)
    }
    return
  }
  if (pointerAction.kind === 'event-item') {
    const action = pointerAction
    const x = action.start.x + (world.x - action.startWorld.x)
    const y = action.start.y + (world.y - action.startWorld.y)
    if (Math.hypot(x - action.start.x, y - action.start.y) * zoom.value > 3) action.moved = true
    if (action.moved) eventItemDrafts.value = { ...eventItemDrafts.value, [action.entry.item.ItemID]: { x, y } }
    return
  }
  if (pointerAction.kind === 'move-group') {
    // Das angefasste Element rastet ein, die anderen gehen um denselben Betrag mit
    const action = pointerAction
    const anchor = action.starts.get(action.item.id)
    const rawX = anchor.x + (world.x - action.startWorld.x)
    const rawY = anchor.y + (world.y - action.startWorld.y)
    const dx = (event.altKey ? rawX : snapToGrid(rawX)) - anchor.x
    const dy = (event.altKey ? rawY : snapToGrid(rawY)) - anchor.y
    if (dx || dy) action.moved = true
    items.value.forEach(entry => {
      const start = action.starts.get(entry.id)
      if (!start) return
      entry.x = start.x + dx
      entry.y = start.y + dy
    })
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
  } else if (pointerAction.kind === 'crop-pan') {
    applyCropPan(pointerAction, world)
  } else if (pointerAction.kind === 'crop-resize') {
    applyCropResize(pointerAction, world)
  } else if (pointerAction.kind === 'vertex') {
    applyVertex(pointerAction, event.altKey ? world : snapPoint(world))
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

  // Bilder behalten an den Ecken ihr Seitenverhältnis — an den Kanten lassen sie sich strecken
  if (action.item.type === 'image' && signX && signY) {
    const factor = Math.max(width / start.width, height / start.height)
    const minFactor = MIN_SIZE / Math.min(start.width, start.height)
    const maxFactor = MAX_SIZE / Math.max(start.width, start.height)
    const scale = Math.max(minFactor, Math.min(maxFactor, factor))
    width = start.width * scale
    height = start.height * scale
  }

  width = signX ? clampSize(width) : start.width
  height = signY ? clampSize(height) : start.height

  placeResized(action.item, start, signX, signY, width, height)
}

/**
 * Neue Größe übernehmen. Der festgehaltene Punkt liegt dem Griff gegenüber;
 * seine Weltposition bleibt gleich, daraus folgt der neue Mittelpunkt.
 */
function placeResized(item, start, signX, signY, width, height) {
  const rotation = start.rotation || 0
  const startCenter = { x: start.x + start.width / 2, y: start.y + start.height / 2 }
  const anchorBefore = rotateVector((-signX * start.width) / 2, (-signY * start.height) / 2, rotation)
  const anchorAfter = rotateVector((-signX * width) / 2, (-signY * height) / 2, rotation)
  const centerX = startCenter.x + anchorBefore.x - anchorAfter.x
  const centerY = startCenter.y + anchorBefore.y - anchorAfter.y

  item.width = width
  item.height = height
  item.x = centerX - width / 2
  item.y = centerY - height / 2
}

// ── Bild zuschneiden ───────────────────────────────────────────────────────
// Das Bild steht beim Zuschneiden still im Raum: Verschieben bewegt es unter
// dem Ausschnitt, die Griffe ändern den Ausschnitt (und damit die Größe des
// Elements), ohne das Bild zu skalieren. Gerechnet wird wie beim Größe-Ändern
// im Eigensystem des (ggf. gedrehten) Elements. Pixel je Bildanteil:
// sx = Breite / crop.w, sy = Höhe / crop.h.

function startCropping(item) {
  if (!board.value?.canEdit || item.type !== 'image' || !item.imageId) return
  stopEditing()
  groupIds.value = new Set()
  selection.value = { kind: 'item', id: item.id }
  croppingId.value = item.id
}

function stopCropping() {
  croppingId.value = null
}

function startCropPan(item, event) {
  if (!board.value?.canEdit) return
  beginPointerAction({
    kind: 'crop-pan',
    item,
    startCrop: { ...item.crop },
    startWorld: screenToWorld(event.clientX, event.clientY),
  })
}

function startCropResize(item, { handle, event }) {
  if (!board.value?.canEdit) return
  beginPointerAction({
    kind: 'crop-resize',
    item,
    handle,
    start: { x: item.x, y: item.y, width: item.width, height: item.height, rotation: item.rotation },
    startCrop: { ...item.crop },
    startWorld: screenToWorld(event.clientX, event.clientY),
  })
}

function localDelta(action, world) {
  return rotateVector(world.x - action.startWorld.x, world.y - action.startWorld.y, -(action.item.rotation || 0))
}

function applyCropPan(action, world) {
  const local = localDelta(action, world)
  const { startCrop, item } = action
  const sx = item.width / startCrop.w
  const sy = item.height / startCrop.h
  item.crop = normalizeCrop({ ...startCrop, x: startCrop.x - local.x / sx, y: startCrop.y - local.y / sy })
}

/** Eine Achse des Ausschnitts: Kante bewegen, das Bild bleibt stehen. */
function cropAxis(sign, delta, size, offset, share, scale) {
  if (!sign) return { size, offset, share }
  const minSize = Math.max(MIN_SIZE, MIN_CROP * scale)
  // Bis zum Bildrand: nach rechts/unten bleibt der Rest hinter dem Ausschnitt,
  // nach links/oben das, was davor liegt
  const maxSize = Math.min(MAX_SIZE, (sign > 0 ? 1 - offset : offset + share) * scale)
  const next = Math.max(minSize, Math.min(maxSize, size + sign * delta))
  const nextShare = next / scale
  return { size: next, offset: sign > 0 ? offset : offset + share - nextShare, share: nextShare }
}

function applyCropResize(action, world) {
  const local = localDelta(action, world)
  const { start, startCrop, handle } = action
  const signX = handle.includes('w') ? -1 : handle.includes('e') ? 1 : 0
  const signY = handle.includes('n') ? -1 : handle.includes('s') ? 1 : 0
  const sx = start.width / startCrop.w
  const sy = start.height / startCrop.h
  const xAxis = cropAxis(signX, local.x, start.width, startCrop.x, startCrop.w, sx)
  const yAxis = cropAxis(signY, local.y, start.height, startCrop.y, startCrop.h, sy)
  placeResized(action.item, start, signX, signY, xAxis.size, yAxis.size)
  action.item.crop = normalizeCrop({ x: xAxis.offset, y: yAxis.offset, w: xAxis.share, h: yAxis.share })
}

function zoomCropBy(item, factor) {
  if (!board.value?.canEdit || item.type !== 'image') return
  item.crop = zoomCrop(item.crop, factor)
  scheduleSave(item.id)
}

/** Ganzes Bild zeigen — in seinem eigenen Seitenverhältnis, Breite und Mitte bleiben. */
function resetCrop(item) {
  if (!board.value?.canEdit || item.type !== 'image') return
  const image = boardImages.value[item.imageId]
  item.crop = { ...FULL_CROP }
  if (image?.width && image?.height) {
    const centerY = item.y + item.height / 2
    item.height = clampSize(item.width * (image.height / image.width))
    item.y = centerY - item.height / 2
  }
  scheduleSave(item.id)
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
    if (pointerAction.moved || pointerAction.middle) {
      // nur geschwenkt
    } else if (event.pointerType === 'touch' && !pointerAction.toolClick && isDoubleTap(event)) {
      // Doppeltippen vergrößert an der Stelle (der Browser-Zoom ist auf der Fläche aus)
      const rect = viewport.value.getBoundingClientRect()
      zoomAt(event.clientX - rect.left, event.clientY - rect.top, 2)
    } else if (pointerAction.toolClick === 'area') {
      addAreaPoint(event)
    } else if (pointerAction.toolClick === 'geo') {
      addGeoPoint(event)
    } else if (pointerAction.viewerTarget) {
      openFromViewerClick(pointerAction.viewerTarget)
    } else {
      clearSelection()
    }
  } else if (pointerAction?.kind === 'event-item') {
    finishEventItemDrag(pointerAction)
  } else if (pointerAction?.kind === 'geo-point') {
    if (pointerAction.moved && !pointerAction.handle.draft) changedGeo()
  } else if (pointerAction?.kind === 'marquee') {
    finishMarquee(pointerAction.base)
  } else if (pointerAction?.kind === 'move-group') {
    if (pointerAction.moved) pointerAction.starts.forEach((_, id) => scheduleSave(id))
    // Klick ohne Ziehen auf ein Element der Mehrfachauswahl: nur noch dieses
    else setSelectedIds([pointerAction.clickedId])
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
  // Außerhalb, auf dem Ausgangselement oder auf einem Marker losgelassen: nichts anlegen
  if (!target || target.type === 'marker') return
  const drop = screenToWorld(event.clientX, event.clientY)
  const connection = createConnection(
    draft.fromId,
    draft.fromSide,
    target.id,
    nearestSide(target, drop),
    lastConnectionStyle.value
  )
  connections.value = [...connections.value, connection]
  groupIds.value = new Set()
  selection.value = { kind: 'connection', id: connection.id }
  scheduleSave(connection.id)
}

// ── Elemente & Verbindungen ────────────────────────────────────────────────

function selectItem(id) {
  if (croppingId.value && croppingId.value !== id) stopCropping()
  groupIds.value = new Set()
  selection.value = { kind: 'item', id }
}

/** IDs aller ausgewählten Elemente (einzeln oder mehrfach) */
function selectedIds() {
  if (groupIds.value.size) return [...groupIds.value]
  return selection.value?.kind === 'item' ? [selection.value.id] : []
}

/** Auswahl setzen: keins, eins (mit Griffen und Werkzeugleiste) oder mehrere */
function setSelectedIds(ids) {
  const list = [...new Set(ids)]
  stopEditing()
  if (list.length >= 2) {
    stopCropping()
    selection.value = null
    groupIds.value = new Set(list)
  } else if (list.length === 1) {
    selectItem(list[0])
  } else {
    clearSelection()
  }
}

function clearSelection() {
  selection.value = null
  groupIds.value = new Set()
}

/** Klick auf ein Element; mit Umschalt/Strg zur Auswahl hinzu bzw. wieder heraus */
function onItemSelect(id, event) {
  if (event && (event.shiftKey || event.ctrlKey || event.metaKey)) {
    const current = new Set(selectedIds())
    if (current.has(id)) current.delete(id)
    else current.add(id)
    setSelectedIds([...current])
    return
  }
  // In einer Mehrfachauswahl bleibt sie zum gemeinsamen Verschieben bestehen
  if (groupIds.value.has(id)) return
  selectItem(id)
}

function finishMarquee(base) {
  const box = marquee.value
  marquee.value = null
  if (!box) return
  const minX = Math.min(box.x1, box.x2)
  const maxX = Math.max(box.x1, box.x2)
  const minY = Math.min(box.y1, box.y2)
  const maxY = Math.max(box.y1, box.y2)
  // Nur geklickt: wie bisher die Auswahl aufheben (bzw. bei Umschalt behalten)
  if ((maxX - minX) * zoom.value < 3 && (maxY - minY) * zoom.value < 3) {
    setSelectedIds([...base])
    return
  }
  const next = new Set(base)
  items.value.filter(isSelectable).forEach(item => {
    const b = itemBounds(item)
    if (b.x <= maxX && b.x + b.width >= minX && b.y <= maxY && b.y + b.height >= minY) next.add(item.id)
  })
  setSelectedIds([...next])
}

function selectAll() {
  setSelectedIds(items.value.filter(isSelectable).map(item => item.id))
}

function setTool(next) {
  if (next !== 'area') areaDraft.value = null
  if (next !== 'geo') {
    geoDraft.value = null
    geoActiveId.value = null
  }
  if (next === 'area' || next === 'geo') clearSelection()
  tool.value = next
}

function selectConnection(id) {
  stopEditing()
  stopCropping()
  groupIds.value = new Set()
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
  const layerId = targetLayerId()
  if (!layerId) return
  const center = clientX === undefined ? viewportCenterWorld() : screenToWorld(clientX, clientY)
  const item = { ...createItem(type, center.x, center.y), layerId }
  // Marker: die Spitze sitzt dort, wo losgelassen bzw. in der Mitte
  if (item.type === 'marker') {
    item.x = snapToGrid(center.x) - item.width / 2
    item.y = snapToGrid(center.y) - item.height
  }
  items.value = [...items.value, item]
  selectItem(item.id)
  scheduleSave(item.id)
  if (item.type === 'marker') openPlanItem(item, true)
  else editingId.value = item.id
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
  if (groupIds.value.has(id)) groupIds.value = new Set([...groupIds.value].filter(entry => entry !== id))
  if (editingId.value === id) editingId.value = null
  if (croppingId.value === id) stopCropping()
  scheduleSave()
}

function removeConnection(id) {
  connections.value = connections.value.filter(entry => entry.id !== id)
  markDeleted(id)
  if (selection.value?.kind === 'connection' && selection.value.id === id) selection.value = null
  scheduleSave()
}

function removeSelection() {
  if (groupIds.value.size) [...groupIds.value].forEach(removeItem)
  else if (selectedItem.value) removeItem(selectedItem.value.id)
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
  if (item.type === 'marker') {
    openPlanItem(item, true)
    return
  }
  editingId.value = item.id
}

function stopEditing() {
  editingId.value = null
}

// Fenster verloren, während die Leertaste gedrückt war: keyup kommt dann nie an
function onWindowBlur() {
  spaceHeld.value = false
}

function onKeyup(event) {
  if (event.key === ' ') spaceHeld.value = false
}

function onKeydown(event) {
  if (!board.value?.canEdit) return
  if (editingId.value) {
    if (event.key === 'Escape') stopEditing()
    return
  }
  const tag = document.activeElement?.tagName
  if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return
  if (document.querySelector('dialog[open]')) return
  const mod = event.ctrlKey || event.metaKey
  const key = event.key.toLowerCase()
  if (event.key === ' ' && !croppingId.value) {
    event.preventDefault()
    spaceHeld.value = true
    return
  }
  // Beim Zuschneiden beenden Esc und Enter nur das Zuschneiden
  if (croppingId.value) {
    if (event.key === 'Escape' || event.key === 'Enter') {
      event.preventDefault()
      stopCropping()
    }
    return
  }
  if (tool.value === 'area') {
    if (event.key === 'Enter') { event.preventDefault(); finishArea(); return }
    if (event.key === 'Escape') { event.preventDefault(); cancelArea(); return }
    if (event.key === 'Backspace' || event.key === 'Delete') { event.preventDefault(); undoAreaPoint(); return }
  }
  if (tool.value === 'geo' && event.key === 'Escape') {
    event.preventDefault()
    if (geoDraft.value) removeGeoPoint(geoDraft.value.id)
    else setTool('select')
    return
  }
  if (!mod && key === 'r') { setTool(tool.value === 'area' ? 'select' : 'area'); return }
  if (!mod && key === 'g' && canEditBase.value) { setTool(tool.value === 'geo' ? 'select' : 'geo'); return }
  if (!mod && key === 'h') { setTool('pan'); return }
  if (!mod && key === 'v') { setTool('select'); return }
  if (mod && key === 'a') { event.preventDefault(); selectAll(); return }
  if (event.key === 'Escape' && tool.value === 'pan') { setTool('select'); return }

  if (groupIds.value.size) {
    if (event.key === 'Escape') clearSelection()
    else if (event.key === 'Delete' || event.key === 'Backspace') { event.preventDefault(); removeSelection() }
    else if (mod && key === 'd') { event.preventDefault(); duplicateGroup() }
    else if (zOrderShortcut(event)) { event.preventDefault(); arrangeSelection(zOrderShortcut(event)) }
    return
  }
  if (!selection.value) return

  if (event.key === 'Escape') {
    selection.value = null
  } else if (event.key === 'Delete' || event.key === 'Backspace') {
    event.preventDefault()
    removeSelection()
  } else if (event.key === 'Enter' && selectedItem.value) {
    event.preventDefault()
    if (selectedItem.value.type === 'image') startCropping(selectedItem.value)
    else startEditing(selectedItem.value)
  } else if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'd' && selectedItem.value) {
    event.preventDefault()
    duplicateItem(selectedItem.value)
  } else if (zOrderShortcut(event) && selectedItem.value) {
    event.preventDefault()
    arrangeSelection(zOrderShortcut(event))
  }
}

/**
 * Ausgewähltes Element in der Stapelfolge verschieben (die Reihenfolge im
 * Array ist die Zeichenreihenfolge, das letzte liegt oben).
 */
function arrangeSelection(action) {
  const ids = selectedIds()
  if (!ids.length) return
  // Nur innerhalb der eigenen Ebene — über die Ebenen hinweg entscheidet deren Reihenfolge
  const next = reorderItems(items.value, new Set(ids), action, item => item.layerId)
  if (!next) return
  items.value = next
  orderVersion += 1
  ids.forEach(id => scheduleSave(id))
}

/** Mehrfachauswahl duplizieren (Verbindungen zwischen den Kopien werden nicht mitkopiert) */
function duplicateGroup() {
  const copies = items.value
    .filter(item => groupIds.value.has(item.id))
    .map(item => ({ ...item, id: newItemId(), x: item.x + GRID, y: item.y + GRID }))
  items.value = [...items.value, ...copies]
  copies.forEach(copy => scheduleSave(copy.id))
  setSelectedIds(copies.map(copy => copy.id))
}

// ── Bilder ─────────────────────────────────────────────────────────────────

// ── Räume zeichnen und Eckpunkte bearbeiten ────────────────────────────────

function snapPoint(point) {
  return { x: snapToGrid(point.x), y: snapToGrid(point.y) }
}

/** Klick mit dem Werkzeug "Raum zeichnen": Eckpunkt setzen oder (am ersten Punkt) abschließen */
function addAreaPoint(pointerEvent) {
  const world = screenToWorld(pointerEvent.clientX, pointerEvent.clientY)
  const point = pointerEvent.altKey ? world : snapPoint(world)
  const draft = areaDraft.value ?? { points: [], pointer: null }
  const first = draft.points[0]
  if (first && draft.points.length >= 3) {
    const screenFirst = worldToScreen(first)
    const screenPoint = worldToScreen(point)
    if (Math.hypot(screenFirst.x - screenPoint.x, screenFirst.y - screenPoint.y) <= 12) {
      finishArea()
      return
    }
  }
  const last = draft.points[draft.points.length - 1]
  if (last && last.x === point.x && last.y === point.y) return
  areaDraft.value = { points: [...draft.points, point], pointer: point }
}

function undoAreaPoint() {
  if (!areaDraft.value) return
  const points = areaDraft.value.points.slice(0, -1)
  areaDraft.value = points.length ? { ...areaDraft.value, points } : null
}

function cancelArea() {
  if (areaDraft.value) areaDraft.value = null
  else setTool('select')
}

/** Gezeichneten Raum als Element anlegen — danach gleich den Namen eintippen */
function finishArea() {
  const points = areaDraft.value?.points ?? []
  if (points.length < 3) {
    showNotice('Ein Raum braucht mindestens drei Eckpunkte.')
    return
  }
  const layerId = targetLayerId()
  if (!layerId) return
  const item = { ...createAreaItem(points), layerId }
  items.value = [...items.value, item]
  areaDraft.value = null
  tool.value = 'select'
  selectItem(item.id)
  editingId.value = item.id
  scheduleSave(item.id)
}

// ── Verorten ───────────────────────────────────────────────────────────────

function readBasemapPreference() {
  try {
    return localStorage.getItem(BASEMAP_KEY) !== 'off'
  } catch {
    return true
  }
}

function toggleBasemap() {
  basemapPreferred.value = !basemapVisible.value
  try {
    localStorage.setItem(BASEMAP_KEY, basemapPreferred.value ? 'on' : 'off')
  } catch {
    // Gilt dann nur für diese Sitzung
  }
}

function changedGeo() {
  geoVersion++
  scheduleSave()
}

/** Klick mit dem Werkzeug "Verorten": neuen Passpunkt im Plan setzen (bzw. den offenen versetzen) */
function addGeoPoint(pointerEvent) {
  const world = screenToWorld(pointerEvent.clientX, pointerEvent.clientY)
  if (geoDraft.value) {
    geoDraft.value = { ...geoDraft.value, ...world }
    return
  }
  if (geo.value.points.length >= MAX_GEO_POINTS) {
    showNotice(`Mehr als ${MAX_GEO_POINTS} Passpunkte gehen nicht.`)
    return
  }
  geoDraft.value = { id: newGeoPointId(), ...world }
  geoActiveId.value = geoDraft.value.id
}

/** Ort auf der Karte für einen Passpunkt (neu oder zum Nachbessern) */
function locateGeoPoint(id, { lat, lng }) {
  if (geoDraft.value?.id === id) {
    geo.value.points.push({ ...geoDraft.value, lat, lng })
    geoDraft.value = null
  } else {
    const point = geo.value.points.find(entry => entry.id === id)
    if (!point) return
    point.lat = lat
    point.lng = lng
  }
  geoActiveId.value = id
  changedGeo()
}

function removeGeoPoint(id) {
  if (geoDraft.value?.id === id) {
    geoDraft.value = null
  } else {
    geo.value.points = geo.value.points.filter(point => point.id !== id)
    changedGeo()
  }
  if (geoActiveId.value === id) geoActiveId.value = null
}

function setGeoMode(mode) {
  geo.value.mode = mode
  changedGeo()
}

function clearGeo() {
  geo.value = emptyGeo()
  geoDraft.value = null
  geoActiveId.value = null
  stopLocate()
  changedGeo()
}

function startGeoPointDrag(handle, pointerEvent) {
  geoActiveId.value = handle.id
  beginPointerAction({
    kind: 'geo-point',
    handle,
    moved: false,
    start: { x: handle.point.x, y: handle.point.y },
    startWorld: screenToWorld(pointerEvent.clientX, pointerEvent.clientY),
    startX: pointerEvent.clientX,
    startY: pointerEvent.clientY,
  })
}

/** Eigenen Standort anzeigen (beim ersten Fix im Plan dorthin schwenken) bzw. wieder aus */
function toggleLocate() {
  if (locating.value) {
    stopLocate()
    return
  }
  if (!navigator.geolocation) {
    showNotice('Dieses Gerät kann seinen Standort nicht bestimmen.')
    return
  }
  locating.value = true
  let first = true
  geoWatchId = navigator.geolocation.watchPosition(
    position => {
      myPosition.value = {
        lat: position.coords.latitude,
        lng: position.coords.longitude,
        accuracy: position.coords.accuracy || 0,
      }
      if (!first || !geoTransform.value) return
      first = false
      const world = geoTransform.value.toWorld(myPosition.value.lat, myPosition.value.lng)
      const bounds = contentBounds()
      const inside = bounds
        && Math.abs(world.x - bounds.centerX) <= bounds.width / 2 + 200
        && Math.abs(world.y - bounds.centerY) <= bounds.height / 2 + 200
      if (inside) centerOn(world.x, world.y)
      else showNotice('Du bist gerade außerhalb dieses Plans.')
    },
    failure => {
      stopLocate()
      showNotice(failure.code === 1 ? 'Der Standort wurde nicht freigegeben.' : 'Der Standort konnte nicht bestimmt werden.')
    },
    { enableHighAccuracy: true, maximumAge: 5000, timeout: 20000 }
  )
}

function stopLocate() {
  if (geoWatchId !== null) navigator.geolocation?.clearWatch(geoWatchId)
  geoWatchId = null
  locating.value = false
  myPosition.value = null
}

function observeViewport(element) {
  viewportObserver?.disconnect()
  viewportObserver = null
  if (!element) return
  const measure = () => {
    viewportSize.value = { width: element.clientWidth, height: element.clientHeight }
  }
  measure()
  viewportObserver = new ResizeObserver(measure)
  viewportObserver.observe(element)
}

/** Eckpunkte einer Fläche in ihrem Eigensystem (Pixel ab der linken oberen Ecke, ungedreht) */
function localAreaPoints(item) {
  return item.points.map(([px, py]) => ({ x: px * item.width, y: py * item.height }))
}

function startVertexDrag(item, { index, event: pointerEvent }) {
  if (!board.value?.canEdit) return
  beginPointerAction({ kind: 'vertex', item, index })
  pointerEvent.preventDefault()
}

/** Weltpunkt in das Eigensystem der Fläche und den Eckpunkt dorthin legen */
function applyVertex(action, world) {
  const item = action.item
  const centerX = item.x + item.width / 2
  const centerY = item.y + item.height / 2
  const local = rotateVector(world.x - centerX, world.y - centerY, -(item.rotation || 0))
  const points = localAreaPoints(item)
  points[action.index] = { x: local.x + item.width / 2, y: local.y + item.height / 2 }
  fitAreaToLocalPoints(item, points)
}

/** Neuen Eckpunkt in der Mitte einer Kante einfügen und gleich ziehen */
function insertVertex(item, { index, event: pointerEvent }) {
  if (!board.value?.canEdit || item.points.length >= 200) return
  const before = item.points[index - 1]
  const after = item.points[index % item.points.length]
  item.points.splice(index, 0, [(before[0] + after[0]) / 2, (before[1] + after[1]) / 2])
  startVertexDrag(item, { index, event: pointerEvent })
}

function removeVertex(item, index) {
  if (!board.value?.canEdit || item.points.length <= 3) return
  const points = localAreaPoints(item)
  points.splice(index, 1)
  fitAreaToLocalPoints(item, points)
  scheduleSave(item.id)
}

// ── Marker und Räume: Details ──────────────────────────────────────────────

function openPlanItem(item, edit = false) {
  planItemModal.value?.open(item, { edit: edit && Boolean(board.value?.canEdit) })
}

function savePlanItem(item, changes) {
  const target = itemsById.value[item.id]
  if (!target || !board.value?.canEdit) return
  Object.assign(target, changes)
  scheduleSave(target.id)
}

/** Klick ohne Bearbeitungsrecht: Marker, Raum oder Objekt unter dem Zeiger öffnen */
function openFromViewerClick(target) {
  const eventItemId = target?.closest?.('.board-event-item')?.dataset?.eventItemId
  if (eventItemId) {
    const entry = eventItems.value.find(item => String(item.ItemID) === eventItemId)
    if (entry) eventItemModal.value?.open(entry)
    return
  }
  const itemId = target?.closest?.('.board-item')?.dataset?.itemId
  const item = itemId ? itemsById.value[itemId] : null
  if (item && (item.type === 'marker' || item.type === 'area')) openPlanItem(item)
}

// ── Ausgeliehene Objekte des Events ────────────────────────────────────────

function startEventItemDrag(entry, pointerEvent) {
  if (!board.value?.canEdit || pointerEvent.button !== 0) return
  pointerEvent.stopPropagation()
  pointerEvent.preventDefault()
  beginPointerAction({
    kind: 'event-item',
    entry,
    moved: false,
    start: { x: entry.x, y: entry.y },
    startWorld: screenToWorld(pointerEvent.clientX, pointerEvent.clientY),
  })
}

function finishEventItemDrag(action) {
  const id = action.entry.item.ItemID
  const draft = eventItemDrafts.value[id]
  if (!action.moved || !draft) {
    eventItemModal.value?.open(action.entry.item)
    return
  }
  saveEventItemPosition(id, draft)
}

/** Objekt auf dieses Board setzen bzw. verschieben — sofort gespeichert, nicht mit dem Board */
async function saveEventItemPosition(itemId, point) {
  if (!boardEvent.value || !board.value) return
  eventItemDrafts.value = { ...eventItemDrafts.value, [itemId]: point }
  try {
    eventItems.value = await orgEventsStore.savePlacement(boardEvent.value.ID, itemId, {
      MapID: board.value.id,
      Position: `${Math.round(point.x * 10) / 10},${Math.round(point.y * 10) / 10}`,
    })
  } catch (e) {
    showNotice(`Objekt konnte nicht gespeichert werden: ${e.message}`)
  } finally {
    const { [itemId]: _done, ...rest } = eventItemDrafts.value
    eventItemDrafts.value = rest
  }
}

function setEventLayerVisible(visible) {
  const overrides = { ...layerVisibility.value }
  if (visible) delete overrides[EVENT_LAYER_KEY]
  else overrides[EVENT_LAYER_KEY] = false
  layerVisibility.value = overrides
  if (board.value) writeVisibility(board.value.id, overrides)
}

/** "Platzieren" in der Ebenen-Liste: in die Mitte der Ansicht, danach verschieben */
function placeEventItem(itemId) {
  if (!board.value?.canEdit) return
  setEventLayerVisible(true)
  saveEventItemPosition(itemId, viewportCenterWorld())
}

function focusEventItem(itemId) {
  const entry = placedEventItems.value.find(candidate => candidate.item.ItemID === itemId)
  if (!entry) return
  setEventLayerVisible(true)
  centerOn(entry.x, entry.y)
}

// ── Ebenen bearbeiten ──────────────────────────────────────────────────────

function layerById(id) {
  return layers.value.find(layer => layer.id === id) ?? null
}

/** Aktive Ebene: muss im Kontext liegen — sonst die oberste bearbeitbare (bzw. oberste) */
function ensureActiveLayer() {
  const list = contextLayers.value
  const current = list.find(layer => layer.id === activeLayerId.value)
  if (current && (!board.value?.canEdit || canEditLayer(current))) return
  const editableLayers = list.filter(canEditLayer)
  activeLayerId.value = (editableLayers[editableLayers.length - 1] ?? list[list.length - 1])?.id ?? null
}

/** Ebene für Neues: die aktive. Ausgeblendet wird sie dafür eingeblendet, gesperrt geht es nicht. */
function targetLayerId() {
  ensureActiveLayer()
  let layer = layerById(activeLayerId.value)
  // Event-Verwalter ohne eigene Ebene: eine für das Event anlegen
  if (layer && !canEditLayer(layer) && canEditEvent.value) {
    layer = addLayer(true)
    if (layer) patchLayer(layer, { title: contextEvent.value?.Title?.slice(0, 100) || layer.title })
  }
  if (!layer) return null
  if (!canEditLayer(layer)) {
    showNotice('Auf dem Grundplan darfst du nichts ändern.')
    return null
  }
  if (layer.locked) {
    showNotice(`Die Ebene „${layer.title}“ ist gesperrt — entsperre sie oder wähle eine andere.`)
    return null
  }
  if (!visibleLayerIds.value.has(layer.id)) setLayerVisible(layer, true)
  return layer.id
}

/** Eigene Sichtbarkeit einer Ebene (nur für diese Person, pro Gerät gemerkt) */
function setLayerVisible(layer, visible) {
  if (!layer) return
  const overrides = { ...layerVisibility.value }
  // Entspricht es der Vorgabe des Boards, braucht es keine eigene Einstellung
  if (visible === !layer.hidden) delete overrides[layer.id]
  else overrides[layer.id] = visible
  layerVisibility.value = overrides
  if (board.value) writeVisibility(board.value.id, overrides)
  dropUnselectable()
}

/** Auswahl auf ausgeblendeten oder gesperrten Ebenen aufheben */
function dropUnselectable() {
  const ids = selectedIds()
  const keep = ids.filter(id => itemsById.value[id] && isSelectable(itemsById.value[id]))
  if (keep.length !== ids.length) setSelectedIds(keep)
  if (selectedConnection.value && !visibleConnections.value.includes(selectedConnection.value)) selection.value = null
}

function patchLayer(layer, changes) {
  if (!layer || !canEditLayer(layer)) return
  Object.assign(layer, changes)
  scheduleSave(layer.id)
  dropUnselectable()
}

/**
 * Neue Ebene — im Grundplan oder (eventScoped) für das gewählte Event — direkt über
 * der aktiven, wenn die von derselben Art ist, sonst zuoberst ihrer Art. Sie wird aktiv.
 */
function addLayer(eventScoped = false) {
  const eventId = eventScoped ? contextEventId.value : null
  if (layers.value.length >= MAX_LAYERS || (eventId ? !canEditEvent.value : !canEditBase.value)) return null
  const layer = createLayer(layers.value, eventId)
  const sameKind = entry => (entry.eventId ?? null) === eventId
  const active = layers.value.findIndex(entry => entry.id === activeLayerId.value && sameKind(entry))
  const lastOfKind = layers.value.reduce((last, entry, position) => (sameKind(entry) ? position : last), -1)
  const index = active >= 0 ? active : lastOfKind
  const next = [...layers.value]
  next.splice(index < 0 ? next.length : index + 1, 0, layer)
  layers.value = next
  orderVersion += 1
  activeLayerId.value = layer.id
  scheduleSave(layer.id)
  return layer
}

/** Ebene samt ihren Elementen löschen — die letzte Ebene bleibt immer. */
function removeLayer(layer) {
  if (!layer || !canEditLayer(layer)) return
  // Der Grundplan behält immer mindestens eine Ebene
  if (!layer.eventId && layers.value.filter(entry => !entry.eventId).length <= 1) return
  items.value.filter(item => item.layerId === layer.id).map(item => item.id).forEach(removeItem)
  layers.value = layers.value.filter(entry => entry.id !== layer.id)
  markDeleted(layer.id)
  ensureActiveLayer()
  scheduleSave()
}

/** Ebene über (above) bzw. unter eine andere derselben Art (Grundplan/Event) legen */
function moveLayer(layerId, targetId, above) {
  const layer = layerById(layerId)
  const target = layerById(targetId)
  if (!layer || !target || layer === target || !canEditLayer(layer)) return
  if ((layer.eventId ?? null) !== (target.eventId ?? null)) return
  const next = layers.value.filter(entry => entry !== layer)
  const index = next.indexOf(target)
  next.splice(above ? index + 1 : index, 0, layer)
  if (next.every((entry, position) => entry === layers.value[position])) return
  layers.value = next
  orderVersion += 1
  scheduleSave(layer.id)
}

/** Ausgewählte Elemente auf eine andere Ebene legen */
function moveSelectionToLayer(layerId) {
  const layer = layerById(layerId)
  if (!layer || !canEditLayer(layer)) return
  selectedIds().forEach(id => {
    const item = itemsById.value[id]
    if (!item || item.layerId === layerId) return
    item.layerId = layerId
    scheduleSave(id)
  })
  activeLayerId.value = layerId
  if (!visibleLayerIds.value.has(layerId)) setLayerVisible(layer, true)
  dropUnselectable()
}

/** Element aus der Ebenen-Liste: hinscrollen und (wenn möglich) auswählen */
function focusItem(id) {
  const item = itemsById.value[id]
  if (!item) return
  if (!visibleLayerIds.value.has(item.layerId)) setLayerVisible(layerById(item.layerId), true)
  const bounds = itemBounds(item)
  centerOn(bounds.centerX, bounds.centerY)
  if (board.value?.canEdit && isSelectable(item)) selectItem(item.id)
}

// Schnittstelle für das Ebenen-Panel rechts in der Text-Seite (TextBoardLayersPanel).
// TextPageView stellt `textPlanPanel` bereit; Board meldet sich dort an und ab.
const planPanel = inject('textPlanPanel', null)
const layersPanel = reactive({
  layers: contextLayers,
  items,
  // Event-Kontext: Abschnitte "Event" und "Grundplan" mit eigenen Rechten
  contextEvent,
  canEditBase,
  canEditEvent,
  canEditLayer,
  // Umgebungskarte als unterste, virtuelle Ebene
  basemapAvailable,
  basemapVisible,
  toggleBasemap,
  activeLayerId,
  maxLayers: MAX_LAYERS,
  selectedIds: computed(() => new Set(selectedIds())),
  canEdit: computed(() => Boolean(board.value?.canEdit)),
  isVisible: layer => visibleLayerIds.value.has(layer.id),
  setActive: id => { activeLayerId.value = id },
  setVisible: setLayerVisible,
  patch: patchLayer,
  add: addLayer,
  remove: removeLayer,
  move: moveLayer,
  moveSelection: moveSelectionToLayer,
  focusItem,
  // Virtuelle Ebene "Objekte" (nur Boards eines Events)
  hasEvent: computed(() => Boolean(boardEvent.value)),
  boardId: computed(() => board.value?.id ?? null),
  eventItems,
  eventPlans,
  eventLayerVisible,
  setEventLayerVisible,
  placeEventItem,
  focusEventItem,
  openEventItem: item => eventItemModal.value?.open(item),
})

function imageUrlFor(item) {
  return localImageUrls.get(item.id) ?? boardImages.value[item.imageId]?.url ?? null
}

function showNotice(message) {
  notice.value = message
  clearTimeout(noticeTimer)
  noticeTimer = setTimeout(() => { notice.value = '' }, NOTICE_MS)
}

function setUploading(id, active) {
  const next = new Set(uploadingIds.value)
  if (active) next.add(id)
  else next.delete(id)
  uploadingIds.value = next
}

/** "Bild" in der Leiste: ohne Speicher erst erklären, sonst Dateiauswahl. */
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
  showNotice(legacyImageCount.value
    ? 'Bunny-Speicher verknüpft — die alten Bilder werden gleich dorthin verschoben.'
    : 'Bunny-Speicher verknüpft — jetzt kannst du Bilder einfügen.')
}

/**
 * Bilder aufs Board bringen: erst lokal anzeigen, dann hochladen und erst
 * danach speichern. Mehrere Bilder werden leicht versetzt abgelegt.
 */
async function addImages(files, center) {
  if (!board.value?.canEdit || !files.length) return
  if (!imageStorage.value?.configured) {
    storageModal.value?.open()
    return
  }
  await Promise.all(files.map((file, index) =>
    addImage(file, { x: center.x + index * GRID * 2, y: center.y + index * GRID * 2 })
  ))
}

async function addImage(file, center) {
  let prepared
  try {
    prepared = await prepareBoardImage(file)
  } catch (e) {
    showNotice(`${file.name}: ${e.message}`)
    return
  }

  const layerId = targetLayerId()
  if (!layerId) return
  const item = { ...createImageItem(center.x, center.y, prepared.width, prepared.height), layerId }
  localImageUrls.set(item.id, URL.createObjectURL(prepared.blob))
  setUploading(item.id, true)
  pendingIds.add(item.id)
  items.value = [...items.value, item]
  selectItem(item.id)

  const form = new FormData()
  const extension = prepared.blob.type.split('/')[1] || 'jpg'
  form.append('file', prepared.blob, `bild.${extension}`)
  let result
  try {
    result = await apiPostForm(`/maps/boardimage/${board.value.id}`, form)
  } catch (e) {
    result = { success: false, error: e.message }
  }

  setUploading(item.id, false)
  // Inzwischen gelöscht? Dann nur aufräumen
  const current = items.value.find(entry => entry.id === item.id)
  if (!result?.success || !current) {
    discardLocalImage(item.id)
    if (result?.needsStorage) {
      imageStorage.value = { ...imageStorage.value, configured: false }
      storageModal.value?.open()
    } else if (!result?.success) {
      showNotice(`Bild konnte nicht hochgeladen werden: ${result?.error || 'unbekannter Fehler'}`)
    }
    return
  }

  const image = result.data.image
  boardImages.value = { ...boardImages.value, [image.id]: image }
  current.imageId = image.id
  scheduleSave(current.id)
}

/** Ein nie gespeichertes Bild-Element wieder entfernen. */
function discardLocalImage(id) {
  const url = localImageUrls.get(id)
  if (url) URL.revokeObjectURL(url)
  localImageUrls.delete(id)
  pendingIds.delete(id)
  items.value = items.value.filter(entry => entry.id !== id)
  connections.value = connections.value.filter(entry => entry.fromId !== id && entry.toId !== id)
  if (selection.value?.id === id) selection.value = null
}

/** Bild-Links sind signiert und laufen ab — dann neue holen (höchstens einmal pro Minute). */
async function refreshImages() {
  if (!board.value || Date.now() - imagesRefreshedAt < IMAGE_REFRESH_MS) return
  imagesRefreshedAt = Date.now()
  try {
    const result = await apiGet(`/maps/boardimages/${board.value.id}`, false)
    if (result?.images) boardImages.value = { ...boardImages.value, ...result.images }
    if (result?.storage) imageStorage.value = result.storage
  } catch {
    // Beim nächsten Fehler erneut
  }
}

function onDragOver(event) {
  if (!board.value?.canEdit || !isFileDrag(event)) return
  event.preventDefault()
  event.dataTransfer.dropEffect = 'copy'
  fileOver.value = true
}

function onDragLeave(event) {
  // Nur beim Verlassen der Zeichenfläche, nicht beim Wechsel zwischen Kindelementen
  if (!viewport.value?.contains(event.relatedTarget)) fileOver.value = false
}

function onDrop(event) {
  if (!board.value?.canEdit || !isFileDrag(event)) return
  event.preventDefault()
  fileOver.value = false
  const files = imageFilesFrom(event.dataTransfer)
  if (!files.length) {
    showNotice('Nur Bilder lassen sich aufs Board ziehen.')
    return
  }
  addImages(files, screenToWorld(event.clientX, event.clientY))
}

/** Strg+V: Bilder aus der Zwischenablage an den Zeiger (sonst in die Mitte). */
function onPaste(event) {
  if (!board.value?.canEdit || editingId.value) return
  const tag = document.activeElement?.tagName
  if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return
  const files = imageFilesFrom(event.clipboardData)
  if (!files.length) return
  event.preventDefault()
  addImages(files, cursorWorld ?? viewportCenterWorld())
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
  const sentOrderVersion = orderVersion
  const sentGeoVersion = geoVersion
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
    savedOrderVersion = sentOrderVersion
    savedGeoVersion = sentGeoVersion
    pendingIds.clear()
    deletedIds.clear()
    // Was nicht mitgeschickt wurde, muss den nächsten Abgleich überleben
    items.value.forEach(item => { if (isUnsaved(item)) pendingIds.add(item.id) })
    connections.value.forEach(connection => { if (isUnsaved(connection)) pendingIds.add(connection.id) })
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

/** Noch hochladende Bilder (und Verbindungen daran) bleiben außen vor, bis die Datei da ist. */
function isUnsaved(entry) {
  return uploadingIds.value.has(entry.id) || uploadingIds.value.has(entry.fromId) || uploadingIds.value.has(entry.toId)
}

function postBoard() {
  const payload = {
    title: title.value,
    items: items.value.filter(item => !isUnsaved(item)),
    connections: connections.value.filter(connection => !isUnsaved(connection)),
    layers: layers.value,
    version: boardVersion.value,
  }
  // Verortung nur, wenn sie hier geändert wurde — sonst bleibt die gespeicherte
  if (geoVersion !== savedGeoVersion) payload.geo = geo.value.points.length ? geo.value : null
  return apiPost(`/maps/saveboard/${board.value.id}`, payload)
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
  if (payload.images && typeof payload.images === 'object') {
    boardImages.value = { ...boardImages.value, ...payload.images }
  }
  if (!Array.isArray(payload.items)) return

  const keepOrder = orderVersion !== savedOrderVersion
  layers.value = mergeCollection(layers.value, normalizeLayers(payload.layers), pendingIds, deletedIds, keepOrder)
  if (!layers.value.length) layers.value = normalizeLayers([])
  items.value = assignLayers(
    mergeCollection(items.value, payload.items.map(normalizeItem), pendingIds, deletedIds, keepOrder),
    layers.value
  )
  ensureActiveLayer()
  const known = new Set(items.value.map(item => item.id))
  connections.value = mergeCollection(
    connections.value,
    (payload.connections ?? []).map(normalizeConnection),
    pendingIds,
    deletedIds
  ).filter(entry => known.has(entry.fromId) && known.has(entry.toId))

  if (!titleDirty && typeof payload.title === 'string') title.value = payload.title
  // Verortung als Ganzes: die eigene, ungespeicherte gewinnt
  if (geoVersion === savedGeoVersion && 'geo' in payload) {
    const remote = normalizeGeo(payload.geo)
    if (JSON.stringify(remote) !== JSON.stringify(geo.value)) geo.value = remote
  }
  if (editingId.value && !known.has(editingId.value)) editingId.value = null
  if (croppingId.value && !known.has(croppingId.value)) croppingId.value = null
  if (selection.value && !selectedItem.value && !selectedConnection.value) selection.value = null
  dropUnselectable()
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

async function loadBoard(keepView = false) {
  if (!keepView) loading.value = true
  error.value = null
  try {
    const context = route.query.event
    const query = context !== undefined && context !== null && context !== '' ? `?event=${encodeURIComponent(context)}` : ''
    const result = await apiGet(`/maps/view/${props.mapId ?? route.params.id}${query}`, false)
    if (result.map?.type !== 'board') throw new Error('Das angeforderte Element ist kein Board.')
    serverCanEdit = !!result.map.canEdit
    serverCanEditRef.value = serverCanEdit
    linkedEvents.value = result.map.linkedEvents || []
    board.value = { ...result.map, canEdit: false }
    title.value = result.map.title || ''
    boardVersion.value = Number(result.map.boardVersion ?? 0)
    boardImages.value = result.map.boardImages || {}
    imageStorage.value = result.map.imageStorage || null
    legacyImageCount.value = Number(result.map.legacyImageCount || 0)
    rooms.value = result.map.rooms || []
    boardEvent.value = result.map.event || null
    refreshCanEdit()
    eventPlans.value = result.map.eventPlans || []
    eventItems.value = result.map.items || []
    geo.value = normalizeGeo(result.map.boardGeo)
    tiles.value = result.map.tiles || null
    geoHint.value = result.map.geoHint || null
    layers.value = normalizeLayers(result.map.boardLayers)
    layerVisibility.value = readVisibility(result.map.id)
    // Oberste Ebene vorauswählen: dort landet Neues sichtbar über dem Rest
    activeLayerId.value = null
    items.value = assignLayers((result.map.boardItems || []).map(normalizeItem), layers.value)
    const known = new Set(items.value.map(item => item.id))
    connections.value = (result.map.boardConnections || [])
      .map(normalizeConnection)
      .filter(entry => known.has(entry.fromId) && known.has(entry.toId))
    ensureActiveLayer()
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
    if (!keepView) requestAnimationFrame(centerBoard)
  }
}

/** Bearbeiten: Seite im Bearbeiten-Modus oder (Event-Verwalter) "Event-Ebenen bearbeiten" */
function refreshCanEdit() {
  if (!board.value) return
  const editMode = props.editable || eventEditing.value
  board.value.canEdit = editMode && (serverCanEdit || contextManage.value)
}

function toggleEventEditing() {
  eventEditing.value = !eventEditing.value
  if (!eventEditing.value) leaveEditing()
  refreshCanEdit()
}

/** Ansicht wechseln: Grundplan (null) oder ein Event — steht in der URL (?event=, 0 = Grundplan) */
function setContext(eventId) {
  router.replace({ query: { ...route.query, event: eventId ?? 0 } })
}

/** Beim Verlassen des Bearbeitens nichts halb Begonnenes stehen lassen */
function leaveEditing() {
  if (tool.value === 'geo' || tool.value === 'area') setTool('select')
  if (saveTimer !== null) saveBoard()
  clearSelection()
  editingId.value = null
  croppingId.value = null
  marquee.value = null
}

watch(viewport, observeViewport)

watch([saveState, saveError], ([state, message]) => emit('save-state', { state, error: message }), { immediate: true })

watch(() => props.editable, editable => {
  if (!board.value) return
  if (!editable && !eventEditing.value) leaveEditing()
  if (editable) eventEditing.value = false
  refreshCanEdit()
})

// Anderer Event-Kontext: Inhalt, Event und Objekte neu laden, Ansicht behalten
watch(() => route.query.event, async (next, previous) => {
  if (!board.value || next === previous) return
  if (saveTimer !== null) await saveBoard()
  eventEditing.value = false
  leaveEditing()
  await loadBoard(true)
  ensureActiveLayer()
})

onMounted(async () => {
  lastConnectionStyle.value = readConnectionStyle()
  showCursors.value = readShowCursors()
  document.addEventListener('keydown', onKeydown)
  document.addEventListener('keyup', onKeyup)
  window.addEventListener('blur', onWindowBlur)
  document.addEventListener('paste', onPaste)
  document.addEventListener('visibilitychange', onVisibilityChange)
  await loadBoard()
  if (board.value) {
    scheduleSync()
    if (planPanel) planPanel.layers = layersPanel
  }
})

onUnmounted(() => {
  if (planPanel?.layers === layersPanel) planPanel.layers = null
  stopLocate()
  viewportObserver?.disconnect()
  if (saveTimer !== null) saveBoard()
  clearTimeout(syncTimer)
  // Abmelden, damit der eigene Zeiger bei den anderen sofort verschwindet
  if (board.value) apiPost(`/maps/boardsync/${board.value.id}`, { leave: true }).catch(() => {})
  document.removeEventListener('keydown', onKeydown)
  document.removeEventListener('keyup', onKeyup)
  window.removeEventListener('blur', onWindowBlur)
  document.removeEventListener('paste', onPaste)
  document.removeEventListener('visibilitychange', onVisibilityChange)
  clearTimeout(noticeTimer)
  localImageUrls.forEach(url => URL.revokeObjectURL(url))
  window.removeEventListener('pointermove', onPointerMove)
  window.removeEventListener('pointerup', endPointerAction)
  window.removeEventListener('pointermove', onTouchMove)
  window.removeEventListener('pointerup', onTouchEnd)
  window.removeEventListener('pointercancel', onTouchEnd)
})
</script>
