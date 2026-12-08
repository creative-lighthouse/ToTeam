import { ref, shallowRef, computed, watch, onBeforeUnmount } from 'vue'
import * as Y from 'yjs'
import { HocuspocusProvider } from '@hocuspocus/provider'
import { getAccessToken, refreshAccessToken } from '@utils/api'

/**
 * Verbindung einer Text-Seite mit dem Hocuspocus-Dienst (Echtzeit, Yjs).
 *
 * - `info` = page.Collab aus der API ({ url, document, live, user }) oder null (dann aus).
 * - Bei `live` liegt der Inhalt im Y.Doc (`ydoc`); der Editor bindet sich daran.
 *   Ohne `live` (Tabellen) dient die Verbindung nur der Anwesenheit.
 * - `users`: die anderen, die die Seite gerade offen haben (Awareness), je Person
 *   einmal — auch wenn jemand mehrere Tabs offen hat.
 * - Schließt der Server mit Code 4000 (ToTeam hat den Inhalt selbst geändert,
 *   z.B. Version wiederhergestellt), wird ein frisches Y.Doc aufgebaut
 *   (`generation` zählt hoch → der Editor wird neu erzeugt). Code 4403: Zugriff entzogen.
 */
export function useTextCollab(getInfo, getMode) {
  const provider = shallowRef(null)
  const ydoc = shallowRef(null)
  const generation = ref(0)
  const status = ref('off') // off | connecting | connected | disconnected | denied
  const synced = ref(false)
  const readOnly = ref(false)
  const users = ref([])

  async function token() {
    return getAccessToken() || (await refreshAccessToken())?.accessToken || ''
  }

  function updateUsers() {
    const awareness = provider.value?.awareness
    if (!awareness) {
      users.value = []
      return
    }
    const own = awareness.clientID
    const myId = getInfo()?.user?.id
    const byUser = new Map()
    awareness.getStates().forEach((state, clientId) => {
      // Eigenes Feld: "user" belegt die Cursor-Erweiterung (nur Name + Farbe)
      const user = state.presence
      if (clientId === own || !user?.id || user.id === myId) return
      const existing = byUser.get(user.id)
      // Mehrere Tabs derselben Person: "bearbeitet" gewinnt
      if (!existing || (state.mode === 'edit' && existing.mode !== 'edit')) {
        byUser.set(user.id, { ...user, mode: state.mode || 'view' })
      }
    })
    users.value = [...byUser.values()].sort((a, b) => a.name.localeCompare(b.name, 'de'))
  }

  function publishPresence() {
    const info = getInfo()
    if (!provider.value || !info) return
    provider.value.setAwarenessField('presence', info.user)
    provider.value.setAwarenessField('mode', getMode?.() || 'view')
  }

  function connect() {
    const info = getInfo()
    if (!info?.url) return
    const doc = new Y.Doc()
    const p = new HocuspocusProvider({
      url: info.url,
      name: info.document,
      document: doc,
      token,
      onStatus: ({ status: s }) => {
        if (status.value !== 'denied') status.value = s
      },
      onSynced: ({ state }) => { synced.value = state },
      onAuthenticated: ({ scope }) => { readOnly.value = scope === 'readonly' },
      onAuthenticationFailed: async () => {
        // Abgelaufenes Token: einmal erneuern und neu senden, sonst kein Zugriff
        const fresh = await refreshAccessToken()
        if (fresh?.accessToken && provider.value === p && !p.__retried) {
          p.__retried = true
          p.sendToken()
          return
        }
        status.value = 'denied'
      },
      onAwarenessChange: updateUsers,
      onClose: ({ event }) => {
        if (provider.value !== p) return
        if (event?.code === 4000) {
          // Inhalt wurde von ToTeam ersetzt: frisch anfangen
          reconnectFresh()
        } else if (event?.code === 4403) {
          status.value = 'denied'
          disconnect()
        }
      },
    })
    provider.value = p
    ydoc.value = doc
    publishPresence()
  }

  function disconnect() {
    provider.value?.destroy()
    ydoc.value?.destroy()
    provider.value = null
    ydoc.value = null
    synced.value = false
    users.value = []
  }

  function reconnectFresh() {
    disconnect()
    status.value = 'connecting'
    connect()
    generation.value++
  }

  const enabled = computed(() => !!getInfo()?.url)
  const live = computed(() => !!getInfo()?.live && enabled.value)

  watch(() => getMode?.(), publishPresence)

  if (enabled.value) {
    status.value = 'connecting'
    connect()
  }

  onBeforeUnmount(disconnect)

  return { provider, ydoc, generation, status, synced, readOnly, users, enabled, live, reconnectFresh }
}
