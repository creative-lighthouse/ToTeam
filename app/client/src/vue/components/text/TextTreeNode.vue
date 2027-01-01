<template>
  <li
    class="text-tree-node"
    :class="{
      'text-tree-node--dragging': drag.dragging.value?.ID === page.ID,
      'text-tree-node--drop-inside': dropPosition === 'inside',
      'text-tree-node--hidden': page.Hidden,
      'text-tree-node--virtual': page.Virtual,
    }"
  >
    <div
      class="text-tree-node_row"
      :class="{
        'text-tree-node_row--active': page.ID === activeId,
        'text-tree-node_row--drop-before': dropPosition === 'before',
        'text-tree-node_row--drop-after': dropPosition === 'after',
      }"
      :style="{ '--TextTreeDepth': depth }"
      :data-drop-zone="`page:${page.ID}`"
      role="treeitem"
      :aria-selected="page.ID === activeId"
      :aria-expanded="children.length ? isOpen : undefined"
      tabindex="0"
      :title="rowTitle"
      @pointerdown="onPointerDown"
      @pointermove="onPointerMove"
      @pointerup="cancelLongPress"
      @pointercancel="cancelLongPress"
      @click="open"
      @keydown.enter.prevent="open"
      @contextmenu.prevent="onContextMenu"
      @keydown.shift.f10.prevent="openMenuFromKeyboard"
      @keydown.context-menu.prevent="openMenuFromKeyboard"
    >
      <button
        type="button"
        class="text-tree-node_toggle"
        :class="{ 'text-tree-node_toggle--empty': !children.length }"
        :aria-label="isOpen ? 'Zuklappen' : 'Aufklappen'"
        tabindex="-1"
        @click.stop="emit('toggle', page.ID)"
      >
        <ChevronRightIcon :size="12" />
      </button>
      <TextPageIcon :icon="page.Icon" :type="page.Type" :size="15" class="text-tree-node_icon" />
      <span class="text-tree-node_title">{{ page.Title }}</span>
      <EyeOffIcon v-if="page.Restricted" :size="11" class="text-tree-node_lock" aria-label="Eingeschränkt sichtbar" />
      <LockIcon v-if="page.Locked" :size="11" class="text-tree-node_lock" aria-label="Gesperrt" />
      <span v-if="editable" class="text-tree-node_handle" data-drag-handle title="Ziehen zum Verschieben" aria-hidden="true">
        <GripVerticalIcon :size="13" />
      </span>
      <button
        v-if="editable"
        type="button"
        class="text-tree-node_add"
        :aria-label="`Unterseite in „${page.Title}“ anlegen`"
        title="Unterseite anlegen"
        @click.stop="create($event)"
      >
        <PlusIcon :size="14" />
      </button>
    </div>

    <ul v-if="isOpen && children.length" class="text-tree" role="group">
      <TextTreeNode
        v-for="child in children"
        :key="child.ID"
        :page="child"
        :depth="depth + 1"
        :active-id="activeId"
        :expanded-ids="expandedIds"
        :can-edit="canEdit"
        @toggle="id => emit('toggle', id)"
        @navigate="emit('navigate')"
      />
    </ul>
  </li>
</template>

<script setup>
import { computed, inject } from 'vue'
import { useRouter } from 'vue-router'
import { ChevronRightIcon, EyeOffIcon, LockIcon, PlusIcon, GripVerticalIcon } from '@lucide/vue'
import { useTextStore } from '@stores/text'
import TextPageIcon from '@components/text/TextPageIcon.vue'

const props = defineProps({
  page: { type: Object, required: true },
  depth: { type: Number, default: 0 },
  activeId: { type: Number, default: null },
  expandedIds: { type: Set, required: true },
  canEdit: { type: Boolean, default: false },
})
const emit = defineEmits(['toggle', 'navigate'])

const store = useTextStore()
const router = useRouter()
const drag = inject('textTreeDrag')
// Von views/Text.vue: Typ-Auswahl am "+" öffnen und Seite anlegen
const createPage = inject('textCreatePage')

const openMenu = inject('textTreeMenu', null)

const children = computed(() => store.childrenOf(props.page.ID))
// Platzhalter (Typ nicht sichtbar, aber Unterseiten) und "Legacy": weder öffnen noch verschieben
const editable = computed(() => props.canEdit && !props.page.Hidden && !props.page.Virtual)
const rowTitle = computed(() => {
  if (props.page.Virtual) return 'Ältere Seiten ohne Notizbuch – zieh sie in ein Notizbuch'
  if (props.page.Hidden) return 'Diesen Seitentyp darfst du nicht ansehen – nur die Seiten darunter'
  return undefined
})
const isOpen = computed(() => props.expandedIds.has(props.page.ID))
const dropPosition = computed(() => {
  const target = drag.dropTarget.value
  return target?.targetId === props.page.ID ? target.position : null
})

function open() {
  if (drag.justDragged() || justLongPressed()) return
  if (props.page.Hidden || props.page.Virtual) {
    emit('toggle', props.page.ID)
    return
  }
  router.push(`/notes/${props.page.Hash}`)
  emit('navigate')
}

function create(event) {
  createPage(event.currentTarget, props.page.ID)
}

// ── Kontextmenü: Rechtsklick, langes Drücken (Touch) oder Kontextmenü-Taste ──
const hasMenu = computed(() => !!openMenu && !props.page.Hidden && !props.page.Virtual)
const LONG_PRESS_MS = 500
const LONG_PRESS_SLOP = 10
let pressTimer = null
let pressStart = null
let longPressedAt = 0
const justLongPressed = () => Date.now() - longPressedAt < 800

function onPointerDown(event) {
  if (editable.value) drag.start(event, props.page)
  if (event.pointerType === 'mouse' || !hasMenu.value) return
  cancelLongPress()
  pressStart = { x: event.clientX, y: event.clientY }
  const row = event.currentTarget
  pressTimer = setTimeout(() => {
    pressTimer = null
    if (drag.dragging.value) return
    longPressedAt = Date.now()
    navigator.vibrate?.(10)
    openMenu(props.page, { clientX: pressStart.x, clientY: pressStart.y, row })
  }, LONG_PRESS_MS)
}

function onPointerMove(event) {
  if (pressTimer && Math.hypot(event.clientX - pressStart.x, event.clientY - pressStart.y) > LONG_PRESS_SLOP) cancelLongPress()
}

function cancelLongPress() {
  clearTimeout(pressTimer)
  pressTimer = null
}

function onContextMenu(event) {
  // Android schickt nach langem Drücken zusätzlich contextmenu
  if (!hasMenu.value || justLongPressed()) return
  openMenu(props.page, { clientX: event.clientX, clientY: event.clientY, row: event.currentTarget })
}

function openMenuFromKeyboard(event) {
  if (!hasMenu.value) return
  const rect = event.currentTarget.getBoundingClientRect()
  openMenu(props.page, { clientX: rect.left + 24, clientY: rect.bottom, row: event.currentTarget, fromKeyboard: true })
}
</script>
