<template>
  <article class="text-page" :class="[`text-page--${page.Type}`, { 'text-page--plan': isPlan, 'text-page--no-head': !showHead, 'text-page--with-panel': commentCtx.visible || versions.open || layersOpen }]">
    <!-- Kopfzeile: bleibt beim Scrollen oben stehen -->
    <header class="text-page_bar no-print">
      <nav class="text-page_breadcrumbs" aria-label="Pfad">
        <router-link v-for="crumb in page.Breadcrumbs" :key="crumb.ID" :to="`/text/${crumb.Hash}`" class="text-page_crumb">
          <TextPageIcon :icon="crumb.Icon" :size="13" />
          <span>{{ crumb.Title }}</span>
        </router-link>
        <!-- Aktuelle Seite: Icon und Titel lassen sich hier direkt ändern (alle Seitentypen) -->
        <span class="text-page_crumb text-page_crumb--current" :title="editedText || undefined">
          <button
            v-if="canRename"
            type="button"
            class="text-page_crumb-btn"
            title="Icon ändern"
            aria-label="Icon ändern"
            :aria-expanded="iconPicker === 'bar'"
            @click="toggleIconPicker('bar')"
          ><TextPageIcon :icon="page.Icon" :type="page.Type" :size="13" /></button>
          <span v-else class="text-page_crumb-btn is-static"><TextPageIcon :icon="page.Icon" :type="page.Type" :size="13" /></span>
          <input
            v-if="renaming === 'bar'"
            ref="barTitleInput"
            v-model="title"
            class="text-page_crumb-input"
            aria-label="Titel"
            maxlength="255"
            :size="Math.max(8, title.length + 1)"
            @input="onTitleInput"
            @blur="renaming = null"
            @keydown.enter.prevent="$event.target.blur()"
            @keydown.esc.prevent="$event.target.blur()"
          />
          <button
            v-else-if="canRename"
            type="button"
            class="text-page_crumb-btn text-page_crumb-title"
            title="Klicken zum Umbenennen"
            @click="startRename('bar')"
          ><span>{{ title }}</span></button>
          <span v-else class="text-page_crumb-btn text-page_crumb-title is-static"><span>{{ title }}</span></span>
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
          <EyeOffIcon :size="12" /> Eingeschränkt
        </span>
        <button
          v-if="page.Lock"
          type="button"
          class="text-page_badge text-page_badge--lock"
          :class="{ 'is-scheduled': !page.Lock.Active }"
          :title="lockTitle"
          :disabled="!page.Lock.CanManage"
          @click="lockModal?.open(page)"
        >
          <LockIcon v-if="page.Lock.Active" :size="12" />
          <ClockIcon v-else :size="12" />
          {{ page.Lock.Active ? 'Gesperrt' : `Sperre ab ${formatShort(page.Lock.Start)}` }}
        </button>
        <TextPresence :users="collab.users.value" />
        <!-- Ebenen eines Boards (Board.vue meldet sich über textPlanPanel an) -->
        <button
          v-if="planPanel.layers"
          type="button"
          class="text-page_bar-btn"
          :class="{ 'is-active': layersOpen }"
          :aria-pressed="layersOpen"
          :title="layersOpen ? 'Ebenen ausblenden' : 'Ebenen anzeigen'"
          :aria-label="layersOpen ? 'Ebenen ausblenden' : 'Ebenen anzeigen'"
          @click="toggleLayers"
        ><LayersIcon :size="17" /></button>
        <button
          v-if="page.CanComment"
          type="button"
          class="text-page_bar-btn text-page_comments-btn"
          :class="{ 'is-active': commentCtx.visible }"
          :aria-pressed="commentCtx.visible"
          :title="commentCtx.visible ? 'Kommentare ausblenden' : 'Kommentare anzeigen'"
          :aria-label="commentCtx.visible ? 'Kommentare ausblenden' : 'Kommentare anzeigen'"
          @click="toggleComments"
        >
          <MessageSquareIcon :size="17" />
          <span v-if="commentCount" class="text-page_comments-count">{{ commentCount }}</span>
        </button>
        <TextModeToggle :model-value="mode" :modes="modes" @update:model-value="selectMode" />
        <!-- Auf dem Handy stehen Export und Import im Drei-Punkte-Menü -->
        <button
          v-if="page.ExportFormats?.length && !isPhone"
          type="button"
          class="text-page_bar-btn"
          title="Exportieren"
          aria-label="Exportieren"
          @click="openExport($event.currentTarget)"
        ><DownloadIcon :size="17" /></button>
        <button
          v-if="page.CanEditUnlocked && !isPhone"
          type="button"
          class="text-page_bar-btn"
          title="Importieren (als Unterseiten)"
          aria-label="Importieren"
          @click="$emit('import', page.ID)"
        ><UploadIcon :size="17" /></button>
        <AppModalMenu label="Seitenaktionen" :items="menuItems" />
        <ContextMenu ref="exportMenu" />
      </div>

      <div
        v-if="iconPicker === 'bar'"
        ref="barIconPicker"
        class="text-page_icon-picker text-page_icon-picker--bar"
        role="listbox"
        aria-label="Icon auswählen"
      >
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
    </header>

    <div v-if="autosave.conflict.value" class="text-page_conflict no-print" role="alert">
      <p><strong>{{ autosave.conflict.value.error }}</strong> Deine Änderungen sind noch nicht gespeichert.</p>
      <div class="text-page_conflict-actions">
        <AppButton size="small" variant="secondary" @click="takeTheirs">Ihre Fassung laden (meine verwerfen)</AppButton>
        <AppButton size="small" variant="danger" @click="autosave.overwrite()">Meine Fassung speichern</AppButton>
      </div>
    </div>
    <!-- Geschlossenes Notizbuch (Archiv): lesbar, aber nicht im Seitenbaum -->
    <div v-if="page.InArchive" class="text-page_archived no-print" role="status">
      <ArchiveIcon :size="16" />
      <span v-if="page.Closed">
        Dieses Notizbuch ist geschlossen{{ page.Closed.By ? ` (von ${page.Closed.By.Name}, ${formatLong(page.Closed.At.replace(' ', 'T'))})` : '' }}
        und steht im Archiv.
      </span>
      <span v-else>Diese Seite liegt in einem geschlossenen Notizbuch (Archiv).</span>
      <AppButton v-if="page.Closed && page.CanClose" size="small" variant="secondary" @click="setClosed(false)">Wieder öffnen</AppButton>
    </div>

    <p v-if="autosave.state.value === 'error'" class="text-page_error no-print" role="alert">
      Speichern fehlgeschlagen: {{ autosave.error.value }}
      <button type="button" class="text-page_retry" @click="autosave.flush()">Erneut versuchen</button>
    </p>

    <!-- Große Überschrift nur bei Fließtext (Dokument, Skript, Notizbuch); sonst steht der Titel nur oben -->
    <div v-if="showHead" class="text-page_head">
      <div class="text-page_title-row">
        <button
          v-if="canRename"
          type="button"
          class="text-page_icon"
          title="Icon ändern"
          :aria-expanded="iconPicker === 'head'"
          @click="toggleIconPicker('head')"
        ><TextPageIcon :icon="page.Icon" :type="page.Type" :size="30" /></button>
        <span v-else class="text-page_icon"><TextPageIcon :icon="page.Icon" :type="page.Type" :size="30" /></span>

        <input
          v-if="renaming === 'head'"
          ref="titleInput"
          v-model="title"
          class="text-page_title text-page_title--input"
          aria-label="Titel"
          maxlength="255"
          @input="onTitleInput"
          @blur="renaming = null"
          @keydown.enter.prevent="$event.target.blur()"
          @keydown.esc.prevent="$event.target.blur()"
        />
        <h1
          v-else
          class="text-page_title"
          :class="{ 'text-page_title--editable': canRename }"
          :title="canRename ? 'Klicken zum Umbenennen' : undefined"
          @click="startRename('head')"
        >{{ title }}</h1>
      </div>

      <div v-if="iconPicker === 'head'" class="text-page_icon-picker no-print" role="listbox" aria-label="Icon auswählen">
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

    <!-- Versionsvorschau: gewählte Version statt des aktuellen Stands -->
    <div v-if="versions.preview" class="text-page_version-banner no-print" role="status">
      <div class="text-page_version-info">
        <HistoryIcon :size="16" />
        <span>
          <strong>Version vom {{ formatLong(versions.preview.version.LastEdited.replace(' ', 'T')) }}</strong>
          <template v-if="versions.preview.version.Author"> · {{ versions.preview.version.Author.Name }}</template>
          <template v-if="versions.preview.version.Title !== page.Title"> · Titel damals: „{{ versions.preview.version.Title }}“</template>
        </span>
      </div>
      <div v-if="versions.highlight && versions.preview.previous" class="text-page_version-legend">
        <template v-if="page.Type === 'sheet'">
          <span class="text-page_version-key is-added">neu</span>
          <span class="text-page_version-key is-changed">geändert</span>
          <span class="text-page_version-key is-removed">geleert</span>
        </template>
        <template v-else>
          <span class="text-diff-ins">hinzugefügt</span>
          <del class="text-diff-del">entfernt</del>
        </template>
      </div>
      <AppButton size="small" variant="secondary" @click="closeVersions">Zum aktuellen Stand</AppButton>
    </div>
    <TextVersionPreview
      v-if="versions.preview"
      :key="versions.preview.version.ID"
      :page="page"
      :version="versions.preview.version"
      :previous="versions.preview.previous"
      :images="versions.preview.images"
      :highlight="versions.highlight"
      @counts="counts => (versions.counts = counts)"
    />

    <component
      :is="typeComponent"
      v-show="!versions.preview"
      :key="page.Type"
      ref="body"
      :page="page"
      :mode="mode"
      :collab="collabContext"
      @change="onContentChange"
      @exit-edit="mode = 'view'"
      @save-state="value => (planSave = value)"
      @refresh="store.refreshPageMeta(page.Hash).then(() => (title = page.Title))"
    />

    <section v-if="page.Children?.length && !isPlan" class="text-page_children no-print">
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

    <Transition name="text-side-panel-slide">
      <TextVersionsPanel
        v-if="versions.open"
        :state="versions"
        @select="selectVersion"
        @restore="restoreSelectedVersion"
        @close="closeVersions"
      />
    </Transition>

    <Transition name="text-side-panel-slide">
      <TextBoardLayersPanel
        v-if="layersOpen"
        :controller="planPanel.layers"
        @close="toggleLayers"
      />
    </Transition>

    <Transition name="text-side-panel-slide">
      <TextCommentsPanel
        v-if="commentCtx.visible"
        :page="page"
        :comments="commentCtx"
        :can-comment="!!page.CanComment"
        @close="toggleComments"
      />
    </Transition>

    <TextSaveStatus v-if="saveStatus" :state="saveStatus.state" :title="saveStatus.title" />

    <TextVisibilityModal ref="visibilityModal" />
    <TextLockModal ref="lockModal" />
  </article>
</template>

<script setup>
import { ref, reactive, shallowReactive, computed, provide, watch, nextTick, onMounted, onBeforeUnmount } from 'vue'
import { useRouter, onBeforeRouteLeave, onBeforeRouteUpdate } from 'vue-router'
import { ArchiveIcon, LayersIcon, StarIcon, HistoryIcon, LockIcon, ClockIcon, EyeOffIcon, MessageSquareIcon, MessageSquarePlusIcon, EyeIcon, PencilIcon, CrosshairIcon, GraduationCapIcon, UsersIcon, DownloadIcon, UploadIcon, FileTextIcon, FileDownIcon, FileJsonIcon, SheetIcon, FileCodeIcon } from '@lucide/vue'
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
import TextLockModal from '@components/text/TextLockModal.vue'
import TextCommentsPanel from '@components/text/TextCommentsPanel.vue'
import { rememberTextMode } from '@utils/textEditor/textMode'
import { useMediaQuery } from '@utils/useMediaQuery'
import { toast } from '@utils/toast'
import TextVersionsPanel from '@components/text/TextVersionsPanel.vue'
import TextBoardLayersPanel from '@components/text/TextBoardLayersPanel.vue'
import TextVersionPreview from '@components/text/TextVersionPreview.vue'
import TextDocumentPage from '@components/text/types/TextDocumentPage.vue'
import TextScriptPage from '@components/text/types/TextScriptPage.vue'
import TextSheetPage from '@components/text/types/TextSheetPage.vue'
import TextNotebookPage from '@components/text/types/TextNotebookPage.vue'
import TextPlanPage from '@components/text/types/TextPlanPage.vue'
import TextSaveStatus from '@components/text/TextSaveStatus.vue'

const props = defineProps({
  page: { type: Object, required: true },
  // 'view' (Standard), 'edit' (frisch angelegte Seite) oder der zuletzt gemerkte Modus
  initialMode: { type: String, default: 'view' },
})
const emit = defineEmits(['create-child', 'import'])

// Seitentypen → Komponente (neue Typen hier und in TextPage::$page_types eintragen)
const TYPE_COMPONENTS = {
  document: TextDocumentPage,
  script: TextScriptPage,
  sheet: TextSheetPage,
  notebook: TextNotebookPage,
  // Pläne: der eingebettete Editor des Plans (Inhalt in einer Map)
  board: TextPlanPage,
  seating: TextPlanPage,
}
const PLAN_TYPES = ['board', 'seating']

const store = useTextStore()
const pageHeaderStore = usePageHeaderStore()
// Wie der Breakpoint max-medium (700px)
const isPhone = useMediaQuery('(max-width: 700px)')
const router = useRouter()
const body = ref(null)
const visibilityModal = ref(null)
const lockModal = ref(null)
const titleInput = ref(null)
const barTitleInput = ref(null)
// Wo Icon-Auswahl bzw. Umbenennen offen ist: 'bar' (Kopfzeile), 'head' (Überschrift) oder null
const iconPicker = ref(null)
const renaming = ref(null)
const title = ref(props.page.Title)
// Gemerkter Modus nur, wenn die Seite ihn erlaubt (gesperrt/ohne Recht: Ansicht)
const mode = ref(
  props.initialMode === 'edit' && props.page.CanEdit ? 'edit'
    : props.initialMode === 'comment' && props.page.CanComment ? 'comment'
      : 'view'
)

/** Modus per Umschalter gewählt: auch fürs nächste Mal merken */
function selectMode(next) {
  if (versions.open) closeVersions()
  mode.value = next
  rememberTextMode(next)
}

// ── Versionen (Seitenleiste + Vorschau im Hauptbereich) ───────────────
const VERSION_DIFF_KEY = 'toteam_text_version_diff'
const versions = reactive({
  open: false,
  list: [],
  activities: [], // Verlauf ohne Inhaltsänderung (Sperren, Termin, Sichtbarkeit …)
  loading: false,
  canRestore: false,
  selectedId: null,
  highlight: (() => {
    try {
      return localStorage.getItem(VERSION_DIFF_KEY) !== '0'
    } catch {
      return true
    }
  })(),
  restoring: false,
  counts: null, // { inserted, deleted } bzw. { cells }
  preview: null, // { version (mit Content), previous (Content | null), images }
})
const versionCache = new Map() // Versions-ID → { version, images }

watch(() => versions.highlight, value => {
  try {
    localStorage.setItem(VERSION_DIFF_KEY, value ? '1' : '0')
  } catch {
    // egal
  }
})

async function openVersions() {
  await autosave.flush()
  setLayersShown(false)
  // In der Vorschau wird nichts bearbeitet
  if (mode.value === 'edit' || mode.value === 'comment') mode.value = 'view'
  versions.open = true
  versions.loading = true
  versionCache.clear()
  try {
    const response = await store.fetchVersions(props.page.ID)
    versions.list = response.versions || []
    versions.activities = response.activities || []
    versions.canRestore = !!response.CanRestore && !isPlan.value
  } finally {
    versions.loading = false
  }
  // Gleich die neueste zeigen: was hat sich zuletzt geändert?
  if (versions.open && versions.list.length && !isPlan.value) selectVersion(versions.list[0].ID)
}

async function loadVersion(id) {
  if (!versionCache.has(id)) {
    const response = await store.fetchVersion(id)
    if (!response?.version) return null
    versionCache.set(id, { version: response.version, images: response.images || {} })
  }
  return versionCache.get(id)
}

async function selectVersion(id) {
  versions.selectedId = id
  versions.counts = null
  // Pläne: der Inhalt liegt nicht in der Seite — Versionen halten nur den Titel fest
  if (isPlan.value) return
  const index = versions.list.findIndex(v => v.ID === id)
  const olderId = versions.list[index + 1]?.ID
  const [current, older] = await Promise.all([loadVersion(id), olderId ? loadVersion(olderId) : null])
  if (versions.selectedId !== id || !versions.open) return
  if (!current) {
    toast.error('Version konnte nicht geladen werden.')
    return
  }
  versions.preview = {
    version: current.version,
    previous: older?.version.Content ?? null,
    images: { ...(older?.images || {}), ...current.images },
  }
}

function closeVersions() {
  versions.open = false
  versions.preview = null
  versions.selectedId = null
  versions.counts = null
}

async function restoreSelectedVersion() {
  if (!confirm('Diese Version wiederherstellen? Der aktuelle Stand bleibt als Version erhalten.')) return
  versions.restoring = true
  try {
    const response = await store.restoreVersion(versions.selectedId)
    if (!response.success) {
      toast.error('Wiederherstellen fehlgeschlagen', { text: response.error })
      return
    }
    closeVersions()
    onRestored(response.data.page)
  } finally {
    versions.restoring = false
  }
}

const typeComponent = computed(() => TYPE_COMPONENTS[props.page.Type] ?? TextDocumentPage)
const isPlan = computed(() => PLAN_TYPES.includes(props.page.Type))
// Fließtext-Seiten behalten die große Überschrift über dem Inhalt
const showHead = computed(() => ['document', 'script', 'notebook'].includes(props.page.Type))

// Alle Seitentypen: Ansicht/Bearbeiten (gesperrt: ausgegraut), Kommentieren;
// Skripte zusätzlich Fokus, Lernen, Rollen
const modes = computed(() => [
  { key: 'view', label: 'Ansicht', icon: EyeIcon },
  (props.page.CanEdit || props.page.CanEditUnlocked) && {
    key: 'edit',
    label: 'Bearbeiten',
    icon: PencilIcon,
    disabled: !props.page.CanEdit,
    title: props.page.CanEdit ? 'Bearbeiten' : lockTitle.value,
  },
  props.page.CanComment && { key: 'comment', label: 'Kommentieren', icon: MessageSquarePlusIcon },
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
  if (next !== 'comment') commentCtx.draft = null
})

// ── Sperre ──────────────────────────────────────────────────────────
const shortFormat = new Intl.DateTimeFormat('de-DE', { day: 'numeric', month: 'numeric', hour: '2-digit', minute: '2-digit' })
const longFormat = new Intl.DateTimeFormat('de-DE', { dateStyle: 'medium', timeStyle: 'short' })
const formatShort = value => (value ? shortFormat.format(new Date(value)) : '')
const formatLong = value => (value ? longFormat.format(new Date(value)) : '')

const lockTitle = computed(() => {
  const lock = props.page.Lock
  if (!lock) return ''
  const until = lock.End ? ` bis ${formatLong(lock.End)}` : ''
  const text = lock.Active ? `Gesperrt${until}` : `Wird ab ${formatLong(lock.Start)} gesperrt${until ? ` (${until.trim()})` : ''}`
  const by = lock.By ? ` — gesetzt von ${lock.By}` : ''
  return `${text}${by}${lock.CanManage ? '. Klicken zum Ändern.' : '.'}`
})

// Wird die Seite gesperrt (geplant oder von jemand anderem), endet das Bearbeiten
watch(() => props.page.CanEdit, canEdit => {
  if (!canEdit && mode.value === 'edit') mode.value = 'view'
})

// Geplante Sperre beginnt/endet: zum Zeitpunkt die Rechte neu laden
let lockTimer = null
function scheduleLockRefresh() {
  clearTimeout(lockTimer)
  const lock = props.page.Lock
  const next = lock && (lock.Active ? lock.End : lock.Start)
  if (!next) return
  // setTimeout verträgt höchstens ~24 Tage; bei längeren Zeiten zwischendurch neu planen
  const delay = Math.min(new Date(next).getTime() - Date.now() + 1000, 86400000)
  lockTimer = setTimeout(async () => {
    if (new Date(next).getTime() <= Date.now()) await store.refreshPageMeta(props.page.Hash)
    scheduleLockRefresh()
  }, Math.max(delay, 1000))
}
watch(() => [props.page.Lock?.Start, props.page.Lock?.End, props.page.Lock?.Active], scheduleLockRefresh, { immediate: true })

// Speichern scheitert an einer frischen Sperre (423): Stand der Sperre holen
watch(() => autosave.error.value, error => {
  if (error && /gesperrt/i.test(error)) store.refreshPageMeta(props.page.Hash)
})

// ── Kommentare ──────────────────────────────────────────────────────
const COMMENTS_KEY = 'toteam_text_comments'
const commentsShown = ref((() => {
  try {
    return localStorage.getItem(COMMENTS_KEY) === '1'
  } catch {
    return false
  }
})())
const commentsLoaded = ref(false)

// Gemeinsamer Zustand für Editor (Markierungen) und Kommentarspalte
const commentCtx = reactive({
  list: [],
  draft: null, // { quote, prefix, suffix } — neuer Kommentar an der markierten Stelle
  activeId: null,
  positions: {}, // Kommentar-ID → Position im Text (fehlt = Stelle nicht mehr da)
  jump: null, // vom Editor gesetzt: (id) => zur Stelle scrollen
  visible: computed(() => !!props.page.CanComment && !versions.open && (commentsShown.value || mode.value === 'comment')),
  canCreate: computed(() => !!props.page.CanComment && mode.value === 'comment'),
  setActive(id) {
    commentCtx.activeId = id
  },
  startComment(anchor) {
    commentCtx.activeId = null
    commentCtx.draft = anchor
  },
})
provide('textComments', commentCtx)

const commentCount = computed(() => (commentsLoaded.value ? commentCtx.list.length : props.page.CommentCount || 0))

function toggleComments() {
  const show = !commentCtx.visible
  if (versions.open) closeVersions()
  if (show) setLayersShown(false)
  commentsShown.value = show
  try {
    localStorage.setItem(COMMENTS_KEY, show ? '1' : '0')
  } catch {
    // egal
  }
  if (!show && mode.value === 'comment') selectMode('view')
}

let commentsTimer = null
let lastCommentsJson = ''
async function loadComments() {
  clearTimeout(commentsTimer)
  if (!commentCtx.visible) return
  if (document.visibilityState === 'visible') {
    const response = await store.fetchComments(props.page.ID)
    if (response?.comments) {
      // Nur bei Änderungen ersetzen — sonst springen Markierungen/Auswahl im Text
      const json = JSON.stringify(response.comments)
      if (json !== lastCommentsJson) {
        lastCommentsJson = json
        commentCtx.list = response.comments
      }
      commentsLoaded.value = true
    }
  }
  commentsTimer = setTimeout(loadComments, 15000)
}
watch(() => commentCtx.visible, visible => {
  if (visible) loadComments()
  else {
    clearTimeout(commentsTimer)
    commentCtx.activeId = null
    commentCtx.draft = null
  }
}, { immediate: true })
// Eigene Änderungen aus der Spalte nicht beim nächsten Abruf erneut "ändern"
watch(() => commentCtx.list, list => {
  lastCommentsJson = JSON.stringify(list)
})

onBeforeUnmount(() => {
  clearTimeout(lockTimer)
  clearTimeout(commentsTimer)
})

onMounted(() => {
  // Live gibt es keine Konflikte beim Inhalt — dann nicht nach fremden Speicherständen fragen
  if (props.page.CanEdit && !collab.live.value) autosave.startPolling()
})

function onContentChange(doc) {
  if (!props.page.CanEdit || collab.live.value) return
  autosave.queue({ Content: doc })
}

const canRename = computed(() => !!props.page.CanEdit && !props.page.Trashed)

async function startRename(where) {
  if (!canRename.value) return
  iconPicker.value = null
  renaming.value = where
  await nextTick()
  const input = where === 'bar' ? barTitleInput.value : titleInput.value
  input?.focus()
  input?.select()
}

function toggleIconPicker(where) {
  iconPicker.value = iconPicker.value === where ? null : where
}

// Auswahl in der Kopfzeile: Klick daneben oder Esc schließt sie
const barIconPicker = ref(null)
function onOutsidePointer(event) {
  if (barIconPicker.value?.contains(event.target) || event.target.closest?.('.text-page_crumb--current')) return
  iconPicker.value = null
}
function onPickerKey(event) {
  if (event.key === 'Escape') iconPicker.value = null
}
watch(iconPicker, (value, previous) => {
  if (value === 'bar') {
    document.addEventListener('pointerdown', onOutsidePointer)
    document.addEventListener('keydown', onPickerKey)
  } else if (previous === 'bar') {
    document.removeEventListener('pointerdown', onOutsidePointer)
    document.removeEventListener('keydown', onPickerKey)
  }
})
onBeforeUnmount(() => {
  document.removeEventListener('pointerdown', onOutsidePointer)
  document.removeEventListener('keydown', onPickerKey)
})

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
  iconPicker.value = null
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

// Speicherstand eingebetteter Pläne (Board, Sitzplan): { state: idle|pending|saving|error, error }
const planSave = ref(null)

// Ebenen-Panel eines Boards: Board.vue setzt `layers` auf seine Schnittstelle, solange
// es angezeigt wird. Teilt sich den Platz rechts mit Kommentaren und Versionen.
const LAYERS_KEY = 'toteam_board_layers_panel'
const planPanel = shallowReactive({ layers: null })
provide('textPlanPanel', planPanel)
const layersShown = ref((() => {
  try {
    return localStorage.getItem(LAYERS_KEY) === '1'
  } catch {
    return false
  }
})())
const layersOpen = computed(() => layersShown.value && !!planPanel.layers && !commentCtx.visible && !versions.open)

function setLayersShown(show) {
  layersShown.value = show
  try {
    localStorage.setItem(LAYERS_KEY, show ? '1' : '0')
  } catch {
    // egal
  }
}

function toggleLayers() {
  const show = !layersOpen.value
  if (show) {
    if (versions.open) closeVersions()
    if (commentCtx.visible) toggleComments()
  }
  setLayersShown(show)
}

/**
 * Einheitliche Speicher-Pille unten links (TextSaveStatus): "Live", wenn der Inhalt
 * synchron mit anderen läuft, sonst "Automatisch gespeichert" — dazwischen die
 * Zwischenstände. Nur wo man gerade bearbeitet (oder live verbunden ist).
 */
const saveStatus = computed(() => {
  if (!props.page.CanEdit || props.page.Trashed || versions.preview) return null
  if (isPlan.value) {
    // Lagepläne speichern über ihren eigenen Knopf — dort keine Pille
    if (mode.value !== 'edit' || !planSave.value) return null
    const state = planSave.value.state === 'idle' ? 'auto' : planSave.value.state
    return { state, title: planSave.value.error || '' }
  }
  if (!collab.live.value && mode.value !== 'edit') return null
  const state = {
    idle: 'auto',
    saved: 'auto',
    error: collab.status.value === 'denied' ? 'denied' : 'error',
  }[saveState.value] ?? saveState.value
  return { state, title: saveState.value === 'error' ? autosave.error.value || '' : '' }
})

const visibilityTitle = computed(() => {
  const names = store.roles.filter(r => props.page.VisibleForRoleIDs?.includes(r.ID)).map(r => r.Title)
  return names.length ? `Sichtbar für: ${names.join(', ')}` : 'Eine übergeordnete Seite ist eingeschränkt'
})

const menuButtonAnchor = () => document.querySelector('.text-page_bar .app-modal-menu')

const menuItems = computed(() => [
  props.page.CanEditUnlocked && { label: 'Unterseite anlegen', onClick: () => emit('create-child', menuButtonAnchor()) },
  // Handy: statt eigener Knöpfe in der Kopfzeile
  isPhone.value && props.page.ExportFormats?.length && { label: 'Exportieren…', onClick: () => setTimeout(() => openExport(menuButtonAnchor())) },
  isPhone.value && props.page.CanEditUnlocked && { label: 'Importieren…', onClick: () => emit('import', props.page.ID) },
  props.page.CanLock && { label: 'Sperren…', onClick: () => lockModal.value?.open(props.page) },
  props.page.Lock?.CanManage && { label: 'Sperre ändern…', onClick: () => lockModal.value?.open(props.page) },
  props.page.CanEditUnlocked && { label: 'Sichtbarkeit…', onClick: () => visibilityModal.value?.open(props.page) },
  props.page.CanEdit && props.page.Type === 'document' && { label: 'In Skript umwandeln', onClick: () => convert('script') },
  props.page.CanEdit && props.page.Type === 'document' && !props.page.ParentID && { label: 'In Notizbuch umwandeln', onClick: () => convert('notebook') },
  props.page.CanEdit && ['script', 'notebook'].includes(props.page.Type) && { label: 'In Dokument umwandeln', onClick: () => convert('document') },
  props.page.CanClose && !props.page.Closed && { label: 'Notizbuch schließen', onClick: () => setClosed(true) },
  props.page.CanClose && props.page.Closed && { label: 'Notizbuch wieder öffnen', onClick: () => setClosed(false) },
  { label: isPlan.value ? 'Verlauf' : 'Versionen', onClick: () => (versions.open ? closeVersions() : openVersions()) },
  !isPlan.value && { label: 'Drucken', onClick: () => window.print() },
  props.page.CanDelete && { label: 'In den Papierkorb', onClick: trash, danger: true },
])

async function setClosed(close) {
  if (close && !confirm(`„${props.page.Title}“ schließen?\n\nDas Notizbuch verschwindet samt seinen Seiten aus der Seitenleiste und steht dann im Archiv, wo es sich wieder öffnen lässt. Links darauf funktionieren weiter.`)) return
  await autosave.flush()
  const response = await store.setNotebookClosed(props.page.ID, close)
  if (!response.success) toast.error('Fehler', { text: response.error })
}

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
