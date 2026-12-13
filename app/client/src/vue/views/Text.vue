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
        <div v-if="store.notebooks.length || canCreate('notebook')" class="text-sidebar_section">
          <button type="button" class="text-sidebar_section-toggle" :aria-expanded="!collapsed.notebooks" @click="toggleSection('notebooks')">
            <ChevronRightIcon :size="12" class="text-sidebar_section-chevron" />
            <span class="text-sidebar_section-title">Notizbücher</span>
          </button>
          <span v-if="canCreate('notebook')" class="text-sidebar_section-actions">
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

        <!-- Archiv und Papierkorb: eigener Block unter dem Seitenbaum -->
        <div class="text-sidebar_links">
          <!-- Geschlossene Notizbücher: Liste im Hauptbereich -->
          <router-link
            v-if="store.organization"
            :to="{ path: '/text', query: { view: 'archive' } }"
            class="text-sidebar_link"
            :class="{ 'is-active': showArchive }"
            @click="sidebarOpen = false"
          >
            <ArchiveIcon :size="14" /> Archiv
          </router-link>
          <button v-if="store.organization?.CanEdit" type="button" class="text-sidebar_link" @click="trashModal?.open()">
            <Trash2Icon :size="14" /> Papierkorb
          </button>
        </div>
      </div>
    </aside>

    <button type="button" class="text-sidebar-toggle no-print" @click="sidebarOpen = !sidebarOpen">
      <PanelLeftIcon :size="16" /> Seiten
    </button>

    <main class="text-main">
      <!-- Beim Laden bleibt die Kopfzeile stehen: Pfad und Titel kommen schon aus dem Baum -->
      <article v-if="pageLoading" class="text-page text-page--loading" aria-busy="true">
        <header class="text-page_bar no-print">
          <nav class="text-page_breadcrumbs" aria-label="Pfad">
            <span v-for="crumb in loadingCrumbs.slice(0, -1)" :key="crumb.ID" class="text-page_crumb">
              <TextPageIcon :icon="crumb.Icon" :type="crumb.Type" :size="13" />
              <span>{{ crumb.Title }}</span>
            </span>
            <!-- Gleicher Aufbau wie in TextPageView (Icon/Titel als Schaltflächen), damit nichts springt -->
            <span v-if="loadingCrumbs.length" class="text-page_crumb text-page_crumb--current">
              <span class="text-page_crumb-btn is-static">
                <TextPageIcon :icon="loadingCrumbs.at(-1).Icon" :type="loadingCrumbs.at(-1).Type" :size="13" />
              </span>
              <span class="text-page_crumb-btn text-page_crumb-title is-static"><span>{{ loadingCrumbs.at(-1).Title }}</span></span>
            </span>
          </nav>
        </header>
        <p class="text-page_loading">Lade Seite…</p>
      </article>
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
      <TextArchive v-else-if="showArchive" />
      <TextHome v-else @create="anchor => createPage(anchor, 0)" />
    </main>

    <ContextMenu ref="typeMenu" />
    <TextTrashModal ref="trashModal" />
    <TextImportModal ref="importModal" />
    <TextSearchModal ref="searchModal" />
  </div>
</template>

<script setup>
import { ref, computed, watch, provide, onMounted, onBeforeUnmount } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ArchiveIcon, PlusIcon, Trash2Icon, PanelLeftIcon, SearchIcon, UploadIcon, HouseIcon, ChevronRightIcon } from '@lucide/vue'
import { useTextStore } from '@stores/text'
import { usePageHeaderStore } from '@stores/pageHeader'
import { pageIcon } from '@utils/textIcons'
import { toast } from '@utils/toast'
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
import TextArchive from '@components/text/TextArchive.vue'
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
// Pfad der Seite, die gerade lädt — aus dem Baum, damit die Kopfzeile sofort steht
const loadingCrumbs = computed(() => {
  const entry = store.pages.find(p => p.Hash === route.params.hash)
  if (!entry) return []
  return [...store.ancestorIds(entry.ID).map(id => store.byId.get(id)).filter(Boolean), entry]
})
const showArchive = computed(() => !route.params.hash && route.query.view === 'archive')

/** Darf man Seiten dieses Typs in der gewählten Organisation anlegen? */
function canCreate(type) {
  return !!store.types.find(t => t.Key === type)?.CanCreate
}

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

// Titel neuer Seiten je Typ
const NEW_TITLES = { notebook: 'Neues Notizbuch', siteplan: 'Neuer Lageplan', board: 'Neues Board', seating: 'Neuer Sitzplan' }

async function createOfType(type, parentId) {
  const response = await store.createPage({ Type: type, ParentID: parentId || 0, Title: NEW_TITLES[type] || 'Neue Seite' })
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
  // Nur Typen, die man anlegen darf; Notizbücher nur auf der obersten Ebene
  const items = store.types
    .filter(type => type.CanCreate && (!parentId || type.Key !== 'notebook'))
    .map(type => ({
      label: type.Label,
      icon: pageIcon(type.Icon, type.Key),
      onClick: () => createOfType(type.Key, parentId),
    }))
  if (!items.length) {
    toast.info('Keine Berechtigung', { text: 'Du darfst hier keine Seiten anlegen.' })
    return
  }
  typeMenu.value?.open({ anchor }, items)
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
