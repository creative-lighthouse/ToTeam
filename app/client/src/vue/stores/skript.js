import { defineStore } from 'pinia'
import { ref } from 'vue'
import { apiGet, apiPost, apiPut, apiDelete, clearCacheForEndpoint } from '@utils/api'
import { toast } from '@utils/toast'
import { useTextStore } from '@stores/text'

/**
 * Skript-Funktionen des Text-Totems: Rollen eines Skripts (Text-Seite vom Typ
 * `script`, Rollen unter `page.TypeData.Roles`), Fokus-/Lernmodus und die
 * Rollenverteilung auf der Event-Seite. Inhalt und Titel laufen über den
 * Text-Store (`@stores/text`).
 */
export const useSkriptStore = defineStore('skript', () => {
  // Person im Fokus-/Lernmodus (bleibt beim Wechsel zwischen Skripten erhalten)
  const focusMemberId = ref(null)

  /** Rollen der geöffneten Skript-Seite (reaktiv im Text-Store) */
  function currentRoles(pageId) {
    const page = useTextStore().currentPage
    return page?.ID === pageId ? page.TypeData?.Roles : null
  }

  async function fetchOrgMembers(orgId) {
    try {
      const response = await apiGet(`/skript/orgMembers/${orgId}`, false)
      return response.members || []
    } catch (err) {
      console.error('Failed to fetch organization members:', err)
      return []
    }
  }

  async function createRole(pageId, { Title, Description = '' }) {
    const response = await apiPost('/skript/roleStore', { PageID: pageId, Title, Description })
    const roles = currentRoles(pageId)
    // Auch von der Event-Seite aus genutzt — dann ist evtl. eine andere Seite geladen
    if (response.success && response.data?.role && roles) {
      roles.push(response.data.role)
    }
    if (response.success) toast.success('Rolle angelegt', { text: Title })
    return response
  }

  async function updateRole(id, data) {
    const response = await apiPut(`/skript/roleUpdate/${id}`, data)
    const page = useTextStore().currentPage
    const roles = page?.TypeData?.Roles
    if (response.success && response.data?.role && roles) {
      const idx = roles.findIndex(r => r.ID === id)
      if (idx !== -1) roles[idx] = response.data.role
    }
    if (response.success) toast.success('Rolle gespeichert', { text: response.data?.role?.Title })
    return response
  }

  /** Löscht die Rolle — der Server entfernt sie auch aus den Absätzen des Skripts */
  async function deleteRole(id) {
    const response = await apiDelete(`/skript/roleRemove/${id}`)
    const page = useTextStore().currentPage
    if (response.success && page?.TypeData?.Roles) {
      page.TypeData.Roles = page.TypeData.Roles.filter(r => r.ID !== id)
    }
    if (response.success) toast.success('Rolle gelöscht')
    return response
  }

  // ── Skripte & Rollenzuteilung eines Events (Feature auf der Event-Seite) ──
  // Alle Aufrufe liefern den vollständigen Stand: { scripts, availableScripts,
  // assignments, members, castingDays, CanManageScripts, CanCreateScripts, CanAssign }

  async function fetchEventScripts(eventId) {
    const response = await apiGet(`/skript/eventScripts/${eventId}`, false)
    if (response?.success === false) throw new Error(response.error || 'Skripte konnten nicht geladen werden')
    return response
  }

  async function eventMutation(promise, fallbackError) {
    const response = await promise
    if (!response?.success) throw new Error(response?.error || fallbackError)
    await clearCacheForEndpoint('/skript')
    return response.data
  }

  /** data: { PageID } für ein vorhandenes Skript oder { Title } für ein neues */
  async function attachEventScript(eventId, data) {
    const result = await eventMutation(apiPost(`/skript/eventScriptAttach/${eventId}`, data), 'Skript konnte nicht hinzugefügt werden')
    toast.success(data?.PageID ? 'Skript hinzugefügt' : 'Skript angelegt', { text: data?.Title || undefined })
    return result
  }

  async function detachEventScript(eventId, pageId) {
    const result = await eventMutation(apiDelete(`/skript/eventScriptDetach/${eventId}?page=${pageId}`), 'Skript konnte nicht entfernt werden')
    toast.success('Skript vom Event entfernt')
    return result
  }

  /** data: { RoleID, MemberID, Date, TimeStart?, TimeEnd? } */
  async function createEventAssignment(eventId, data) {
    const result = await eventMutation(apiPost(`/skript/eventAssignmentStore/${eventId}`, data), 'Zuteilung konnte nicht gespeichert werden')
    toast.success('Rolle zugeteilt')
    return result
  }

  async function deleteEventAssignment(assignmentId) {
    const result = await eventMutation(apiDelete(`/skript/eventAssignmentRemove/${assignmentId}`), 'Zuteilung konnte nicht entfernt werden')
    toast.success('Zuteilung entfernt')
    return result
  }

  function setFocusMember(memberId) {
    focusMemberId.value = memberId
  }

  return {
    focusMemberId,
    fetchOrgMembers,
    createRole,
    updateRole,
    deleteRole,
    fetchEventScripts,
    attachEventScript,
    detachEventScript,
    createEventAssignment,
    deleteEventAssignment,
    setFocusMember,
  }
})
