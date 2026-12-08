<template>
  <component :is="component" :size="size" class="text-page-icon" aria-hidden="true" />
</template>

<script setup>
import { computed } from 'vue'
import { pageIcon } from '@utils/textIcons'

// Icon einer Text-Seite (Lucide-Name in page.Icon, sonst Standard des Seitentyps)
const props = defineProps({
  icon: { type: String, default: null },
  type: { type: String, default: 'document' },
  size: { type: Number, default: 16 },
})

const component = computed(() => pageIcon(props.icon, props.type))
</script>
