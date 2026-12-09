<template>
  <!--
    Ein Element des Sitzplans als SVG-Gruppe — überall gleich gezeichnet: im
    Editor, auf der Buchungsseite und in der Buchungsverwaltung. Farben kommen
    aus SeatingItemShape.scss über die Klassen (Zustand `state` bei Sitzen),
    damit der Dunkelmodus eigene Töne bekommt.
  -->
  <g
    class="seating-item"
    :class="[`seating-item--${item.type}`, stateClass, classColor ? `has-class-${classColor}` : '', { 'is-interactive': interactive }]"
    :data-id="item.id"
    :transform="itemTransform(item)"
  >
    <template v-if="item.type === 'seat'">
      <title v-if="title">{{ title }}</title>
      <!-- Unsichtbare Trefferfläche: der ganze Kasten zählt, nicht nur Polster und Lehne -->
      <rect class="seating-item_hit" :x="-item.width / 2" :y="-item.height / 2" :width="item.width" :height="item.height" />
      <template v-if="seat.kind === 'round'">
        <path class="seating-item_back" :d="seat.back.d" :stroke-width="seat.back.strokeWidth" />
        <circle class="seating-item_cushion" :cx="seat.cushion.cx" :cy="seat.cushion.cy" :r="seat.cushion.r" />
      </template>
      <template v-else>
        <rect class="seating-item_back-fill" v-bind="seat.back" />
        <rect class="seating-item_cushion" v-bind="seat.cushion" />
      </template>
      <text
        v-if="shortLabel && showLabels"
        class="seating-item_label"
        :y="seat.labelY"
        :font-size="seat.fontSize"
        :transform="`rotate(${-item.rotation || 0} 0 ${seat.labelY})`"
      >{{ shortLabel }}</text>
    </template>

    <template v-else-if="item.type === 'table'">
      <ellipse v-if="table.kind === 'ellipse'" class="seating-item_table" :rx="table.rx" :ry="table.ry" />
      <rect v-else class="seating-item_table" :x="table.x" :y="table.y" :width="table.width" :height="table.height" :rx="table.rx" />
      <text
        v-if="item.label"
        class="seating-item_table-label"
        :font-size="Math.max(8, Math.min(item.width, item.height) * 0.22)"
        :transform="`rotate(${-item.rotation || 0})`"
      >{{ item.label }}</text>
    </template>

    <template v-else-if="item.type === 'label'">
      <rect
        class="seating-item_area"
        :class="`seating-item_area--${item.color}`"
        :x="-item.width / 2"
        :y="-item.height / 2"
        :width="item.width"
        :height="item.height"
        rx="6"
      />
      <text class="seating-item_area-label" :font-size="item.fontSize">{{ item.label }}</text>
    </template>

    <template v-else-if="item.type === 'image'">
      <image
        v-if="imageUrl"
        :href="imageUrl"
        :x="-item.width / 2"
        :y="-item.height / 2"
        :width="item.width"
        :height="item.height"
        :opacity="item.opacity"
        preserveAspectRatio="none"
        @error="$emit('image-error')"
      />
      <rect
        v-else
        class="seating-item_image-placeholder"
        :x="-item.width / 2"
        :y="-item.height / 2"
        :width="item.width"
        :height="item.height"
      />
    </template>
  </g>
</template>

<script setup>
import { computed } from 'vue'
import { itemTransform, seatGeometry, seatShortLabel, tableGeometry } from '@utils/seatingItems'

const props = defineProps({
  item: { type: Object, required: true },
  // Nur Sitze: free | taken | manual | highlight | selected | own | booked | checked | muted-free | muted-taken
  state: { type: String, default: '' },
  imageUrl: { type: String, default: null },
  interactive: { type: Boolean, default: false },
  showLabels: { type: Boolean, default: true },
  title: { type: String, default: '' },
  // Nur Sitze: Farbschlüssel der Preisklasse (TicketPriceClass::COLORS) — färbt den Rand
  classColor: { type: String, default: '' },
})

defineEmits(['image-error'])

const seat = computed(() => (props.item.type === 'seat' ? seatGeometry(props.item) : null))
const table = computed(() => (props.item.type === 'table' ? tableGeometry(props.item) : null))
const shortLabel = computed(() => (props.item.type === 'seat' ? seatShortLabel(props.item) : ''))
const stateClass = computed(() => (props.state ? `is-${props.state}` : ''))
</script>
