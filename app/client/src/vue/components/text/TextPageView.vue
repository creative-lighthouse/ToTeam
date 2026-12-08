<template>
  <article class="text-page" :class="`text-page--${page.Type}`">
    <!-- Kopfzeile: bleibt beim Scrollen oben stehen -->
    <header class="text-page_bar no-print">
      <nav class="text-page_breadcrumbs" aria-label="Pfad">
        <router-link v-for="crumb in page.Breadcrumbs" :key="crumb.ID" :to="`/text/${crumb.Hash}`" class="text-page_crumb">
          <TextPageIcon :icon="crumb.Icon" :size="13" />
          <span>{{ crumb.Title }}</span>
        </router-link>
        <span class="text-page_crumb text-page_crumb--current">
          <TextPageIcon :icon="page.Icon" :type="page.Type" :size="13" />
          <span>{{ page.Title }}</span>
        </span>
        <!-- Persönlicher Favorit (Abschnitt "Favoriten" in der Seitenleiste) -->
        <button
          v-if="!page.Trashed"
          type="button"
          class="text-page_star"
          :class="{ 'is-active': page.IsFavorite }"
          :aria-pressed="!!page.IsFavorite"
          :title="page.IsFavorite ? 'Aus den Favoriten entfernen' : 'Zu den Favoriten'"
          :aria-label="page.IsFavorite ? 'Aus den Favoriten entfernen' : 'Zu den Favoriten'"
          @click="toggleFavorite"
        ><StarIcon :size="15" /></button>
      </nav>

      <div class="text-page_bar-actions">
        <span v-if="page.Trashed" class="text-page_badge text-page_badge--danger">Im Papierkorb</span>
        <span v-if="page.VisibleForRoleIDs?.length || page.RestrictedByAncestor" class="text-page_badge" :title="visibilityTitle">
          <LockIcon :size="12" /> Eingeschränkt
        </span>
        <span v-if="page.CanEdit && saveLabel" class="text-page_save" :class="`text-page_save--${saveState}`">{{ saveLabel }}</span>
        <TextPresence :users="collab.users.value" />
        <TextModeToggle v-model="mode" :modes="modes" />
        <button
          v-if="page.ExportFormats?.length"
          type="button"
          class="text-page_bar-btn"
          title="Exportieren"
          aria-label="Exportieren"
          @click="openExport($event.currentTarget)"
        ><DownloadIcon :size="17" /></button>
        <button
          v-if="page.CanEdit"
          type="button"
          class="text-page_bar-btn"
          title="Importieren (als Unterseiten)"
          aria-label="Importieren"
          @click="$emit('import', page.ID)"
        ><UploadIcon :size="17" /></button>
        <AppModalMenu label="Seitenaktionen" :items="menuItems" />
        <ContextMenu ref="exportMenu" />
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

    <div class="text-page_head">
      <div class="text-page_title-row">
        <button
          v-if="page.CanEdit"
          type="button"
          class="text-page_icon"
          title="Icon ändern"
          :aria-expanded="iconPickerOpen"
          @click="iconPickerOpen = !iconPickerOpen"
        ><TextPageIcon :icon="page.Icon" :type="page.Type" :size="30" /></button>
        <span v-else class="text-page_icon"><TextPageIcon :icon="page.Icon" :type="page.Type" :size="30" /></span>

        <input
          v-if="renaming"
          ref="titleInput"
          v-model="title"
          class="text-page_title text-page_title--input"
          aria-label="Titel"
          maxlength="255"
          @input="onTitleInput"
          @blur="renaming = false"
          @keydown.enter.prevent="$event.target.blur()"
          @keydown.esc.prevent="$event.target.blur()"
        />
        <h1
          v-else
          class="text-page_title"
          :class="{ 'text-page_title--editable': page.CanEdit }"
          :title="page.CanEdit ? 'Klicken zum Umbenennen' : undefined"
          @click="startRename"
        >{{ title }}</h1>
      </div>

      <div v-if="iconPickerOpen" class="text-page_icon-picker no-print" role="listbox" aria-label="Icon auswählen">
        <button
          v-for="(component, key) in PAGE_ICONS"
          :key="key"
          type="button"
          role="option"
          class="text-page_icon-option"
          :class="{ 'text-page_icon-option--active': key === page.Icon }"
          :aria-selected="key === page.Icon"
          :title="key"
          @click="setIcon(key)"
        ><component :is="component" :size="18" /></button>
      </div>

      <p class="text-page_edited">{{ editedText }}</p>
    </div>

    <component
      :is="typeComponent"
      :key="page.Type"
      ref="body"
      :page="page"
      :mode="mode"
      :collab="collabContext"
      @change="onContentChange"
    />

    <section v-if="page.Children?.length" class="text-page_children no-print">
      <h2 class="text-page_children-title">{{ page.Type === 'notebook' ? 'Seiten in diesem Notizbuch' : 'Unterseiten' }}</h2>
      <ul class="text-page_children-list">
        <li v-for="child in page.Children" :key="child.ID">
          <router-link :to="`/text/${child.Hash}`" class="text-page_child">
            <TextPageIcon :icon="child.Icon" :type="child.Type" :size="18" />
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
import { ref, computed, watch, nextTick, onMounted } from 'vue'
import { useRouter, onBeforeRouteLeave, onBeforeRouteUpdate } from 'vue-router'
import { StarIcon, LockIcon, EyeIcon, PencilIcon, CrosshairIcon, GraduationCapIcon, UsersIcon, DownloadIcon, UploadIcon, FileTextIcon, FileDownIcon, FileJsonIcon, SheetIcon, FileCodeIcon } from '@lucide/vue'
import { apiDownload } from '@utils/api'
import ContextMenu from '@components/ui/ContextMenu.vue'
import { useTextStore } from '@stores/text'
import { usePageHeaderStore } from '@stores/pageHeader'
import { usePageAutosave } from '@utils/textEditor/usePageAutosave'
import { PAGE_ICONS } from '@utils/textIcons'
import AppButton from '@components/ui/AppButton.vue'
import AppModalMenu from '@components/ui/AppModalMenu.vue'
import TextPageIcon from '@components/text/TextPageIcon.vue'
import TextModeToggle from '@components/text/TextModeToggle.vue'
import TextPresence from '@components/text/TextPresence.vue'
import { useTextCollab } from '@utils/textEditor/useTextCollab'
import TextVisibilityModal from '@components/text/TextVisibilityModal.vue'
import TextVersionsModal from '@components/text/TextVersionsModal.vue'
import TextDocumentPage from '@components/text/types/TextDocumentPage.vue'
import TextScriptPage from '@components/text/types/TextScriptPage.vue'
import TextSheetPage from '@components/text/types/TextSheetPage.vue'
import TextNotebookPage from '@components/text/types/TextNotebookPage.vue'

const props = defineProps({
  page: { type: Object, required: true },
  // 'view' (Standard) oder 'edit' (frisch angelegte Seite)
  initialMode: { type: String, default: 'view' },
})
const emit = defineEmits(['create-child', 'import'])

// Seitentypen → Komponente (neue Typen hier und in TextPage::$page_types eintragen)
const TYPE_COMPONENTS = {
  document: TextDocumentPage,
  script: TextScriptPage,
  sheet: TextSheetPage,
  notebook: TextNotebookPage,
}

const store = useTextStore()
const pageHeaderStore = usePageHeaderStore()
const router = useRouter()
const body = ref(null)
const visibilityModal = ref(null)
const versionsModal = ref(null)
const titleInput = ref(null)
const iconPickerOpen = ref(false)
const renaming = ref(false)
const title = ref(props.page.Title)
const mode = ref(props.page.CanEdit ? props.initialMode : 'view')

const typeComponent = computed(() => TYPE_COMPONENTS[props.page.Type] ?? TextDocumentPage)

// Alle Seitentypen: Ansicht/Bearbeiten; Skripte zusätzlich Fokus, Lernen, Rollen
const modes = computed(() => [
  { key: 'view', label: 'Ansicht', icon: EyeIcon },
  props.page.CanEdit && { key: 'edit', label: 'Bearbeiten', icon: PencilIcon },
  props.page.Type === 'script' && { key: 'focus', label: 'Fokus', icon: CrosshairIcon },
  props.page.Type === 'script' && { key: 'learn', label: 'Lernen', icon: GraduationCapIcon },
  props.page.Type === 'script' && props.page.TypeData?.CanManageRoles && { key: 'roles', label: 'Rollen', icon: UsersIcon },
].filter(Boolean))

// Echtzeit (Hocuspocus): Inhalt live über Yjs, Anwesenheit für alle Seitentypen
const collab = useTextCollab(() => props.page.Collab, () => mode.value)
const collabContext = computed(() => (collab.live.value && collab.ydoc.value
  ? { ydoc: collab.ydoc.value, provider: collab.provider.value, user: props.page.Collab.user, generation: collab.generation.value }
  : null))

const autosave = usePageAutosave(() => store.currentPage, {
  onRemoteChange: fresh => {
    title.value = fresh.Title
    if (!collab.live.value) body.value?.setContent(fresh.Content)
  },
  // Live: der Inhalt läuft über Yjs — Titel/Icon ohne Versionsprüfung speichern
  checkVersion: () => !collab.live.value,
})

// Beim Verlassen des Bearbeiten-Modus sofort speichern
watch(mode, (next, previous) => {
  if (previous === 'edit' && next !== 'edit') autosave.flush()
})

onMounted(() => {
  // Live gibt es keine Konflikte beim Inhalt — dann nicht nach fremden Speicherständen fragen
  if (props.page.CanEdit && !collab.live.value) autosave.startPolling()
})

function onContentChange(doc) {
  if (!props.page.CanEdit || collab.live.value) return
  autosave.queue({ Content: doc })
}

async function startRename() {
  if (!props.page.CanEdit || props.page.Trashed) return
  renaming.value = true
  await nextTick()
  titleInput.value?.focus()
  titleInput.value?.select()
}

function onTitleInput() {
  const value = title.value.trim()
  if (!value) return
  props.page.Title = value
  store.byId.get(props.page.ID) && (store.byId.get(props.page.ID).Title = value)
  pageHeaderStore.setTitle(value)
  autosave.queue({ Title: value })
}

function setIcon(key) {
  props.page.Icon = key
  const entry = store.byId.get(props.page.ID)
  if (entry) entry.Icon = key
  iconPickerOpen.value = false
  autosave.queue({ Icon: key })
}

async function toggleFavorite() {
  const response = await store.toggleFavorite(props.page.ID, !props.page.IsFavorite)
  if (!response.success) alert('Fehler: ' + (response.error || 'Favorit konnte nicht gespeichert werden.'))
}

function takeTheirs() {
  autosave.takeTheirs()
}

function onRestored(restored) {
  Object.assign(props.page, restored)
  title.value = restored.Title
  // Live kommt der wiederhergestellte Stand über Hocuspocus (Reset → frisches Y.Doc)
  if (!collab.live.value) body.value?.setContent(restored.Content)
}

const dateFormat = new Intl.DateTimeFormat('de-DE', { dateStyle: 'medium', timeStyle: 'short' })
const editedText = computed(() => {
  const when = props.page.LastEdited ? dateFormat.format(new Date(props.page.LastEdited.replace(' ', 'T'))) : ''
  const who = props.page.LastEditedBy?.Name
  return who ? `Zuletzt bearbeitet von ${who}, ${when}` : when ? `Zuletzt bearbeitet ${when}` : ''
})

// Live: Verbindungsstatus statt Speicherstand (Titel/Icon speichern trotzdem per REST)
const saveState = computed(() => {
  if (!collab.live.value || ['pending', 'saving', 'error'].includes(autosave.state.value)) return autosave.state.value
  return { connected: collab.synced.value ? 'live' : 'connecting', connecting: 'connecting', disconnected: 'offline', denied: 'error' }[collab.status.value] || 'connecting'
})

const saveLabel = computed(() => ({
  idle: '',
  pending: 'Ungespeichert…',
  saving: 'Speichert…',
  saved: 'Gespeichert',
  error: collab.status.value === 'denied' ? 'Kein Zugriff' : 'Nicht gespeichert',
  conflict: 'Konflikt',
  live: 'Live',
  connecting: 'Verbinde…',
  offline: 'Offline – wird nachgeholt',
}[saveState.value]))

const visibilityTitle = computed(() => {
  const names = store.roles.filter(r => props.page.VisibleForRoleIDs?.includes(r.ID)).map(r => r.Title)
  return names.length ? `Sichtbar für: ${names.join(', ')}` : 'Eine übergeordnete Seite ist eingeschränkt'
})

const menuButtonAnchor = () => document.querySelector('.text-page_bar .app-modal-menu')

const menuItems = computed(() => [
  props.page.CanEdit && { label: 'Unterseite anlegen', onClick: () => emit('create-child', menuButtonAnchor()) },
  props.page.CanEdit && { label: 'Sichtbarkeit…', onClick: () => visibilityModal.value?.open(props.page) },
  props.page.CanEdit && props.page.Type === 'document' && { label: 'In Skript umwandeln', onClick: () => convert('script') },
  props.page.CanEdit && props.page.Type === 'document' && !props.page.ParentID && { label: 'In Notizbuch umwandeln', onClick: () => convert('notebook') },
  props.page.CanEdit && ['script', 'notebook'].includes(props.page.Type) && { label: 'In Dokument umwandeln', onClick: () => convert('document') },
  { label: 'Versionen…', onClick: () => versionsModal.value?.open(props.page) },
  { label: 'Drucken', onClick: () => window.print() },
  props.page.CanDelete && { label: 'In den Papierkorb', onClick: trash, danger: true },
])

// Was beim Umwandeln verloren geht (Hinweis in der Rückfrage)
function convertLoss(type) {
  if (type === 'script') return 'Eine Termin-Verknüpfung samt Datum und Anwesenheit geht dabei verloren.'
  if (type === 'notebook') return 'Eine Termin-Verknüpfung samt Datum und Anwesenheit geht dabei verloren. Die Unterseiten stehen danach im Notizbuch.'
  return props.page.Type === 'notebook'
    ? 'Die Event-Zuordnungen des Notizbuchs gehen dabei verloren; die Seiten bleiben als Unterseiten erhalten.'
    : 'Rollen, Rollenverteilung (Besetzungen), Event-Verknüpfungen, Rollen-Angaben an den Absätzen und Charakter-Markierungen auf Fotos gehen dabei verloren.'
}

async function convert(type) {
  const label = { script: 'Skript', notebook: 'Notizbuch', document: 'Dokument' }[type]
  if (!confirm(`„${props.page.Title}“ in ein ${label} umwandeln?\n\n${convertLoss(type)} Der Text bleibt erhalten, der alte Stand auch unter „Versionen“.`)) return
  await autosave.flush()
  const response = await store.convertPage(props.page.ID, type)
  if (!response.success) {
    alert('Fehler: ' + (response.error || 'Umwandeln fehlgeschlagen.'))
    return
  }
  mode.value = 'view'
}

// ── Export ──────────────────────────────────────────────────────────
const exportMenu = ref(null)
const EXPORT_LABELS = {
  pdf: { label: 'PDF', icon: FileDownIcon, ext: 'pdf' },
  md: { label: 'Markdown', icon: FileTextIcon, ext: 'md' },
  json: { label: 'JSON', icon: FileJsonIcon, ext: 'json' },
  csv: { label: 'CSV', icon: FileCodeIcon, ext: 'csv' },
  xlsx: { label: 'Excel (XLSX)', icon: SheetIcon, ext: 'xlsx' },
}

function fileName(ext) {
  const base = (props.page.Title || 'Seite').replace(/[\\/:*?"<>|]+/g, '').trim() || 'Seite'
  return `${base}.${ext}`
}

async function download(format, children = false) {
  await autosave.flush()
  // Markdown mit Unterseiten oder Bildern kommt als ZIP
  const zip = format === 'md' && (children || Object.keys(props.page.Images || {}).length)
  try {
    await apiDownload(`/text/export/${props.page.ID}?format=${format}${children ? '&children=1' : ''}`, fileName(zip ? 'zip' : EXPORT_LABELS[format].ext))
  } catch (err) {
    alert('Export fehlgeschlagen: ' + err.message)
  }
}

function openExport(anchor) {
  const formats = props.page.ExportFormats || []
  const items = formats.map(f => ({ label: EXPORT_LABELS[f].label, icon: EXPORT_LABELS[f].icon, onClick: () => download(f) }))
  if (props.page.Children?.length) {
    for (const f of formats.filter(f => ['pdf', 'md', 'json'].includes(f))) {
      items.push({ label: `${EXPORT_LABELS[f].label} mit Unterseiten`, icon: EXPORT_LABELS[f].icon, onClick: () => download(f, true) })
    }
  }
  exportMenu.value?.open({ anchor }, items)
}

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
