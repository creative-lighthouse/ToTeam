<template>
  <div
    class="section section--TextPage"
    :class="{ 'text-layout--sidebar-open': sidebarOpen, 'text-layout--sidebar-dragging': swipeX !== null }"
    :style="swipeX ? { '--TextSidebarDrag': swipeX + 'px' } : null"
  >
    <aside
      id="text-sidebar"
      class="text-sidebar no-print"
      aria-label="Seiten"
      @keydown.esc="closeSidebar"
      @touchstart.passive="onSwipeStart"
      @touchmove="onSwipeMove"
      @touchend="onSwipeEnd"
      @touchcancel="onSwipeEnd"
    >
      <!-- Handy: derselbe Knopf an derselben Stelle wie außen, fährt die Leiste wieder ein -->
      <div class="text-sidebar_drawer-head">
        <button type="button" class="text-sidebar-toggle is-open" aria-controls="text-sidebar" aria-expanded="true" @click="closeSidebar">
          <PanelLeftCloseIcon :size="16" /> Seiten
        </button>
      </div>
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
        <router-link to="/notes" class="text-sidebar_home" :class="{ 'is-active': !route.params.hash }" @click="sidebarOpen = false">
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
        <!-- Notizbücher: auf oberster Ebene stehen nur Notizbücher, alle Seiten gehören in eins.
             Ältere Seiten ohne Notizbuch zeigt der Baum unter "Legacy" ganz oben. -->
        <div class="text-sidebar_section">
          <span class="text-sidebar_section-heading">
            <span class="text-sidebar_section-title">Notizbücher</span>
          </span>
          <span v-if="store.organization?.CanEdit" class="text-sidebar_section-actions">
            <button
              v-if="canCreate('notebook')"
              type="button"
              class="text-sidebar_section-add"
              aria-label="Importieren"
              title="Importieren in ein neues Notizbuch (CSV, Markdown, Docmost, Notion, JSON)"
              @click="importModal?.open(0)"
            ><UploadIcon :size="14" /></button>
            <button
              v-if="canCreate('notebook')"
              type="button"
              class="text-sidebar_section-add"
              aria-label="Neues Notizbuch"
              title="Neues Notizbuch"
              @click="createNotebook"
            ><PlusIcon :size="14" /></button>
          </span>
        </div>
        <TextTree
          section="notebooks"
          :roots="store.treeRoots"
          empty-text="Noch keine Notizbücher."
          :active-id="store.currentPage?.ID ?? null"
          @navigate="sidebarOpen = false"
        />

        <!-- Archiv und Papierkorb: eigener Block unter dem Seitenbaum -->
        <div class="text-sidebar_links">
          <!-- Geschlossene Notizbücher: Liste im Hauptbereich -->
          <router-link
            v-if="store.organization"
            :to="{ path: '/notes', query: { view: 'archive' } }"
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

    <div class="text-sidebar-backdrop no-print" aria-hidden="true" @click="closeSidebar" />

    <!-- Ohne Kopfzeile einer Seite (Startseite, Archiv, Fehler) steht der Knopf für sich -->
    <button
      v-if="!hasPageBar"
      type="button"
      class="text-sidebar-toggle no-print"
      aria-controls="text-sidebar"
      :aria-expanded="sidebarOpen"
      @click="toggleSidebar"
    >
      <PanelLeftIcon :size="16" /> Seiten
    </button>

    <main class="text-main">
      <!-- Beim Laden bleibt die Kopfzeile stehen: Pfad und Titel kommen schon aus dem Baum -->
      <article v-if="pageLoading" class="text-page text-page--loading" aria-busy="true">
        <header class="text-page_bar no-print">
          <button
          type="button"
          class="text-sidebar-toggle text-sidebar-toggle--bar"
          aria-controls="text-sidebar"
          :aria-expanded="sidebarOpen"
          @click="toggleSidebar"
        ><PanelLeftIcon :size="16" /> Seiten</button>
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
        <AppState kind="loading">Lade Seite…</AppState>
      </article>
      <div v-else-if="pageError" class="text-main_info"><p>{{ pageError }}</p></div>
      <TextPageView
        v-else-if="store.currentPage"
        :key="store.currentPage.ID"
        :page="store.currentPage"
        :initial-mode="newPageId === store.currentPage.ID || route.query.edit === '1' ? 'edit' : storedTextMode()"
        @create-child="(anchor) => createPage(anchor, store.currentPage.ID)"
        @import="id => importModal?.open(id)"
      >
        <!-- Handy: in der mitlaufenden Kopfzeile, so ist die Seitenleiste auch weiter unten erreichbar -->
        <template #bar-start>
          <button
            type="button"
            class="text-sidebar-toggle text-sidebar-toggle--bar"
            aria-controls="text-sidebar"
            :aria-expanded="sidebarOpen"
            @click="toggleSidebar"
          ><PanelLeftIcon :size="16" /> Seiten</button>
        </template>
      </TextPageView>
      <div v-else-if="!store.loading && !store.organizations.length" class="text-main_info">
        <p>Keine deiner Organisationen nutzt das Notizen-Totem.</p>
      </div>
      <TextArchive v-else-if="showArchive" />
      <TextHome v-else @create="anchor => createPage(anchor, 0)" />
    </main>

    <ContextMenu ref="typeMenu" />
    <TextTreeContextMenu ref="treeMenu" />
    <TextTrashModal ref="trashModal" />
    <TextImportModal ref="importModal" />
    <TextSearchModal ref="searchModal" />
  </div>
</template>

<script setup>
import { ref, computed, watch, provide, onMounted, onBeforeUnmount } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ArchiveIcon, PlusIcon, Trash2Icon, PanelLeftIcon, PanelLeftCloseIcon, SearchIcon, UploadIcon, HouseIcon, ChevronRightIcon } from '@lucide/vue'
import { useTextStore } from '@stores/text'
import { usePageHeaderStore } from '@stores/pageHeader'
import { pageIcon } from '@utils/textIcons'
import { toast } from '@utils/toast'
import AppButton from '@components/ui/AppButton.vue'
import ContextMenu from '@components/ui/ContextMenu.vue'
import TextTree from '@components/text/TextTree.vue'
import TextTreeContextMenu from '@components/text/TextTreeContextMenu.vue'
import TextOrgSwitcher from '@components/text/TextOrgSwitcher.vue'
import TextPageIcon from '@components/text/TextPageIcon.vue'
import TextPageView from '@components/text/TextPageView.vue'
import TextTrashModal from '@components/text/TextTrashModal.vue'
import TextImportModal from '@components/text/TextImportModal.vue'
import TextSearchModal from '@components/text/TextSearchModal.vue'
import TextHome from '@components/text/TextHome.vue'
import TextArchive from '@components/text/TextArchive.vue'
import { storedTextMode } from '@utils/textEditor/textMode'
import AppState from '@components/ui/AppState.vue'

const route = useRoute()
const router = useRouter()
const store = useTextStore()
const pageHeaderStore = usePageHeaderStore()
pageHeaderStore.setHeader('Notizen')

const typeMenu = ref(null)
const treeMenu = ref(null)
const trashModal = ref(null)
const importModal = ref(null)
const searchModal = ref(null)
const sidebarOpen = ref(false)
// Hat der Hauptbereich gerade die Kopfzeile einer Seite? Dann sitzt der Seiten-Knopf darin.
const hasPageBar = computed(() => pageLoading.value || (!pageError.value && !!store.currentPage))

// Handy: Seitenleiste als Schublade von links
function toggleSidebar() {
  if (sidebarOpen.value) closeSidebar()
  else {
    sidebarOpen.value = true
    // Fokus in die Leiste, damit Tastatur und Screenreader dort weitermachen
    setTimeout(() => document.querySelector('#text-sidebar .text-sidebar-toggle')?.focus(), 0)
  }
}
function closeSidebar() {
  if (!sidebarOpen.value) return
  const hadFocus = document.getElementById('text-sidebar')?.contains(document.activeElement)
  sidebarOpen.value = false
  if (hadFocus) document.querySelector('.section--TextPage > .text-sidebar-toggle, .text-main .text-sidebar-toggle--bar')?.focus()
}

// Nach links wischen schiebt die offene Leiste mit dem Finger hinaus
const swipeX = ref(null)
let swipeStart = null
function onSwipeStart(event) {
  if (!sidebarOpen.value || event.touches.length !== 1) return
  const touch = event.touches[0]
  swipeStart = { x: touch.clientX, y: touch.clientY, horizontal: null }
}
function onSwipeMove(event) {
  if (!swipeStart) return
  const touch = event.touches[0]
  const dx = touch.clientX - swipeStart.x
  const dy = touch.clientY - swipeStart.y
  if (swipeStart.horizontal === null) {
    if (Math.abs(dx) < 10 && Math.abs(dy) < 10) return
    // Senkrecht = normal scrollen, dann für diese Berührung nicht mehr eingreifen
    swipeStart.horizontal = Math.abs(dx) > Math.abs(dy) && dx < 0
    if (!swipeStart.horizontal) { swipeStart = null; return }
  }
  event.preventDefault()
  swipeX.value = Math.min(0, dx)
}
function onSwipeEnd() {
  if (swipeX.value !== null && swipeX.value < -70) closeSidebar()
  swipeX.value = null
  swipeStart = null
}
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
    pageHeaderStore.setTitle('Notizen')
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
    router.push('/notes')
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
const NEW_TITLES = { notebook: 'Neues Notizbuch', board: 'Neues Board', seating: 'Neuer Sitzplan' }

async function createOfType(type, parentId) {
  const response = await store.createPage({ Type: type, ParentID: parentId || 0, Title: NEW_TITLES[type] || 'Neue Seite' })
  if (!response.success) {
    toast.error('Fehler', { text: (response.error || 'Seite konnte nicht angelegt werden.') })
    return
  }
  newPageId.value = response.data.page.ID
  sidebarOpen.value = false
  router.push(`/notes/${response.data.page.Hash}`)
}

function createNotebook() {
  createOfType('notebook', 0)
}

function createPage(anchor, parentId = 0) {
  // Auf oberster Ebene gibt es nur Notizbücher — dann gleich eins anlegen
  if (!parentId) {
    if (canCreate('notebook')) createNotebook()
    else toast.info('Keine Berechtigung', { text: 'Du darfst keine Notizbücher anlegen.' })
    return
  }
  // Nur Typen, die man anlegen darf; Notizbücher nur auf der obersten Ebene
  const items = store.types
    .filter(type => type.CanCreate && type.Key !== 'notebook')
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
// Rechtsklick/langes Drücken auf eine Zeile im Baum
provide('textTreeMenu', (page, position) => treeMenu.value?.open(page, position))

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
