<template>
  <div class="section section--TextPage" :class="{ 'text-layout--sidebar-open': sidebarOpen }">
    <aside class="text-sidebar no-print" aria-label="Seiten">
      <div class="text-sidebar_top">
        <TextOrgSwitcher @change="switchOrganization" />
        <button
          type="button"
          class="text-sidebar_search-btn"
          aria-label="Suchen"
          title="Suchen (Strg+K)"
          @click="searchModal?.open()"
        ><SearchIcon :size="16" /></button>
      </div>

      <!-- Bleibt stehen: Startseite und Favoriten -->
      <div class="text-sidebar_fixed">
        <router-link to="/text" class="text-sidebar_home" :class="{ 'is-active': !route.params.hash }" @click="sidebarOpen = false">
          <HouseIcon :size="15" /> Startseite
        </router-link>

        <!-- Favoriten (persönlich, mit Unterseiten) -->
        <template v-if="store.favoritePages.length">
          <div class="text-sidebar_section">
            <button type="button" class="text-sidebar_section-toggle" :aria-expanded="!collapsed.favorites" @click="toggleSection('favorites')">
              <ChevronRightIcon :size="12" class="text-sidebar_section-chevron" />
              <span class="text-sidebar_section-title">Favoriten</span>
            </button>
          </div>
          <TextTree
            v-show="!collapsed.favorites"
            class="text-sidebar_favorites"
            section="favorites"
            :roots="store.favoritePages"
            :root-drop="false"
            :active-id="store.currentPage?.ID ?? null"
            @navigate="sidebarOpen = false"
          />
        </template>
      </div>

      <!-- Nur dieser Teil scrollt: Notizbücher, Seiten, Papierkorb -->
      <div class="text-sidebar_scroll">
        <!-- Notizbücher: Seiten der obersten Ebene, die weitere Seiten enthalten -->
        <div v-if="store.notebooks.length || store.organization?.CanEdit" class="text-sidebar_section">
          <button type="button" class="text-sidebar_section-toggle" :aria-expanded="!collapsed.notebooks" @click="toggleSection('notebooks')">
            <ChevronRightIcon :size="12" class="text-sidebar_section-chevron" />
            <span class="text-sidebar_section-title">Notizbücher</span>
          </button>
          <span v-if="store.organization?.CanEdit" class="text-sidebar_section-actions">
            <button
              type="button"
              class="text-sidebar_section-add"
              aria-label="Neues Notizbuch"
              title="Neues Notizbuch"
              @click="createNotebook"
            ><PlusIcon :size="14" /></button>
          </span>
        </div>
        <TextTree
          v-show="!collapsed.notebooks"
          section="notebooks"
          :roots="store.notebooks"
          empty-text="Noch keine Notizbücher."
          :active-id="store.currentPage?.ID ?? null"
          @navigate="sidebarOpen = false"
        />

        <div class="text-sidebar_section">
          <button type="button" class="text-sidebar_section-toggle" :aria-expanded="!collapsed.pages" @click="toggleSection('pages')">
            <ChevronRightIcon :size="12" class="text-sidebar_section-chevron" />
            <span class="text-sidebar_section-title">Seiten</span>
          </button>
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
        <TextTree
          v-show="!collapsed.pages"
          section="pages"
          :roots="store.plainRootPages"
          :active-id="store.currentPage?.ID ?? null"
          @navigate="sidebarOpen = false"
        />

        <button v-if="store.organization?.CanEdit" type="button" class="text-sidebar_link" @click="trashModal?.open()">
          <Trash2Icon :size="14" /> Papierkorb
        </button>
      </div>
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
        :initial-mode="newPageId === store.currentPage.ID || route.query.edit === '1' ? 'edit' : storedTextMode()"
        @create-child="(anchor) => createPage(anchor, store.currentPage.ID)"
        @import="id => importModal?.open(id)"
      />
      <div v-else-if="!store.loading && !store.organizations.length" class="text-main_info">
        <p>Keine deiner Organisationen nutzt das Text-Totem.</p>
      </div>
      <TextHome v-else @create="anchor => createPage(anchor, 0)" />
    </main>

    <ContextMenu ref="typeMenu" />
    <TextTrashModal ref="trashModal" />
    <TextImportModal ref="importModal" />
    <TextSearchModal ref="searchModal" />
  </div>
</template>

<script setup>
import { ref, watch, provide, onMounted, onBeforeUnmount } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { PlusIcon, Trash2Icon, PanelLeftIcon, SearchIcon, UploadIcon, HouseIcon, ChevronRightIcon } from '@lucide/vue'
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
import TextSearchModal from '@components/text/TextSearchModal.vue'
import TextHome from '@components/text/TextHome.vue'
import { storedTextMode } from '@utils/textEditor/textMode'

const route = useRoute()
const router = useRouter()
const store = useTextStore()
const pageHeaderStore = usePageHeaderStore()
pageHeaderStore.setHeader('Texte')

const typeMenu = ref(null)
const trashModal = ref(null)
const importModal = ref(null)
const searchModal = ref(null)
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
// Eingeklappte Abschnitte der Seitenleiste (pro Gerät gemerkt)
const SECTIONS_KEY = 'toteam_text_sections'
const collapsed = ref((() => {
  try { return JSON.parse(localStorage.getItem(SECTIONS_KEY) || '{}') } catch { return {} }
})())
function toggleSection(name) {
  collapsed.value = { ...collapsed.value, [name]: !collapsed.value[name] }
  localStorage.setItem(SECTIONS_KEY, JSON.stringify(collapsed.value))
}

async function createOfType(type, parentId) {
  const response = await store.createPage({ Type: type, ParentID: parentId || 0, Title: type === 'notebook' ? 'Neues Notizbuch' : 'Neue Seite' })
  if (!response.success) {
    alert('Fehler: ' + (response.error || 'Seite konnte nicht angelegt werden.'))
    return
  }
  newPageId.value = response.data.page.ID
  sidebarOpen.value = false
  router.push(`/text/${response.data.page.Hash}`)
}

function createNotebook() {
  createOfType('notebook', 0)
}

function createPage(anchor, parentId = 0) {
  // Notizbücher gibt es nur auf der obersten Ebene
  const types = PAGE_TYPES.filter(type => !parentId || type.key !== 'notebook')
  typeMenu.value?.open({ anchor }, types.map(type => ({
    label: type.label,
    icon: pageIcon(type.icon),
    onClick: () => createOfType(type.key, parentId),
  })))
}
provide('textCreatePage', createPage)

// Strg+K / ⌘K öffnet die Suche (wie in Notion & Co.)
function onKeydown(event) {
  if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
    event.preventDefault()
    searchModal.value?.open()
  }
}
window.addEventListener('keydown', onKeydown)
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown))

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
