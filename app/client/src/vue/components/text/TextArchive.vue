<template>
  <section class="text-archive">
    <header class="text-archive_head">
      <h1 class="text-archive_title"><ArchiveIcon :size="26" /> Archiv</h1>
      <p class="text-archive_note">
        Geschlossene Notizbücher. Sie stehen samt ihren Seiten nicht mehr in der Seitenleiste,
        lassen sich hier aber lesen und wieder öffnen.
      </p>
    </header>

    <p v-if="loading" class="text-archive_empty">Lade…</p>
    <p v-else-if="!pages.length" class="text-archive_empty">Es gibt keine geschlossenen Notizbücher.</p>
    <ul v-else class="text-archive_list">
      <li v-for="page in pages" :key="page.ID" class="text-archive_item">
        <router-link :to="`/text/${page.Hash}`" class="text-archive_link">
          <TextPageIcon :icon="page.Icon" :type="page.Type" :size="22" class="text-archive_icon" />
          <span class="text-archive_info">
            <strong>{{ page.Title }}</strong>
            <small>
              {{ page.PageCount ? `${page.PageCount} Seite${page.PageCount === 1 ? '' : 'n'} · ` : '' }}
              geschlossen {{ formatDate(page.ClosedAt) }}{{ page.ClosedBy ? ` von ${page.ClosedBy.Name}` : '' }}
            </small>
            <small v-if="page.Events?.length" class="text-archive_events">
              <CalendarRangeIcon :size="12" /> {{ page.Events.map(e => e.Title).join(', ') }}
            </small>
          </span>
        </router-link>
        <AppButton
          v-if="page.CanReopen"
          variant="secondary"
          size="small"
          :disabled="busy === page.ID"
          @click="reopen(page)"
        >Wieder öffnen</AppButton>
      </li>
    </ul>
  </section>
</template>

<script setup>
import { ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { ArchiveIcon, CalendarRangeIcon } from '@lucide/vue'
import { useTextStore } from '@stores/text'
import { toast } from '@utils/toast'
import AppButton from '@components/ui/AppButton.vue'
import TextPageIcon from '@components/text/TextPageIcon.vue'

/**
 * Archiv des Text-Totems (views/Text.vue, `/text?view=archive`): die
 * geschlossenen Notizbücher der gewählten Organisation.
 */
const store = useTextStore()
const router = useRouter()
const pages = ref([])
const loading = ref(false)
const busy = ref(null)

const dateFormat = new Intl.DateTimeFormat('de-DE', { dateStyle: 'medium' })
function formatDate(value) {
  return value ? dateFormat.format(new Date(value.replace(' ', 'T'))) : ''
}

async function load() {
  if (!store.organizationId) return
  loading.value = true
  try {
    const response = await store.fetchArchive()
    pages.value = response.pages || []
  } finally {
    loading.value = false
  }
}

async function reopen(page) {
  busy.value = page.ID
  try {
    const response = await store.setNotebookClosed(page.ID, false)
    if (!response.success) {
      toast.error('Fehler', { text: response.error })
      return
    }
    router.push(`/text/${page.Hash}`)
  } finally {
    busy.value = null
  }
}

watch(() => store.organizationId, load, { immediate: true })
</script>
