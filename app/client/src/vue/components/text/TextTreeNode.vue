<template>
  <li
    class="text-tree-node"
    :class="{
      'text-tree-node--dragging': drag.dragging.value?.ID === page.ID,
      'text-tree-node--drop-inside': dropPosition === 'inside',
      'text-tree-node--hidden': page.Hidden,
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
      :title="page.Hidden ? 'Diesen Seitentyp darfst du nicht ansehen – nur die Seiten darunter' : undefined"
      @pointerdown="editable && drag.start($event, page)"
      @click="open"
      @keydown.enter.prevent="open"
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

const children = computed(() => store.childrenOf(props.page.ID))
// Platzhalter (Typ nicht sichtbar, aber Unterseiten): weder öffnen noch verschieben
const editable = computed(() => props.canEdit && !props.page.Hidden)
const isOpen = computed(() => props.expandedIds.has(props.page.ID))
const dropPosition = computed(() => {
  const target = drag.dropTarget.value
  return target?.targetId === props.page.ID ? target.position : null
})

function open() {
  if (drag.justDragged()) return
  if (props.page.Hidden) {
    emit('toggle', props.page.ID)
    return
  }
  router.push(`/text/${props.page.Hash}`)
  emit('navigate')
}

function create(event) {
  createPage(event.currentTarget, props.page.ID)
}
</script>
