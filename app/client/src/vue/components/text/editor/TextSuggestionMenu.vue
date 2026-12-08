<template>
  <div class="text-suggestion-menu" role="listbox">
    <p v-if="!items.length" class="text-suggestion-menu_empty">{{ emptyText }}</p>
    <button
      v-for="(item, index) in items"
      :key="item.key ?? item.title"
      type="button"
      role="option"
      class="text-suggestion-menu_item"
      :class="{ 'text-suggestion-menu_item--active': index === selected }"
      :aria-selected="index === selected"
      @mousedown.prevent="choose(index)"
      @mouseenter="selected = index"
    >
      <span class="text-suggestion-menu_icon"><component :is="item.icon" :size="16" /></span>
      <span class="text-suggestion-menu_text">
        <span class="text-suggestion-menu_title">{{ item.title }}</span>
        <span v-if="item.hint" class="text-suggestion-menu_hint">{{ item.hint }}</span>
      </span>
    </button>
  </div>
</template>

<script setup>
import { ref, watch } from 'vue'

const props = defineProps({
  items: { type: Array, default: () => [] },
  command: { type: Function, required: true },
  emptyText: { type: String, default: 'Nichts gefunden' },
})

const selected = ref(0)
watch(() => props.items, () => { selected.value = 0 })

function choose(index) {
  const item = props.items[index]
  if (item) props.command(item)
}

/** Von der Suggestion-Erweiterung aufgerufen; true = Taste verbraucht */
function onKeyDown(event) {
  if (!props.items.length) return false
  if (event.key === 'ArrowDown') {
    selected.value = (selected.value + 1) % props.items.length
    return true
  }
  if (event.key === 'ArrowUp') {
    selected.value = (selected.value - 1 + props.items.length) % props.items.length
    return true
  }
  if (event.key === 'Enter' || event.key === 'Tab') {
    choose(selected.value)
    return true
  }
  return false
}

defineExpose({ onKeyDown })
</script>
