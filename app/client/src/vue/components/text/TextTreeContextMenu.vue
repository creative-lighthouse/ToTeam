<!--
  Kontextmenü der Seitenleiste im Notizen-Totem (Rechtsklick, langes Drücken,
  Kontextmenü-Taste auf einer Zeile). Bietet die Aktionen aus dem Drei-Punkte-
  Menü einer Seite, die ohne geöffnete Seite Sinn ergeben. Die Rechte stehen
  nicht im Baum, deshalb wird die Seite beim Öffnen kurz geladen (die geöffnete
  Seite nicht, die ist schon da).
-->
<template>
  <ContextMenu ref="menu" />
  <ContextMenu ref="exportMenu" />
  <TextLockModal ref="lockModal" />
  <TextVisibilityModal ref="visibilityModal" />
</template>

<script setup>
import { ref, inject } from 'vue'
import { useRouter } from 'vue-router'
import {
  ArchiveIcon, ArchiveRestoreIcon, DownloadIcon, EyeIcon, ExternalLinkIcon, FileCodeIcon, FileDownIcon, FileJsonIcon,
  FileTextIcon, LinkIcon, LockIcon, PlusIcon, SheetIcon, StarIcon, StarOffIcon, Trash2Icon,
} from '@lucide/vue'
import { useTextStore } from '@stores/text'
import { apiGet, apiDownload } from '@utils/api'
import { toast } from '@utils/toast'
import { confirmDialog } from '@utils/confirm'
import ContextMenu from '@components/ui/ContextMenu.vue'
import TextLockModal from '@components/text/TextLockModal.vue'
import TextVisibilityModal from '@components/text/TextVisibilityModal.vue'

const store = useTextStore()
const router = useRouter()
// Von views/Text.vue: Typ-Auswahl für eine neue Unterseite
const createPage = inject('textCreatePage')

const menu = ref(null)
const exportMenu = ref(null)
const lockModal = ref(null)
const visibilityModal = ref(null)

const EXPORT_LABELS = {
  pdf: { label: 'PDF', icon: FileDownIcon, ext: 'pdf' },
  md: { label: 'Markdown', icon: FileTextIcon, ext: 'md' },
  json: { label: 'JSON', icon: FileJsonIcon, ext: 'json' },
  csv: { label: 'CSV', icon: FileCodeIcon, ext: 'csv' },
  xlsx: { label: 'Excel (XLSX)', icon: SheetIcon, ext: 'xlsx' },
}

let openToken = 0

/**
 * @param {object} entry Eintrag aus dem Baum
 * @param {{ clientX: number, clientY: number, row?: HTMLElement, fromKeyboard?: boolean }} position
 */
async function open(entry, position) {
  const token = ++openToken
  let page = store.currentPage?.ID === entry.ID ? store.currentPage : null
  if (!page) {
    try {
      page = (await apiGet(`/notes/page?hash=${encodeURIComponent(entry.Hash)}`, false))?.page
    } catch {
      page = null
    }
  }
  // Inzwischen ein anderes Menü geöffnet
  if (token !== openToken) return
  if (!page) {
    toast.error('Seite konnte nicht geladen werden')
    return
  }

  const isCurrent = store.currentPage?.ID === page.ID
  const isNotebook = page.Type === 'notebook'
  const items = [
    !isCurrent && { label: 'Öffnen', icon: ExternalLinkIcon, onClick: () => router.push(`/notes/${page.Hash}`) },
    page.CanEditUnlocked && { label: isNotebook ? 'Seite anlegen' : 'Unterseite anlegen', icon: PlusIcon, onClick: () => createPage(position.row, page.ID) },
    { label: page.IsFavorite ? 'Aus Favoriten entfernen' : 'Zu Favoriten', icon: page.IsFavorite ? StarOffIcon : StarIcon, onClick: () => store.toggleFavorite(page.ID, !page.IsFavorite) },
    { label: 'Link kopieren', icon: LinkIcon, onClick: () => copyLink(page) },
    page.ExportFormats?.length && { label: 'Exportieren…', icon: DownloadIcon, onClick: () => setTimeout(() => openExport(page, position)) },
    page.CanLock && !page.Lock?.Active && { label: 'Sperren…', icon: LockIcon, onClick: () => lockModal.value?.open(page) },
    page.Lock?.CanManage && { label: 'Sperre ändern…', icon: LockIcon, onClick: () => lockModal.value?.open(page) },
    page.CanEditUnlocked && { label: 'Sichtbarkeit…', icon: EyeIcon, onClick: () => visibilityModal.value?.open(page) },
    page.CanClose && !page.Closed && { label: 'Notizbuch schließen', icon: ArchiveIcon, onClick: () => setClosed(page, true) },
    page.CanClose && page.Closed && { label: 'Notizbuch wieder öffnen', icon: ArchiveRestoreIcon, onClick: () => setClosed(page, false) },
    page.CanDelete && { label: 'In den Papierkorb', icon: Trash2Icon, danger: true, onClick: () => trash(page) },
  ].filter(Boolean)

  menu.value?.open({ clientX: position.clientX, clientY: position.clientY, fromKeyboard: position.fromKeyboard }, items)
}

async function copyLink(page) {
  const url = `${window.location.origin}/app/notes/${page.Hash}`
  try {
    await navigator.clipboard.writeText(url)
    toast.success('Link kopiert')
  } catch {
    toast.error('Link konnte nicht kopiert werden', { text: url })
  }
}

// ── Export (wie im Drei-Punkte-Menü der Seite) ──────────────────────────────

function fileName(page, ext) {
  const base = (page.Title || 'Seite').replace(/[\\/:*?"<>|]+/g, '').trim() || 'Seite'
  return `${base}.${ext}`
}

async function download(page, format, children = false) {
  // Markdown mit Unterseiten oder Bildern kommt als ZIP
  const zip = format === 'md' && (children || Object.keys(page.Images || {}).length)
  try {
    await apiDownload(`/notes/export/${page.ID}?format=${format}${children ? '&children=1' : ''}`, fileName(page, zip ? 'zip' : EXPORT_LABELS[format].ext))
  } catch (err) {
    toast.error('Export fehlgeschlagen', { text: err.message })
  }
}

function openExport(page, position) {
  const formats = (page.ExportFormats || []).filter(f => EXPORT_LABELS[f])
  const items = formats.map(f => ({ label: EXPORT_LABELS[f].label, icon: EXPORT_LABELS[f].icon, onClick: () => download(page, f) }))
  if (store.childrenOf(page.ID).length) {
    for (const f of formats.filter(f => ['pdf', 'md', 'json'].includes(f))) {
      items.push({ label: `${EXPORT_LABELS[f].label} mit Unterseiten`, icon: EXPORT_LABELS[f].icon, onClick: () => download(page, f, true) })
    }
  }
  exportMenu.value?.open({ clientX: position.clientX, clientY: position.clientY, fromKeyboard: position.fromKeyboard }, items)
}

// ── Schließen, Papierkorb ───────────────────────────────────────────────────

/** Liegt die geöffnete Seite in diesem Teilbaum (oder ist es)? */
function containsCurrent(id) {
  const current = store.currentPage?.ID
  return !!current && (current === id || store.descendantIds(id).has(current))
}

async function setClosed(page, close) {
  if (close && !await confirmDialog({
    title: `„${page.Title}“ schließen?`,
    text: 'Das Notizbuch verschwindet samt seinen Seiten aus der Seitenleiste und steht dann im Archiv, wo es sich wieder öffnen lässt.\n\nLinks darauf funktionieren weiter.',
    confirmLabel: 'Schließen',
  })) return
  const response = await store.setNotebookClosed(page.ID, close)
  if (!response.success) toast.error('Fehler', { text: response.error })
}

async function trash(page) {
  const count = store.descendantIds(page.ID).size
  const extra = count ? ` samt ${count} Unterseite${count === 1 ? '' : 'n'}` : ''
  if (!await confirmDialog({
    title: 'In den Papierkorb?',
    text: `„${page.Title}“${extra} wird in den Papierkorb verschoben. Dort lässt es sich wiederherstellen.`,
    confirmLabel: 'In den Papierkorb',
    danger: true,
  })) return
  // Ist die Seite gerade offen: erst wegnavigieren (sichert ungespeicherte Änderungen), dann löschen
  if (containsCurrent(page.ID)) await router.push('/notes')
  const response = await store.trashPage(page.ID)
  if (!response.success) toast.error('Fehler', { text: response.error || 'Seite konnte nicht gelöscht werden.' })
}

defineExpose({ open })
</script>
