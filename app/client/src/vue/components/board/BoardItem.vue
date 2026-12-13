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
      item.borderColor && item.borderColor !== 'auto' ? `board-item--border-${item.borderColor}` : null,
      {
        'is-cropping': cropping,
        'is-selected': selected,
        'is-grouped': grouped,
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
    <!-- Bilder liegen unter der SVG-Form, die bei ihnen nur den Rahmen zeichnet -->
    <template v-if="item.type === 'image'">
      <!-- Beim Zuschneiden: das ganze Bild blass um den Ausschnitt herum; daran lässt es sich verschieben -->
      <!-- Gleicher Bezugsrahmen wie das Bild selbst, nur ohne Abschneiden -->
      <div v-if="cropping && imageUrl" class="board-item_crop-area" :style="frameStyle">
        <img
          :src="imageUrl"
          class="board-item_crop-ghost"
          :style="imageStyle"
          alt=""
          draggable="false"
        />
      </div>
      <div class="board-item_image-frame" :style="frameStyle">
        <img
          v-if="imageUrl"
          :src="imageUrl"
          class="board-item_image"
          :style="imageStyle"
          alt=""
          draggable="false"
          @error="$emit('image-error')"
        />
      </div>
      <span v-if="uploading" class="board-item_uploading" :style="frameStyle">Lädt hoch…</span>
    </template>

    <svg
      class="board-item_shape"
      :viewBox="`0 0 ${item.width} ${item.height}`"
      preserveAspectRatio="none"
      aria-hidden="true"
    >
      <!-- rect, ellipse, polygon oder path — je nach shapeGeometry() -->
      <component
        :is="shape.kind"
        v-bind="shape.attrs"
        :stroke-width="shape.stroke"
        :stroke-dasharray="shape.dash"
      />
    </svg>

    <textarea
      v-if="editing && hasText"
      ref="textEl"
      :value="item.text"
      class="board-item_input"
      aria-label="Text bearbeiten"
      placeholder="Text eingeben…"
      rows="1"
      @pointerdown.stop
      @input="onInput"
      @blur="$emit('edit-end')"
    />
    <p v-else-if="hasText" class="board-item_text" :class="{ 'is-empty': !item.text }">{{ item.text || placeholder }}</p>

    <!-- Zuschneiden: die Griffe verändern den Ausschnitt, nicht das Bild -->
    <template v-if="cropping">
      <button
        v-for="handle in HANDLES"
        :key="`crop-${handle}`"
        type="button"
        class="board-item_handle board-item_handle--crop"
        :class="[`board-item_handle--${handle}`, handle.length === 2 ? 'board-item_handle--corner' : 'board-item_handle--edge']"
        :style="handleStyle(handle)"
        :aria-label="`Ausschnitt ändern (${HANDLE_LABELS[handle]})`"
        @pointerdown.stop="$emit('crop-resize', { handle, event: $event })"
      />
    </template>

    <template v-else-if="selected && canEdit && !editing">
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
import { cropImageStyle, normalizeAngle, shapeGeometry, supportsText } from '@utils/boardItems'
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
  // Teil einer Mehrfachauswahl (Rahmen statt Griffe)
  grouped: { type: Boolean, default: false },
  editing: { type: Boolean, default: false },
  canEdit: { type: Boolean, default: false },
  zoom: { type: Number, default: 1 },
  // Ziel einer gerade gezogenen Verbindung
  connectTarget: { type: Boolean, default: false },
  // Nur Bilder: Link zur Datei (bzw. die lokale Vorschau, solange sie hochlädt)
  imageUrl: { type: String, default: null },
  uploading: { type: Boolean, default: false },
  // Nur Bilder: Ausschnitt wird gerade bearbeitet
  cropping: { type: Boolean, default: false },
})

const emit = defineEmits(['select', 'drag', 'resize', 'rotate', 'connect', 'text', 'edit-start', 'edit-end', 'image-error', 'crop-start', 'crop-pan', 'crop-resize'])

const hasText = computed(() => supportsText(props.item))

const imageStyle = computed(() => cropImageStyle(props.item.crop))

// Das Bild endet auf der Mittellinie des Rahmens und hat dort dessen Eckradius.
// Mit vollem Radius bis an den Außenrand ragten die Ecken sonst über die
// Linie hinaus, deren Außenkante stärker gerundet ist (Radius + halbe Dicke).
const frameStyle = computed(() => {
  if (props.item.type !== 'image') return null
  const { x, y, width, height, rx } = shape.value.attrs
  return {
    left: `${x}px`,
    top: `${y}px`,
    width: `${width}px`,
    height: `${height}px`,
    borderRadius: `${rx}px`,
  }
})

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
  // Beim Schreiben ist das Textfeld nur so hoch wie der Text: ein Klick auf die
  // freie Fläche der Form soll trotzdem im Text bleiben, statt ihn zu beenden
  if (props.editing) {
    event.stopPropagation()
    event.preventDefault()
    textEl.value?.focus()
    return
  }
  if (event.target.closest('.board-item_handle, .board-item_rotate, .board-item_connector')) return
  // Rechtsklick wählt nur aus
  event.stopPropagation()
  // Beim Zuschneiden verschiebt Ziehen das Bild unter dem Ausschnitt
  if (props.cropping) {
    if (event.button === 0) emit('crop-pan', event)
    return
  }
  emit('select', event)
  // Umschalt/Strg-Klick ändert nur die Auswahl
  if (props.canEdit && event.button === 0 && !event.shiftKey && !event.ctrlKey && !event.metaKey) emit('drag', event)
}

// Auswählen und Schreiben sind getrennt: einmal klicken wählt aus,
// doppelt klicken schreibt — wie in Whimsical
function onDoubleClick(event) {
  if (!props.canEdit || props.editing) return
  event.stopPropagation()
  // Bilder tragen keinen Text — Doppelklick schneidet sie stattdessen zu
  if (props.item.type === 'image') {
    if (props.item.imageId && !props.cropping) emit('crop-start')
    return
  }
  if (!hasText.value) return
  emit('edit-start')
}

/**
 * Ein <textarea> kann seinen Inhalt nicht senkrecht ausrichten. Deshalb ist es
 * nur so hoch wie der Text (höchstens wie die Form) und wird von derselben
 * Flexbox ausgerichtet wie der fertige Text — beim Schreiben steht der Text
 * schon dort, wo er hinterher steht.
 */
function fitTextarea() {
  const el = textEl.value
  if (!el) return
  el.style.height = 'auto'
  el.style.height = `${el.scrollHeight}px`
}

function onInput(event) {
  fitTextarea()
  emit('text', event.target.value)
}

watch(
  () => props.editing,
  async editing => {
    if (!editing) return
    await nextTick()
    fitTextarea()
    // Schreibmarke ans Ende, wie beim Weiterschreiben erwartet
    const el = textEl.value
    el?.focus()
    el?.setSelectionRange(el.value.length, el.value.length)
  },
  { immediate: true }
)

// Größe der Form oder Text von außen (gemeinsames Arbeiten) geändert
watch(
  () => [props.item.width, props.item.height, props.item.text],
  () => { if (props.editing) nextTick(fitTextarea) }
)
</script>
