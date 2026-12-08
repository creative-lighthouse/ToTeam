<template>
  <NodeViewWrapper as="span" class="text-page-link" :class="{ 'text-page-link--missing': !target }">
    <router-link v-if="target" :to="`/text/${target.Hash}`" class="text-page-link_link" contenteditable="false" @click.stop>
      <span class="text-page-link_icon">{{ target.Icon || '📄' }}</span>{{ target.Title }}
    </router-link>
    <span v-else class="text-page-link_link" contenteditable="false" title="Seite gelöscht oder für dich nicht sichtbar">
      <span class="text-page-link_icon">🚫</span>Nicht verfügbar
    </span>
  </NodeViewWrapper>
</template>

<script setup>
import { computed, inject } from 'vue'
import { NodeViewWrapper, nodeViewProps } from '@tiptap/vue-3'

const props = defineProps(nodeViewProps)
const ctx = inject('textEditorContext', {})

// Erst die von der API aufgelösten Links der Seite, dann der Baum (neu eingefügte Links)
const target = computed(() => {
  const id = props.node.attrs.pageId
  if (ctx.links && Object.prototype.hasOwnProperty.call(ctx.links, id)) {
    return ctx.links[id] ?? ctx.pagesById?.get(id) ?? null
  }
  return ctx.pagesById?.get(id) ?? null
})
</script>
