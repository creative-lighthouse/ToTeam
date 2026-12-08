<template>
  <NodeViewWrapper class="text-callout" :class="`text-callout--${node.attrs.kind}`">
    <button
      v-if="ctx.editable"
      type="button"
      class="text-callout_icon"
      contenteditable="false"
      title="Art wechseln"
      @click="cycle"
    ><component :is="ICONS[node.attrs.kind]" :size="18" /></button>
    <span v-else class="text-callout_icon" contenteditable="false" aria-hidden="true"><component :is="ICONS[node.attrs.kind]" :size="18" /></span>
    <NodeViewContent class="text-callout_content" />
  </NodeViewWrapper>
</template>

<script setup>
import { inject } from 'vue'
import { InfoIcon, TriangleAlertIcon, CircleCheckIcon, OctagonAlertIcon } from '@lucide/vue'
import { NodeViewWrapper, NodeViewContent, nodeViewProps } from '@tiptap/vue-3'

const props = defineProps(nodeViewProps)
const ctx = inject('textEditorContext', {})

const ICONS = { info: InfoIcon, warning: TriangleAlertIcon, success: CircleCheckIcon, danger: OctagonAlertIcon }
const KINDS = Object.keys(ICONS)

function cycle() {
  const next = KINDS[(KINDS.indexOf(props.node.attrs.kind) + 1) % KINDS.length]
  props.updateAttributes({ kind: next })
}
</script>
