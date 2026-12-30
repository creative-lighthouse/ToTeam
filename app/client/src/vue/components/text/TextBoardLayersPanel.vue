<template>
  <aside class="text-side-panel text-layers-panel no-print" aria-label="Ebenen">
    <header class="text-side-panel_head">
      <LayersIcon :size="16" />
      <h2>Ebenen</h2>
      <button
        v-if="canAddAny && controller.layers.length < controller.maxLayers"
        type="button"
        class="text-side-panel_close"
        :title="controller.canEditEvent ? 'Neue Ebene für das Event' : 'Neue Ebene'"
        aria-label="Neue Ebene"
        @click="addLayer(controller.canEditEvent)"
      ><PlusIcon :size="16" /></button>
      <button type="button" class="text-side-panel_close" aria-label="Ebenen schließen" title="Ebenen schließen" @click="$emit('close')">
        <XIcon :size="16" />
      </button>
    </header>

    <div class="text-side-panel_body">
      <!-- Board eines Events: die ausgeliehenen Objekte als eigene, immer oberste Ebene -->
      <div v-if="controller.hasEvent" class="text-layers-panel_layer" :aria-expanded="expanded.has(OBJECTS)">
        <div class="text-layers-panel_row" :class="{ 'is-hidden': !controller.eventLayerVisible }">
          <span v-if="controller.canEdit" class="text-layers-panel_handle-space" aria-hidden="true" />
          <button
            type="button"
            class="text-layers-panel_toggle"
            :class="{ 'is-empty': !controller.eventItems.length }"
            :aria-label="expanded.has(OBJECTS) ? 'Objekte zuklappen' : 'Objekte aufklappen'"
            @click="toggleExpanded(OBJECTS)"
          ><ChevronRightIcon :size="14" /></button>
          <PackageIcon :size="14" class="text-layers-panel_item-icon" />
          <span class="text-layers-panel_title">Ausgeliehene Objekte</span>
          <span class="text-layers-panel_count" :title="`${placedHere} von ${controller.eventItems.length} auf diesem Board`">
            {{ placedHere }}/{{ controller.eventItems.length }}
          </span>
          <button
            type="button"
            class="text-layers-panel_icon"
            :class="{ 'is-on': !controller.eventLayerVisible }"
            :title="controller.eventLayerVisible ? 'Ausblenden (nur für dich)' : 'Einblenden (nur für dich)'"
            :aria-label="controller.eventLayerVisible ? 'Objekte ausblenden' : 'Objekte einblenden'"
            :aria-pressed="!controller.eventLayerVisible"
            @click="controller.setEventLayerVisible(!controller.eventLayerVisible)"
          >
            <EyeIcon v-if="controller.eventLayerVisible" :size="14" />
            <EyeOffIcon v-else :size="14" />
          </button>
        </div>
        <ul v-if="expanded.has(OBJECTS)" class="text-layers-panel_items">
          <li v-for="entry in controller.eventItems" :key="entry.ItemID" class="text-layers-panel_object">
            <button type="button" class="text-layers-panel_item" @click="onObjectClick(entry)">
              <span class="text-layers-panel_badge" :style="itemBadgeStyle(entry)">{{ itemMarkerText(entry) }}</span>
              <span>{{ entry.Title }}</span>
              <small v-if="objectStatus(entry)" class="text-layers-panel_status">{{ objectStatus(entry) }}</small>
            </button>
            <button
              v-if="controller.canEdit && entry.MapID !== controller.boardId"
              type="button"
              class="text-layers-panel_icon is-on"
              :title="entry.MapID ? 'Hierher holen (vom anderen Plan nehmen)' : 'Auf diesem Board platzieren'"
              aria-label="Auf diesem Board platzieren"
              @click="controller.placeEventItem(entry.ItemID)"
            ><MapPinPlusIcon :size="14" /></button>
          </li>
        </ul>
      </div>

      <!-- Oben in der Liste = oben auf dem Board. Im Kontext eines Events: erst dessen
           Ebenen, darunter der Grundplan (gilt für alle Events) -->
      <section v-for="section in sections" :key="section.key" class="text-layers-panel_section">
      <header v-if="section.title" class="text-layers-panel_section-head">
        <CalendarDaysIcon v-if="section.eventScoped" :size="13" aria-hidden="true" />
        <MapIcon v-else :size="13" aria-hidden="true" />
        <span>{{ section.title }}</span>
        <button
          v-if="section.canAdd && controller.layers.length < controller.maxLayers"
          type="button"
          class="text-layers-panel_icon"
          :title="section.eventScoped ? 'Neue Ebene für dieses Event' : 'Neue Ebene im Grundplan'"
          aria-label="Neue Ebene"
          @click="addLayer(section.eventScoped)"
        ><PlusIcon :size="14" /></button>
      </header>
      <p v-if="section.eventScoped && !section.layers.length" class="text-layers-panel_empty-section">
        Noch keine Ebenen nur für dieses Event{{ section.canAdd ? ' — mit + anlegen, oder einfach etwas hinzufügen.' : '.' }}
      </p>
      <ul class="text-layers-panel_list" role="tree" :aria-label="section.title ? `${section.title}, oberste Ebene zuerst` : 'Ebenen, oberste zuerst'">
        <li
          v-for="layer in section.layers"
          :key="layer.id"
          class="text-layers-panel_layer"
          :class="{
            'is-dragging': dragging?.id === layer.id,
            'is-drop-before': overZone === layer.id && dragging?.id !== layer.id && overRatio < 0.5,
            'is-drop-after': overZone === layer.id && dragging?.id !== layer.id && overRatio >= 0.5,
          }"
          role="treeitem"
          :aria-expanded="expanded.has(layer.id)"
          :data-drop-zone="layer.id"
        >
          <div
            class="text-layers-panel_row"
            :class="{
              'is-active': canEdit(layer) && controller.activeLayerId === layer.id,
              'is-hidden': !controller.isVisible(layer),
            }"
            :title="canEdit(layer) ? 'Neue Elemente landen auf der aktiven Ebene' : undefined"
            @click="canEdit(layer) && controller.setActive(layer.id)"
            @pointerdown="canEdit(layer) && startDrag($event, layer)"
          >
            <span v-if="canEdit(layer)" class="text-layers-panel_handle" data-drag-handle aria-hidden="true">
              <GripVerticalIcon :size="14" />
            </span>
            <span v-else-if="controller.canEdit" class="text-layers-panel_handle-space" aria-hidden="true" />
            <button
              type="button"
              class="text-layers-panel_toggle"
              :class="{ 'is-empty': !countOf(layer) }"
              :aria-label="expanded.has(layer.id) ? 'Elemente zuklappen' : 'Elemente aufklappen'"
              @click.stop="toggleExpanded(layer.id)"
            ><ChevronRightIcon :size="14" /></button>
            <button
              type="button"
              class="text-layers-panel_swatch"
              :class="`text-layers-panel_swatch--${layer.color}`"
              :disabled="!canEdit(layer)"
              :title="canEdit(layer) ? 'Farbe ändern' : undefined"
              :aria-label="`Farbe der Ebene ${layer.title}`"
              @click.stop="toggleColors(layer.id)"
            />

            <input
              v-if="renamingId === layer.id"
              ref="renameInput"
              v-model="renameValue"
              class="text-layers-panel_input"
              maxlength="100"
              aria-label="Name der Ebene"
              @click.stop
              @blur="finishRename(layer)"
              @keydown.enter.prevent="$event.target.blur()"
              @keydown.esc.prevent="cancelRename"
            />
            <span
              v-else
              class="text-layers-panel_title"
              @dblclick.stop="startRename(layer)"
            >{{ layer.title }}<small v-if="layer.hidden" class="text-layers-panel_flag">standardmäßig aus</small></span>

            <span class="text-layers-panel_count" :title="`${countOf(layer)} Elemente`">{{ countOf(layer) }}</span>

            <button
              v-if="canMoveSelectionTo(layer)"
              type="button"
              class="text-layers-panel_icon"
              title="Auswahl auf diese Ebene legen"
              aria-label="Auswahl auf diese Ebene legen"
              @click.stop="controller.moveSelection(layer.id)"
            ><ArrowRightToLineIcon :size="14" /></button>
            <button
              v-if="canEdit(layer) || layer.locked"
              type="button"
              class="text-layers-panel_icon"
              :class="{ 'is-on': layer.locked }"
              :disabled="!canEdit(layer)"
              :title="layer.locked ? 'Gesperrt — Elemente nicht auswählbar' : 'Ebene sperren'"
              :aria-label="layer.locked ? 'Ebene entsperren' : 'Ebene sperren'"
              :aria-pressed="layer.locked"
              @click.stop="controller.patch(layer, { locked: !layer.locked })"
            >
              <LockIcon v-if="layer.locked" :size="14" />
              <LockOpenIcon v-else :size="14" />
            </button>
            <button
              type="button"
              class="text-layers-panel_icon"
              :class="{ 'is-on': !controller.isVisible(layer) }"
              :title="controller.isVisible(layer) ? 'Ausblenden (nur für dich)' : 'Einblenden (nur für dich)'"
              :aria-label="controller.isVisible(layer) ? 'Ebene ausblenden' : 'Ebene einblenden'"
              :aria-pressed="!controller.isVisible(layer)"
              @click.stop="controller.setVisible(layer, !controller.isVisible(layer))"
            >
              <EyeIcon v-if="controller.isVisible(layer)" :size="14" />
              <EyeOffIcon v-else :size="14" />
            </button>
            <button
              v-if="canEdit(layer)"
              type="button"
              class="text-layers-panel_icon"
              title="Weitere Aktionen"
              :aria-label="`Aktionen für ${layer.title}`"
              @click.stop="openMenu($event.currentTarget, layer)"
            ><EllipsisIcon :size="14" /></button>
          </div>

          <div v-if="colorsFor === layer.id" class="text-layers-panel_colors" role="listbox" aria-label="Farbe wählen">
            <button
              v-for="color in LAYER_COLORS"
              :key="color.key"
              type="button"
              class="text-layers-panel_swatch"
              :class="[`text-layers-panel_swatch--${color.key}`, { 'is-selected': layer.color === color.key }]"
              :title="color.label"
              :aria-label="color.label"
              role="option"
              :aria-selected="layer.color === color.key"
              @click="pickColor(layer, color.key)"
            />
          </div>

          <ul v-if="expanded.has(layer.id)" class="text-layers-panel_items" role="group">
            <li v-for="item in itemsOf(layer)" :key="item.id">
              <button
                type="button"
                class="text-layers-panel_item"
                :class="{ 'is-selected': controller.selectedIds.has(item.id) }"
                @click="focusItem(item.id)"
              >
                <component :is="TYPE_ICONS[item.type] || SquareIcon" :size="13" class="text-layers-panel_item-icon" />
                <span>{{ itemLabel(item) }}</span>
              </button>
            </li>
            <li v-if="!itemsOf(layer).length" class="text-layers-panel_empty">Keine Elemente</li>
          </ul>
        </li>
      </ul>
      </section>

      <!-- Umgebungskarte (verortete Boards): unter allen Ebenen, schnell ein- und ausblenden -->
      <div v-if="controller.basemapAvailable" class="text-layers-panel_layer text-layers-panel_basemap">
        <div class="text-layers-panel_row" :class="{ 'is-hidden': !controller.basemapVisible }">
          <span v-if="controller.canEdit" class="text-layers-panel_handle-space" aria-hidden="true" />
          <span class="text-layers-panel_toggle is-empty" aria-hidden="true" />
          <MapIcon :size="14" class="text-layers-panel_item-icon" />
          <span class="text-layers-panel_title">Umgebungskarte</span>
          <button
            type="button"
            class="text-layers-panel_icon"
            :class="{ 'is-on': !controller.basemapVisible }"
            :title="controller.basemapVisible ? 'Karte ausblenden' : 'Karte einblenden'"
            :aria-label="controller.basemapVisible ? 'Umgebungskarte ausblenden' : 'Umgebungskarte einblenden'"
            :aria-pressed="!controller.basemapVisible"
            @click="controller.toggleBasemap()"
          >
            <EyeIcon v-if="controller.basemapVisible" :size="14" />
            <EyeOffIcon v-else :size="14" />
          </button>
        </div>
      </div>
      <p v-if="controller.canEdit" class="text-layers-panel_hint">
        Neue Elemente landen auf der markierten Ebene. Ziehen am Griff ändert die Reihenfolge.
      </p>
    </div>
    <ContextMenu ref="menu" />
  </aside>
</template>

<script setup>
import { ref, computed, nextTick } from 'vue'
import {
  ArrowRightToLineIcon,
  CalendarDaysIcon,
  ChevronRightIcon,
  CircleIcon,
  CloudIcon,
  DiamondIcon,
  EllipsisIcon,
  EyeIcon,
  EyeOffIcon,
  GripVerticalIcon,
  HeartIcon,
  ImageIcon,
  LayersIcon,
  LockIcon,
  LockOpenIcon,
  MapIcon,
  MapPinIcon,
  MapPinPlusIcon,
  PackageIcon,
  PentagonIcon,
  PlusIcon,
  RectangleHorizontalIcon,
  SquareIcon,
  StickyNoteIcon,
  TriangleIcon,
  XIcon,
} from '@lucide/vue'
import ContextMenu from '@components/ui/ContextMenu.vue'
import { BOARD_COLORS, boardType } from '@utils/boardItems'
import { usePointerDrag } from '@utils/pointerDrag'
import { itemBadgeStyle, itemMarkerText } from '@utils/eventItems'
import { confirmDialog } from '@utils/confirm'

/**
 * Ebenen eines Boards rechts neben der Seite (gleicher Platz wie Kommentare und
 * Versionen). Alles Rechnen und Speichern macht Board.vue — `controller` ist die
 * Schnittstelle, die es über `textPlanPanel` bereitstellt (siehe Board.vue).
 */
const props = defineProps({
  controller: { type: Object, required: true },
})
const emit = defineEmits(['close'])

const TYPE_ICONS = {
  text: RectangleHorizontalIcon,
  sticky: StickyNoteIcon,
  rect: SquareIcon,
  ellipse: CircleIcon,
  diamond: DiamondIcon,
  triangle: TriangleIcon,
  heart: HeartIcon,
  cloud: CloudIcon,
  image: ImageIcon,
  marker: MapPinIcon,
  area: PentagonIcon,
}
// Schlüssel der Objekte-Zeile in `expanded` (kann keine Ebenen-ID sein)
const OBJECTS = '__objects'
// Weiß wäre als Ebenenfarbe kaum zu sehen
const LAYER_COLORS = BOARD_COLORS.filter(color => color.key !== 'default')

const menu = ref(null)
const expanded = ref(new Set())
const colorsFor = ref(null)
const renamingId = ref(null)
const renameValue = ref('')
const renameInput = ref(null)

// Oberste zuerst; im Event-Kontext getrennt nach Event-Ebenen und Grundplan
const sections = computed(() => {
  const controller = props.controller
  const all = [...controller.layers].reverse()
  if (!controller.contextEvent) return [{ key: 'base', title: null, layers: all, eventScoped: false, canAdd: controller.canEditBase }]
  return [
    { key: 'event', title: controller.contextEvent.Title, layers: all.filter(layer => layer.eventId), eventScoped: true, canAdd: controller.canEditEvent },
    { key: 'base', title: 'Grundplan', layers: all.filter(layer => !layer.eventId), eventScoped: false, canAdd: controller.canEditBase },
  ]
})

const canAddAny = computed(() => props.controller.canEditBase || props.controller.canEditEvent)

function canEdit(layer) {
  return Boolean(props.controller.canEdit) && props.controller.canEditLayer(layer)
}

const itemsByLayer = computed(() => {
  const groups = new Map()
  props.controller.items.forEach(item => {
    if (!groups.has(item.layerId)) groups.set(item.layerId, [])
    groups.get(item.layerId).push(item)
  })
  return groups
})

function itemsOf(layer) {
  // Oberstes zuerst, wie die Ebenen selbst
  return [...(itemsByLayer.value.get(layer.id) ?? [])].reverse()
}

function countOf(layer) {
  return itemsByLayer.value.get(layer.id)?.length ?? 0
}

function itemLabel(item) {
  const text = String(item.text ?? '').trim().split('\n')[0]
  if (text) return text.length > 40 ? `${text.slice(0, 40)}…` : text
  return boardType(item.type).label
}

const placedHere = computed(() =>
  props.controller.eventItems.filter(entry => entry.MapID === props.controller.boardId && entry.Position).length
)

function objectStatus(entry) {
  if (entry.MapID === props.controller.boardId) return ''
  if (!entry.MapID) return 'nicht platziert'
  const plan = props.controller.eventPlans.find(candidate => candidate.ID === entry.MapID)
  return plan ? `auf „${plan.Title}“` : 'auf anderem Plan'
}

// Auf dem Handy liegt das Panel als Blatt über dem Board: nach dem Hinspringen zuklappen
const SHEET_QUERY = '(max-width: 700px)'

function closeIfSheet() {
  if (window.matchMedia?.(SHEET_QUERY).matches) emit('close')
}

function focusItem(id) {
  props.controller.focusItem(id)
  closeIfSheet()
}

function onObjectClick(entry) {
  if (entry.MapID === props.controller.boardId) {
    props.controller.focusEventItem(entry.ItemID)
    closeIfSheet()
  }
  else props.controller.openEventItem(entry)
}

function toggleExpanded(id) {
  const next = new Set(expanded.value)
  if (next.has(id)) next.delete(id)
  else next.add(id)
  expanded.value = next
}

function canMoveSelectionTo(layer) {
  if (!canEdit(layer) || !props.controller.selectedIds.size) return false
  return [...props.controller.selectedIds].some(id => props.controller.items.find(item => item.id === id)?.layerId !== layer.id)
}

function addLayer(eventScoped = false) {
  const layer = props.controller.add(eventScoped)
  if (layer) startRename(layer)
}

function toggleColors(id) {
  if (!canEdit(props.controller.layers.find(layer => layer.id === id))) return
  colorsFor.value = colorsFor.value === id ? null : id
}

function pickColor(layer, color) {
  props.controller.patch(layer, { color })
  colorsFor.value = null
}

async function startRename(layer) {
  if (!canEdit(layer)) return
  renamingId.value = layer.id
  renameValue.value = layer.title
  await nextTick()
  const input = Array.isArray(renameInput.value) ? renameInput.value[0] : renameInput.value
  input?.focus()
  input?.select()
}

function finishRename(layer) {
  if (renamingId.value !== layer.id) return
  const title = renameValue.value.trim()
  renamingId.value = null
  if (title && title !== layer.title) props.controller.patch(layer, { title })
}

function cancelRename() {
  renamingId.value = null
}

function openMenu(anchor, layer) {
  const count = countOf(layer)
  menu.value?.open({ anchor }, [
    { label: 'Umbenennen', onClick: () => startRename(layer) },
    {
      label: layer.hidden ? 'Für alle standardmäßig einblenden' : 'Für alle standardmäßig ausblenden',
      onClick: () => props.controller.patch(layer, { hidden: !layer.hidden }),
    },
    (layer.eventId || props.controller.layers.filter(entry => !entry.eventId).length > 1) && {
      label: 'Ebene löschen',
      danger: true,
      onClick: async () => {
        const ok = await confirmDialog({
          title: `Ebene „${layer.title}“ löschen?`,
          text: count ? `${count === 1 ? 'Ein Element' : `${count} Elemente`} darauf ${count === 1 ? 'wird' : 'werden'} mitgelöscht.` : '',
          confirmLabel: 'Löschen',
          danger: true,
        })
        if (ok) props.controller.remove(layer)
      },
    },
  ].filter(Boolean))
}

// ── Sortieren per Ziehen ───────────────────────────────────────────────────
// Angezeigt wird oben = oben auf dem Board; die Stapelfolge zählt von unten.
const { dragging, overZone, overRatio, start } = usePointerDrag({
  onDrop(layer, zoneId, ratio) {
    // Obere Hälfte der Zeile = über der Ziel-Ebene (nur innerhalb von Grundplan bzw. Event)
    if (zoneId && zoneId !== layer.id) props.controller.move(layer.id, zoneId, ratio < 0.5)
  },
})

function startDrag(event, layer) {
  if (renamingId.value === layer.id) return
  start(event, layer)
}
</script>
