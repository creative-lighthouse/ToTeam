<template>
  <NodeViewWrapper
    class="text-image"
    :class="{ 'text-image--selected': selected && ctx.editable }"
    :style="{ '--TextImageWidth': `${node.attrs.width || 100}%` }"
    data-drag-handle
  >
    <figure class="text-image_figure">
      <img
        v-if="image?.url"
        :src="image.url"
        :alt="node.attrs.alt || ''"
        :width="image.width || undefined"
        :height="image.height || undefined"
        class="text-image_img"
        loading="lazy"
        draggable="false"
        @error="ctx.refreshImages?.()"
      />
      <div v-else class="text-image_missing">
        {{ image ? 'Bild nicht verfügbar (Speicher der Organisation fehlt)' : 'Bild wird geladen…' }}
      </div>
      <figcaption v-if="node.attrs.alt && !ctx.editable" class="text-image_caption">{{ node.attrs.alt }}</figcaption>
    </figure>

    <div v-if="ctx.editable && selected" class="text-image_toolbar" contenteditable="false">
      <button
        v-for="w in WIDTHS"
        :key="w"
        type="button"
        class="text-image_btn"
        :class="{ 'text-image_btn--active': (node.attrs.width || 100) === w }"
        @click="updateAttributes({ width: w === 100 ? null : w })"
      >{{ w }}%</button>
      <button type="button" class="text-image_btn" @click="editAlt">Beschreibung</button>
      <button type="button" class="text-image_btn text-image_btn--danger" @click="deleteNode">Entfernen</button>
    </div>
  </NodeViewWrapper>
</template>

<script setup>
import { computed, inject } from 'vue'
import { NodeViewWrapper, nodeViewProps } from '@tiptap/vue-3'
import { promptDialog } from '@utils/prompt'

const props = defineProps(nodeViewProps)
const ctx = inject('textEditorContext', {})

const WIDTHS = [25, 50, 75, 100]

const image = computed(() => ctx.images?.[props.node.attrs.imageId] ?? null)

async function editAlt() {
  const alt = await promptDialog({
    title: 'Bildbeschreibung',
    label: 'Beschreibung',
    value: props.node.attrs.alt || '',
    text: 'Wird von Screenreadern vorgelesen und bei der Suche berücksichtigt.',
  })
  if (alt !== null) props.updateAttributes({ alt: alt.trim() || null })
}
</script>
