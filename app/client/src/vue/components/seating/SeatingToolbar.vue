<template>
  <!--
    Werkzeugleiste über der Auswahl im Sitzplan-Editor. Was sie zeigt, hängt
    davon ab, was ausgewählt ist: ein Sitz (Form, Reihe, Platz, "Block
    erzeugen"), ein Tisch (Form, Krümmung, Beschriftung, "Stühle drumherum"),
    eine Beschriftung (Text, Farbe, Größe), ein Bild (Deckkraft, fixieren),
    eine Wand (Stärke) oder mehreres (nummerieren, drehen). Sie meldet nur
    Absichten; Änderungen übernimmt views/SeatingPlan.vue.
  -->
  <div class="seating-toolbar" :style="position" role="toolbar" aria-label="Auswahl bearbeiten" @pointerdown.stop @wheel.stop>
    <!-- ── Ein Sitz ─────────────────────────────────────────── -->
    <template v-if="single?.type === 'seat'">
      <div class="seating-toolbar_segment" role="group" aria-label="Form">
        <button
          v-for="shape in SEAT_SHAPES"
          :key="shape.key"
          type="button"
          :class="{ 'is-active': single.shape === shape.key }"
          @click="$emit('update', { shape: shape.key })"
        >{{ shape.label }}</button>
      </div>
      <label class="seating-toolbar_field seating-toolbar_field--short">
        <span>Reihe</span>
        <input :value="single.row" maxlength="40" @input="$emit('update', { row: $event.target.value })" />
      </label>
      <label class="seating-toolbar_field seating-toolbar_field--short">
        <span>Platz</span>
        <input :value="single.label" maxlength="20" @input="$emit('update', { label: $event.target.value })" />
      </label>
      <button type="button" class="seating-toolbar_text-button" title="Aus diesem Sitz Reihen und Blöcke erzeugen" @click="$emit('generate', 'block')">
        <Grid3x3Icon :size="16" aria-hidden="true" /> Block erzeugen
      </button>
    </template>

    <!-- ── Ein Tisch ────────────────────────────────────────── -->
    <template v-else-if="single?.type === 'table'">
      <div class="seating-toolbar_segment" role="group" aria-label="Form">
        <button
          v-for="shape in TABLE_SHAPES"
          :key="shape.key"
          type="button"
          :class="{ 'is-active': single.shape === shape.key }"
          @click="$emit('update', tableShapeChange(shape.key))"
        >{{ shape.label }}</button>
      </div>
      <label v-if="single.shape === 'rect'" class="seating-toolbar_field">
        <span>Krümmung</span>
        <input
          type="range"
          min="0"
          :max="TABLE_RADIUS_STEPS.length - 1"
          step="1"
          :value="stepIndex(TABLE_RADIUS_STEPS, single.radius)"
          @input="$emit('update', { radius: TABLE_RADIUS_STEPS[$event.target.value] })"
        />
      </label>
      <label class="seating-toolbar_field">
        <span>Name</span>
        <input :value="single.label" maxlength="60" placeholder="z.B. Tisch 4" @input="$emit('update', { label: $event.target.value })" />
      </label>
      <button type="button" class="seating-toolbar_text-button" title="Stühle rund um den Tisch stellen" @click="$emit('generate', 'table')">
        <ArmchairIcon :size="16" aria-hidden="true" /> Stühle drumherum
      </button>
    </template>

    <!-- ── Beschriftung / Bereich ──────────────────────────── -->
    <template v-else-if="single?.type === 'label'">
      <label class="seating-toolbar_field">
        <span>Text</span>
        <input :value="single.label" maxlength="200" @input="$emit('update', { label: $event.target.value })" />
      </label>
      <div class="seating-toolbar_colors" role="group" aria-label="Fläche">
        <button
          v-for="color in LABEL_COLORS"
          :key="color.key"
          type="button"
          class="seating-toolbar_color"
          :class="[`seating-toolbar_color--${color.key}`, { 'is-active': single.color === color.key }]"
          :title="color.label"
          :aria-label="color.label"
          @click="$emit('update', { color: color.key })"
        />
      </div>
      <label class="seating-toolbar_field">
        <span>Größe</span>
        <input type="range" min="10" max="72" step="2" :value="single.fontSize" @input="$emit('update', { fontSize: Number($event.target.value) })" />
      </label>
    </template>

    <!-- ── Grundriss-Bild ─────────────────────────────────── -->
    <template v-else-if="single?.type === 'image'">
      <label class="seating-toolbar_field">
        <span>Deckkraft</span>
        <input type="range" min="0.1" max="1" step="0.05" :value="single.opacity" @input="$emit('update', { opacity: Number($event.target.value) })" />
      </label>
      <button type="button" class="seating-toolbar_text-button" title="Bilder fixieren, damit sie beim Platzieren nicht verrutschen" @click="$emit('lock-images')">
        <LockIcon :size="16" aria-hidden="true" /> Fixieren
      </button>
    </template>

    <!-- ── Wand ───────────────────────────────────────────── -->
    <template v-else-if="wallOnly">
      <label class="seating-toolbar_field">
        <span>Stärke</span>
        <input
          type="range"
          min="0"
          :max="WALL_THICKNESS_STEPS.length - 1"
          step="1"
          :value="stepIndex(WALL_THICKNESS_STEPS, walls[0].thickness)"
          @input="$emit('update-walls', { thickness: WALL_THICKNESS_STEPS[$event.target.value] })"
        />
      </label>
    </template>

    <!-- ── Mehreres ───────────────────────────────────────── -->
    <template v-else>
      <span class="seating-toolbar_count">{{ countLabel }}</span>
      <button v-if="seatCount > 1" type="button" class="seating-toolbar_text-button" title="Ausgewählte Sitze neu nummerieren" @click="$emit('generate', 'number')">
        <ListOrderedIcon :size="16" aria-hidden="true" /> Nummerieren
      </button>
    </template>

    <span class="seating-toolbar_divider" aria-hidden="true" />
    <button v-if="items.length" type="button" class="seating-toolbar_icon" title="Gegen den Uhrzeigersinn drehen (Umschalt+R)" aria-label="Links drehen" @click="$emit('rotate', -15)">
      <RotateCcwIcon :size="18" aria-hidden="true" />
    </button>
    <button v-if="items.length" type="button" class="seating-toolbar_icon" title="Im Uhrzeigersinn drehen (R)" aria-label="Rechts drehen" @click="$emit('rotate', 15)">
      <RotateCwIcon :size="18" aria-hidden="true" />
    </button>
    <button
      v-if="items.length"
      ref="arrangeButton"
      type="button"
      class="seating-toolbar_icon"
      title="Anordnen: nach vorne oder hinten (Strg+] / Strg+[)"
      aria-label="Anordnen"
      aria-haspopup="menu"
      @click="openArrangeMenu"
    >
      <LayersIcon :size="18" aria-hidden="true" />
    </button>
    <button type="button" class="seating-toolbar_icon" title="Duplizieren (Strg+D)" aria-label="Duplizieren" @click="$emit('duplicate')">
      <CopyIcon :size="18" aria-hidden="true" />
    </button>
    <button type="button" class="seating-toolbar_icon seating-toolbar_icon--danger" title="Löschen (Entf)" aria-label="Löschen" @click="$emit('delete')">
      <Trash2Icon :size="18" aria-hidden="true" />
    </button>
  </div>
  <!-- Außerhalb der Leiste: deren transform würde das fixierte Menü sonst mitverschieben -->
  <div class="seating-toolbar_menu" @pointerdown.stop @wheel.stop>
    <ContextMenu ref="arrangeMenu" />
  </div>
</template>

<script setup>
import { computed, ref } from 'vue'
import {
  ArmchairIcon,
  BringToFrontIcon,
  CopyIcon,
  Grid3x3Icon,
  LayerArrowDownIcon,
  LayerArrowUpIcon,
  LayersIcon,
  SendToBackIcon,
  ListOrderedIcon,
  LockIcon,
  RotateCcwIcon,
  RotateCwIcon,
  Trash2Icon,
} from '@lucide/vue'
import {
  LABEL_COLORS,
  SEAT_SHAPES,
  TABLE_RADIUS_STEPS,
  TABLE_SHAPES,
  WALL_THICKNESS_STEPS,
} from '@utils/seatingItems'
import ContextMenu from '@components/ui/ContextMenu.vue'
import { Z_ORDER_ACTIONS } from '@utils/zOrder'

const props = defineProps({
  items: { type: Array, default: () => [] },
  walls: { type: Array, default: () => [] },
  position: { type: Object, default: null },
})

const emit = defineEmits(['update', 'update-walls', 'generate', 'rotate', 'duplicate', 'arrange', 'delete', 'lock-images'])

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

const single = computed(() => (props.items.length === 1 && !props.walls.length ? props.items[0] : null))
const wallOnly = computed(() => !props.items.length && props.walls.length > 0)
const seatCount = computed(() => props.items.filter(item => item.type === 'seat').length)

const countLabel = computed(() => {
  const parts = []
  if (seatCount.value) parts.push(`${seatCount.value} ${seatCount.value === 1 ? 'Sitz' : 'Sitze'}`)
  const others = props.items.length - seatCount.value
  if (others) parts.push(`${others} ${others === 1 ? 'Element' : 'Elemente'}`)
  if (props.walls.length) parts.push(`${props.walls.length} ${props.walls.length === 1 ? 'Wand' : 'Wände'}`)
  return parts.join(', ')
})

function stepIndex(steps, value) {
  let best = 0
  steps.forEach((step, index) => {
    if (Math.abs(step - value) < Math.abs(steps[best] - value)) best = index
  })
  return best
}

// Rund = gleich breit wie hoch; beim Wechsel auf oval wird er etwas breiter
function tableShapeChange(shape) {
  const item = single.value
  if (shape === 'round') {
    const size = Math.max(item.width, item.height)
    return { shape, width: size, height: size, x: item.x + (item.width - size) / 2, y: item.y + (item.height - size) / 2 }
  }
  if (shape === 'oval' && item.width === item.height) {
    const width = Math.round(item.width * 1.6)
    return { shape, width, x: item.x - (width - item.width) / 2 }
  }
  return { shape }
}
</script>
