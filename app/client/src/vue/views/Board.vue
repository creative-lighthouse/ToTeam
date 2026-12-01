<template>
  <div class="section section--BoardView">
    <div class="board-view_toolbar">
      <AppButton :to="board?.event ? { path: '/map', query: { tab: 'events' } } : '/map'" variant="secondary">
        ← Pläne &amp; Boards
      </AppButton>
      <label class="board-view_title">
        <span class="sr-only">Board-Titel</span>
        <input v-if="board?.canEdit" v-model="title" maxlength="255" @input="scheduleSave" />
        <strong v-else>{{ title }}</strong>
      </label>
      <span class="board-view_status" role="status">{{ status }}</span>
      <div class="board-view_actions">
        <template v-if="board?.canEdit">
          <AppButton variant="primary" @click="addTextArea">+ Textfläche</AppButton>
          <AppButton variant="secondary" :disabled="saving" @click="saveBoard">Speichern</AppButton>
        </template>
        <button type="button" class="board-view_zoom" aria-label="Verkleinern" @click="changeZoom(0.85)">−</button>
        <span class="board-view_zoom-label">{{ Math.round(zoom * 100) }}%</span>
        <button type="button" class="board-view_zoom" aria-label="Vergrößern" @click="changeZoom(1.18)">+</button>
      </div>
    </div>

    <div v-if="loading" class="board-view_message">Lade Board…</div>
    <div v-else-if="error" class="board-view_message board-view_message--error">
      <p>{{ error }}</p>
      <AppButton to="/map" variant="primary">Zur Übersicht</AppButton>
    </div>
    <div
      v-else
      ref="viewport"
      class="board-viewport"
      :class="{ 'is-editable': board?.canEdit, 'is-panning': panning }"
      aria-label="Whiteboard. Mit Ziehen oder Scrollen navigieren."
      @pointerdown="startPan"
      @wheel="onWheel"
    >
      <div class="board-hint">Ziehen oder scrollen zum Navigieren<span v-if="board?.canEdit"> · Strg + Scrollen zum Zoomen</span></div>
      <div class="board-stage" :style="stageStyle">
        <article
          v-for="item in items"
          :key="item.id"
          class="board-card"
          :class="{ 'board-card--editable': board?.canEdit }"
          :style="cardStyle(item)"
          @pointerup="measureCard(item, $event)"
        >
          <header
            class="board-card_header"
            :class="{ 'board-card_header--draggable': board?.canEdit }"
            @pointerdown.stop="startCardDrag(item, $event)"
          >
            <span>Textfläche</span>
            <button
              v-if="board?.canEdit"
              type="button"
              aria-label="Textfläche löschen"
              title="Textfläche löschen"
              @pointerdown.stop
              @click="removeItem(item.id)"
            >×</button>
          </header>
          <textarea
            v-if="board?.canEdit"
            v-model="item.text"
            aria-label="Textfläche bearbeiten"
            placeholder="Text eingeben…"
            @input="scheduleSave"
          />
          <p v-else class="board-card_text">{{ item.text }}</p>
        </article>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { useRoute } from 'vue-router'
import { usePageHeaderStore } from '@stores/pageHeader'
import { apiGet, apiPost } from '@utils/api'
import AppButton from '@components/ui/AppButton.vue'

const route = useRoute()
usePageHeaderStore().setHeader('Whiteboard', '')

const viewport = ref(null)
const board = ref(null)
const title = ref('')
const items = ref([])
const loading = ref(true)
const error = ref(null)
const status = ref('')
const saving = ref(false)
const zoom = ref(1)
const offset = ref({ x: 0, y: 0 })
const panning = ref(false)
const stageStyle = computed(() => ({
  transform: `translate(${offset.value.x}px, ${offset.value.y}px) scale(${zoom.value})`,
}))

let pointerAction = null
let saveTimer = null
let saveQueued = false

function cardStyle(item) {
  return {
    left: `${item.x}px`,
    top: `${item.y}px`,
    width: `${item.width}px`,
    height: `${item.height}px`,
  }
}

function clampZoom(value) {
  return Math.max(0.2, Math.min(2.5, value))
}

function centerBoard() {
  const rect = viewport.value?.getBoundingClientRect()
  if (!rect) return
  offset.value = { x: rect.width / 2 - 4000 * zoom.value, y: rect.height / 2 - 4000 * zoom.value }
}

function changeZoom(factor) {
  const rect = viewport.value?.getBoundingClientRect()
  if (!rect) return
  const centerX = rect.width / 2
  const centerY = rect.height / 2
  const worldX = (centerX - offset.value.x) / zoom.value
  const worldY = (centerY - offset.value.y) / zoom.value
  zoom.value = clampZoom(zoom.value * factor)
  offset.value = { x: centerX - worldX * zoom.value, y: centerY - worldY * zoom.value }
}

function onWheel(event) {
  if (event.target.closest('.board-card')) return
  event.preventDefault()
  if (event.ctrlKey || event.metaKey) {
    const rect = viewport.value.getBoundingClientRect()
    const px = event.clientX - rect.left
    const py = event.clientY - rect.top
    const worldX = (px - offset.value.x) / zoom.value
    const worldY = (py - offset.value.y) / zoom.value
    zoom.value = clampZoom(zoom.value * (event.deltaY < 0 ? 1.08 : 0.92))
    offset.value = { x: px - worldX * zoom.value, y: py - worldY * zoom.value }
    return
  }
  offset.value = {
    x: offset.value.x - event.deltaX,
    y: offset.value.y - event.deltaY,
  }
}

function startPan(event) {
  if (event.button !== 0 || event.target.closest('.board-card')) return
  panning.value = true
  pointerAction = { kind: 'pan', x: event.clientX, y: event.clientY }
  window.addEventListener('pointermove', onPointerMove)
  window.addEventListener('pointerup', endPointerAction, { once: true })
}

function startCardDrag(item, event) {
  if (!board.value?.canEdit || event.button !== 0 || event.target.closest('button')) return
  pointerAction = { kind: 'card', item, x: event.clientX, y: event.clientY }
  window.addEventListener('pointermove', onPointerMove)
  window.addEventListener('pointerup', endPointerAction, { once: true })
}

function onPointerMove(event) {
  if (!pointerAction) return
  const dx = event.clientX - pointerAction.x
  const dy = event.clientY - pointerAction.y
  pointerAction.x = event.clientX
  pointerAction.y = event.clientY
  if (pointerAction.kind === 'pan') {
    offset.value = { x: offset.value.x + dx, y: offset.value.y + dy }
  } else {
    pointerAction.item.x += dx / zoom.value
    pointerAction.item.y += dy / zoom.value
    scheduleSave()
  }
}

function endPointerAction() {
  if (pointerAction?.kind === 'card') scheduleSave()
  pointerAction = null
  panning.value = false
  window.removeEventListener('pointermove', onPointerMove)
}

function addTextArea() {
  const rect = viewport.value?.getBoundingClientRect()
  if (!rect) return
  items.value.push({
    id: `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`,
    text: '',
    x: (rect.width / 2 - offset.value.x) / zoom.value - 140,
    y: (rect.height / 2 - offset.value.y) / zoom.value - 90,
    width: 280,
    height: 180,
  })
  scheduleSave()
}

function removeItem(id) {
  items.value = items.value.filter(item => item.id !== id)
  scheduleSave()
}

function measureCard(item, event) {
  if (!board.value?.canEdit) return
  const card = event.currentTarget
  if (card.offsetWidth !== item.width || card.offsetHeight !== item.height) {
    item.width = card.offsetWidth
    item.height = card.offsetHeight
    scheduleSave()
  }
}

function scheduleSave() {
  if (!board.value?.canEdit) return
  status.value = 'Änderungen nicht gespeichert'
  clearTimeout(saveTimer)
  saveTimer = setTimeout(saveBoard, 600)
}

async function saveBoard() {
  clearTimeout(saveTimer)
  saveTimer = null
  if (!board.value?.canEdit) return
  if (saving.value) {
    saveQueued = true
    return
  }
  saving.value = true
  status.value = 'Speichert…'
  try {
    const result = await apiPost(`/maps/saveboard/${board.value.id}`, {
      title: title.value,
      items: items.value,
    })
    if (!result?.success) throw new Error(result?.error || 'Board konnte nicht gespeichert werden.')
    status.value = 'Gespeichert'
  } catch (e) {
    status.value = `Speichern fehlgeschlagen: ${e.message}`
  } finally {
    saving.value = false
    if (saveQueued) {
      saveQueued = false
      saveBoard()
    }
  }
}

async function loadBoard() {
  loading.value = true
  error.value = null
  try {
    const result = await apiGet(`/maps/view/${route.params.id}`, false)
    if (result.map?.type !== 'board') throw new Error('Das angeforderte Element ist kein Board.')
    board.value = result.map
    title.value = result.map.title || ''
    items.value = (result.map.boardItems || []).map(item => ({
      id: String(item.id),
      text: String(item.text ?? ''),
      x: Number(item.x) || 0,
      y: Number(item.y) || 0,
      width: Number(item.width) || 280,
      height: Number(item.height) || 180,
    }))
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
    requestAnimationFrame(centerBoard)
  }
}

onMounted(loadBoard)
onUnmounted(() => {
  if (saveTimer !== null) saveBoard()
  window.removeEventListener('pointermove', onPointerMove)
  window.removeEventListener('pointerup', endPointerAction)
})
</script>
