<template>
  <div class="section section--TextPage">
    <div class="section_content text-layout" :class="{ 'text-layout--sidebar-open': sidebarOpen }">
      <aside class="text-sidebar no-print">
        <div class="text-sidebar_head">
          <select
            v-if="store.organizations.length > 1"
            class="text-sidebar_org input"
            :value="store.organizationId"
            aria-label="Organisation"
            @change="switchOrganization(Number($event.target.value))"
          >
            <option v-for="org in store.organizations" :key="org.ID" :value="org.ID">{{ org.Title }}</option>
          </select>
          <p v-else-if="store.organization" class="text-sidebar_org-title">{{ store.organization.Title }}</p>

          <input
            v-model="query"
            type="search"
            class="text-sidebar_search input"
            placeholder="Seiten durchsuchen…"
            aria-label="Seiten durchsuchen"
          />
        </div>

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
            <span class="text-sidebar_result-title">{{ result.Icon }} {{ result.Title }}</span>
            <span v-if="result.Path" class="text-sidebar_result-path">{{ result.Path }}</span>
            <span v-if="result.Snippet" class="text-sidebar_result-snippet">{{ result.Snippet }}</span>
          </router-link>
        </div>

        <TextTree v-else :active-id="store.currentPage?.ID ?? null" @create="openCreate" @navigate="sidebarOpen = false" />

        <div v-if="store.organization?.CanEdit" class="text-sidebar_foot">
          <AppButton size="small" @click="openCreate(0)"><PlusIcon :size="14" /> Neue Seite</AppButton>
          <AppButton size="small" variant="secondary" @click="trashModal?.open()"><Trash2Icon :size="14" /> Papierkorb</AppButton>
        </div>
      </aside>

      <button type="button" class="text-layout_sidebar-toggle no-print" @click="sidebarOpen = !sidebarOpen">
        <PanelLeftIcon :size="16" /> Seiten
      </button>

      <main class="text-main">
        <div v-if="pageLoading" class="section_infobox"><p>Lade Seite…</p></div>
        <div v-else-if="pageError" class="section_infobox"><p>{{ pageError }}</p></div>
        <TextPageView v-else-if="store.currentPage" :key="store.currentPage.ID" :page="store.currentPage" @create-child="openCreate" />
        <div v-else-if="!store.loading && !store.organizations.length" class="section_infobox">
          <p>Keine deiner Organisationen nutzt das Text-Totem.</p>
        </div>
        <div v-else class="text-welcome">
          <h1 class="hl2">Texte {{ store.organization ? `– ${store.organization.Title}` : '' }}</h1>
          <p>Wissen, Anleitungen, Skripte und Protokolle eurer Organisation an einem Ort. Seiten lassen sich beliebig verschachteln.</p>
          <ul v-if="store.rootPages.length" class="text-page_children-list">
            <li v-for="page in store.rootPages" :key="page.ID">
              <router-link :to="`/text/${page.Hash}`" class="text-page_child">
                <span class="text-page_child-icon">{{ page.Icon || '📄' }}</span>
                <span>{{ page.Title }}</span>
              </router-link>
            </li>
          </ul>
          <AppButton v-if="store.organization?.CanEdit" @click="openCreate(0)">Erste Seite anlegen</AppButton>
        </div>
      </main>
    </div>

    <TextPageCreateModal ref="createModal" @created="page => router.push(`/text/${page.Hash}`)" />
    <TextTrashModal ref="trashModal" />
  </div>
</template>

<script setup>
import { ref, watch, onMounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { PlusIcon, Trash2Icon, PanelLeftIcon } from '@lucide/vue'
import { useTextStore } from '@stores/text'
import { usePageHeaderStore } from '@stores/pageHeader'
import AppButton from '@components/ui/AppButton.vue'
import TextTree from '@components/text/TextTree.vue'
import TextPageView from '@components/text/TextPageView.vue'
import TextPageCreateModal from '@components/text/TextPageCreateModal.vue'
import TextTrashModal from '@components/text/TextTrashModal.vue'

const route = useRoute()
const router = useRouter()
const store = useTextStore()
const pageHeaderStore = usePageHeaderStore()
pageHeaderStore.setHeader('Texte')

const createModal = ref(null)
const trashModal = ref(null)
const sidebarOpen = ref(false)
const pageLoading = ref(false)
const pageError = ref(null)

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

function openCreate(parentId = 0) {
  createModal.value?.open({ parentId })
}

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
