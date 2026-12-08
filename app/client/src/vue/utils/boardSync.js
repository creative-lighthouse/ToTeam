// Gemeinsames Arbeiten an einem Board ohne WebSocket.
//
// Jeder Client fragt im Sekundentakt `maps/boardsync` ab. Der Server kennt nur
// ganze Dokumente, die Zusammenführung passiert deshalb hier und je Element:
// Was seit dem letzten erfolgreichen Speichern lokal angefasst wurde, gewinnt;
// alles andere kommt vom Server. Das ist bewusst "der letzte gewinnt, aber
// einzeln pro Element" — zwei Leute an derselben Karte überschreiben sich
// weiterhin, zwei Leute an verschiedenen Karten nicht mehr.

/**
 * @param {Array} local aktueller eigener Stand
 * @param {Array} remote Stand des Servers (bereits normalisiert)
 * @param {Set<string>} pending lokal geändert, noch nicht gespeichert
 * @param {Set<string>} deleted lokal gelöscht, noch nicht gespeichert
 */
export function mergeCollection(local, remote, pending, deleted) {
  const remoteById = new Map(remote.map(entry => [entry.id, entry]))
  const merged = []
  const handled = new Set()

  local.forEach(entry => {
    handled.add(entry.id)
    const incoming = remoteById.get(entry.id)
    if (pending.has(entry.id)) {
      // Eigene, noch nicht gespeicherte Fassung behalten
      merged.push(entry)
    } else if (incoming) {
      // Bestehendes Objekt weiterverwenden statt zu ersetzen: Auswahl und eine
      // laufende Zeigeraktion verweisen darauf
      Object.assign(entry, incoming)
      merged.push(entry)
    }
    // sonst: jemand anders hat es gelöscht
  })

  remote.forEach(entry => {
    if (!handled.has(entry.id) && !deleted.has(entry.id)) merged.push(entry)
  })

  return merged
}

/**
 * Feste Farbe je Person. Der goldene Winkel sorgt dafür, dass auch
 * aufeinanderfolgende Mitglieds-IDs weit auseinanderliegende Töne bekommen.
 */
export function presenceColor(memberId) {
  return `hsl(${Math.round((Number(memberId) * 137.508) % 360)} 65% 45%)`
}
