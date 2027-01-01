// Suche in den Rollenlisten von Skript und Zeitablauf: alle Wörter müssen im
// Namen, in der Beschreibung oder bei den besetzten Personen vorkommen.

/**
 * @param {string} query Eingabe im Suchfeld
 * @param {string} title Name der Rolle bzw. des Charakters
 * @param {{ Description?: string, Members?: { Name: string }[] }|null} role Skript-Rolle, falls es eine ist
 */
export function matchesRoleSearch(query, title, role = null) {
  const words = query.trim().toLowerCase().split(/\s+/).filter(Boolean)
  if (!words.length) return true
  const haystack = [title, role?.Description, ...(role?.Members ?? []).map(member => member.Name)]
    .filter(Boolean)
    .join(' ')
    .toLowerCase()
  return words.every(word => haystack.includes(word))
}
