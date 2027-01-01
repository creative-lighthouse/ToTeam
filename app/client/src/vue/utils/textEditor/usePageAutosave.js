import { ref, onBeforeUnmount } from 'vue'
import { apiGet } from '@utils/api'
import { useTextStore } from '@stores/text'

/**
 * Speichert Änderungen an einer Text-Seite verzögert (Autosave) und erkennt,
 * wenn jemand anderes inzwischen gespeichert hat:
 *
 * - `queue({ Title?, Icon?, Content? })` merkt Felder vor, gespeichert wird nach `delay` ms.
 * - Gespeichert wird immer mit `BaseVersion` = der Version, auf der man arbeitet.
 *   Antwortet der Server mit 409, wechselt der Zustand auf `conflict` und
 *   `conflict.value` enthält den Stand der anderen Person. Dann entscheidet man:
 *   `overwrite()` (eigene Fassung erzwingen) oder `takeTheirs()` (eigene verwerfen).
 * - Alle `pollInterval` ms wird der Stand geprüft (`text/status`). Hat jemand
 *   gespeichert und man selbst nichts Ungespeichertes, wird der neue Inhalt
 *   still übernommen (`onRemoteChange`); sonst gibt es den Konflikt sofort.
 *
 * @param {() => object} getPage   aktuelle Seite (Store-Objekt mit ID/Version)
 * @param {{ onRemoteChange: (page) => void, delay?: number, pollInterval?: number }} options
 */
export function usePageAutosave(getPage, { onRemoteChange, delay = 1000, pollInterval = 20000, checkVersion = () => true } = {}) {
  const store = useTextStore()
  const state = ref('idle') // idle | pending | saving | saved | error | conflict
  const error = ref(null)
  const conflict = ref(null) // { page, error }

  let pending = {}
  let timer = null
  let chain = Promise.resolve()
  let pollTimer = null

  function hasPending() {
    return Object.keys(pending).length > 0
  }

  function queue(fields) {
    pending = { ...pending, ...fields }
    if (state.value === 'conflict') return
    state.value = 'pending'
    clearTimeout(timer)
    timer = setTimeout(() => enqueue(false), delay)
  }

  function enqueue(force) {
    chain = chain.then(() => save(force))
    return chain
  }

  async function save(force) {
    const page = getPage()
    if (!page || !hasPending()) {
      if (state.value === 'pending') state.value = 'saved'
      return
    }
    const data = pending
    pending = {}
    state.value = 'saving'
    try {
      const response = await store.savePage(page.ID, { ...data, BaseVersion: checkVersion() ? page.Version : undefined, Force: force || undefined })
      if (response?.conflict) {
        pending = { ...data, ...pending }
        conflict.value = { page: response.page, error: response.error }
        state.value = 'conflict'
        return
      }
      if (!response?.success) {
        pending = { ...data, ...pending }
        error.value = response?.error || 'Speichern fehlgeschlagen'
        state.value = 'error'
        return
      }
      error.value = null
      state.value = hasPending() ? 'pending' : 'saved'
    } catch (err) {
      pending = { ...data, ...pending }
      error.value = err.message
      state.value = 'error'
    }
  }

  /** Sofort speichern (vor Moduswechsel/Verlassen der Seite) */
  async function flush() {
    clearTimeout(timer)
    if (state.value === 'conflict') return
    await enqueue(false)
  }

  /** Konflikt: eigene Fassung trotzdem speichern */
  async function overwrite() {
    conflict.value = null
    state.value = 'pending'
    await enqueue(true)
  }

  /** Konflikt: Fassung der anderen Person übernehmen, eigene Änderungen verwerfen */
  function takeTheirs() {
    const theirs = conflict.value?.page
    pending = {}
    conflict.value = null
    state.value = 'saved'
    if (theirs) {
      Object.assign(getPage(), theirs)
      onRemoteChange?.(theirs)
    }
  }

  async function poll() {
    const page = getPage()
    if (!page || document.hidden || state.value === 'saving' || state.value === 'conflict') return
    try {
      const status = await apiGet(`/notes/status/${page.ID}`, false)
      if (!status || status.Version === undefined || status.Version <= page.Version) return
      const fresh = await store.fetchPage(page.Hash)
      const freshPage = fresh?.page
      if (!freshPage) return
      if (hasPending()) {
        conflict.value = { page: freshPage, error: `${freshPage.LastEditedBy?.Name || 'Jemand'} hat die Seite gerade geändert.` }
        state.value = 'conflict'
        clearTimeout(timer)
      } else {
        onRemoteChange?.(freshPage)
      }
    } catch {
      // offline o.ä. — beim nächsten Mal wieder
    }
  }

  function startPolling() {
    stopPolling()
    pollTimer = setInterval(poll, pollInterval)
  }

  function stopPolling() {
    clearInterval(pollTimer)
    pollTimer = null
  }

  function onVisibility() {
    if (!document.hidden) poll()
  }
  document.addEventListener('visibilitychange', onVisibility)

  onBeforeUnmount(() => {
    stopPolling()
    document.removeEventListener('visibilitychange', onVisibility)
  })

  return { state, error, conflict, queue, flush, overwrite, takeTheirs, startPolling, stopPolling, hasPending, poll }
}
