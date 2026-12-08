<template>
  <li
    class="text-tree-node"
    :class="{
      'text-tree-node--dragging': drag.dragging.value?.ID === page.ID,
      'text-tree-node--drop-inside': dropPosition === 'inside',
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
      @pointerdown="canEdit && drag.start($event, page)"
    >
      <span v-if="canEdit" class="text-tree-node_handle" data-drag-handle title="Ziehen zum Verschieben" aria-hidden="true" />
      <button
        type="button"
        class="text-tree-node_toggle"
        :class="{ 'text-tree-node_toggle--empty': !children.length }"
        :aria-expanded="children.length ? isOpen : undefined"
        :aria-label="isOpen ? 'Zuklappen' : 'Aufklappen'"
        :tabindex="children.length ? 0 : -1"
        @click="emit('toggle', page.ID)"
      >
        <ChevronRightIcon :size="14" />
      </button>
      <router-link :to="`/text/${page.Hash}`" class="text-tree-node_link" :title="page.Title" @click="emit('navigate')">
        <span class="text-tree-node_icon">{{ page.Icon || '📄' }}</span>
        <span class="text-tree-node_title">{{ page.Title }}</span>
        <LockIcon v-if="page.Restricted" :size="12" class="text-tree-node_lock" aria-label="Eingeschränkt sichtbar" />
      </router-link>
      <button
        v-if="canEdit"
        type="button"
        class="text-tree-node_add"
        :aria-label="`Unterseite in „${page.Title}“ anlegen`"
        title="Unterseite anlegen"
        @click="emit('create', page.ID)"
      >
        <PlusIcon :size="14" />
      </button>
    </div>

    <ul v-if="isOpen && children.length" class="text-tree">
      <TextTreeNode
        v-for="child in children"
        :key="child.ID"
        :page="child"
        :depth="depth + 1"
        :active-id="activeId"
        :expanded-ids="expandedIds"
        :can-edit="canEdit"
        @toggle="id => emit('toggle', id)"
        @create="id => emit('create', id)"
        @navigate="emit('navigate')"
      />
    </ul>
  </li>
</template>

<script setup>
import { computed, inject } from 'vue'
import { ChevronRightIcon, LockIcon, PlusIcon } from '@lucide/vue'
import { useTextStore } from '@stores/text'

const props = defineProps({
  page: { type: Object, required: true },
  depth: { type: Number, default: 0 },
  activeId: { type: Number, default: null },
  expandedIds: { type: Set, required: true },
  canEdit: { type: Boolean, default: false },
})
const emit = defineEmits(['toggle', 'create', 'navigate'])

const store = useTextStore()
const drag = inject('textTreeDrag')

const children = computed(() => store.childrenOf(props.page.ID))
const isOpen = computed(() => props.expandedIds.has(props.page.ID))
const dropPosition = computed(() => {
  const target = drag.dropTarget.value
  return target?.targetId === props.page.ID ? target.position : null
})
</script>
