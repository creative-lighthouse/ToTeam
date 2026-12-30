<template>
  <AppModal ref="modal" class="app-bar-customize-modal" title="Appbar anpassen" @close="close">
    <p class="app-bar-customize-modal_hint">
      Zieh Totems in die Leiste oder wieder heraus, oder tippe sie an. Bis zu {{ APP_BAR_MAX }} Plätze —
      Dashboard und Mehr stehen immer drin.
    </p>

    <!-- Vorschau der Leiste -->
    <div class="app-bar-customize-modal_bar" :class="{ 'is-over': overZone === 'bar' }" data-drop="bar">
      <div class="app-bar-customize-modal_tile is-fixed" title="Steht immer in der Appbar">
        <img :src="DASHBOARD_ITEM.icon" alt="" class="app-bar-customize-modal_icon" draggable="false">
        <span class="app-bar-customize-modal_label">{{ DASHBOARD_ITEM.shortLabel }}</span>
        <LockIcon class="app-bar-customize-modal_lock" aria-hidden="true" />
      </div>

      <template v-for="(slot, index) in slots" :key="slot ? slot.key : `empty-${index}`">
        <div
          v-if="slot"
          class="app-bar-customize-modal_tile is-pinned"
          :class="{ 'is-over': overZone === `slot:${index}`, 'is-dragging': dragKey === slot.key }"
          :data-drop="`slot:${index}`"
          role="button"
          tabindex="0"
          :aria-label="`${slot.label} aus der Appbar nehmen`"
          @pointerdown="startDrag($event, slot.key)"
          @dragstart.prevent
          @click="onTileClick(slot.key)"
          @keydown.enter.prevent="unpin(slot.key)"
          @keydown.space.prevent="unpin(slot.key)"
          @keydown.left.prevent="move(slot.key, -1)"
          @keydown.right.prevent="move(slot.key, 1)"
        >
          <img :src="slot.icon" alt="" class="app-bar-customize-modal_icon" draggable="false">
          <span class="app-bar-customize-modal_label">{{ slot.shortLabel }}</span>
          <span class="app-bar-customize-modal_remove" aria-hidden="true"><XIcon /></span>
        </div>
        <div
          v-else
          class="app-bar-customize-modal_tile is-empty"
          :class="{ 'is-over': overZone === `slot:${index}` }"
          :data-drop="`slot:${index}`"
          aria-hidden="true"
        ></div>
      </template>

      <div class="app-bar-customize-modal_tile is-fixed" title="Steht immer in der Appbar">
        <span class="app-bar-customize-modal_more" aria-hidden="true"><span></span><span></span><span></span></span>
        <span class="app-bar-customize-modal_label">Mehr</span>
        <LockIcon class="app-bar-customize-modal_lock" aria-hidden="true" />
      </div>
    </div>
    <p class="app-bar-customize-modal_count" :class="{ 'is-full': isFull }" aria-live="polite">
      {{ draft.length }} von {{ APP_BAR_MAX }} Plätzen belegt<template v-if="isFull"> — zieh ein Totem auf einen Platz, um ihn zu ersetzen</template>
    </p>

    <!-- Alle übrigen Totems (stehen im Mehr-Menü) -->
    <h3 class="app-bar-customize-modal_title">Im Mehr-Menü</h3>
    <div class="app-bar-customize-modal_pool" :class="{ 'is-over': overZone === 'pool' }" data-drop="pool">
      <div
        v-for="item in poolItems"
        :key="item.key"
        class="app-bar-customize-modal_tile is-pool"
        :class="{ 'is-dragging': dragKey === item.key, 'is-disabled': isFull }"
        role="button"
        tabindex="0"
        :aria-label="isFull ? `${item.label} (Appbar ist voll)` : `${item.label} zur Appbar hinzufügen`"
        @pointerdown="startDrag($event, item.key)"
        @dragstart.prevent
        @click="onTileClick(item.key)"
        @keydown.enter.prevent="pin(item.key)"
        @keydown.space.prevent="pin(item.key)"
      >
        <img :src="item.icon" alt="" class="app-bar-customize-modal_icon" draggable="false">
        <span class="app-bar-customize-modal_label">{{ item.label }}</span>
      </div>
      <p v-if="!poolItems.length" class="app-bar-customize-modal_empty">Alle Totems liegen in der Appbar.</p>
    </div>

    <template #actions>
      <AppButton variant="secondary" size="small" :disabled="isDefault" @click="reset">Standard</AppButton>
      <AppSaveState :state="saver.state.value" :error="saver.error.value" hint="" />
      <AppButton variant="primary" @click="done">Fertig</AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref, computed, watch, onBeforeUnmount } from 'vue'
import { LockIcon, XIcon } from '@lucide/vue'
import AppModal from '@components/ui/AppModal.vue'
import AppButton from '@components/ui/AppButton.vue'
import AppSaveState from '@components/ui/AppSaveState.vue'
import { useDirectSave } from '@utils/useDirectSave'
import { useAuthStore } from '@stores/auth'
import { apiPost } from '@utils/api'
import { APP_BAR_ITEMS, APP_BAR_DEFAULT, APP_BAR_MAX, DASHBOARD_ITEM, appBarItem, pinnedAppBarItems } from '@utils/appBar'

const authStore = useAuthStore()

const modal = ref(null)
const draft = ref([]) // Schlüssel der Punkte in der Leiste, in Reihenfolge

const available = computed(() => APP_BAR_ITEMS.filter(item => authStore.hasTotem(item.totem)))
const availableKeys = computed(() => available.value.map(item => item.key))
const slots = computed(() => Array.from({ length: APP_BAR_MAX }, (_, i) => appBarItem(draft.value[i]) ?? null))
const poolItems = computed(() => available.value.filter(item => !draft.value.includes(item.key)))
const isFull = computed(() => draft.value.length >= APP_BAR_MAX)
const defaultKeys = computed(() => APP_BAR_DEFAULT.filter(key => availableKeys.value.includes(key)))
const isDefault = computed(() => draft.value.join() === defaultKeys.value.join())

function open() {
  const keys = pinnedAppBarItems(authStore.user?.AppBarItems, key => authStore.hasTotem(key)).map(item => item.key)
  opening = true
  draft.value = [...keys]
  saver.reset()
  modal.value?.open()
}

function close() {
  cancelDrag()
  saver.flush()
  modal.value?.close()
}

// ── Belegung ändern ─────────────────────────────────────────────────────────

function pin(key, index = draft.value.length) {
  const list = draft.value.filter(k => k !== key)
  const at = Math.min(index, list.length)
  if (list.length >= APP_BAR_MAX) {
    // Voll: das Totem auf dem Zielplatz geht zurück ins Mehr-Menü
    if (index >= APP_BAR_MAX) return
    list.splice(at, 1, key)
  } else {
    list.splice(at, 0, key)
  }
  draft.value = list
}

function unpin(key) {
  draft.value = draft.value.filter(k => k !== key)
}

function move(key, delta) {
  const list = [...draft.value]
  const from = list.indexOf(key)
  const to = from + delta
  if (from < 0 || to < 0 || to >= list.length) return
  list.splice(from, 1)
  list.splice(to, 0, key)
  draft.value = list
}

function onTileClick(key) {
  if (suppressClick) return
  if (draft.value.includes(key)) unpin(key)
  else if (!isFull.value) pin(key)
}

function reset() {
  draft.value = [...defaultKeys.value]
}

// Jede Änderung landet direkt in der Appbar (und dahinter sofort sichtbar).
// Während des Ziehens wird noch nicht gespeichert, erst nach dem Loslassen.
let opening = false
const saver = useDirectSave(async () => {
  const keys = [...draft.value]
  const response = await apiPost('/settings', { AppBarItems: keys })
  if (response?.success === false) throw new Error(response.error || 'Appbar konnte nicht gespeichert werden.')
  if (authStore.user) authStore.user.AppBarItems = response?.data?.AppBarItems ?? keys
})

watch(draft, () => {
  if (opening) {
    opening = false
    return
  }
  saver.schedule()
})

async function done() {
  if (await saver.flush()) close()
}

// ── Ziehen ──────────────────────────────────────────────────────────────────
// Eigene kleine Variante statt usePointerDrag: deren Kopie hängt am <body> und
// läge damit unter dem Dialog (top layer). Hier wird die Kachel selbst per
// transform verschoben; Ablageziele tragen data-drop ("slot:<i>", "bar", "pool").

const DRAG_THRESHOLD = 6
const dragKey = ref(null)
const overZone = ref(null)
let pending = null // { key, el, x, y }
let suppressClick = false

function startDrag(event, key) {
  if (event.button !== 0) return
  pending = { key, el: event.currentTarget, x: event.clientX, y: event.clientY }
  window.addEventListener('pointermove', onMove, { passive: false })
  window.addEventListener('pointerup', onUp)
  window.addEventListener('pointercancel', cancelDrag)
}

function onMove(event) {
  if (!pending) return
  const dx = event.clientX - pending.x
  const dy = event.clientY - pending.y
  if (!dragKey.value) {
    if (Math.hypot(dx, dy) < DRAG_THRESHOLD) return
    dragKey.value = pending.key
  }
  event.preventDefault()
  pending.el.style.transform = `translate(${dx}px, ${dy}px) scale(1.08)`
  const zone = document.elementFromPoint(event.clientX, event.clientY)?.closest('[data-drop]')
  overZone.value = zone?.dataset.drop ?? null
}

function onUp() {
  const key = dragKey.value
  const zone = overZone.value
  const wasDragging = !!key
  cancelDrag()
  if (!wasDragging) return
  // Der Klick nach dem Loslassen soll nicht zusätzlich umschalten
  suppressClick = true
  setTimeout(() => { suppressClick = false }, 0)
  if (!zone) return
  if (zone === 'pool') unpin(key)
  else if (zone === 'bar') pin(key)
  else if (zone.startsWith('slot:')) pin(key, Number(zone.slice(5)))
}

function cancelDrag() {
  window.removeEventListener('pointermove', onMove)
  window.removeEventListener('pointerup', onUp)
  window.removeEventListener('pointercancel', cancelDrag)
  if (pending?.el) pending.el.style.transform = ''
  pending = null
  dragKey.value = null
  overZone.value = null
}

onBeforeUnmount(cancelDrag)

defineExpose({ open, close })
</script>
