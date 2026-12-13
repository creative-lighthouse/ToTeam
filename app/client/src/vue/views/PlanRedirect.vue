<template>
  <div class="section">
    <div class="section_content">
      <p v-if="error" class="section_infobox error">{{ error }}</p>
      <p v-else class="section_infobox">Öffne Plan…</p>
    </div>
  </div>
</template>

<script setup>
import { ref, onMounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useTextStore } from '@stores/text'

/**
 * Lagepläne, Boards und Sitzpläne leben im Text-Totem. Alte Links und
 * Benachrichtigungen (/map/:id, /board/:id, /seating/:id) landen hier und werden
 * auf die Seite des Plans umgeleitet; Query-Parameter (edit=1, droppedImages)
 * gehen mit.
 */
const route = useRoute()
const router = useRouter()
const store = useTextStore()
const error = ref(null)

onMounted(async () => {
  try {
    const response = await store.pageForMap(route.params.id)
    if (!response?.Hash) {
      error.value = response?.error || 'Plan nicht gefunden.'
      return
    }
    router.replace({ path: `/text/${response.Hash}`, query: route.query })
  } catch (e) {
    error.value = e.message
  }
})
</script>
