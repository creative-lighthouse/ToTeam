<template>
  <!-- Einzelner Feed-Beitrag, z.B. aus einer Push-Benachrichtigung oder einem geteilten Link -->
  <div class="section section--AnnouncementDetailPage">
    <div class="section_content">
      <AppState v-if="loading" kind="loading">Lade Beitrag…</AppState>

      <AppState v-else-if="loadError" kind="error" @retry="load(route.params.id)">Fehler beim Laden: {{ loadError }}</AppState>

      <AppState v-else-if="!post">
        <p>Diesen Beitrag gibt es nicht (mehr) oder er ist nicht für dich sichtbar.</p>
        <template #actions>
          <router-link :to="{ name: 'Announcements' }">Zum Feed →</router-link>
        </template>
      </AppState>

      <template v-else>
        <FeedPostCard :post="post" detail @delete="deletePost" />
        <router-link :to="{ name: 'Announcements' }" class="announcement-detail_back">← Zum Feed</router-link>
      </template>
    </div>
  </div>
</template>

<script setup>
import { ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAnnouncementsStore } from '@stores/announcements'
import { usePageHeaderStore } from '@stores/pageHeader'
import FeedPostCard from '@components/announcements/FeedPostCard.vue'
import { confirmDialog } from '@utils/confirm'
import { toast } from '@utils/toast'
import AppState from '@components/ui/AppState.vue'

const route = useRoute()
const router = useRouter()
const store = useAnnouncementsStore()
const pageHeader = usePageHeaderStore()
pageHeader.setHeader('Beitrag', '')

const post = ref(null)
const loading = ref(true)
const loadError = ref(null)

async function load(id) {
  loading.value = true
  loadError.value = null
  try {
    post.value = await store.fetchPost(Number(id))
    pageHeader.setHeader('Beitrag', post.value.Organization?.Title ?? post.value.Author?.Name ?? '')
  } catch (err) {
    post.value = null
    // fetchPost wirft auch, wenn es den Beitrag nicht gibt — das ist kein Ladefehler
    if (err.message?.startsWith('API Error') || err instanceof TypeError) loadError.value = err.message
  } finally {
    loading.value = false
  }
}

async function deletePost(p) {
  if (!await confirmDialog({ title: 'Diesen Beitrag wirklich löschen?', confirmLabel: 'Löschen', danger: true })) return
  try {
    await store.deletePost(p.ID)
    router.push({ name: 'Announcements' })
  } catch (e) {
    toast.error('Fehler', { text: e.message })
  }
}

watch(() => route.params.id, id => { if (id) load(id) }, { immediate: true })
</script>
