<template>
  <!--
    Ausgeliehenes Objekt eines Events auf dem Board (Ebene "Objekte"). Es liegt
    nicht im Board-Inhalt, sondern als OrgEventItemPlacement in der Datenbank
    (Position "x,y" in Board-Pixeln). Gleiche Nadel wie ein Marker, gefärbt nach
    dem Objektnamen (utils/eventItems.js), in fester Bildschirmgröße.
  -->
  <div
    class="board-event-item"
    :class="{ 'is-editable': editable }"
    :style="{ left: `${x}px`, top: `${y}px`, transform: 'scale(var(--BoardInverseZoom, 1))' }"
    :data-event-item-id="item.ItemID"
    @pointerdown="$emit('grab', $event)"
  >
    <svg class="board-event-item_pin" viewBox="0 0 32 42" aria-hidden="true">
      <path :style="{ fill: color }" d="M16 40.5C16 40.5 3 25.5 3 15.5a13 13 0 1 1 26 0c0 10-13 25-13 25Z" />
    </svg>
    <span class="board-event-item_text" :style="{ color: textColor }">{{ itemMarkerText(item) }}</span>
    <span class="board-event-item_title">{{ item.Title }}</span>
  </div>
</template>

<script setup>
import { computed } from 'vue'
import { itemColor, itemMarkerText, itemTextColor } from '@utils/eventItems'

const props = defineProps({
  item: { type: Object, required: true },
  x: { type: Number, required: true },
  y: { type: Number, required: true },
  zoom: { type: Number, default: 1 },
  editable: { type: Boolean, default: false },
})
defineEmits(['grab'])

const color = computed(() => itemColor(props.item.Title))
const textColor = computed(() => itemTextColor(color.value))
</script>
