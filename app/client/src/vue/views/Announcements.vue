<template>
  <div class="section section--AnnouncementsPage">
    <div class="section_content">
      <!-- Neuer Beitrag (Text, als Person oder Organisation, öffentlich oder intern, optional geplant) -->
      <!-- Eingeklappt, bis man über die Kopfzeile einen Beitrag anfängt; ein Entwurf bleibt beim Zuklappen erhalten -->
      <AppDisclosure v-model:open="composerOpen" class="announcements-composer" :heading-level="2">
        <template #title>
          <SquarePenIcon :size="18" class="announcements-composer_icon" aria-hidden="true" />
          <span class="announcements-composer_title">Neuen Post erstellen</span>
        </template>
        <FeedComposer ref="composer" @posted="composerOpen = false" />
      </AppDisclosure>

      <AppState v-if="store.loading" kind="loading">Lade Feed…</AppState>

      <AppState v-else-if="store.error" kind="error" @retry="store.refresh()">Fehler beim Laden: {{ store.error }}</AppState>

      <!-- Feed: neueste Beiträge zuerst -->
      <div v-else class="feed-list">
        <FeedPostCard v-for="post in store.posts" :key="post.ID" :post="post" @delete="deletePost" />

        <AppState v-if="store.posts.length === 0">Noch keine Beiträge — schreib den ersten!</AppState>
      </div>

      <!-- Abgelaufene Beiträge -->
      <div v-if="!store.loading && !store.error" class="announcements-archive">
        <AppIconButton
          variant="neutral"
          class="announcements-archive_toggle"
          :aria-label="showArchive ? 'Vergangene Beiträge ausblenden' : 'Vergangene Beiträge anzeigen'"
          :title="showArchive ? 'Vergangene Beiträge ausblenden' : 'Vergangene Beiträge anzeigen'"
          :aria-expanded="showArchive"
          @click="toggleArchive"
        >
          <HistoryIcon class="icon-mask" aria-hidden="true" />
        </AppIconButton>

        <template v-if="showArchive">
          <h2 class="announcements-archive_title">Vergangene Beiträge</h2>

          <AppState v-if="store.archiveLoading" kind="loading">Lade vergangene Beiträge…</AppState>

          <AppState v-else-if="store.archiveError" kind="error" @retry="store.fetchArchive()">Fehler beim Laden: {{ store.archiveError }}</AppState>

          <div v-else class="feed-list feed-list--archive">
            <FeedPostCard v-for="post in store.archivedPosts" :key="post.ID" :post="post" @delete="deletePost" />

            <AppState v-if="store.archivedPosts.length === 0">Keine vergangenen Beiträge.</AppState>
          </div>
        </template>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, nextTick, onMounted, watch } from 'vue'
import { SquarePenIcon, HistoryIcon } from '@lucide/vue'
import { useAnnouncementsStore } from '@stores/announcements'
import { usePageHeaderStore } from '@stores/pageHeader'
import AppButton from '@components/ui/AppButton.vue'
import AppIconButton from '@components/ui/AppIconButton.vue'
import FeedComposer from '@components/announcements/FeedComposer.vue'
import FeedPostCard from '@components/announcements/FeedPostCard.vue'
import { confirmDialog } from '@utils/confirm'
import { toast } from '@utils/toast'
import AppState from '@components/ui/AppState.vue'
import AppDisclosure from '@components/ui/AppDisclosure.vue'

const store = useAnnouncementsStore()
const showArchive = ref(false)

// Formular für neue Beiträge: standardmäßig eingeklappt; beim Öffnen gleich ins Textfeld
const composer = ref(null)
const composerOpen = ref(false)
watch(composerOpen, open => { if (open) nextTick(() => composer.value?.focus()) })
usePageHeaderStore().setHeader('Mitteilungen', 'Beiträge aus deinen Organisationen und ganz ToTeam.')

async function deletePost(post) {
  if (!await confirmDialog({ title: 'Diesen Beitrag wirklich löschen?', confirmLabel: 'Löschen', danger: true })) return
  try {
    await store.deletePost(post.ID)
  } catch (e) {
    toast.error('Fehler', { text: e.message })
  }
}

async function toggleArchive() {
  showArchive.value = !showArchive.value
  if (showArchive.value && !store.archiveLoaded) {
    await store.fetchArchive()
  }
}

onMounted(() => store.fetchFeed())
</script>
