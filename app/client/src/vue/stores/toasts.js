import { defineStore } from 'pinia'
import { ref } from 'vue'

// Kleine Rückmeldungen unten rechts ("Termin angelegt"), angezeigt von
// components/layout/AppToasts.vue. Aufrufen über utils/toast.js:
//   toast.success('Termin angelegt')
//   toast.error('Nicht gespeichert', { text: e.message })
//   toast.success('Platz A3 anwesend', { action: { label: 'Rückgängig', onClick } })

// Sichtbar bleiben höchstens so viele — die ältesten gehen zuerst
const MAX_VISIBLE = 4
const DEFAULT_DURATION = { success: 3500, info: 3500, warning: 6000, error: 7000 }

export const useToastStore = defineStore('toasts', () => {
  const toasts = ref([])
  const timers = new Map()
  let nextId = 1

  function startTimer(toast, duration) {
    clearTimeout(timers.get(toast.id))
    if (!duration) return
    toast.endsAt = Date.now() + duration
    timers.set(toast.id, setTimeout(() => dismiss(toast.id), duration))
  }

  /**
   * @param {'success'|'info'|'warning'|'error'} kind
   * @param {string} title
   * @param {{ text?: string, action?: { label: string, onClick: Function }, duration?: number, key?: string }} options
   *   `duration` 0 = bleibt, bis man ihn schließt. `key`: ein neuer Toast mit demselben Schlüssel
   *   ersetzt den alten, statt sich dazuzustapeln (z.B. bei schnell aufeinander folgenden Aktionen).
   */
  function show(kind, title, options = {}) {
    if (options.key) {
      const existing = toasts.value.find(entry => entry.key === options.key)
      if (existing) dismiss(existing.id)
    }
    const toast = {
      id: nextId++,
      kind,
      title,
      text: options.text ?? '',
      action: options.action ?? null,
      key: options.key ?? null,
      duration: options.duration ?? DEFAULT_DURATION[kind] ?? 4000,
      remaining: null,
    }
    toasts.value = [...toasts.value, toast].slice(-MAX_VISIBLE)
    // Rausgefallene ohne Timer-Leiche
    const ids = new Set(toasts.value.map(entry => entry.id))
    timers.forEach((timer, id) => { if (!ids.has(id)) { clearTimeout(timer); timers.delete(id) } })
    startTimer(toast, toast.duration)
    return toast.id
  }

  function dismiss(id) {
    clearTimeout(timers.get(id))
    timers.delete(id)
    toasts.value = toasts.value.filter(entry => entry.id !== id)
  }

  /** Beim Überfahren mit der Maus anhalten, damit man in Ruhe lesen / "Rückgängig" treffen kann */
  function pause(id) {
    const toast = toasts.value.find(entry => entry.id === id)
    if (!toast || !toast.duration || !timers.has(id)) return
    clearTimeout(timers.get(id))
    timers.delete(id)
    toast.remaining = Math.max(1000, toast.endsAt - Date.now())
  }

  function resume(id) {
    const toast = toasts.value.find(entry => entry.id === id)
    if (!toast || toast.remaining === null) return
    startTimer(toast, toast.remaining)
    toast.remaining = null
  }

  return { toasts, show, dismiss, pause, resume }
})
