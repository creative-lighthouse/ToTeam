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
          <!-- Was auf der Zeitachse zu sehen ist: je Art ein Schalter -->
          <span ref="showMenu" class="timeline-show">
            <AppIconButton
              variant="ghost"
              aria-label="Anzeige: was im Zeitablauf zu sehen ist"
              title="Anzeige"
              aria-haspopup="dialog"
              :aria-expanded="showMenuOpen"
              :class="{ 'timeline-show_button--filtered': hiddenKinds > 0 }"
              @click="showMenuOpen = !showMenuOpen"
            >
              <ListFilterIcon :size="18" />
            </AppIconButton>
            <div v-if="showMenuOpen" class="timeline-show_panel modalform" role="dialog" aria-label="Anzeige" @keydown.esc.stop="showMenuOpen = false">
              <AppToggle
                v-for="option in SHOW_OPTIONS"
                :key="option.key"
                v-model="show[option.key]"
                :label="option.label"
              />
            </div>
          </span>
          <!-- Player der geladenen Musik -->
          <span v-if="mixClips.length" class="timeline-player" role="group" aria-label="Musik">
            <AppIconButton variant="ghost" aria-label="Zum Anfang der Musik" title="Zum Anfang" @click="resetPlayback">
              <SkipBackIcon :size="18" />
            </AppIconButton>
            <AppIconButton
              variant="primary"
              :aria-label="playing ? 'Pausieren' : 'Abspielen'"
              :title="playing ? 'Pausieren' : 'Abspielen'"
              @click="togglePlayback"
            >
              <PauseIcon v-if="playing" :size="18" />
              <PlayIcon v-else :size="18" />
            </AppIconButton>
            <span class="timeline-player_info">
              <span class="timeline-player_title">{{ playerTitle }}</span>
              <span class="timeline-player_time">{{ playerTime }}</span>
            </span>
            <AppIconButton variant="ghost" aria-label="Musik schließen" title="Schließen" @click="stopPlayback">
              <XIcon :size="18" />
            </AppIconButton>
          </span>
          <label v-if="hasAudio" class="timeline-volume" title="Lautstärke der Musik">
            <component :is="volume > 0 ? Volume2Icon : VolumeXIcon" :size="16" aria-hidden="true" />
            <input
              v-model.number="volume"
              type="range"
              min="0"
              max="1"
              step="0.05"
              aria-label="Lautstärke der Musik"
            />
          </label>
          <template v-if="editable">
            <AppButton size="small" variant="secondary" @click="openSettings">Einstellungen</AppButton>
            <ContextMenu ref="layerMenu" />
          </template>
        </div>
      </div>

      <p v-if="editable" class="timeline-help">
        Klicke in eine Zeile, um dort einen Punkt, einen neuen Verlauf, Musik oder ein Bild anzulegen. Ein Klick auf eine
        Linie wählt sie, ein weiterer setzt dort einen Punkt; Rechtsklick oder langes Drücken macht die Strecke zum Bereich
        (z.B. „Pause“) oder dupliziert den Verlauf. Alt beim Ziehen: ohne Raster. Strg und Mausrad zoomen.
      </p>
      <p v-else-if="!timeline.points.length && !timeline.characters.length && !timeline.clips.length" class="timeline-help">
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
            <div class="timeline-axis_head">
              <!-- Die ganze Show: Skript aller Rollen nach der Zeit und alle Verläufe -->
              <button type="button" class="timeline-show-button" title="Den ganzen Ablauf abspielen" @click="openShowPlayer">
                <PlayIcon :size="16" aria-hidden="true" />
                <span>Ablauf</span>
              </button>
            </div>
            <div class="timeline-axis_track" :class="{ 'is-seekable': !!mixRange }" @pointerdown="onSeekPointerDown">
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
              <!-- Musik und Bilder: Balken oben in der Zeile, so lang wie ihre Zeitspanne -->
              <div
                v-for="entry in clipsByLayer[layer.id].entries"
                :key="entry.clip.id"
                v-context-menu.pointer="editable ? (event => openClipMenu(event, entry.clip)) : null"
                class="timeline-clip"
                :class="[`timeline-clip--${entry.clip.kind}`, {
                  'has-wave': !!wavePaths[entry.clip.fileId] && entry.clip.kind === 'audio',
                  'is-editable': editable,
                  'is-dragging': drag?.clip === entry.clip,
                  'is-playing': playing && inMix(entry.clip),
                  'is-loaded': inMix(entry.clip),
                }]"
                :style="clipStyle(entry)"
                :title="clipHint(entry.clip)"
                @click.stop="onClipClick(entry.clip)"
                @pointerdown="onClipPointerDown($event, entry.clip, 'move')"
              >
                <img
                  v-if="entry.clip.kind === 'image' && images[entry.clip.fileId]?.url"
                  class="timeline-clip_image"
                  :src="images[entry.clip.fileId].url"
                  alt=""
                  draggable="false"
                  @error="onClipImageError"
                  @load="$event.target.style.visibility = ''"
                />
                <!-- Lautstärkekurve der Datei (beim Hochladen ermittelt); ohne sie bleiben die Streifen -->
                <svg
                  v-if="entry.clip.kind === 'audio' && wavePaths[entry.clip.fileId]"
                  class="timeline-clip_wave"
                  :viewBox="`0 0 ${audioFiles[entry.clip.fileId].peaks.length} 100`"
                  preserveAspectRatio="none"
                  aria-hidden="true"
                >
                  <path :d="wavePaths[entry.clip.fileId]" />
                </svg>
                <button
                  v-if="entry.clip.kind === 'audio'"
                  type="button"
                  class="timeline-clip_play"
                  :aria-label="inMix(entry.clip) ? `${clipTitle(entry.clip)} aus der Wiedergabe nehmen` : `${clipTitle(entry.clip)} ${mixIds.length ? 'dazuschalten' : 'abspielen'}`"
                  :title="inMix(entry.clip) ? 'Aus der Wiedergabe nehmen' : (mixIds.length ? 'Dazuschalten' : 'Abspielen')"
                  @pointerdown.stop
                  @click.stop="togglePlay(entry.clip)"
                >
                  <Volume2Icon v-if="inMix(entry.clip)" :size="13" />
                  <PlayIcon v-else :size="13" />
                </button>
                <span class="timeline-clip_title">{{ clipTitle(entry.clip) }}</span>
                <button
                  v-if="editable"
                  type="button"
                  class="timeline-clip_remove"
                  :aria-label="`${clipTitle(entry.clip)} entfernen`"
                  title="Entfernen"
                  @pointerdown.stop
                  @click.stop="removeClip(entry.clip)"
                >
                  <XIcon :size="13" />
                </button>
                <template v-if="editable && entry.clip.kind === 'image'">
                  <span class="timeline-clip_edge timeline-clip_edge--start" @pointerdown.stop="onClipPointerDown($event, entry.clip, 'start')" />
                  <span class="timeline-clip_edge timeline-clip_edge--end" @pointerdown.stop="onClipPointerDown($event, entry.clip, 'end')" />
                </template>
              </div>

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
                  v-context-menu.pointer="editable ? (event => openPointMenu(event, entry.point)) : null"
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

          <!-- Nadel der geladenen Musik: über die ganze Höhe, wandert mit der Wiedergabe.
               Gezogen wird am Griff oben (oder in der Zeitachse) — die Linie selbst lässt
               Klicks durch, damit man genau an ihr Punkte setzen kann. -->
          <div
            v-if="playhead !== null"
            class="timeline-playhead"
            :class="{ 'is-paused': !playing }"
            :style="{ transform: `translateX(${playhead * pxPerSecond}px)` }"
          >
            <span
              class="timeline-playhead_grip"
              role="slider"
              tabindex="0"
              aria-label="Stelle in der Musik"
              :aria-valuemin="Math.round(mixRange.start)"
              :aria-valuemax="Math.round(mixRange.end)"
              :aria-valuenow="Math.round(playhead)"
              :aria-valuetext="formatTimelineTime(Math.floor(playhead))"
              @pointerdown="onSeekPointerDown"
              @keydown="onNeedleKeydown"
              @click.stop
            />
            <span class="timeline-playhead_time" aria-hidden="true">{{ formatTimelineTime(Math.floor(playhead)) }}</span>
          </div>

          <!-- Die senkrechten Zeitlinien: über alle Zeilen bis zum unteren Rand -->
          <div class="timeline-rows_grid" aria-hidden="true" />

          <TimelineTracks
            v-if="shownCharacters.length"
            class="timeline-rows_tracks"
            :class="{ 'is-dragging': !!drag }"
            :characters="shownCharacters"
            :layer-index="layerIndex"
            :duration="timeline.duration"
            :px-per-second="pxPerSecond"
            :row-tops="rowLayout.tops"
            :row-heights="rowLayout.heights"
            :track-slots="trackSlots"
            :editable="editable"
            :selected="selectedWaypoint"
            :active-track-id="activeTrackId"
            :dragged-waypoint="drag?.moved ? drag.waypoint ?? null : null"
            @line-menu="openLineMenu"
            @play="openRolePlayer"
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
      :storage-ready="storageInfo.configured"
      :add-clip="addClip"
      @needs-storage="storageModal?.openDirect()"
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

    <!-- Ohne Bunny-Speicher: einrichten (wer darf) bzw. Hinweis, an wen man sich wendet -->
    <BoardImageStorageModal
      ref="storageModal"
      :storage="storageInfo"
      title="Musik und Bilder im Zeitablauf"
      subject="Musik und Bilder in Zeitabläufen"
      @configured="textStore.fetchIndex(textStore.organizationId)"
    />

    <!-- Rollen-Player: Vorschau eines Verlaufs über die Zeit -->
    <TimelineRolePlayer
      ref="rolePlayer"
      v-model:volume="volume"
      :timeline="timeline"
      :images="images"
      :audio="audioFiles"
      :cues="page.TypeData?.ScriptCues ?? []"
      :roles="page.TypeData?.Roles ?? []"
      @media-error="refreshMedia"
    />

    <!-- Player für die ganze Show: Skript nach der Zeit und alle Verläufe -->
    <TimelineShowPlayer
      ref="showPlayer"
      v-model:volume="volume"
      :timeline="timeline"
      :audio="audioFiles"
      :cues="page.TypeData?.ScriptCues ?? []"
      :roles="page.TypeData?.Roles ?? []"
      @media-error="refreshMedia"
    />

    <AppModal ref="imageModal" class="app-modal--wide timeline-image-modal" :title="preview?.title || 'Bild'" @close="imageModal?.close()">
      <img v-if="preview?.url" class="timeline-image-modal_image" :src="preview.url" :alt="preview.title" @error="refreshMedia" />
      <template #actions>
        <AppButton variant="primary" @click="imageModal?.close()">Fertig</AppButton>
      </template>
    </AppModal>
  </div>
</template>

<script setup>
import { ref, reactive, computed, watch, onMounted, onBeforeUnmount, nextTick } from 'vue'
import { ClockIcon, ZoomInIcon, ZoomOutIcon, MaximizeIcon, GripVerticalIcon, PencilIcon, PlusIcon, Trash2Icon, DoorOpenIcon, DramaIcon, PlayIcon, PauseIcon, EyeIcon, XIcon, Volume2Icon, VolumeXIcon, SkipBackIcon, ListFilterIcon, CopyIcon, EraserIcon, RectangleHorizontalIcon, PaletteIcon } from '@lucide/vue'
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
import TimelineRolePlayer from '@components/text/timeline/TimelineRolePlayer.vue'
import TimelineShowPlayer from '@components/text/timeline/TimelineShowPlayer.vue'
import { useTextStore } from '@stores/text'
import AppModal from '@components/ui/AppModal.vue'
import AppToggle from '@components/ui/AppToggle.vue'
import BoardImageStorageModal from '@components/board/BoardImageStorageModal.vue'
import { analyzeAudio, waveformPath } from '@utils/timelineMedia'
import { formatFileSize } from '@utils/format'
import { promptDialog } from '@utils/prompt'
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
  trackLines,
  trackOrder,
  MAX_TRACKS,
  MAX_WAYPOINTS,
  MAX_AREA_LABEL,
  TRACK_GAP,
  clipLanes,
  CLIP_LANE,
  MAX_CLIPS,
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
// Der gewählte Verlauf: weitere Klicks auf seine Linie setzen dort Punkte
const activeTrackId = ref(null)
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
  endSeek()
  document.removeEventListener('pointerdown', onShowMenuOutside, true)
  stopPlayback()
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
  for (const point of shownPoints.value) (byLayer[point.layerId] ??= []).push(point)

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
  frozenTrackSlots = trackLayout(timeline.layers, trackLines(shownCharacters.value), timeline.duration)
  return frozenTrackSlots
})

// ── Anzeige: welche Arten von Einträgen zu sehen sind (je Gerät gemerkt) ──
const SHOW_OPTIONS = [
  { key: 'points', label: 'Punkte' },
  { key: 'tracks', label: 'Verläufe' },
  { key: 'audio', label: 'Musik' },
  { key: 'image', label: 'Bilder' },
]
const SHOW_KEY = 'toteam_timeline_show'
function storedShow() {
  try {
    return JSON.parse(localStorage.getItem(SHOW_KEY) || '{}') || {}
  } catch {
    return {}
  }
}
// Alles an, solange nichts ausgeschaltet wurde — neue Arten erscheinen so von selbst
const show = reactive(Object.fromEntries(SHOW_OPTIONS.map(option => [option.key, storedShow()[option.key] !== false])))
watch(show, value => localStorage.setItem(SHOW_KEY, JSON.stringify(value)), { deep: true })
const hiddenKinds = computed(() => SHOW_OPTIONS.filter(option => !show[option.key]).length)

const shownPoints = computed(() => (show.points ? timeline.points : []))
const shownCharacters = computed(() => (show.tracks ? timeline.characters : []))
const shownClips = computed(() => timeline.clips.filter(clip => show[clip.kind]))

// Das kleine Fenster schließt bei einem Klick daneben
const showMenu = ref(null)
const showMenuOpen = ref(false)
function onShowMenuOutside(event) {
  if (!showMenu.value?.contains(event.target)) showMenuOpen.value = false
}
watch(showMenuOpen, (open) => {
  if (open) document.addEventListener('pointerdown', onShowMenuOutside, true)
  else document.removeEventListener('pointerdown', onShowMenuOutside, true)
})

/** Musik und Bilder je Ebene, gleichzeitige untereinander */
const clipsByLayer = computed(() => clipLanes(timeline.layers, shownClips.value))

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
  // Band für Musik und Bilder oben in der Zeile (je Spur CLIP_LANE hoch)
  const clipBands = timeline.layers.map((layer) => {
    const count = clipsByLayer.value[layer.id]?.lanes ?? 0
    return count ? count * CLIP_LANE + 4 : 0
  })
  const heights = pointHeights.map((height, index) => {
    const tracks = trackSlots.value.counts[timeline.layers[index].id] ?? 0
    return clipBands[index] + height + Math.max(0, tracks - 1) * TRACK_GAP
  })
  const tops = []
  let total = 0
  for (const height of heights) {
    tops.push(total)
    total += height
  }
  return { lanes, pointHeights, clipBands, heights, tops, total }
})

/** Lage eines Clips: von seinem Beginn an so breit wie seine Dauer, im Band oben in der Zeile */
function clipStyle(entry) {
  return {
    left: px(entry.clip.start),
    width: `${Math.max(26, Math.round(entry.clip.length * pxPerSecond.value))}px`,
    top: `${3 + entry.lane * CLIP_LANE}px`,
    height: `${CLIP_LANE - 4}px`,
  }
}

/** Lage eines Punkts: waagerecht die Zeit, senkrecht seine Spur */
function pointStyle(entry, rowIndex) {
  const height = rowLayout.value.pointHeights[rowIndex] / rowLayout.value.lanes[rowIndex]
  return {
    left: px(entry.point.time),
    top: `${Math.round(rowLayout.value.clipBands[rowIndex] + entry.lane * height)}px`,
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
  // Verläufe in der Reihenfolge ihrer Nummer (Start von oben nach unten)
  const order = trackOrder(timeline.layers.map(layer => layer.id))
  for (const character of timeline.characters) character.tracks.sort(order)
  emit('change', JSON.parse(JSON.stringify({
    type: 'timeline',
    duration: timeline.duration,
    startTime: timeline.startTime,
    startNote: timeline.startNote,
    endNote: timeline.endNote,
    layers: timeline.layers.map(({ id, title, roomId }) => ({ id, title, roomId })),
    points: timeline.points.map(({ id, layerId, time, title, note, color }) => ({ id, layerId, time, title, note, color })),
    clips: timeline.clips.map(({ id, layerId, kind, fileId, start, length, title }) => ({ id, layerId, kind, fileId, start, length, title })),
    characters: timeline.characters.map(({ id, title, color, lineWidth, lineStyle, roleId, tracks }) => ({
      id,
      title,
      color,
      lineWidth,
      lineStyle,
      roleId,
      tracks: tracks.map(track => ({
        id: track.id,
        startArea: !!track.startArea,
        startLabel: track.startArea ? track.startLabel ?? '' : '',
        waypoints: track.waypoints.map(({ time, layerId, area, label }) => ({ time, layerId, area: !!area, label: area ? label ?? '' : '' })),
      })),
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
  // Je Verlauf: führt er auch durch andere Ebenen, bleibt er; lag er nur hier, verschwindet er
  const touches = track => track.waypoints.some(point => point.layerId === layer.id)
  const onlyHere = track => track.waypoints.every(point => point.layerId === layer.id)
  const affected = timeline.characters.filter(character => character.tracks.some(touches))
  const lost = affected.filter(character => character.tracks.some(onlyHere))
  const kept = affected.filter(character => character.tracks.some(track => touches(track) && !onlyHere(track)))
  const names = list => list.map(character => `„${character.title || 'Ohne Namen'}“`).join(', ')

  const lines = []
  if (points) lines.push(`${points} ${points === 1 ? 'Punkt wird' : 'Punkte werden'} mit gelöscht.`)
  const clips = timeline.clips.filter(clip => clip.layerId === layer.id).length
  if (clips) lines.push(`${clips} ${clips === 1 ? 'Musik- oder Bild-Eintrag wird' : 'Musik- und Bild-Einträge werden'} mit gelöscht.`)
  if (kept.length) {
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
  stopIfPlaying(timeline.clips.filter(clip => clip.layerId === layer.id))
  timeline.clips = timeline.clips.filter(clip => clip.layerId !== layer.id)
  timeline.layers = timeline.layers.filter(entry => entry.id !== layer.id)
  if (!timeline.layers.length) {
    timeline.layers.push({ id: timelineId('l'), title: 'Ebene 1', roomId: 0 })
  }
  if (selectedWaypoint.value) selectedWaypoint.value = null
  activeTrackId.value = null
  tidyWaypoints()
  emitChange()
}

/** Wege auf die vorhandenen Ebenen eindampfen (nach dem Löschen einer Ebene); leere Verläufe fallen weg */
function tidyWaypoints() {
  const ids = new Set(timeline.layers.map(layer => layer.id))
  for (const character of timeline.characters) {
    for (const track of character.tracks) {
      track.waypoints = cleanWaypoints(track.waypoints, ids, timeline.duration)
    }
    // … und die übrigen stehen in der Reihenfolge ihrer Nummer (Start von oben nach unten)
    character.tracks = character.tracks.filter(track => track.waypoints.length).sort(trackOrder([...ids]))
  }
}

/** Verlauf samt Charakter zu einer ID */
function findTrack(trackId) {
  for (const character of timeline.characters) {
    const track = character.tracks.find(entry => entry.id === trackId)
    if (track) return { character, track }
  }
  return null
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
    // Was man gerade anlegt, soll man auch sehen
    show.points = true
    timeline.points.push({ ...values, id: timelineId('p', timeline.points.map(point => point.id)) })
  }
  emitChange()
}

// ── Musik und Bilder (Clips) ──────────────────────────────────────────
const storageModal = ref(null)
const imageModal = ref(null)
const preview = ref(null)
const images = computed(() => props.page.Images || {})
const audioFiles = computed(() => props.page.Audio || {})

// Bunny-Speicher der Organisation (wie im Text-Editor): ohne ihn keine Dateien
const storageInfo = computed(() => {
  const org = textStore.organizations.find(entry => entry.ID === props.page.Organization?.ID)
  return {
    configured: !!org?.HasStorage,
    canManage: !!org?.CanManageStorage,
    organizationId: props.page.Organization?.ID,
    organizationTitle: props.page.Organization?.Title,
  }
})

// Lautstärkekurven der Audiodateien als SVG-Pfad (je Datei einmal gerechnet)
const wavePaths = computed(() => Object.fromEntries(
  Object.entries(audioFiles.value)
    .filter(([, file]) => file.peaks?.length)
    .map(([id, file]) => [id, waveformPath(file.peaks)])
))

function clipTitle(clip) {
  return clip.title || (clip.kind === 'audio' ? audioFiles.value[clip.fileId]?.title || 'Musik' : 'Bild')
}

function clipHint(clip) {
  return `${clipTitle(clip)} · ${formatTimelineTime(clip.start)}–${formatTimelineTime(Math.round(clip.start + clip.length))}`
}

/**
 * Aus dem Dialog: Datei hochladen und als Clip in die Ebene legen.
 * @returns {Promise<string|null>} Fehlermeldung oder null
 */
async function addClip({ kind, file, layerId, start, length, onStatus = () => {} }) {
  if (timeline.clips.length >= MAX_CLIPS) return `Mehr als ${MAX_CLIPS} Musik- und Bild-Einträge gehen nicht.`
  const name = file.name.replace(/\.[^.]+$/, '')
  try {
    let response
    let span = length
    const megabytes = formatFileSize(file.size)
    // Ist die Datei beim Server, reicht der sie noch an Bunny weiter — das dauert bei Musik spürbar
    const onProgress = share => (share < 1
      ? onStatus(`Wird hochgeladen … ${Math.round(share * 100)} % von ${megabytes}`, share)
      : onStatus('Wird im Speicher eurer Organisation abgelegt …', null))
    if (kind === 'audio') {
      onStatus('Musik wird ausgewertet (Länge und Lautstärke) …', null)
      const analysis = await analyzeAudio(file)
      span = analysis.duration
      onStatus(`Wird hochgeladen … 0 % von ${megabytes}`, 0)
      response = await textStore.uploadAudio(props.page.ID, file, { duration: span, title: name, peaks: analysis.peaks, onProgress })
    } else {
      onStatus(`Wird hochgeladen … 0 % von ${megabytes}`, 0)
      response = await textStore.uploadImage(props.page.ID, file, onProgress)
    }
    if (response?.needsStorage) {
      pointModal.value?.close()
      storageModal.value?.openDirect()
      return null
    }
    if (!response?.success) return response?.error || 'Die Datei konnte nicht hochgeladen werden.'
    const fileId = kind === 'audio' ? response.data.audio.id : response.data.image.id
    timeline.clips.push({
      id: timelineId('m', timeline.clips.map(clip => clip.id)),
      layerId,
      kind,
      fileId,
      start,
      length: kind === 'image' ? Math.max(1, Math.min(span, timeline.duration - start)) : Math.round(span * 10) / 10,
      title: kind === 'audio' ? name.slice(0, 120) : '',
    })
    show[kind] = true
    emitChange()
    return null
  } catch (error) {
    return error.message || 'Die Datei konnte nicht hochgeladen werden.'
  }
}

// Signierte URLs laufen ab — höchstens einmal pro Minute neu holen
let lastMediaRefresh = 0
function refreshMedia() {
  if (Date.now() - lastMediaRefresh < 60000) return
  lastMediaRefresh = Date.now()
  textStore.refreshImages(props.page.ID)
}

/** Bild lädt nicht (URL abgelaufen): ausblenden statt Platzhalter-Symbol, URLs neu holen */
function onClipImageError(event) {
  event.target.style.visibility = 'hidden'
  refreshMedia()
}

// ── Wiedergabe: ein kleiner Player für die Musik des Ablaufs ───────────
// Mehrere Musikstücke lassen sich zusammenschalten ("Mix"): alle hängen an
// einer gemeinsamen Uhr, der Stelle im Ablauf (`playhead`, die Nadel). Jedes
// Stück spielt genau dann, wenn die Nadel in seinem Balken steht — überlagern
// sich zwei, hört man beide. Pausieren behält die Stelle, "Zum Anfang" spult
// an den Beginn des ersten Stücks, Schließen legt alles weg.
const players = new Map() // Clip-ID → Audio-Element (bewusst nicht reaktiv)
let playheadFrame = 0
let clockBase = 0 // Stelle im Ablauf, als die Uhr zuletzt gestellt wurde …
let clockStart = 0 // … und wann das war (performance.now())
const mixIds = ref([])
const playing = ref(false)
// Stelle im Ablauf (Sekunden ab Beginn) — dort steht die Nadel; null = nichts geladen
const playhead = ref(null)
const hasAudio = computed(() => timeline.clips.some(clip => clip.kind === 'audio'))
const mixClips = computed(() => mixIds.value.map(id => timeline.clips.find(clip => clip.id === id)).filter(Boolean))
// Von wo bis wo die zugeschaltete Musik reicht — so weit lässt sich die Nadel bewegen
const mixRange = computed(() => (mixClips.value.length
  ? {
      start: Math.min(...mixClips.value.map(clip => clip.start)),
      end: Math.max(...mixClips.value.map(clip => clip.start + clip.length)),
    }
  : null))
const inMix = clip => mixIds.value.includes(clip.id)

const playerTitle = computed(() => (mixClips.value.length === 1 ? clipTitle(mixClips.value[0]) : `${mixClips.value.length} Musikstücke`))
// Ein Stück: Stelle in der Datei; mehrere: Stelle im Ablauf bis zum Ende des letzten
const playerTime = computed(() => {
  if (playhead.value === null || !mixRange.value) return ''
  if (mixClips.value.length === 1) {
    const clip = mixClips.value[0]
    const offset = Math.max(0, Math.min(clip.length, playhead.value - clip.start))
    return `${formatTimelineTime(Math.floor(offset))} / ${formatTimelineTime(Math.round(clip.length))}`
  }
  return `${formatTimelineTime(Math.floor(playhead.value))} / ${formatTimelineTime(Math.round(mixRange.value.end))}`
})

// Lautstärke für alle Musik, je Gerät gemerkt
const VOLUME_KEY = 'toteam_timeline_volume'
const storedVolume = parseFloat(localStorage.getItem(VOLUME_KEY) ?? '')
const volume = ref(Number.isFinite(storedVolume) ? Math.min(1, Math.max(0, storedVolume)) : 0.8)
watch(volume, (value) => {
  for (const audio of players.values()) audio.volume = value
  localStorage.setItem(VOLUME_KEY, String(value))
})

/**
 * Jedes Stück auf die Uhr bringen: spielt, solange die Nadel in seinem Balken
 * steht, sonst schweigt es. `force` setzt die Stelle auch ohne erkennbare
 * Abweichung (nach einem Sprung).
 */
function syncPlayers(force = false) {
  for (const clip of mixClips.value) {
    const audio = players.get(clip.id)
    if (!audio) continue
    const offset = playhead.value - clip.start
    const length = Number.isFinite(audio.duration) ? audio.duration : clip.length
    const audible = playing.value && offset >= 0 && offset < length - 0.05
    if (!audible) {
      if (!audio.paused) audio.pause()
      continue
    }
    if (audio.paused) {
      audio.currentTime = offset
      audio.play().catch(() => players.get(clip.id) === audio && playbackFailed(clip))
    } else if (force || (Math.abs(audio.currentTime - offset) > 0.35 && audio.readyState >= 3 && !audio.seeking)) {
      // Auseinandergelaufen (gesprungen, Balken verschoben, nachgeladen): wieder angleichen
      audio.currentTime = offset
    }
  }
}

/** Uhr je Bild weiterstellen, Stücke angleichen, Nadel im sichtbaren Bereich halten */
function followPlayback() {
  if (!playing.value || !mixRange.value) return
  playhead.value = clockBase + (performance.now() - clockStart) / 1000
  if (playhead.value >= mixRange.value.end) {
    // Am Ende: zurück an den Anfang und dort anhalten — zugeschaltet bleibt alles
    pausePlayback()
    playhead.value = mixRange.value.start
    return
  }
  syncPlayers()
  const element = scroller.value
  if (element && !seeking) {
    const x = headWidth() + playhead.value * pxPerSecond.value
    if (x > element.scrollLeft + element.clientWidth - 40) element.scrollLeft = x - headWidth() - 40
  }
  playheadFrame = requestAnimationFrame(followPlayback)
}

function resumePlayback() {
  if (!mixRange.value) return
  if (playhead.value === null || playhead.value >= mixRange.value.end) playhead.value = mixRange.value.start
  clockBase = playhead.value
  clockStart = performance.now()
  playing.value = true
  syncPlayers()
  cancelAnimationFrame(playheadFrame)
  playheadFrame = requestAnimationFrame(followPlayback)
}

function pausePlayback() {
  cancelAnimationFrame(playheadFrame)
  playing.value = false
  for (const audio of players.values()) audio.pause()
}

function togglePlayback() {
  if (playing.value) pausePlayback()
  else resumePlayback()
}

/** Zurück an den Anfang der zugeschalteten Musik — spielt weiter, wenn sie gerade spielt */
function resetPlayback() {
  if (mixRange.value) seekTo(mixRange.value.start)
}

/** An eine Stelle des Ablaufs springen (Sekunden ab Beginn), begrenzt auf die zugeschaltete Musik */
function seekTo(seconds) {
  if (!mixRange.value) return
  playhead.value = Math.max(mixRange.value.start, Math.min(mixRange.value.end - 0.05, seconds))
  clockBase = playhead.value
  clockStart = performance.now()
  syncPlayers(true)
}

/** Alle Musik weglegen (Nadel verschwindet) */
function stopPlayback() {
  pausePlayback()
  players.clear()
  mixIds.value = []
  playhead.value = null
}

function removeFromMix(clipId) {
  players.get(clipId)?.pause()
  players.delete(clipId)
  mixIds.value = mixIds.value.filter(id => id !== clipId)
  if (!mixIds.value.length) stopPlayback()
  // Die Nadel bleibt im Bereich dessen, was noch zugeschaltet ist
  else if (playhead.value !== null) seekTo(playhead.value)
}

function stopIfPlaying(clips) {
  for (const clip of clips) {
    if (inMix(clip)) removeFromMix(clip.id)
  }
}

function playbackFailed(clip) {
  removeFromMix(clip.id)
  refreshMedia()
  toast.error(`„${clipTitle(clip)}“ ließ sich nicht abspielen.`, { text: 'Versuch es gleich noch einmal.', key: 'timeline-audio' })
}

/**
 * Knopf am Balken: die erste Musik startet an ihrem Anfang; jede weitere wird
 * dazugeschaltet, ohne die Stelle zu ändern. Ein zweiter Klick nimmt sie wieder heraus.
 */
function togglePlay(clip) {
  if (inMix(clip)) {
    removeFromMix(clip.id)
    return
  }
  const url = audioFiles.value[clip.fileId]?.url
  if (!url) {
    toast.error('Die Musik lässt sich gerade nicht abspielen.', { key: 'timeline-audio' })
    return
  }
  const audio = new Audio(url)
  audio.volume = volume.value
  audio.onerror = () => players.get(clip.id) === audio && playbackFailed(clip)
  const first = !mixIds.value.length
  players.set(clip.id, audio)
  mixIds.value = [...mixIds.value, clip.id]
  if (first) {
    playhead.value = clip.start
    resumePlayback()
  } else {
    syncPlayers()
  }
}

// Nadel ziehen (am Griff oben) oder in die Zeitachse klicken/ziehen: springen
let seeking = false
function onSeekPointerDown(event) {
  if (!mixRange.value || (event.button !== undefined && event.button !== 0)) return
  event.preventDefault()
  event.stopPropagation()
  seeking = true
  seekFromPointer(event)
  window.addEventListener('pointermove', seekFromPointer)
  window.addEventListener('pointerup', endSeek)
  window.addEventListener('pointercancel', endSeek)
}

function seekFromPointer(event) {
  const origin = scroller.value?.querySelector('.timeline-rows_grid')?.getBoundingClientRect()
  if (origin) seekTo((event.clientX - origin.left) / pxPerSecond.value)
}

function endSeek() {
  seeking = false
  window.removeEventListener('pointermove', seekFromPointer)
  window.removeEventListener('pointerup', endSeek)
  window.removeEventListener('pointercancel', endSeek)
}

function onNeedleKeydown(event) {
  if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return
  event.preventDefault()
  seekTo(playhead.value + (event.key === 'ArrowLeft' ? -1 : 1) * (event.shiftKey ? 10 : 1))
}

function openPreview(clip) {
  const url = images.value[clip.fileId]?.url
  if (!url) return
  preview.value = { url, title: clipTitle(clip) }
  imageModal.value?.open()
}

let clipDragged = false
function onClipClick(clip) {
  if (clipDragged) return
  if (clip.kind === 'image') openPreview(clip)
}

async function renameClip(clip) {
  const title = await promptDialog({ title: 'Eintrag umbenennen', label: 'Name', value: clipTitle(clip), maxlength: 120, confirmLabel: 'Speichern' })
  if (title === null || title.trim() === clip.title) return
  clip.title = title.trim()
  emitChange()
}

async function removeClip(clip) {
  const ok = await confirmDialog({
    title: `„${clipTitle(clip)}“ aus dem Zeitablauf entfernen?`,
    confirmLabel: 'Entfernen',
    danger: true,
  })
  if (!ok) return
  stopIfPlaying([clip])
  timeline.clips = timeline.clips.filter(entry => entry.id !== clip.id)
  emitChange()
}

function openClipMenu(event, clip) {
  layerMenu.value?.open(event, [
    clip.kind === 'audio'
      ? { label: inMix(clip) ? 'Aus der Wiedergabe nehmen' : (mixIds.value.length ? 'Dazuschalten' : 'Abspielen'), icon: inMix(clip) ? VolumeXIcon : PlayIcon, onClick: () => togglePlay(clip) }
      : { label: 'Ansehen', icon: EyeIcon, onClick: () => openPreview(clip) },
    { label: 'Umbenennen', icon: PencilIcon, onClick: () => renameClip(clip) },
    { label: 'Entfernen', icon: Trash2Icon, danger: true, onClick: () => removeClip(clip) },
  ])
}

/** Clip verschieben (`move`) oder — nur Bilder — Anfang/Ende ziehen (`start`/`end`) */
function onClipPointerDown(event, clip, mode) {
  if (!editable.value || (event.button !== undefined && event.button !== 0)) return
  event.stopPropagation()
  event.preventDefault()
  drag.value = {
    clip,
    mode,
    startX: event.clientX,
    startY: event.clientY,
    startTime: clip.start,
    startLength: clip.length,
    startLayer: clip.layerId,
    moved: false,
  }
  window.addEventListener('pointermove', onPointerMove)
  window.addEventListener('pointerup', onPointerUp)
  window.addEventListener('pointercancel', cancelDrag)
}

function moveClip(state, event) {
  const clip = state.clip
  const delta = (event.clientX - state.startX) / pxPerSecond.value
  const snap = seconds => snapTime(seconds, pxPerSecond.value, event.altKey)
  const end = state.startTime + state.startLength
  if (state.mode === 'end') {
    clip.length = Math.max(1, Math.min(timeline.duration, snap(end + delta)) - clip.start)
    return
  }
  if (state.mode === 'start') {
    clip.start = Math.max(0, Math.min(end - 1, snap(state.startTime + delta)))
    clip.length = end - clip.start
    return
  }
  // Ein Bild bleibt ganz im Ablauf, Musik darf über das Ende hinauslaufen
  const latest = clip.kind === 'image' ? timeline.duration - clip.length : timeline.duration - 1
  clip.start = Math.max(0, Math.min(latest, snap(state.startTime + delta)))
  const row = document.elementFromPoint(event.clientX, event.clientY)?.closest('[data-layer-id]')
  if (row?.dataset.layerId) clip.layerId = row.dataset.layerId
}

// ── Charaktere ────────────────────────────────────────────────────────
function addCharacter() {
  if (timeline.characters.length >= MAX_CHARACTERS) {
    toast.info(`Mehr als ${MAX_CHARACTERS} Charaktere gehen nicht.`, { key: 'timeline-limit' })
    return
  }
  characterModal.value?.open({ title: '', color: nextLayerColor(timeline.characters), lineWidth: 'normal', lineStyle: 'solid', tracks: [] })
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
  activeTrackId.value = null
  emitChange()
}

/**
 * Ein neuer Stützpunkt auf einem vorhandenen Verlauf (Klick auf seine Linie),
 * in der Ebene unter dem Zeiger. Gleiche Ebene wie davor hält die Linie bis
 * dahin dort; zwischen zwei Punkten verschiedener Ebenen läuft sie schräg, und
 * diese Strecke ist der Übergang.
 */
function setWaypoint(track, layerId, time) {
  if (track.waypoints.length >= MAX_WAYPOINTS) {
    toast.info(`Mehr als ${MAX_WAYPOINTS} Punkte in einem Verlauf gehen nicht.`, { key: 'timeline-limit' })
    return
  }
  // Der neue Punkt liegt in einem Bereich? Dann gehört auch die Strecke danach dazu
  const before = [...track.waypoints].reverse().find(point => point.time <= time)
  const inArea = !!before?.area
  track.waypoints = cleanWaypoints(
    [...track.waypoints, { time, layerId, area: inArea, label: '' }],
    new Set(timeline.layers.map(layer => layer.id)),
    timeline.duration
  )
  // Der neue Punkt wird meist gleich verschoben — also schon auswählen
  const index = track.waypoints.findIndex(point => point.time === time && point.layerId === layerId)
  if (index >= 0) selectedWaypoint.value = { trackId: track.id, index }
  emitChange()
}

/**
 * Aus dem Dialog (Klick in eine freie Fläche): immer ein neuer Verlauf des
 * Charakters, auch wenn er schon einen hat — Punkte auf einem vorhandenen
 * Verlauf setzt man auf dessen Linie. Die neue Linie läuft erst einmal
 * waagerecht durch die ganze Ebene.
 */
function saveWaypoint({ characterId, layerId, time }) {
  const character = timeline.characters.find(entry => entry.id === characterId)
  if (!character) return
  if (character.tracks.length >= MAX_TRACKS) {
    toast.info(`Mehr als ${MAX_TRACKS} Verläufe je Charakter gehen nicht.`, { key: 'timeline-limit' })
    return
  }
  show.tracks = true
  const track = { id: newTrackId(), startArea: false, startLabel: '', waypoints: [{ time, layerId, area: false, label: '' }] }
  character.tracks.push(track)
  activeCharacterId.value = character.id
  activeTrackId.value = track.id
  selectedWaypoint.value = { trackId: track.id, index: 0 }
  emitChange()
}

function newTrackId() {
  return timelineId('t', timeline.characters.flatMap(character => character.tracks.map(track => track.id)))
}

/** Verlauf kopieren: dieselben Stationen, etwas später — z.B. die nächste Zuschauergruppe */
function duplicateTrack(character, track) {
  if (character.tracks.length >= MAX_TRACKS) {
    toast.info(`Mehr als ${MAX_TRACKS} Verläufe je Charakter gehen nicht.`, { key: 'timeline-limit' })
    return
  }
  const last = track.waypoints.at(-1)?.time ?? 0
  // Versatz: ein Zwanzigstel des Ablaufs, aber nie über das Ende hinaus
  const offset = Math.max(0, Math.min(Math.max(1, Math.round(timeline.duration / 20)), timeline.duration - last))
  const copy = {
    ...track,
    id: newTrackId(),
    waypoints: track.waypoints.map(waypoint => ({ ...waypoint, time: waypoint.time + offset })),
  }
  character.tracks.push(copy)
  activeCharacterId.value = character.id
  activeTrackId.value = copy.id
  selectedWaypoint.value = null
  emitChange()
  toast.success('Verlauf dupliziert', { text: 'Zieh die Punkte der Kopie an ihre Stellen.', key: 'timeline-track' })
}

function removeTrack(character, track) {
  character.tracks = character.tracks.filter(entry => entry.id !== track.id)
  if (activeTrackId.value === track.id) activeTrackId.value = null
  selectedWaypoint.value = null
  emitChange()
}

/**
 * Rechtsklick/langes Drücken auf eine Linie: die Strecke unter dem Zeiger
 * (vom Wegpunkt davor bis zum nächsten) zum Bereich machen, den Verlauf
 * duplizieren oder löschen. Beschriften lässt sich ein Bereich nur, solange er
 * waagerecht liegt; schräg (Raumwechsel währenddessen) ist er nur der Balken.
 */
function openLineMenu(event, character, track, { time }) {
  if (!editable.value) return
  activeCharacterId.value = character.id
  activeTrackId.value = track.id
  const index = track.waypoints.findLastIndex(waypoint => waypoint.time <= time)
  const waypoint = track.waypoints[index]
  const next = track.waypoints[index + 1]
  const level = waypoint && (!next || next.layerId === waypoint.layerId)
  const items = []
  if (!waypoint) {
    // Vor dem ersten Wegpunkt: der Bereich vom Beginn des Ablaufs hängt am Verlauf selbst
    const lead = {
      get area() { return track.startArea },
      set area(value) { track.startArea = value },
      get label() { return track.startLabel },
      set label(value) { track.startLabel = value },
    }
    items.push({ label: track.startArea ? 'Beschriftung ändern…' : 'Als Bereich beschriften…', icon: track.startArea ? PencilIcon : RectangleHorizontalIcon, onClick: () => labelArea(lead) })
    if (track.startArea) items.push({ label: 'Bereich entfernen', icon: EraserIcon, onClick: () => setArea(lead, false, '') })
  } else if (!waypoint.area) {
    items.push(level
      ? { label: 'Als Bereich beschriften…', icon: RectangleHorizontalIcon, onClick: () => labelArea(waypoint) }
      : { label: 'Als Bereich markieren', icon: RectangleHorizontalIcon, onClick: () => setArea(waypoint, true, '') })
  } else {
    if (level) items.push({ label: 'Beschriftung ändern…', icon: PencilIcon, onClick: () => labelArea(waypoint) })
    items.push({ label: 'Bereich entfernen', icon: EraserIcon, onClick: () => setArea(waypoint, false, '') })
  }
  items.push(
    // Farbe, Strichstärke und Strichart gehören der Rolle — gilt für alle ihre Verläufe
    { label: 'Abspielen', icon: PlayIcon, onClick: () => openRolePlayer(character, track) },
    { label: 'Stil…', icon: PaletteIcon, onClick: () => characterModal.value?.open(character) },
    { label: 'Verlauf duplizieren', icon: CopyIcon, onClick: () => duplicateTrack(character, track) },
    { label: 'Verlauf löschen', icon: Trash2Icon, danger: true, onClick: () => removeTrack(character, track) },
  )
  layerMenu.value?.open(event, items)
}

/** Play-Knopf am Namen einer Linie: der Rollen-Player für diesen Verlauf (der Mix der Seite pausiert) */
const rolePlayer = ref(null)
function openRolePlayer(character, track) {
  if (playing.value) pausePlayback()
  rolePlayer.value?.open(character, track)
}

/** Play-Knopf oben links: der Player für die ganze Show */
const showPlayer = ref(null)
function openShowPlayer() {
  if (playing.value) pausePlayback()
  showPlayer.value?.open()
}

function setArea(waypoint, area, label) {
  waypoint.area = area
  waypoint.label = area ? label : ''
  emitChange()
}

async function labelArea(waypoint) {
  const label = await promptDialog({
    title: waypoint.area ? 'Beschriftung ändern' : 'Bereich beschriften',
    label: 'Beschriftung',
    value: waypoint.label ?? '',
    text: 'Zum Beispiel „Pause“. Ohne Text bleibt es ein Balken ohne Beschriftung.',
    placeholder: 'Pause',
    maxlength: MAX_AREA_LABEL,
    confirmLabel: 'Speichern',
  })
  if (label === null) return
  setArea(waypoint, true, label.trim())
}

/** Rechtsklick/langes Drücken auf den Strich eines Punkts: bearbeiten, duplizieren, löschen */
function openPointMenu(event, point) {
  // Langes Drücken hat schon ein Ziehen begonnen — das Loslassen soll nicht den Dialog öffnen
  stopDrag()
  hideTooltip(point)
  layerMenu.value?.open(event, [
    { label: 'Bearbeiten', icon: PencilIcon, onClick: () => onPointClick(point) },
    { label: 'Duplizieren', icon: CopyIcon, onClick: () => duplicatePoint(point) },
    { label: 'Löschen', icon: Trash2Icon, danger: true, onClick: () => removePoint(point) },
  ])
}

/** Kopie in derselben Ebene, einen Rasterschritt später (am Ende: früher), damit sie nicht genau darüber liegt */
function duplicatePoint(point) {
  if (timeline.points.length >= MAX_POINTS) {
    toast.info(`Mehr als ${MAX_POINTS} Punkte gehen nicht.`, { key: 'timeline-limit' })
    return
  }
  const step = Math.max(1, snapStep(pxPerSecond.value) * 2)
  const time = point.time + step <= timeline.duration ? point.time + step : Math.max(0, point.time - step)
  timeline.points.push({ ...point, id: timelineId('p', timeline.points.map(entry => entry.id)), time })
  show.points = true
  emitChange()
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
  let time = snapTime(timeAt(event, event.currentTarget), pxPerSecond.value, event.altKey)
  // Beim Anhören: ein Klick dicht an der Nadel meint genau ihre Stelle
  if (playhead.value !== null && Math.abs(timeAt(event, event.currentTarget) - playhead.value) * pxPerSecond.value <= 8) {
    time = Math.min(timeline.duration, Math.round(playhead.value))
  }

  // Ein Dialog für alles: Punkt, neuer Verlauf, Musik, Bild. Ist ein Charakter
  // gewählt (Linie angeklickt), ist ein weiterer Verlauf für ihn vorgeschlagen.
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
  activeTrackId.value = null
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
  if (state.clip) {
    moveClip(state, event)
    return
  }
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
  if (state.clip) {
    // Der Klick nach dem Loslassen soll das Bild nicht öffnen
    clipDragged = true
    setTimeout(() => (clipDragged = false))
    emitChange()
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
  if (state.clip) {
    Object.assign(state.clip, { start: state.startTime, length: state.startLength, layerId: state.startLayer })
    return
  }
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
function onWaypointPointerDown(event, track, index) {
  if (!editable.value || (event.button !== undefined && event.button !== 0)) return
  event.stopPropagation()
  event.preventDefault()
  event.currentTarget.focus?.()
  selectedWaypoint.value = { trackId: track.id, index }
  activeTrackId.value = track.id
  activeCharacterId.value = findTrack(track.id)?.character.id ?? null
  const waypoint = track.waypoints[index]
  drag.value = {
    waypoint,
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
 * Klick auf eine Linie: ist es ein anderer Verlauf, wird er gewählt; auf dem
 * gewählten kommt dort ein neuer Punkt dazu (in der Ebene unter dem Zeiger).
 */
function onTrackLineClick(character, track, { time, layerId }) {
  if (!editable.value) return
  if (activeTrackId.value !== track.id) {
    activeTrackId.value = track.id
    activeCharacterId.value = character.id
    selectedWaypoint.value = null
    return
  }
  if (!layerId) return
  setWaypoint(track, layerId, snapTime(time, pxPerSecond.value))
}

/** Der letzte Punkt nimmt seinen Verlauf mit (der Charakter bleibt) */
function removeWaypoint(track, index) {
  if (!editable.value) return
  track.waypoints.splice(index, 1)
  selectedWaypoint.value = null
  if (!track.waypoints.length) {
    const owner = findTrack(track.id)?.character
    if (owner) owner.tracks = owner.tracks.filter(entry => entry.id !== track.id)
    if (activeTrackId.value === track.id) activeTrackId.value = null
  }
  emitChange()
}

function onWaypointKeydown(event, track, index) {
  if (!editable.value) return
  if (event.key === 'Delete' || event.key === 'Backspace') {
    event.preventDefault()
    removeWaypoint(track, index)
    return
  }
  const step = snapStep(pxPerSecond.value)
  if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
    event.preventDefault()
    const waypoint = track.waypoints[index]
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
