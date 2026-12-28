<template>
  <div class="text-icon-picker no-print" role="group" aria-label="Icon auswählen">
    <!-- Zurück zum Icon des Seitentyps (der Server setzt es bei Icon = null) -->
    <button
      type="button"
      class="text-icon-picker_default"
      :class="{ 'is-active': isDefault }"
      :aria-pressed="isDefault"
      @click="$emit('select', null)"
    ><component :is="PAGE_ICONS[defaultKey]" :size="16" /> Standard</button>

    <!-- Nur die Icons scrollen, "Standard" bleibt oben stehen -->
    <div class="text-icon-picker_scroll">
      <section v-for="group in PAGE_ICON_GROUPS" :key="group.label" class="text-icon-picker_group">
        <h4 class="text-icon-picker_heading">{{ group.label }}</h4>
        <div class="text-icon-picker_grid">
          <button
            v-for="key in group.keys"
            :key="key"
            type="button"
            class="text-icon-picker_option"
            :class="{ 'is-active': key === current }"
            :aria-pressed="key === current"
            :title="key"
            :aria-label="key"
            @click="$emit('select', key)"
          ><component :is="PAGE_ICONS[key]" :size="18" /></button>
        </div>
      </section>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue'
import { PAGE_ICONS, PAGE_ICON_GROUPS, defaultPageIcon } from '@utils/textIcons'

/** Icon-Auswahl einer Text-Seite, gruppiert; select(null) = Standard des Seitentyps */
const props = defineProps({
  current: { type: String, default: null },
  type: { type: String, default: 'document' },
})
defineEmits(['select'])

const defaultKey = computed(() => defaultPageIcon(props.type))
const isDefault = computed(() => !props.current || props.current === defaultKey.value)
</script>
