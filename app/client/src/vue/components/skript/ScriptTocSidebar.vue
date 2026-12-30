<template>
  <nav class="script-toc" :class="{ 'script-toc--collapsed': collapsed }" aria-label="Gliederung">
    <button
      type="button"
      class="script-toc_toggle"
      :aria-expanded="!collapsed"
      :title="collapsed ? 'Gliederung einblenden' : 'Gliederung ausblenden'"
      @click="toggle"
    >
      <ChevronRightIcon class="script-toc_toggle-icon" :size="14" aria-hidden="true" />
      <span class="script-toc_toggle-label">Gliederung</span>
    </button>

    <template v-if="!collapsed">
      <p v-if="entries.length === 0" class="script-toc_empty">Keine Überschriften.</p>
      <ul v-else class="script-toc_list">
        <li
          v-for="entry in entries"
          :key="entry.index"
          class="script-toc_item"
          :class="`script-toc_item--level-${entry.level}`"
        >
          <button type="button" class="script-toc_link" @click="jumpTo(entry.index)">
            {{ entry.text || '(ohne Titel)' }}
          </button>
        </li>
      </ul>
    </template>
  </nav>
</template>

<script setup>
import { ChevronRightIcon } from '@lucide/vue'
import { ref } from 'vue'
import { getCookie, setCookie } from '@utils/cookies'

const COLLAPSE_COOKIE = 'toteam_skript_toc_collapsed'

defineProps({
  entries: { type: Array, default: () => [] },
})

// Remembers the user's choice across visits; on the very first visit it
// defaults to collapsed on narrow (mobile) screens and expanded otherwise.
const savedState = getCookie(COLLAPSE_COOKIE)
const collapsed = ref(
  savedState !== null ? savedState === '1' : window.matchMedia('(max-width: 700px)').matches
)

function toggle() {
  collapsed.value = !collapsed.value
  setCookie(COLLAPSE_COOKIE, collapsed.value ? '1' : '0')
}

// entries: { index, level, text } — index = Position des Blocks im Dokument (data-toc-index der Node-View)
function jumpTo(index) {
  const el = document.querySelector(`[data-toc-index="${index}"]`)
  el?.scrollIntoView({ behavior: 'smooth', block: 'start' })
}
</script>
