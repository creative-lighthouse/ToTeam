<template>
  <!--
    Schwebt über dem ausgewählten Element. Bewusst nicht in der Bühne, sondern im
    Bildschirmraum — sonst würde sie mitskalieren und mitdrehen. Board.vue
    rechnet die Position aus dem (ggf. gedrehten) Rechteck des Elements aus.
  -->
  <div class="board-item-toolbar" :style="position" @pointerdown.stop @wheel.stop>
    <!-- Zuschneiden eines Bilds: eigene, kleine Leiste -->
    <div v-if="cropping" class="board-item-toolbar_bar" role="toolbar" aria-label="Bild zuschneiden">
      <button type="button" class="board-item-toolbar_button" aria-label="Herauszoomen" title="Herauszoomen" @click="$emit('crop-zoom', 1 / CROP_ZOOM_STEP)">
        <ZoomOutIcon :size="18" :stroke-width="1.75" aria-hidden="true" />
      </button>
      <button type="button" class="board-item-toolbar_button" aria-label="Hineinzoomen" title="Hineinzoomen (oder Mausrad)" @click="$emit('crop-zoom', CROP_ZOOM_STEP)">
        <ZoomInIcon :size="18" :stroke-width="1.75" aria-hidden="true" />
      </button>
      <button type="button" class="board-item-toolbar_button" aria-label="Ganzes Bild" title="Ganzes Bild zeigen" @click="$emit('crop-reset')">
        <RotateCcwIcon :size="18" :stroke-width="1.75" aria-hidden="true" />
      </button>
      <span class="board-item-toolbar_divider" aria-hidden="true" />
      <button type="button" class="board-item-toolbar_done" @click="$emit('crop-done')">
        <CheckIcon :size="16" :stroke-width="2" aria-hidden="true" /> Fertig
      </button>
    </div>

    <div v-else class="board-item-toolbar_bar">
      <button
        v-if="hasColor"
        type="button"
        class="board-item-toolbar_color"
        :class="[`board-item-toolbar_color--${shownColor}`, { 'is-active': panel === 'color', 'is-layer': item.color === LAYER_COLOR }]"
        :aria-label="isConnection ? 'Linienfarbe' : 'Hintergrundfarbe'"
        :title="isConnection ? 'Linienfarbe' : 'Hintergrundfarbe'"
        :aria-expanded="panel === 'color'"
        @click="toggle('color')"
      />
      <button
        v-if="canRound"
        type="button"
        class="board-item-toolbar_button"
        :class="{ 'is-active': panel === 'radius' }"
        aria-label="Eckenrundung"
        title="Eckenrundung"
        :aria-expanded="panel === 'radius'"
        @click="toggle('radius')"
      >
        <svg viewBox="0 0 20 20" aria-hidden="true"><path d="M3 17V9a6 6 0 0 1 6-6h8" /></svg>
      </button>
      <button
        v-if="!isConnection && hasText"
        type="button"
        class="board-item-toolbar_button"
        :class="{ 'is-active': panel === 'align' }"
        aria-label="Textausrichtung"
        title="Textausrichtung"
        :aria-expanded="panel === 'align'"
        @click="toggle('align')"
      >
        <svg viewBox="0 0 18 18" aria-hidden="true"><path d="M2 4h14M2 9h9M2 14h12" /></svg>
      </button>
      <button
        v-if="isImage"
        type="button"
        class="board-item-toolbar_button"
        aria-label="Zuschneiden"
        title="Zuschneiden und zoomen (Doppelklick)"
        :disabled="!item.imageId"
        @click="$emit('crop-start')"
      >
        <CropIcon :size="18" :stroke-width="1.75" aria-hidden="true" />
      </button>
      <button
        v-if="isPlan"
        type="button"
        class="board-item-toolbar_button"
        aria-label="Details"
        :title="item.type === 'marker' ? 'Name, Text im Marker, Beschreibung, Raum (Doppelklick)' : 'Name und Beschreibung'"
        @click="$emit('details')"
      >
        <InfoIcon :size="18" :stroke-width="1.75" aria-hidden="true" />
      </button>
      <button
        v-if="hasBorder"
        type="button"
        class="board-item-toolbar_button"
        :class="{ 'is-active': panel === 'border' }"
        :aria-label="isConnection ? 'Linie' : 'Rahmen'"
        :title="isConnection ? 'Linie' : 'Rahmen'"
        :aria-expanded="panel === 'border'"
        @click="toggle('border')"
      >
        <svg viewBox="0 0 20 20" aria-hidden="true"><rect x="3" y="3" width="14" height="14" rx="3" stroke-dasharray="4 3" /></svg>
      </button>
      <span class="board-item-toolbar_divider" aria-hidden="true" />
      <button
        v-if="!isConnection"
        ref="arrangeButton"
        type="button"
        class="board-item-toolbar_button"
        aria-label="Anordnen"
        title="Anordnen: nach vorne oder hinten (Strg+] / Strg+[)"
        aria-haspopup="menu"
        @click="openArrangeMenu"
      >
        <LayersIcon :size="18" :stroke-width="1.75" aria-hidden="true" />
      </button>
      <button
        v-if="!isConnection"
        type="button"
        class="board-item-toolbar_button"
        aria-label="Duplizieren"
        title="Duplizieren (Strg+D)"
        @click="$emit('duplicate')"
      >
        <svg viewBox="0 0 20 20" aria-hidden="true"><rect x="3" y="3" width="11" height="11" rx="2" /><path d="M7 17h8a2 2 0 0 0 2-2V7" /></svg>
      </button>
      <button
        type="button"
        class="board-item-toolbar_button board-item-toolbar_button--danger"
        aria-label="Löschen"
        title="Löschen (Entf)"
        @click="$emit('delete')"
      >
        <svg viewBox="0 0 20 20" aria-hidden="true"><path d="M4 6h12M8 6V4h4v2M6 6l1 11h6l1-11" /></svg>
      </button>
    </div>

    <div v-if="panel === 'color'" class="board-item-toolbar_panel board-item-toolbar_swatches" role="group" aria-label="Hintergrundfarbe">
      <!-- Plan-Elemente: Farbe der Ebene übernehmen (folgt ihr, wenn sie sich ändert) -->
      <button
        v-if="isPlan"
        type="button"
        class="board-item-toolbar_swatch is-layer"
        :class="[`board-item-toolbar_color--${layerColor || 'blue'}`, { 'is-current': item.color === LAYER_COLOR }]"
        aria-label="Farbe der Ebene"
        :aria-pressed="item.color === LAYER_COLOR"
        title="Farbe der Ebene"
        @click="$emit('update', { color: LAYER_COLOR })"
      />
      <button
        v-for="color in BOARD_COLORS"
        :key="color.key"
        type="button"
        class="board-item-toolbar_swatch"
        :class="[`board-item-toolbar_color--${color.key}`, { 'is-current': color.key === item.color }]"
        :aria-label="color.label"
        :aria-pressed="color.key === item.color"
        :title="color.label"
        @click="$emit('update', { color: color.key })"
      />
    </div>

    <div v-else-if="panel === 'radius'" class="board-item-toolbar_panel board-item-toolbar_measure">
      <!-- Schieber über die Rastpunkte statt über Pixel: so rastet jeder Schritt ein -->
      <label>
        <span class="sr-only">Eckenrundung</span>
        <input
          type="range"
          min="0"
          :max="RADIUS_STEPS.length - 1"
          step="1"
          list="board-radius-steps"
          :value="stepIndex(RADIUS_STEPS, item.radius)"
          @input="$emit('update', { radius: RADIUS_STEPS[Number($event.target.value)] })"
        />
        <datalist id="board-radius-steps">
          <option v-for="(step, index) in RADIUS_STEPS" :key="step" :value="index" />
        </datalist>
      </label>
      <output>{{ item.radius }} px</output>
    </div>

    <div v-else-if="panel === 'align'" class="board-item-toolbar_panel board-item-toolbar_border">
      <div class="board-item-toolbar_styles" role="group" aria-label="Waagerechte Ausrichtung">
        <button
          v-for="align in ALIGN_X"
          :key="align.key"
          type="button"
          class="board-item-toolbar_style"
          :class="{ 'is-current': align.key === item.alignX }"
          :aria-label="align.label"
          :aria-pressed="align.key === item.alignX"
          :title="align.label"
          @click="$emit('update', { alignX: align.key })"
        >
          <svg viewBox="0 0 18 18" aria-hidden="true">
            <path v-if="align.key === 'left'" d="M2 4h14M2 9h9M2 14h12" />
            <path v-else-if="align.key === 'center'" d="M2 4h14M5 9h8M3 14h12" />
            <path v-else d="M2 4h14M7 9h9M4 14h12" />
          </svg>
        </button>
      </div>

      <div class="board-item-toolbar_styles" role="group" aria-label="Senkrechte Ausrichtung">
        <button
          v-for="align in ALIGN_Y"
          :key="align.key"
          type="button"
          class="board-item-toolbar_style"
          :class="{ 'is-current': align.key === item.alignY }"
          :aria-label="align.label"
          :aria-pressed="align.key === item.alignY"
          :title="align.label"
          @click="$emit('update', { alignY: align.key })"
        >
          <svg viewBox="0 0 18 18" aria-hidden="true">
            <path :d="{ top: 'M2 3h14', middle: 'M2 9h14', bottom: 'M2 15h14' }[align.key]" />
            <rect
              x="5"
              :y="{ top: 6, middle: 4.5, bottom: 3 }[align.key]"
              width="8"
              height="9"
              rx="1"
            />
          </svg>
        </button>
      </div>
    </div>

    <div v-else-if="panel === 'border'" class="board-item-toolbar_panel board-item-toolbar_border">
      <!-- Rahmenfarbe — Verbindungen färben die Linie über die normale Farbwahl -->
      <div v-if="!isConnection" class="board-item-toolbar_swatches" role="group" aria-label="Rahmenfarbe">
        <button
          v-for="color in BORDER_COLORS"
          :key="color.key"
          type="button"
          class="board-item-toolbar_swatch board-item-toolbar_swatch--ring"
          :class="[
            `board-item-toolbar_ring--${color.key === 'auto' ? autoBorderKey : color.key}`,
            { 'is-current': color.key === currentBorderColor, 'is-auto': color.key === 'auto' },
          ]"
          :aria-label="`Rahmenfarbe: ${color.label}`"
          :aria-pressed="color.key === currentBorderColor"
          :title="color.label"
          @click="$emit('update', { borderColor: color.key })"
        >
          <span v-if="color.key === 'auto'" aria-hidden="true">A</span>
        </button>
      </div>
      <div class="board-item-toolbar_styles" role="group" :aria-label="isConnection ? 'Linienart' : 'Rahmenart'">
        <button
          v-for="style in BORDER_STYLES"
          :key="style.key"
          type="button"
          class="board-item-toolbar_style"
          :class="{ 'is-current': style.key === item.borderStyle }"
          :aria-label="style.label"
          :aria-pressed="style.key === item.borderStyle"
          :title="style.label"
          @click="$emit('update', { borderStyle: style.key })"
        >
          <svg viewBox="0 0 44 12" aria-hidden="true">
            <line x1="3" y1="6" x2="41" y2="6" :stroke-dasharray="borderDashArray(style.key, 2)" />
          </svg>
        </button>
      </div>
      <div v-if="isConnection" class="board-item-toolbar_styles board-item-toolbar_styles--two" role="group" aria-label="Verlauf">
        <button
          v-for="shape in CONNECTION_SHAPES"
          :key="shape.key"
          type="button"
          class="board-item-toolbar_style"
          :class="{ 'is-current': shape.key === item.shape }"
          :aria-label="shape.label"
          :aria-pressed="shape.key === item.shape"
          :title="shape.label"
          @click="$emit('update', { shape: shape.key })"
        >
          <svg viewBox="0 0 34 18" aria-hidden="true">
            <path v-if="shape.key === 'elbow'" d="M3 4 H13 V14 H31" />
            <path v-else d="M3 4 C 13 4 13 14 31 14" />
          </svg>
        </button>
      </div>

      <div v-if="isConnection" class="board-item-toolbar_styles board-item-toolbar_styles--four" role="group" aria-label="Pfeilspitzen">
        <button
          v-for="arrow in CONNECTION_ARROWS"
          :key="arrow.key"
          type="button"
          class="board-item-toolbar_style"
          :class="{ 'is-current': arrow.key === currentArrow }"
          :aria-label="arrow.label"
          :aria-pressed="arrow.key === currentArrow"
          :title="arrow.label"
          @click="$emit('update', arrowFlags(arrow.key))"
        >
          <svg viewBox="0 0 34 12" aria-hidden="true">
            <line :x1="arrow.start ? 10 : 3" y1="6" :x2="arrow.end ? 24 : 31" y2="6" />
            <path v-if="arrow.start" class="board-item-toolbar_tip" d="M3 6 L11 2 L11 10 Z" />
            <path v-if="arrow.end" class="board-item-toolbar_tip" d="M31 6 L23 2 L23 10 Z" />
          </svg>
        </button>
      </div>

      <div class="board-item-toolbar_measure">
        <label>
          <span class="sr-only">{{ isConnection ? 'Liniendicke' : 'Randdicke' }}</span>
          <input
            type="range"
            min="0"
            :max="widthSteps.length - 1"
            step="1"
            list="board-border-steps"
            :value="stepIndex(widthSteps, item.borderWidth)"
            @input="$emit('update', { borderWidth: widthSteps[Number($event.target.value)] })"
          />
          <datalist id="board-border-steps">
            <option v-for="(step, index) in widthSteps" :key="step" :value="index" />
          </datalist>
        </label>
        <output>{{ item.borderWidth === 0 ? 'ohne' : `${item.borderWidth} px` }}</output>
      </div>

      <button
        v-if="canResetRouting"
        type="button"
        class="board-item-toolbar_reset"
        @click="$emit('reset-routing')"
      >Führung zurücksetzen</button>
    </div>
  </div>
  <!-- Außerhalb der Leiste: deren transform würde das fixierte Menü sonst mitverschieben -->
  <div class="board-item-toolbar_menu" @pointerdown.stop @wheel.stop>
    <ContextMenu ref="arrangeMenu" />
  </div>
</template>

<script setup>
import { computed, ref, watch, onBeforeUnmount } from 'vue'
import {
  ALIGN_X,
  ALIGN_Y,
  BOARD_COLORS,
  BORDER_COLORS,
  BORDER_STYLES,
  BORDER_WIDTH_STEPS,
  RADIUS_STEPS,
  LAYER_COLOR,
  borderDashArray,
  isPlanItem,
  resolvedColor,
  supports,
  supportsRadius,
  supportsText,
} from '@utils/boardItems'
import { CONNECTION_ARROWS, CONNECTION_SHAPES, arrowFlags, arrowKey } from '@utils/boardConnections'
import {
  BringToFrontIcon,
  CheckIcon,
  CropIcon,
  InfoIcon,
  LayerArrowDownIcon,
  LayerArrowUpIcon,
  LayersIcon,
  RotateCcwIcon,
  SendToBackIcon,
  ZoomInIcon,
  ZoomOutIcon,
} from '@lucide/vue'
import ContextMenu from '@components/ui/ContextMenu.vue'
import { Z_ORDER_ACTIONS } from '@utils/zOrder'

// Ein Klick auf +/− beim Zuschneiden zoomt um diesen Faktor
const CROP_ZOOM_STEP = 1.25

const props = defineProps({
  // Element oder Verbindung — beide tragen color/borderWidth/borderStyle
  item: { type: Object, required: true },
  kind: { type: String, default: 'item' }, // 'item' | 'connection'
  // Bildschirmposition (left/top/transform), ausgerechnet in Board.vue
  position: { type: Object, default: () => ({}) },
  // Bild wird gerade zugeschnitten — dann nur Zoom, Zurücksetzen und Fertig
  cropping: { type: Boolean, default: false },
  // Farbschlüssel der Ebene des Elements (Plan-Elemente mit Farbe 'layer')
  layerColor: { type: String, default: null },
})

const emit = defineEmits(['details', 'update', 'duplicate', 'arrange', 'delete', 'reset-routing', 'crop-start', 'crop-zoom', 'crop-reset', 'crop-done'])

const ARRANGE_ICONS = { front: BringToFrontIcon, forward: LayerArrowUpIcon, backward: LayerArrowDownIcon, back: SendToBackIcon }
const arrangeButton = ref(null)
const arrangeMenu = ref(null)

function openArrangeMenu() {
  if (arrangeMenu.value?.isOpen) {
    arrangeMenu.value.close({ restoreFocus: true })
    return
  }
  arrangeMenu.value?.open({ anchor: arrangeButton.value }, Z_ORDER_ACTIONS.map(action => ({
    label: `${action.label} (${action.shortcut})`,
    icon: ARRANGE_ICONS[action.key],
    onClick: () => emit('arrange', action.key),
  })))
}

const panel = ref(null)

const isConnection = computed(() => props.kind === 'connection')

const canRound = computed(() => !isConnection.value && supportsRadius(props.item))
// Bilder haben weder Hintergrundfarbe noch Text
const hasText = computed(() => supportsText(props.item))
const hasColor = computed(() => isConnection.value || props.item.type !== 'image')
const isImage = computed(() => !isConnection.value && props.item.type === 'image')
const isPlan = computed(() => !isConnection.value && isPlanItem(props.item))
const hasBorder = computed(() => isConnection.value || supports(props.item, 'border'))
const shownColor = computed(() => (isConnection.value ? props.item.color : resolvedColor(props.item, props.layerColor)))

const currentBorderColor = computed(() => props.item.borderColor || 'auto')
// "Passend" zeigt den Rahmenton, der ohne eigene Wahl gilt — der der Füllfarbe
const autoBorderKey = computed(() => shownColor.value || 'default')

const currentArrow = computed(() => arrowKey(props.item))

// Nur eckige Verbindungen haben einen Abschnitt, der verschoben sein kann
const canResetRouting = computed(
  () => isConnection.value && props.item.shape !== 'curved' && props.item.offset !== null
)

// Eine Verbindung mit Dicke 0 wäre unsichtbar und nicht mehr auffindbar
const widthSteps = computed(() =>
  isConnection.value ? BORDER_WIDTH_STEPS.filter(step => step > 0) : BORDER_WIDTH_STEPS
)

/** Nächstgelegener Rastpunkt — gespeicherte Werte können auch dazwischen liegen. */
function stepIndex(steps, value) {
  let best = 0
  steps.forEach((step, index) => {
    if (Math.abs(step - value) < Math.abs(steps[best] - value)) best = index
  })
  return best
}

function toggle(name) {
  panel.value = panel.value === name ? null : name
}

function onPointerDownOutside(event) {
  if (!event.target.closest('.board-item-toolbar')) panel.value = null
}

watch(panel, open => {
  if (open) document.addEventListener('pointerdown', onPointerDownOutside, true)
  else document.removeEventListener('pointerdown', onPointerDownOutside, true)
})

// Anderes Element ausgewählt oder Zuschneiden begonnen — ein offenes Feld gehört nicht mehr dazu
watch(() => [props.item.id, props.cropping], () => { panel.value = null })

onBeforeUnmount(() => document.removeEventListener('pointerdown', onPointerDownOutside, true))
</script>
