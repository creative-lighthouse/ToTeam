<template>
  <div class="text-home">
    <header class="text-home_head">
      <h1 class="text-home_title">{{ store.organization?.Title || 'Texte' }}</h1>
      <p class="text-home_lead">Wissen, Anleitungen, Skripte, Tabellen und Protokolle eurer Organisation an einem Ort.</p>
    </header>

    <p v-if="loading" class="text-home_hint">Lade…</p>

    <template v-else>
      <section v-if="notebooks.length" class="text-home_section">
        <h2 class="text-home_section-title"><BookOpenIcon :size="16" /> Notizbücher</h2>
        <div class="text-home_grid text-home_grid--books">
          <router-link v-for="book in notebooks" :key="book.ID" :to="`/text/${book.Hash}`" class="text-home_book">
            <TextPageIcon :icon="book.Icon" type="notebook" :size="28" class="text-home_book-icon" />
            <span class="text-home_book-title">{{ book.Title }}</span>
            <span class="text-home_meta">{{ book.PageCount }} Seite{{ book.PageCount === 1 ? '' : 'n' }} · {{ relative(book.LastEdited) }}</span>
            <span v-if="book.Events?.length" class="text-home_events">
              <span v-for="event in book.Events" :key="event.ID" class="text-home_event"><CalendarRangeIcon :size="12" /> {{ event.Title }}</span>
            </span>
          </router-link>
        </div>
      </section>

      <section class="text-home_section">
        <h2 class="text-home_section-title"><ClockIcon :size="16" /> Zuletzt bearbeitet</h2>
        <p v-if="!recent.length" class="text-home_hint">
          Noch keine Seiten.
          <AppButton v-if="store.organization?.CanEdit" size="small" @click="$emit('create', $event.currentTarget)"><PlusIcon :size="14" /> Erste Seite anlegen</AppButton>
        </p>
        <div v-else class="text-home_grid">
          <router-link v-for="page in recent" :key="page.ID" :to="`/text/${page.Hash}`" class="text-home_card">
            <span class="text-home_card-head">
              <TextPageIcon :icon="page.Icon" :type="page.Type" :size="16" />
              <span class="text-home_card-title">{{ page.Title }}</span>
            </span>
            <span v-if="page.Path" class="text-home_card-path">{{ page.Path }}</span>
            <span v-if="page.Excerpt" class="text-home_card-excerpt">{{ page.Excerpt }}</span>
            <span class="text-home_meta">
              {{ page.LastEditedBy?.Name ? `${page.LastEditedBy.Name} · ` : '' }}{{ relative(page.LastEdited) }}
            </span>
          </router-link>
        </div>
      </section>
    </template>
  </div>
</template>

<script setup>
import { ref, watch } from 'vue'
import { BookOpenIcon, ClockIcon, CalendarRangeIcon, PlusIcon } from '@lucide/vue'
import { useTextStore } from '@stores/text'
import AppButton from '@components/ui/AppButton.vue'
import TextPageIcon from '@components/text/TextPageIcon.vue'

/** Startseite des Text-Totems: Notizbücher und zuletzt bearbeitete Seiten der Organisation */
defineEmits(['create'])

const store = useTextStore()
const loading = ref(true)
const recent = ref([])
const notebooks = ref([])

const rtf = new Intl.RelativeTimeFormat('de-DE', { numeric: 'auto' })
function relative(value) {
  if (!value) return ''
  const seconds = (new Date(value.replace(' ', 'T')).getTime() - Date.now()) / 1000
  const steps = [[60, 'second'], [60, 'minute'], [24, 'hour'], [7, 'day'], [4.35, 'week'], [12, 'month'], [Infinity, 'year']]
  let amount = seconds
  for (const [size, unit] of steps) {
    if (Math.abs(amount) < size) return rtf.format(Math.round(amount), unit)
    amount /= size
  }
  return ''
}

async function load() {
  if (!store.organizationId) return
  loading.value = true
  try {
    const response = await store.fetchHome()
    recent.value = response.recent || []
    notebooks.value = response.notebooks || []
  } finally {
    loading.value = false
  }
}

watch(() => store.organizationId, load, { immediate: true })
</script>
