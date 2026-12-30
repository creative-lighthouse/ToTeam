<template>
  <nav class="text-tree-panel" aria-label="Seiten">
    <ul v-if="roots.length" class="text-tree text-tree--root" role="tree">
      <TextTreeNode
        v-for="page in roots"
        :key="page.ID"
        :page="page"
        :active-id="activeId"
        :expanded-ids="expandedIds"
        :can-edit="canEdit"
        @toggle="toggle"
        @navigate="emit('navigate')"
      />
    </ul>
    <p v-else class="text-tree-panel_empty">{{ emptyText }}</p>

    <!-- Ganz nach oben ziehen = oberste Ebene, ans Ende -->
    <div
      v-if="canEdit && dragging?.Type === 'notebook' && rootDrop"
      class="text-tree-panel_root-drop"
      :class="{ 'text-tree-panel_root-drop--over': overZone === `root:${section}` }"
      :data-drop-zone="`root:${section}`"
    >Ans Ende verschieben</div>
  </nav>
</template>

<script setup>
import { ref, computed, watch, provide } from 'vue'
import { usePointerDrag } from '@utils/pointerDrag'
import { useTextStore, LEGACY_ID } from '@stores/text'
import TextTreeNode from '@components/text/TextTreeNode.vue'
import { toast } from '@utils/toast'

const props = defineProps({
  activeId: { type: Number, default: null },
  // Seiten der obersten Ebene dieses Abschnitts (Favoriten, Notizbücher, Seiten)
  roots: { type: Array, required: true },
  // Name des Abschnitts (für das Merken des Aufklapp-Zustands)
  section: { type: String, default: 'pages' },
  // Ablagefläche "Auf oberste Ebene verschieben" anbieten
  rootDrop: { type: Boolean, default: true },
  emptyText: { type: String, default: 'Noch keine Seiten.' },
})
const emit = defineEmits(['navigate'])

const store = useTextStore()
const canEdit = computed(() => !!store.organization?.CanEdit)

// Aufgeklappte Seiten, pro Organisation gemerkt
const storageKey = computed(() => `toteam_text_tree_${props.section}_${store.organizationId}`)
const expandedIds = ref(new Set())

function loadExpanded() {
  try {
    expandedIds.value = new Set(JSON.parse(localStorage.getItem(storageKey.value) || '[]'))
  } catch {
    expandedIds.value = new Set()
  }
}

function saveExpanded() {
  localStorage.setItem(storageKey.value, JSON.stringify([...expandedIds.value]))
}

function toggle(id) {
  const next = new Set(expandedIds.value)
  if (next.has(id)) next.delete(id)
  else next.add(id)
  expandedIds.value = next
  saveExpanded()
}

function expand(ids) {
  const next = new Set(expandedIds.value)
  ids.forEach(id => next.add(id))
  expandedIds.value = next
  saveExpanded()
}

watch(() => store.organizationId, loadExpanded, { immediate: true })

// Die geöffnete Seite im Baum sichtbar machen
watch(() => [props.activeId, store.pages.length], () => {
  if (!props.activeId) return
  const ancestors = store.ancestorIds(props.activeId)
  // Seite ohne Notizbuch: liegt unter "Legacy"
  const root = store.byId.get(ancestors[0] ?? props.activeId)
  if (root && root.Type !== 'notebook' && !(root.ParentID > 0)) ancestors.unshift(LEGACY_ID)
  expand(ancestors)
}, { immediate: true })

// ── Drag & Drop: Kopfzeile oben/unten = davor/dahinter, Mitte = hinein ────────
const EDGE = 0.3

const { start, dragging, overZone, overRatio } = usePointerDrag({
  onDrop: (page, zone, ratio) => drop(page, zone, ratio),
  bottomInset: () => 90,
})

function resolveTarget(page, zone, ratio) {
  const match = zone?.match(/^page:(\d+)$/)
  if (!page || !match) return null
  const targetId = Number(match[1])
  if (targetId === page.ID || store.descendantIds(page.ID).has(targetId)) return null
  // Auf "Legacy" selbst lässt sich nichts ablegen
  if (targetId === LEGACY_ID) return null
  const target = store.byId.get(targetId)
  if (!target) return null
  const position = ratio < EDGE ? 'before' : ratio > 1 - EDGE ? 'after' : 'inside'
  const newParent = position === 'inside' ? targetId : (target.ParentID || 0)
  if (page.Type === 'notebook') {
    // Notizbücher bleiben auf der obersten Ebene, zwischen anderen Notizbüchern
    if (position === 'inside' || newParent !== 0 || target.Type !== 'notebook') return null
  } else if (newParent === 0) {
    // Oben stehen nur Notizbücher: ältere Seiten dort nur unter sich umsortieren
    if ((page.ParentID || 0) !== 0 || target.Type === 'notebook') return null
  }
  return { targetId, position }
}

const dropTarget = computed(() => (dragging.value ? resolveTarget(dragging.value, overZone.value, overRatio.value) : null))

// Nach dem Loslassen feuert der Browser noch einen Klick auf die Zeile — der soll die Seite nicht öffnen
let lastDragEnd = 0
watch(dragging, (now, before) => {
  if (before && !now) lastDragEnd = Date.now()
})
const justDragged = () => Date.now() - lastDragEnd < 300

provide('textTreeDrag', { start, dragging, dropTarget, justDragged })

// Über einer zugeklappten Seite verweilen ("hinein") klappt sie auf
let expandTimer = null
watch(dropTarget, target => {
  clearTimeout(expandTimer)
  if (target?.position === 'inside' && !expandedIds.value.has(target.targetId)) {
    expandTimer = setTimeout(() => toggle(target.targetId), 700)
  }
})

async function drop(page, zone, ratio) {
  clearTimeout(expandTimer)
  let parentId
  let siblings
  if (zone?.startsWith('root:')) {
    parentId = 0
    siblings = [...store.rootPages.filter(p => p.ID !== page.ID), page]
  } else {
    const target = resolveTarget(page, zone, ratio)
    if (!target) return
    if (target.position === 'inside') {
      parentId = target.targetId
      siblings = [...store.childrenOf(parentId).filter(p => p.ID !== page.ID), page]
    } else {
      const targetPage = store.byId.get(target.targetId)
      parentId = targetPage.ParentID || 0
      siblings = store.childrenOf(parentId).filter(p => p.ID !== page.ID)
      const index = siblings.findIndex(p => p.ID === target.targetId) + (target.position === 'after' ? 1 : 0)
      siblings.splice(index, 0, page)
    }
  }

  const orderedIds = siblings.map(p => p.ID)
  const currentOrder = store.childrenOf(page.ParentID || 0).map(p => p.ID)
  if (parentId === (page.ParentID || 0) && orderedIds.join() === currentOrder.join()) return

  if (parentId) expand([parentId])
  const response = await store.movePage(page.ID, parentId, orderedIds)
  if (!response.success) toast.error('Fehler', { text: (response.error || 'Seite konnte nicht verschoben werden.') })
}

defineExpose({ expand })
</script>
