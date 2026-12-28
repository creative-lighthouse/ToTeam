// Dark Mode: gespeichert pro Gerät in localStorage ('theme' = 'dark' | 'light'),
// aktiv über die Klasse `theme--dark` am body (Farbwerte in scss/base/variables.scss).
// app.js setzt das gespeicherte Theme vor dem Mounten, damit es auf jeder Seite
// (auch Login) von Anfang an gilt und alle Komponenten den richtigen Zustand lesen.
import { ref, computed } from 'vue'

const STORAGE_KEY = 'theme'

// Reaktiver Zustand, damit alle Schalter (Profilmenü, Einstellungen) gleich stehen
const darkModeState = ref(false)

/** Beschreibbares computed für v-model: liest/setzt den Dark Mode */
export function useDarkMode() {
  return computed({
    get: () => darkModeState.value,
    set: enabled => setDarkMode(enabled),
  })
}

export function isDarkMode() {
  return document.body.classList.contains('theme--dark')
}

export function setDarkMode(enabled) {
  darkModeState.value = !!enabled
  document.body.classList.toggle('theme--dark', !!enabled)
  try {
    localStorage.setItem(STORAGE_KEY, enabled ? 'dark' : 'light')
  } catch {
    // z.B. privater Modus: gilt dann nur für diese Sitzung
  }
}

export function applyStoredTheme() {
  let stored = null
  try {
    stored = localStorage.getItem(STORAGE_KEY)
  } catch {
    // kein Zugriff auf localStorage → helles Theme
  }
  darkModeState.value = stored === 'dark'
  document.body.classList.toggle('theme--dark', stored === 'dark')
}
