<template>
  <!-- Notizbücher des Notizen-Totems, die diesem Event zugeordnet sind (lädt sich selbst, ohne Notizbücher unsichtbar) -->
  <section v-if="notebooks.length" class="event-page_section org-event-notebooks">
    <h2 class="hl3 event-page_subtitle">{{ notebooks.length === 1 ? 'Notizbuch' : 'Notizbücher' }}</h2>
    <ul class="org-event-notebooks_list">
      <li v-for="book in notebooks" :key="book.ID">
        <router-link :to="`/notes/${book.Hash}`" class="org-event-notebooks_item">
          <BookOpenIcon :size="18" />
          <span class="org-event-notebooks_title">{{ book.Title }}</span>
          <span class="org-event-notebooks_meta">{{ book.PageCount }} Seite{{ book.PageCount === 1 ? '' : 'n' }}</span>
        </router-link>
      </li>
    </ul>
  </section>
</template>

<script setup>
import { ref, watch } from 'vue'
import { BookOpenIcon } from '@lucide/vue'
import { useAuthStore } from '@stores/auth'
import { useTextStore } from '@stores/text'

const props = defineProps({
  event: { type: Object, required: true },
})

const authStore = useAuthStore()
const textStore = useTextStore()
const notebooks = ref([])

watch(() => props.event?.ID, async id => {
  notebooks.value = []
  if (!id || !authStore.hasTotem('notes')) return
  try {
    const response = await textStore.fetchEventNotebooks(id)
    notebooks.value = response.notebooks || []
  } catch {
    notebooks.value = []
  }
}, { immediate: true })
</script>
