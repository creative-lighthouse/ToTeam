<template>
  <NodeViewWrapper class="text-callout" :class="`text-callout--${node.attrs.kind}`">
    <button
      v-if="ctx.editable"
      type="button"
      class="text-callout_icon"
      contenteditable="false"
      title="Art wechseln"
      @click="cycle"
    >{{ ICONS[node.attrs.kind] }}</button>
    <span v-else class="text-callout_icon" contenteditable="false" aria-hidden="true">{{ ICONS[node.attrs.kind] }}</span>
    <NodeViewContent class="text-callout_content" />
  </NodeViewWrapper>
</template>

<script setup>
import { inject } from 'vue'
import { NodeViewWrapper, NodeViewContent, nodeViewProps } from '@tiptap/vue-3'

const props = defineProps(nodeViewProps)
const ctx = inject('textEditorContext', {})

const ICONS = { info: 'ℹ️', warning: '⚠️', success: '✅', danger: '⛔' }
const KINDS = Object.keys(ICONS)

function cycle() {
  const next = KINDS[(KINDS.indexOf(props.node.attrs.kind) + 1) % KINDS.length]
  props.updateAttributes({ kind: next })
}
</script>
