<template>
  <div class="section section--TextPage" :class="{ 'text-layout--sidebar-open': sidebarOpen }">
    <aside class="text-sidebar no-print" aria-label="Seiten">
      <TextOrgSwitcher @change="switchOrganization" />

      <label class="text-sidebar_search">
        <SearchIcon :size="14" aria-hidden="true" />
        <input v-model="query" type="search" placeholder="Suchen" aria-label="Seiten durchsuchen" />
      </label>

      <div v-if="query.trim()" class="text-sidebar_results">
        <p v-if="searching" class="text-sidebar_hint">Suche…</p>
        <p v-else-if="!results.length" class="text-sidebar_hint">Keine Treffer.</p>
        <router-link
          v-for="result in results"
          :key="result.ID"
          :to="`/text/${result.Hash}`"
          class="text-sidebar_result"
          @click="sidebarOpen = false"
        >
          <span class="text-sidebar_result-title">
            <TextPageIcon :icon="result.Icon" :type="result.Type" :size="14" /> {{ result.Title }}
          </span>
          <span v-if="result.Path" class="text-sidebar_result-path">{{ result.Path }}</span>
          <span v-if="result.Snippet" class="text-sidebar_result-snippet">{{ result.Snippet }}</span>
        </router-link>
      </div>

      <template v-else>
        <div class="text-sidebar_section">
          <span class="text-sidebar_section-title">Seiten</span>
          <span v-if="store.organization?.CanEdit" class="text-sidebar_section-actions">
            <button
              type="button"
              class="text-sidebar_section-add"
              aria-label="Importieren"
              title="Importieren (CSV, Markdown, Docmost, Notion, JSON)"
              @click="importModal?.open(0)"
            ><UploadIcon :size="14" /></button>
            <button
              type="button"
              class="text-sidebar_section-add"
              aria-label="Neue Seite"
              title="Neue Seite"
              @click="createPage($event.currentTarget, 0)"
            ><PlusIcon :size="14" /></button>
          </span>
        </div>
        <TextTree :active-id="store.currentPage?.ID ?? null" @navigate="sidebarOpen = false" />
      </template>

      <button v-if="store.organization?.CanEdit" type="button" class="text-sidebar_link" @click="trashModal?.open()">
        <Trash2Icon :size="14" /> Papierkorb
      </button>
    </aside>

    <button type="button" class="text-sidebar-toggle no-print" @click="sidebarOpen = !sidebarOpen">
      <PanelLeftIcon :size="16" /> Seiten
    </button>

    <main class="text-main">
      <div v-if="pageLoading" class="text-main_info"><p>Lade Seite…</p></div>
      <div v-else-if="pageError" class="text-main_info"><p>{{ pageError }}</p></div>
      <TextPageView
        v-else-if="store.currentPage"
        :key="store.currentPage.ID"
        :page="store.currentPage"
        :initial-mode="newPageId === store.currentPage.ID || route.query.edit === '1' ? 'edit' : 'view'"
        @create-child="(anchor) => createPage(anchor, store.currentPage.ID)"
        @import="id => importModal?.open(id)"
      />
      <div v-else-if="!store.loading && !store.organizations.length" class="text-main_info">
        <p>Keine deiner Organisationen nutzt das Text-Totem.</p>
      </div>
      <div v-else class="text-welcome">
        <h1 class="text-welcome_title">{{ store.organization?.Title || 'Texte' }}</h1>
        <p>Wissen, Anleitungen, Skripte und Protokolle eurer Organisation an einem Ort. Seiten lassen sich beliebig verschachteln.</p>
        <ul v-if="store.rootPages.length" class="text-page_children-list">
          <li v-for="page in store.rootPages" :key="page.ID">
            <router-link :to="`/text/${page.Hash}`" class="text-page_child">
              <TextPageIcon :icon="page.Icon" :type="page.Type" :size="18" />
              <span>{{ page.Title }}</span>
            </router-link>
          </li>
        </ul>
        <AppButton v-if="store.organization?.CanEdit" @click="createPage($event.currentTarget, 0)">
          <PlusIcon :size="14" /> Neue Seite
        </AppButton>
      </div>
    </main>

    <ContextMenu ref="typeMenu" />
    <TextTrashModal ref="trashModal" />
    <TextImportModal ref="importModal" />
  </div>
</template>

<script setup>
import { ref, watch, provide, onMounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { PlusIcon, Trash2Icon, PanelLeftIcon, SearchIcon, UploadIcon } from '@lucide/vue'
import { useTextStore } from '@stores/text'
import { usePageHeaderStore } from '@stores/pageHeader'
import { PAGE_TYPES, pageIcon } from '@utils/textIcons'
import AppButton from '@components/ui/AppButton.vue'
import ContextMenu from '@components/ui/ContextMenu.vue'
import TextTree from '@components/text/TextTree.vue'
import TextOrgSwitcher from '@components/text/TextOrgSwitcher.vue'
import TextPageIcon from '@components/text/TextPageIcon.vue'
import TextPageView from '@components/text/TextPageView.vue'
import TextTrashModal from '@components/text/TextTrashModal.vue'
import TextImportModal from '@components/text/TextImportModal.vue'

const route = useRoute()
const router = useRouter()
const store = useTextStore()
const pageHeaderStore = usePageHeaderStore()
pageHeaderStore.setHeader('Texte')

const typeMenu = ref(null)
const trashModal = ref(null)
const importModal = ref(null)
const sidebarOpen = ref(false)
const pageLoading = ref(false)
const pageError = ref(null)
// Gerade angelegte Seite: öffnet direkt im Bearbeiten-Modus
const newPageId = ref(null)

const ORG_KEY = 'toteam_text_organization'

async function loadPage(hash) {
  pageError.value = null
  if (!hash) {
    store.currentPage = null
    pageHeaderStore.setTitle('Texte')
    return
  }
  pageLoading.value = !store.currentPage || store.currentPage.Hash !== hash
  try {
    const response = await store.fetchPage(hash)
    if (!response?.page) {
      pageError.value = response?.error || 'Seite nicht gefunden.'
      return
    }
    pageHeaderStore.setTitle(response.page.Title)
    localStorage.setItem(ORG_KEY, String(response.page.Organization.ID))
  } catch (err) {
    pageError.value = err.message
  } finally {
    pageLoading.value = false
  }
}

async function switchOrganization(orgId) {
  localStorage.setItem(ORG_KEY, String(orgId))
  await store.fetchIndex(orgId)
  if (store.currentPage && store.currentPage.Organization?.ID !== orgId) {
    router.push('/text')
  }
}

/**
 * "+": Seitentyp auswählen, die Seite sofort als "Neue Seite" anlegen und öffnen.
 * Umbenannt wird über den Titel der Seite.
 */
function createPage(anchor, parentId = 0) {
  typeMenu.value?.open({ anchor }, PAGE_TYPES.map(type => ({
    label: type.label,
    icon: pageIcon(type.icon),
    onClick: async () => {
      const response = await store.createPage({ Type: type.key, ParentID: parentId || 0, Title: 'Neue Seite' })
      if (!response.success) {
        alert('Fehler: ' + (response.error || 'Seite konnte nicht angelegt werden.'))
        return
      }
      newPageId.value = response.data.page.ID
      sidebarOpen.value = false
      router.push(`/text/${response.data.page.Hash}`)
    },
  })))
}
provide('textCreatePage', createPage)

// ── Suche (Volltext über alle Seiten der Organisation) ──────────────────────
const query = ref('')
const results = ref([])
const searching = ref(false)
let searchTimer = null
watch(query, value => {
  clearTimeout(searchTimer)
  if (!value.trim()) {
    results.value = []
    return
  }
  searching.value = true
  searchTimer = setTimeout(async () => {
    try {
      const response = await store.search(value.trim(), store.organizationId)
      if (query.value === value) results.value = response.results || []
    } finally {
      searching.value = false
    }
  }, 250)
})

onMounted(async () => {
  if (!route.params.hash) {
    await store.fetchIndex(Number(localStorage.getItem(ORG_KEY)) || null)
  }
  await loadPage(route.params.hash)
})

watch(() => route.params.hash, hash => {
  sidebarOpen.value = false
  loadPage(hash)
})
</script>
