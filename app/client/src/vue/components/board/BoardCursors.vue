<template>
  <!--
    Die Zeiger der anderen. Positionen kommen nur im Sekundentakt herein, also
    wird dazwischen weich nachgeführt (exponentielle Annäherung je Bild) — damit
    wirkt es flüssig, obwohl nichts gestreamt wird. Gerechnet wird in
    Weltkoordinaten, umgerechnet erst beim Zeichnen: so folgen die Zeiger beim
    Schwenken und Zoomen sofort, ohne auf die nächste Antwort zu warten.
  -->
  <div class="board-cursors" aria-hidden="true">
    <div v-for="cursor in rendered" :key="cursor.memberId" class="board-cursor" :style="cursorStyle(cursor)">
      <svg class="board-cursor_pointer" viewBox="0 0 16 20">
        <path d="M1.5 1.5 L1.5 15 L5.2 11.6 L7.6 17.5 L10.2 16.4 L7.9 10.8 L13.2 10.6 Z" />
      </svg>
      <span class="board-cursor_name">{{ cursor.name }}</span>
    </div>
  </div>
</template>

<script setup>
import { ref, watch, onBeforeUnmount } from 'vue'
import { presenceColor } from '@utils/boardSync'

// Anteil der Reststrecke je Bild — höher wirkt direkter, niedriger weicher
const SMOOTHING = 0.18
const SETTLED = 0.4 // Weltpixel, ab denen die Annäherung als fertig gilt

const props = defineProps({
  // [{ memberId, name, x, y }]
  cursors: { type: Array, default: () => [] },
  offset: { type: Object, default: () => ({ x: 0, y: 0 }) },
  zoom: { type: Number, default: 1 },
})

const rendered = ref([])

const positions = new Map()
let frame = null

function cursorStyle(cursor) {
  return {
    left: `${props.offset.x + cursor.x * props.zoom}px`,
    top: `${props.offset.y + cursor.y * props.zoom}px`,
    '--CursorColor': presenceColor(cursor.memberId),
  }
}

function tick() {
  frame = null
  let moving = false
  const active = new Set()

  rendered.value = props.cursors.map(cursor => {
    active.add(cursor.memberId)
    const current = positions.get(cursor.memberId) ?? { x: cursor.x, y: cursor.y }
    const dx = cursor.x - current.x
    const dy = cursor.y - current.y
    if (Math.abs(dx) > SETTLED || Math.abs(dy) > SETTLED) {
      current.x += dx * SMOOTHING
      current.y += dy * SMOOTHING
      moving = true
    } else {
      current.x = cursor.x
      current.y = cursor.y
    }
    positions.set(cursor.memberId, current)
    return { memberId: cursor.memberId, name: cursor.name, x: current.x, y: current.y }
  })

  positions.forEach((_, memberId) => {
    if (!active.has(memberId)) positions.delete(memberId)
  })

  // Steht alles, wird die Schleife angehalten, bis neue Positionen kommen
  if (moving) frame = requestAnimationFrame(tick)
}

function start() {
  if (frame === null) frame = requestAnimationFrame(tick)
}

watch(() => props.cursors, start, { immediate: true, deep: true })

onBeforeUnmount(() => {
  if (frame !== null) cancelAnimationFrame(frame)
})
</script>
