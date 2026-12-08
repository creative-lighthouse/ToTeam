<template>
  <AppModal ref="modal" class="text-search-modal" title="Texte durchsuchen" @close="close">
    <label class="text-search-modal_field">
      <SearchIcon :size="20" aria-hidden="true" />
      <input
        ref="input"
        v-model="query"
        type="search"
        :placeholder="placeholder"
        aria-label="Suchbegriff"
        @keydown.enter.prevent="openFirst"
      />
      <span v-if="searching" class="text-search-modal_spinner" aria-hidden="true" />
    </label>

    <p v-if="!query.trim()" class="text-search-modal_hint">
      Durchsucht Titel und Inhalt aller Seiten, die du sehen darfst. Mehrere Wörter müssen alle vorkommen.
    </p>
    <p v-else-if="!searching && !results.length" class="text-search-modal_hint">Nichts gefunden.</p>

    <div v-else-if="results.length" class="text-search-modal_results">
      <!-- Links: Seiten mit Treffern → öffnet die Seite oben -->
      <nav class="text-search-modal_pages" aria-label="Seiten mit Treffern">
        <button
          v-for="result in results"
          :key="result.ID"
          type="button"
          class="text-search-modal_page"
          :class="{ 'is-active': result.ID === activeId }"
          @click="openPage(result)"
          @mouseenter="activeId = result.ID"
          @focus="activeId = result.ID"
        >
          <TextPageIcon :icon="result.Icon" :type="result.Type" :size="16" class="text-search-modal_page-icon" />
          <span class="text-search-modal_page-text">
            <span class="text-search-modal_page-title">{{ result.Title }}</span>
            <span v-if="result.Path" class="text-search-modal_page-path">{{ result.Path }}</span>
          </span>
          <span v-if="result.Matches?.count" class="text-search-modal_count">{{ result.Matches.count }}</span>
        </button>
      </nav>

      <!-- Rechts: Fundstellen als Ausschnitte → springt genau dorthin -->
      <div ref="snippetList" class="text-search-modal_snippets">
        <section
          v-for="result in results"
          :key="result.ID"
          :ref="el => (groups[result.ID] = el)"
          class="text-search-modal_group"
          :class="{ 'is-active': result.ID === activeId }"
        >
          <h3 class="text-search-modal_group-title">
            <TextPageIcon :icon="result.Icon" :type="result.Type" :size="14" />
            {{ result.Title }}
          </h3>
          <p v-if="!result.Matches?.snippets?.length" class="text-search-modal_title-only">Treffer im Titel</p>
          <button
            v-for="(snippet, i) in result.Matches?.snippets || []"
            :key="i"
            type="button"
            class="text-search-modal_snippet"
            @click="openSnippet(result, snippet)"
          >
            <template v-for="(part, j) in snippet.parts" :key="j">
              <mark v-if="part.hit">{{ part.text }}</mark>
              <template v-else>{{ part.text }}</template>
            </template>
          </button>
          <p v-if="result.Matches?.count > (result.Matches?.snippets?.length || 0)" class="text-search-modal_more">
            und weitere Treffer auf dieser Seite
          </p>
        </section>
      </div>
    </div>
  </AppModal>
</template>

<script setup>
import { ref, computed, watch, nextTick } from 'vue'
import { useRouter } from 'vue-router'
import { SearchIcon } from '@lucide/vue'
import { useTextStore } from '@stores/text'
import AppModal from '@components/ui/AppModal.vue'
import TextPageIcon from '@components/text/TextPageIcon.vue'

/**
 * Volltextsuche im Text-Totem: große Suchleiste, links die Seiten mit Treffern
 * (Klick öffnet die Seite oben), rechts die Fundstellen als Ausschnitte (Klick
 * springt genau dorthin und lässt die Stelle kurz aufleuchten — ?find=&n=, siehe
 * utils/textEditor/findInDoc.js bzw. TextSheetPage).
 */
const store = useTextStore()
const router = useRouter()

const modal = ref(null)
const input = ref(null)
const snippetList = ref(null)
const query = ref('')
const results = ref([])
const searching = ref(false)
const activeId = ref(null)
const groups = {}

const placeholder = computed(() => `In ${store.organization?.Title || 'allen Seiten'} suchen…`)

let timer = null
let requestId = 0
watch(query, value => {
  clearTimeout(timer)
  const q = value.trim()
  if (!q) {
    results.value = []
    searching.value = false
    return
  }
  searching.value = true
  timer = setTimeout(async () => {
    const id = ++requestId
    try {
      const response = await store.search(q, store.organizationId)
      if (id !== requestId) return
      results.value = response.results || []
      activeId.value = results.value[0]?.ID ?? null
    } finally {
      if (id === requestId) searching.value = false
    }
  }, 220)
})

// Fundstellen der markierten Seite rechts in Sicht bringen
watch(activeId, id => {
  const el = groups[id]
  if (el && snippetList.value) {
    snippetList.value.scrollTo({ top: el.offsetTop - snippetList.value.offsetTop, behavior: 'smooth' })
  }
})

function openPage(result) {
  close()
  router.push(`/text/${result.Hash}`)
}

function openSnippet(result, snippet) {
  close()
  router.push({ path: `/text/${result.Hash}`, query: { find: snippet.term, n: snippet.occurrence } })
}

function openFirst() {
  const first = results.value[0]
  if (!first) return
  const snippet = first.Matches?.snippets?.[0]
  if (snippet) openSnippet(first, snippet)
  else openPage(first)
}

async function open() {
  modal.value?.open()
  await nextTick()
  input.value?.focus()
  input.value?.select()
}

function close() {
  modal.value?.close()
}

defineExpose({ open, close })
</script>
