import { defineStore } from 'pinia'
import { ref, computed } from 'vue'
import { apiGet, apiPost, apiPut, apiDelete, apiPostForm, apiUploadForm } from '@utils/api'
import { toast } from '@utils/toast'

/**
 * Notizen-Totem: Seitenbaum der gewählten Organisation und die geöffnete Seite.
 * Seiten werden über `/notes` (Baum), `/notes/page?hash=` (Seite) usw. geladen —
 * siehe App\Controllers\Api\TextApiController. Nichts davon wird gecacht: Seiten
 * ändern sich oft und mehrere Leute arbeiten gleichzeitig daran.
 */
/** ID des virtuellen Notizbuchs "Legacy" (ältere Seiten ohne Notizbuch) */
export const LEGACY_ID = -1
export const LEGACY_NODE = Object.freeze({ ID: LEGACY_ID, Title: 'Legacy', Type: 'notebook', Icon: 'archive', ParentID: 0, Virtual: true })

export const useTextStore = defineStore('text', () => {
  const organizations = ref([])
  const organizationId = ref(null)
  const pages = ref([]) // flach: { ID, Hash, Title, Icon, Type, ParentID, SortOrder, Restricted }
  const roles = ref([]) // OrgRoles der Organisation (Sichtbarkeit)
  const types = ref([]) // { Key, Label, Icon }
  const favorites = ref([]) // persönliche Favoriten (Seiten-IDs) in dieser Organisation
  const loading = ref(false)
  const currentPage = ref(null)

  const organization = computed(() => organizations.value.find(o => o.ID === organizationId.value) ?? null)
  const byId = computed(() => new Map(pages.value.map(p => [p.ID, p])))

  function childrenOf(parentId) {
    // "Legacy" ist kein echtes Notizbuch: darunter stehen die älteren Seiten auf oberster Ebene
    if (parentId === LEGACY_ID) return childrenOf(0).filter(p => p.Type !== 'notebook')
    return pages.value
      .filter(p => (p.ParentID || 0) === (parentId || 0))
      .sort((a, b) => a.SortOrder - b.SortOrder || a.ID - b.ID)
  }

  const rootPages = computed(() => childrenOf(0))
  // Auf oberster Ebene stehen nur Notizbücher; ältere Seiten ohne Notizbuch
  // zeigt der Baum unter dem virtuellen Notizbuch "Legacy" (LEGACY_NODE)
  const notebooks = computed(() => rootPages.value.filter(p => p.Type === 'notebook'))
  const plainRootPages = computed(() => rootPages.value.filter(p => p.Type !== 'notebook'))
  /** Wurzeln des Seitenbaums: Legacy (falls nötig) über allen Notizbüchern */
  const treeRoots = computed(() => (plainRootPages.value.length ? [LEGACY_NODE, ...notebooks.value] : notebooks.value))
  const favoritePages = computed(() => favorites.value.map(id => byId.value.get(id)).filter(Boolean))

  function descendantIds(id) {
    const result = new Set()
    const queue = [id]
    while (queue.length) {
      const current = queue.shift()
      for (const child of childrenOf(current)) {
        if (!result.has(child.ID)) {
          result.add(child.ID)
          queue.push(child.ID)
        }
      }
    }
    return result
  }

  /** IDs von der Wurzel bis zur Seite (für das Aufklappen im Baum) */
  function ancestorIds(id) {
    const result = []
    let current = byId.value.get(id)
    const seen = new Set()
    while (current?.ParentID && !seen.has(current.ParentID)) {
      seen.add(current.ParentID)
      result.unshift(current.ParentID)
      current = byId.value.get(current.ParentID)
    }
    return result
  }

  async function fetchIndex(orgId = null) {
    loading.value = pages.value.length === 0
    try {
      const query = orgId ? `?organization=${orgId}` : ''
      const response = await apiGet(`/notes${query}`, false)
      organizations.value = response.organizations || []
      organizationId.value = response.organization ?? null
      pages.value = response.pages || []
      roles.value = response.roles || []
      types.value = response.types || []
      favorites.value = response.favorites || []
      return response
    } finally {
      loading.value = false
    }
  }

  /** Lädt eine Seite per Hash; wechselt bei Bedarf die Organisation des Baums */
  async function fetchPage(hash) {
    const response = await apiGet(`/notes/page?hash=${encodeURIComponent(hash)}`, false)
    if (!response?.page) {
      currentPage.value = null
      return response
    }
    currentPage.value = response.page
    // Baum neu laden bei anderer Organisation — oder wenn die Seite (bzw. ihre
    // Eltern) noch fehlen, z.B. ein Protokoll, das gerade im Kalender angelegt wurde
    // (Seiten in geschlossenen Notizbüchern stehen nie im Baum)
    const missing = !response.page.InArchive && [response.page.ID, ...(response.page.Breadcrumbs || []).map(c => c.ID)].some(id => !byId.value.has(id))
    if (response.page.Organization?.ID !== organizationId.value || missing) {
      await fetchIndex(response.page.Organization.ID)
    }
    return response
  }

  function syncTreeEntry(page) {
    const entry = byId.value.get(page.ID)
    if (entry) {
      Object.assign(entry, { Title: page.Title, Icon: page.Icon, Type: page.Type, Hash: page.Hash, Locked: !!page.Lock?.Active })
    }
  }

  async function createPage(data) {
    const response = await apiPost('/notes/store', { OrganizationID: organizationId.value, ...data })
    if (response.success && response.data?.page) {
      const page = response.data.page
      pages.value.push({
        ID: page.ID,
        Hash: page.Hash,
        Title: page.Title,
        Icon: page.Icon,
        Type: page.Type,
        ParentID: page.ParentID,
        SortOrder: Number.MAX_SAFE_INTEGER,
        Restricted: false,
      })
    }
    return response
  }

  /**
   * Speichert Titel/Icon/Inhalt. Antwortet die API mit 409 (jemand anderes hat
   * inzwischen gespeichert), kommt `{ conflict: true, page }` zurück.
   */
  async function savePage(id, data) {
    const response = await apiPut(`/notes/update/${id}`, data)
    if (response.success && response.data?.page) {
      syncTreeEntry(response.data.page)
      if (currentPage.value?.ID === id) {
        // Inhalt nicht überschreiben: der Editor ist schon weiter (Autosave läuft weiter)
        const { Content, ...rest } = response.data.page
        Object.assign(currentPage.value, rest)
      }
    }
    return response
  }

  async function movePage(id, parentId, orderedIds) {
    const response = await apiPost(`/notes/move/${id}`, { ParentID: parentId || 0, OrderedIDs: orderedIds })
    if (response.success && response.data?.pages) {
      pages.value = response.data.pages
    }
    return response
  }

  /** Seitentyp wechseln (Dokument ⇄ Skript); ersetzt die geöffnete Seite samt Inhalt */
  async function convertPage(id, type) {
    const response = await apiPost(`/notes/convert/${id}`, { Type: type })
    if (response.success && response.data?.page) {
      syncTreeEntry(response.data.page)
      if (currentPage.value?.ID === id) currentPage.value = response.data.page
    }
    return response
  }

  async function setVisibility(id, roleIds) {
    const response = await apiPut(`/notes/visibility/${id}`, { RoleIDs: roleIds })
    if (response.success && response.data?.page) {
      const entry = byId.value.get(id)
      if (entry) entry.Restricted = roleIds.length > 0
      if (currentPage.value?.ID === id) {
        currentPage.value.VisibleForRoleIDs = response.data.page.VisibleForRoleIDs
      }
    }
    return response
  }

  async function trashPage(id) {
    const response = await apiDelete(`/notes/remove/${id}`)
    if (response.success) {
      const gone = descendantIds(id)
      gone.add(id)
      pages.value = pages.value.filter(p => !gone.has(p.ID))
      toast.success('In den Papierkorb verschoben')
    }
    return response
  }

  // ── Archiv (geschlossene Notizbücher) ───────────────────────────────

  function fetchArchive() {
    return apiGet(`/notes/archive/${organizationId.value}`, false)
  }

  /** Notizbuch schließen (close = true) oder wieder öffnen */
  async function setNotebookClosed(id, close) {
    const response = await apiPost(`/notes/${close ? 'close' : 'reopen'}/${id}`, {})
    if (response.success) {
      toast.success(close ? 'Notizbuch geschlossen' : 'Notizbuch wieder geöffnet', close ? { text: 'Es steht jetzt im Archiv.' } : {})
      if (currentPage.value?.ID === id) Object.assign(currentPage.value, response.data.page)
      await fetchIndex(organizationId.value)
    }
    return response
  }

  /** Seite eines Plans (Map-ID) — für alte Links auf /map, /board, /seating */
  function pageForMap(mapId) {
    return apiGet(`/notes/pageForMap/${mapId}`, false)
  }

  function fetchTrash() {
    return apiGet(`/notes/trash/${organizationId.value}`, false)
  }

  async function restorePage(id) {
    const response = await apiPost(`/notes/restore/${id}`, {})
    if (response.success) {
      toast.success('Seite wiederhergestellt')
      await fetchIndex(organizationId.value)
    }
    return response
  }

  async function purgePage(id) {
    const response = await apiDelete(`/notes/purge/${id}`)
    if (response.success) toast.success('Endgültig gelöscht')
    return response
  }

  function fetchVersions(id) {
    return apiGet(`/notes/versions/${id}`, false)
  }

  function fetchVersion(versionId) {
    return apiGet(`/notes/version/${versionId}`, false)
  }

  async function restoreVersion(versionId) {
    const response = await apiPost(`/notes/restoreVersion/${versionId}`, {})
    if (response.success) toast.success('Version wiederhergestellt')
    return response
  }

  function search(q, orgId = null) {
    const params = new URLSearchParams({ q })
    if (orgId) params.set('organization', orgId)
    return apiGet(`/notes/search?${params}`, false)
  }

  /** Datei importieren (CSV, Markdown, JSON, ZIP) als Seiten unter parentId; lädt danach den Baum */
  async function importFile(file, parentId = 0) {
    const form = new FormData()
    form.append('file', file)
    form.append('OrganizationID', organizationId.value)
    form.append('ParentID', parentId || 0)
    const response = await apiPostForm('/notes/import', form)
    if (response?.success) await fetchIndex(organizationId.value)
    return response
  }

  /** Bild hochladen; 409 mit `needsStorage`, wenn die Organisation keinen Bunny-Speicher hat */
  async function uploadImage(pageId, file, onProgress = null) {
    const form = new FormData()
    form.append('file', file)
    const response = onProgress
      ? await apiUploadForm(`/notes/image/${pageId}`, form, onProgress)
      : await apiPostForm(`/notes/image/${pageId}`, form)
    if (response.success && response.data?.image && currentPage.value?.ID === pageId) {
      const image = response.data.image
      currentPage.value.Images = { ...currentPage.value.Images, [image.id]: image }
    }
    return response
  }

  /** Frisch signierte URLs der Bilder und Audiodateien einer Seite (sie laufen ab) */
  async function refreshImages(pageId) {
    const response = await apiGet(`/notes/images/${pageId}`, false)
    if (response?.images && currentPage.value?.ID === pageId) {
      currentPage.value.Images = response.images
      if (response.audio) currentPage.value.Audio = response.audio
    }
    return response
  }

  /**
   * Audiodatei (Musik im Zeitablauf) hochladen; Länge (`duration`, Sekunden) und
   * Lautstärkekurve (`peaks`) ermittelt der Browser vorher (utils/timelineMedia.js)
   */
  async function uploadAudio(pageId, file, { duration, title = '', peaks = null, onProgress = null }) {
    const form = new FormData()
    form.append('file', file)
    form.append('duration', String(duration))
    form.append('title', title)
    if (peaks) form.append('peaks', JSON.stringify(peaks))
    const response = await apiUploadForm(`/notes/audio/${pageId}`, form, onProgress)
    if (response.success && response.data?.audio && currentPage.value?.ID === pageId) {
      const audio = response.data.audio
      currentPage.value.Audio = { ...currentPage.value.Audio, [audio.id]: audio }
    }
    return response
  }

  // ── Favoriten, Startseite, Notizbücher ──────────────────────────────

  async function toggleFavorite(id, favorite) {
    const response = await apiPost(`/notes/favorite/${id}`, { Favorite: favorite })
    if (response.success) {
      favorites.value = response.data.favorites
      if (currentPage.value?.ID === id) currentPage.value.IsFavorite = favorite
    }
    return response
  }

  function fetchHome() {
    return apiGet(`/notes/home?organization=${organizationId.value}`, false)
  }

  function fetchPageEvents(id) {
    return apiGet(`/notes/pageEvents/${id}`, false)
  }

  async function savePageEvents(id, eventIds) {
    const response = await apiPut(`/notes/pageEvents/${id}`, { EventIDs: eventIds })
    if (response.success && currentPage.value?.ID === id) {
      currentPage.value.TypeData = response.data.page.TypeData
    }
    return response
  }

  /**
   * Zeitablauf: Skript zuordnen (0 = lösen). Die Antwort bringt die
   * abgeglichenen Charaktere mit, deshalb samt Inhalt übernehmen.
   */
  async function saveTimelineScript(id, scriptPageId) {
    const response = await apiPut(`/notes/update/${id}`, { ScriptPageID: scriptPageId || 0 })
    if (response.success && response.data?.page && currentPage.value?.ID === id) {
      currentPage.value = response.data.page
    }
    return response
  }

  function fetchEventNotebooks(eventId) {
    return apiGet(`/notes/eventNotebooks/${eventId}`, false)
  }

  // ── Sperre ──────────────────────────────────────────────────────────

  /** Seite sperren: { start?, end? } als ISO-Zeitpunkte (ohne start = sofort) */
  async function lockPage(id, { start = null, end = null } = {}) {
    const response = applyPage(await apiPost(`/notes/lock/${id}`, { start, end }))
    if (response.success) syncTreeEntry(response.data.page)
    return response
  }

  async function unlockPage(id) {
    const response = applyPage(await apiPost(`/notes/unlock/${id}`, {}))
    if (response.success) syncTreeEntry(response.data.page)
    return response
  }

  /**
   * Die geöffnete Seite samt Inhalt neu laden — anders als `refreshPageMeta`
   * (das den Inhalt bewusst stehen lässt, weil der Editor weiter sein kann).
   * Für Änderungen, die den Inhalt serverseitig mitziehen, z.B. die Rollen des
   * Skripts eines Zeitablaufs.
   */
  async function reloadPage(hash) {
    const response = await apiGet(`/notes/page?hash=${encodeURIComponent(hash)}`, false)
    if (response?.page && currentPage.value?.ID === response.page.ID) currentPage.value = response.page
    return response
  }

  /** Sperr-/Rechte-Felder der geöffneten Seite neu laden (Sperre beginnt/endet) */
  async function refreshPageMeta(hash) {
    const response = await apiGet(`/notes/page?hash=${encodeURIComponent(hash)}`, false)
    if (response?.page) applyPage({ success: true, data: { page: response.page } })
    return response
  }

  // ── Kommentare ──────────────────────────────────────────────────────

  function fetchComments(pageId) {
    return apiGet(`/notes/comments/${pageId}`, false)
  }

  /** data: { content, quote, prefix, suffix } oder { content, parentId } */
  function createComment(pageId, data) {
    return apiPost(`/notes/commentStore/${pageId}`, data)
  }

  function updateComment(commentId, content) {
    return apiPost(`/notes/commentUpdate/${commentId}`, { content })
  }

  function deleteComment(commentId) {
    return apiPost(`/notes/commentRemove/${commentId}`, {})
  }

  function likeComment(commentId) {
    return apiPost(`/notes/commentLike/${commentId}`, {})
  }

  // ── Protokolle ──────────────────────────────────────────────────────

  function applyPage(response) {
    if (response.success && response.data?.page && currentPage.value?.ID === response.data.page.ID) {
      // Inhalt nicht anfassen (der Editor ist evtl. weiter), nur Typ-Daten/Metadaten
      const { Content, ...rest } = response.data.page
      Object.assign(currentPage.value, rest)
    }
    return response
  }

  function fetchProtocolAppointments(pageId, q = '') {
    return apiGet(`/notes/protocolAppointments/${pageId}${q ? `?q=${encodeURIComponent(q)}` : ''}`, false)
  }

  /** data: { AppointmentID?, ProtocolDate? } */
  async function saveProtocol(pageId, data) {
    return applyPage(await apiPut(`/notes/protocol/${pageId}`, data))
  }

  /** "Aus Zusagen übernehmen" — überschreibt die Anwesenheit */
  async function syncProtocol(pageId) {
    return applyPage(await apiPost(`/notes/protocolSync/${pageId}`, {}))
  }

  async function setAttendee(pageId, memberId, present) {
    return applyPage(await apiPut(`/notes/protocolAttendee/${pageId}`, { MemberID: memberId, Present: present }))
  }

  /** Für den Termin-Dialog: { protocols, organizations } */
  function fetchAppointmentProtocols(appointmentId) {
    return apiGet(`/notes/appointmentProtocols/${appointmentId}`, false)
  }

  function createAppointmentProtocol(appointmentId, organizationId = null) {
    return apiPost(`/notes/appointmentProtocol/${appointmentId}`, organizationId ? { OrganizationID: organizationId } : {})
  }

  return {
    lockPage,
    unlockPage,
    refreshPageMeta,
    fetchArchive,
    setNotebookClosed,
    pageForMap,
    fetchComments,
    createComment,
    updateComment,
    deleteComment,
    likeComment,
    favorites,
    favoritePages,
    notebooks,
    treeRoots,
    toggleFavorite,
    fetchHome,
    fetchPageEvents,
    savePageEvents,
    saveTimelineScript,
    reloadPage,
    fetchEventNotebooks,
    fetchProtocolAppointments,
    saveProtocol,
    syncProtocol,
    setAttendee,
    fetchAppointmentProtocols,
    createAppointmentProtocol,
    organizations,
    organizationId,
    organization,
    pages,
    roles,
    types,
    loading,
    currentPage,
    byId,
    rootPages,
    childrenOf,
    descendantIds,
    ancestorIds,
    fetchIndex,
    fetchPage,
    createPage,
    savePage,
    movePage,
    convertPage,
    setVisibility,
    trashPage,
    fetchTrash,
    restorePage,
    purgePage,
    fetchVersions,
    fetchVersion,
    restoreVersion,
    search,
    uploadImage,
    uploadAudio,
    importFile,
    refreshImages,
  }
})
