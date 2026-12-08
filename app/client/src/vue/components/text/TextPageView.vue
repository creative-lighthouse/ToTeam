<template>
  <article class="text-page" :class="`text-page--${page.Type}`">
    <header class="text-page_header no-print">
      <nav v-if="page.Breadcrumbs?.length" class="text-page_breadcrumbs" aria-label="Pfad">
        <router-link v-for="crumb in page.Breadcrumbs" :key="crumb.ID" :to="`/text/${crumb.Hash}`" class="text-page_crumb">
          {{ crumb.Icon }} {{ crumb.Title }}
        </router-link>
      </nav>

      <div class="text-page_meta">
        <span v-if="page.Trashed" class="text-page_badge text-page_badge--danger">Im Papierkorb</span>
        <span v-if="page.VisibleForRoleIDs?.length || page.RestrictedByAncestor" class="text-page_badge" :title="visibilityTitle">
          <LockIcon :size="12" /> Eingeschränkt
        </span>
        <span class="text-page_edited">{{ editedText }}</span>
        <span v-if="page.CanEdit" class="text-page_save" :class="`text-page_save--${autosave.state.value}`">{{ saveLabel }}</span>
        <AppModalMenu label="Seitenaktionen" :items="menuItems" />
      </div>
    </header>

    <div v-if="autosave.conflict.value" class="text-page_conflict no-print" role="alert">
      <p><strong>{{ autosave.conflict.value.error }}</strong> Deine Änderungen sind noch nicht gespeichert.</p>
      <div class="text-page_conflict-actions">
        <AppButton size="small" variant="secondary" @click="takeTheirs">Ihre Fassung laden (meine verwerfen)</AppButton>
        <AppButton size="small" variant="danger" @click="autosave.overwrite()">Meine Fassung speichern</AppButton>
      </div>
    </div>
    <p v-if="autosave.state.value === 'error'" class="text-page_error no-print" role="alert">
      Speichern fehlgeschlagen: {{ autosave.error.value }}
      <button type="button" class="text-page_retry" @click="autosave.flush()">Erneut versuchen</button>
    </p>

    <div class="text-page_title-row">
      <button
        v-if="page.CanEdit"
        type="button"
        class="text-page_icon"
        title="Icon ändern"
        @click="iconPickerOpen = !iconPickerOpen"
      >{{ page.Icon || '📄' }}</button>
      <span v-else class="text-page_icon" aria-hidden="true">{{ page.Icon || '📄' }}</span>

      <input
        v-if="page.CanEdit"
        v-model="title"
        class="text-page_title text-page_title--input"
        aria-label="Titel"
        maxlength="255"
        @input="onTitleInput"
        @keydown.enter.prevent="$event.target.blur()"
      />
      <h1 v-else class="text-page_title">{{ page.Title }}</h1>
    </div>

    <div v-if="iconPickerOpen" class="text-page_icon-picker no-print">
      <button v-for="icon in ICONS" :key="icon" type="button" class="text-page_icon-option" @click="setIcon(icon)">{{ icon }}</button>
      <input
        class="text-page_icon-input"
        placeholder="Eigenes Emoji"
        maxlength="8"
        @keydown.enter.prevent="setIcon($event.target.value)"
      />
    </div>

    <component
      :is="typeComponent"
      ref="body"
      :page="page"
      @change="onContentChange"
      @before-mode-change="autosave.flush()"
    />

    <section v-if="page.Children?.length" class="text-page_children no-print">
      <h2 class="text-page_children-title">Unterseiten</h2>
      <ul class="text-page_children-list">
        <li v-for="child in page.Children" :key="child.ID">
          <router-link :to="`/text/${child.Hash}`" class="text-page_child">
            <span class="text-page_child-icon">{{ child.Icon || '📄' }}</span>
            <span>{{ child.Title }}</span>
          </router-link>
        </li>
      </ul>
    </section>

    <TextVisibilityModal ref="visibilityModal" />
    <TextVersionsModal ref="versionsModal" @restored="onRestored" />
  </article>
</template>

<script setup>
import { ref, computed, watch, onMounted } from 'vue'
import { useRouter, onBeforeRouteLeave, onBeforeRouteUpdate } from 'vue-router'
import { LockIcon } from '@lucide/vue'
import { useTextStore } from '@stores/text'
import { usePageAutosave } from '@utils/textEditor/usePageAutosave'
import AppButton from '@components/ui/AppButton.vue'
import AppModalMenu from '@components/ui/AppModalMenu.vue'
import TextVisibilityModal from '@components/text/TextVisibilityModal.vue'
import TextVersionsModal from '@components/text/TextVersionsModal.vue'
import TextDocumentPage from '@components/text/types/TextDocumentPage.vue'
import TextScriptPage from '@components/text/types/TextScriptPage.vue'
import TextProtocolPage from '@components/text/types/TextProtocolPage.vue'

const props = defineProps({
  page: { type: Object, required: true },
})
const emit = defineEmits(['create-child'])

// Seitentypen → Komponente (neue Typen hier und in TextPage::$page_types eintragen)
const TYPE_COMPONENTS = {
  document: TextDocumentPage,
  script: TextScriptPage,
  protocol: TextProtocolPage,
}

const ICONS = ['📄', '📘', '📝', '🎭', '🎬', '💡', '🔧', '⚡', '🎨', '📋', '📅', '✅', '📌', '🗂️', '🧭', '🎤', '🔦', '🏠', '👥', '💶']

const store = useTextStore()
const router = useRouter()
const body = ref(null)
const visibilityModal = ref(null)
const versionsModal = ref(null)
const iconPickerOpen = ref(false)
const title = ref(props.page.Title)

const typeComponent = computed(() => TYPE_COMPONENTS[props.page.Type] ?? TextDocumentPage)

const autosave = usePageAutosave(() => store.currentPage, {
  onRemoteChange: fresh => {
    title.value = fresh.Title
    body.value?.setContent(fresh.Content)
  },
})

watch(() => props.page.ID, () => {
  title.value = props.page.Title
})

onMounted(() => {
  if (props.page.CanEdit) autosave.startPolling()
})

function onContentChange(doc) {
  if (!props.page.CanEdit) return
  autosave.queue({ Content: doc })
}

function onTitleInput() {
  const value = title.value.trim()
  if (value) autosave.queue({ Title: value })
}

function setIcon(icon) {
  const value = (icon || '').trim()
  if (!value) return
  props.page.Icon = value
  iconPickerOpen.value = false
  autosave.queue({ Icon: value })
}

function takeTheirs() {
  autosave.takeTheirs()
}

function onRestored(restored) {
  Object.assign(props.page, restored)
  title.value = restored.Title
  body.value?.setContent(restored.Content)
}

const dateFormat = new Intl.DateTimeFormat('de-DE', { dateStyle: 'medium', timeStyle: 'short' })
const editedText = computed(() => {
  const when = props.page.LastEdited ? dateFormat.format(new Date(props.page.LastEdited.replace(' ', 'T'))) : ''
  const who = props.page.LastEditedBy?.Name
  return who ? `Zuletzt bearbeitet von ${who}, ${when}` : when ? `Zuletzt bearbeitet ${when}` : ''
})

const saveLabel = computed(() => ({
  idle: '',
  pending: 'Ungespeichert…',
  saving: 'Speichert…',
  saved: 'Gespeichert',
  error: 'Nicht gespeichert',
  conflict: 'Konflikt',
}[autosave.state.value]))

const visibilityTitle = computed(() => {
  const names = store.roles.filter(r => props.page.VisibleForRoleIDs?.includes(r.ID)).map(r => r.Title)
  return names.length ? `Sichtbar für: ${names.join(', ')}` : 'Eine übergeordnete Seite ist eingeschränkt'
})

const menuItems = computed(() => [
  props.page.CanEdit && { label: 'Unterseite anlegen', onClick: () => emit('create-child', props.page.ID) },
  props.page.CanEdit && { label: 'Sichtbarkeit…', onClick: () => visibilityModal.value?.open(props.page) },
  { label: 'Versionen…', onClick: () => versionsModal.value?.open(props.page) },
  { label: 'Drucken', onClick: () => window.print() },
  props.page.CanDelete && { label: 'In den Papierkorb', onClick: trash, danger: true },
])

async function trash() {
  const count = store.descendantIds(props.page.ID).size
  const extra = count ? ` samt ${count} Unterseite${count === 1 ? '' : 'n'}` : ''
  if (!confirm(`„${props.page.Title}“${extra} in den Papierkorb verschieben?`)) return
  await autosave.flush()
  const parent = props.page.Breadcrumbs?.at(-1)
  const response = await store.trashPage(props.page.ID)
  if (!response.success) {
    alert('Fehler: ' + (response.error || 'Seite konnte nicht gelöscht werden.'))
    return
  }
  router.push(parent ? `/text/${parent.Hash}` : '/text')
}

// Vor dem Verlassen ungespeicherte Änderungen sichern
onBeforeRouteLeave(() => autosave.flush())
onBeforeRouteUpdate(() => autosave.flush())

defineExpose({ flush: () => autosave.flush() })
</script>
