<template>
  <!--
    Vorschau eines Element-Typs für die Elemente-Leiste — mit derselben Geometrie
    (shapeGeometry) und denselben Farbtönen wie das echte Element, damit die
    Leiste zeigt, was entsteht.
  -->
  <svg
    class="board-shape-icon"
    :class="`board-shape-icon--color-${type.defaults.color}`"
    :viewBox="`0 0 ${size.width} ${size.height}`"
    :width="size.width"
    :height="size.height"
    aria-hidden="true"
  >
    <component
      :is="shape.kind"
      v-bind="shape.attrs"
      :stroke-width="shape.stroke"
      :stroke-dasharray="shape.dash"
    />
  </svg>
</template>

<script setup>
import { computed } from 'vue'
import { boardType, shapeGeometry } from '@utils/boardItems'

const props = defineProps({
  typeKey: { type: String, required: true },
  // Größte Kante der Vorschau in px
  max: { type: Number, default: 44 },
})

const type = computed(() => boardType(props.typeKey))

// Seitenverhältnis wie beim echten Element, auf `max` verkleinert
const size = computed(() => {
  const { width, height } = type.value.defaults
  const factor = props.max / Math.max(width, height)
  return { width: Math.round(width * factor), height: Math.round(height * factor) }
})

const shape = computed(() => {
  const { defaults } = type.value
  return shapeGeometry({
    type: type.value.key,
    width: size.value.width,
    height: size.value.height,
    radius: defaults.radius * (size.value.width / defaults.width),
    // Rahmen in der kleinen Vorschau immer sichtbar, aber nicht dicker als 2px
    borderWidth: Math.min(2, Math.max(defaults.borderWidth, 1)),
    borderStyle: defaults.borderStyle,
  })
})
</script>
