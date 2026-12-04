<template>
  <!--
    Ein Element auf dem Board. Die Form steckt allein in der Typ-Klasse, die
    Farbe als Schlüssel-Klasse (dunkelmodus-fähig, siehe BoardItem.scss).
    Alle Rechnerei (Verschieben, Größe, Drehen) macht Board.vue — hier werden
    nur die Absichten gemeldet, damit die Geometrie an einer Stelle liegt.
  -->
  <div
    class="board-item"
    :class="[
      `board-item--${item.type}`,
      `board-item--color-${item.color}`,
      `board-item--align-x-${item.alignX}`,
      `board-item--align-y-${item.alignY}`,
      {
        'is-selected': selected,
        'is-editing': editing,
        'is-editable': canEdit,
        'is-connect-target': connectTarget,
      },
    ]"
    :style="itemStyle"
    :data-item-id="item.id"
    @pointerdown="onPointerDown"
    @dblclick="onDoubleClick"
  >
    <svg
      class="board-item_shape"
      :viewBox="`0 0 ${item.width} ${item.height}`"
      preserveAspectRatio="none"
      aria-hidden="true"
    >
      <rect
        v-if="shape.kind === 'rect'"
        v-bind="shape.attrs"
        :stroke-width="shape.stroke"
        :stroke-dasharray="shape.dash"
      />
      <ellipse
        v-else-if="shape.kind === 'ellipse'"
        v-bind="shape.attrs"
        :stroke-width="shape.stroke"
        :stroke-dasharray="shape.dash"
      />
      <polygon
        v-else
        v-bind="shape.attrs"
        :stroke-width="shape.stroke"
        :stroke-dasharray="shape.dash"
      />
    </svg>

    <textarea
      v-if="editing"
      ref="textEl"
      :value="item.text"
      class="board-item_input"
      aria-label="Text bearbeiten"
      placeholder="Text eingeben…"
      @pointerdown.stop
      @input="$emit('text', $event.target.value)"
      @blur="$emit('edit-end')"
    />
    <p v-else class="board-item_text" :class="{ 'is-empty': !item.text }">{{ item.text || placeholder }}</p>

    <template v-if="selected && canEdit && !editing">
      <button
        v-for="handle in HANDLES"
        :key="handle"
        type="button"
        class="board-item_handle"
        :class="[`board-item_handle--${handle}`, handle.length === 2 ? 'board-item_handle--corner' : 'board-item_handle--edge']"
        :style="handleStyle(handle)"
        :aria-label="`Größe ändern (${HANDLE_LABELS[handle]})`"
        @pointerdown.stop="$emit('resize', { handle, event: $event })"
      />
      <button
        v-for="side in CONNECTION_SIDES"
        :key="`connect-${side}`"
        type="button"
        class="board-item_connector"
        :class="`board-item_connector--${side}`"
        :style="connectorStyle(side)"
        :aria-label="`Verbindung ab ${SIDE_LABELS[side]} ziehen`"
        title="Verbindung zu einem anderen Element ziehen"
        @pointerdown.stop="$emit('connect', { side, event: $event })"
      />
      <button
        type="button"
        class="board-item_rotate"
        :style="rotateStyle"
        aria-label="Drehen"
        title="Drehen (15°-Schritte, Alt: stufenlos)"
        @pointerdown.stop="$emit('rotate', $event)"
      />
      <span class="board-item_rotate-stalk" :style="stalkStyle" aria-hidden="true" />
    </template>
  </div>
</template>

<script setup>
import { computed, ref, watch, nextTick } from 'vue'
import { normalizeAngle, shapeGeometry } from '@utils/boardItems'
import { CONNECTION_SIDES } from '@utils/boardConnections'

const HANDLES = ['nw', 'n', 'ne', 'e', 'se', 's', 'sw', 'w']
const HANDLE_LABELS = {
  nw: 'oben links', n: 'oben', ne: 'oben rechts', e: 'rechts',
  se: 'unten rechts', s: 'unten', sw: 'unten links', w: 'links',
}
// Richtung des Griffs vom Mittelpunkt aus, 0° = oben — daraus wird zusammen mit
// der Drehung der passende Größenänderungs-Zeiger gewählt
const HANDLE_ANGLES = { n: 0, ne: 45, e: 90, se: 135, s: 180, sw: 225, w: 270, nw: 315 }
const CURSORS = ['ns-resize', 'nesw-resize', 'ew-resize', 'nwse-resize']
const ROTATE_DISTANCE = 44 // px unter dem Item, in Bildschirmgröße (unterhalb des Verbindungspunkts)
const CONNECTOR_DISTANCE = 20 // px, die die Verbindungspunkte außerhalb der Form sitzen
const SIDE_LABELS = { n: 'oben', e: 'rechts', s: 'unten', w: 'links' }

const props = defineProps({
  item: { type: Object, required: true },
  selected: { type: Boolean, default: false },
  editing: { type: Boolean, default: false },
  canEdit: { type: Boolean, default: false },
  zoom: { type: Number, default: 1 },
  // Ziel einer gerade gezogenen Verbindung
  connectTarget: { type: Boolean, default: false },
})

const emit = defineEmits(['select', 'drag', 'resize', 'rotate', 'connect', 'text', 'edit-start', 'edit-end'])

const textEl = ref(null)

const placeholder = computed(() => (props.canEdit ? 'Doppelklick zum Schreiben' : ''))

const shape = computed(() => shapeGeometry(props.item))

const itemStyle = computed(() => ({
  left: `${props.item.x}px`,
  top: `${props.item.y}px`,
  width: `${props.item.width}px`,
  height: `${props.item.height}px`,
  transform: props.item.rotation ? `rotate(${props.item.rotation}deg)` : null,
}))

// Griffe sollen auf dem Bildschirm immer gleich groß sein, egal wie weit
// hineingezoomt ist — die Bühne skaliert alles, also hier gegenrechnen.
// Zentriert werden sie über negative Ränder (BoardItem.scss), nicht über
// translate(-50%): Prozentwerte würden mitskalieren und danebenliegen.
const counterScale = computed(() => `scale(${1 / props.zoom})`)

function handleStyle(handle) {
  const angle = normalizeAngle(HANDLE_ANGLES[handle] + (props.item.rotation || 0))
  return {
    transform: counterScale.value,
    cursor: CURSORS[Math.round(angle / 45) % 4],
  }
}

// Dreh-Griff hängt unter dem Item, mit immer gleichem Bildschirmabstand
const rotateStyle = computed(() => ({
  transform: `translateY(${ROTATE_DISTANCE / props.zoom}px) ${counterScale.value}`,
}))

function connectorStyle(side) {
  const offset = CONNECTOR_DISTANCE / props.zoom
  const shift = {
    n: `translateY(${-offset}px)`,
    s: `translateY(${offset}px)`,
    e: `translateX(${offset}px)`,
    w: `translateX(${-offset}px)`,
  }[side]
  return { transform: `${shift} ${counterScale.value}` }
}

const stalkStyle = computed(() => ({
  height: `${ROTATE_DISTANCE / props.zoom}px`,
  width: `${1 / props.zoom}px`,
}))

function onPointerDown(event) {
  if (props.editing) return
  if (event.target.closest('.board-item_handle, .board-item_rotate, .board-item_connector')) return
  // Rechtsklick wählt nur aus
  event.stopPropagation()
  emit('select')
  if (props.canEdit && event.button === 0) emit('drag', event)
}

// Auswählen und Schreiben sind getrennt: einmal klicken wählt aus,
// doppelt klicken schreibt — wie in Whimsical
function onDoubleClick(event) {
  if (!props.canEdit || props.editing) return
  event.stopPropagation()
  emit('edit-start')
}

watch(
  () => props.editing,
  async editing => {
    if (!editing) return
    await nextTick()
    textEl.value?.focus()
  },
  { immediate: true }
)
</script>
