// Zuletzt gewählter Modus einer Text-Seite (Ansicht/Bearbeiten/Kommentieren/Rollen),
// pro Gerät gemerkt: beim Neuladen oder Wechsel auf eine andere Seite geht es darin
// weiter — sofern die Seite das zulässt (sonst Ansicht, ohne den Wunsch zu vergessen).
// "Rollen" gibt es nur bei Skripten und Zeitabläufen, bleibt aber zwischen diesen
// erhalten. Fokus und Lernen gelten nur für ein Skript und werden nicht gemerkt.
const KEY = 'toteam_text_mode'
const REMEMBERED = ['view', 'edit', 'comment', 'roles']

export function storedTextMode() {
  try {
    const value = localStorage.getItem(KEY)
    return REMEMBERED.includes(value) ? value : 'view'
  } catch {
    return 'view'
  }
}

export function rememberTextMode(mode) {
  if (!REMEMBERED.includes(mode)) return
  try {
    localStorage.setItem(KEY, mode)
  } catch {
    // privater Modus o. ä.: dann eben nicht
  }
}
