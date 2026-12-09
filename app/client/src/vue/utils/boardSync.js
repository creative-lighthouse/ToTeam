// Gemeinsames Arbeiten an einem Board ohne WebSocket.
//
// Jeder Client fragt im Sekundentakt `maps/boardsync` ab. Der Server kennt nur
// ganze Dokumente, die Zusammenführung passiert deshalb hier und je Element:
// Was seit dem letzten erfolgreichen Speichern lokal angefasst wurde, gewinnt;
// alles andere kommt vom Server. Das ist bewusst "der letzte gewinnt, aber
// einzeln pro Element" — zwei Leute an derselben Karte überschreiben sich
// weiterhin, zwei Leute an verschiedenen Karten nicht mehr.

/**
 * Die Reihenfolge ist die Stapelfolge (was später kommt, liegt oben). Wer
 * seit dem letzten Speichern selbst umsortiert hat (`keepLocalOrder`),
 * behält seine Reihenfolge; sonst gilt die des Servers, damit "nach vorne"/
 * "nach hinten" der anderen auch hier ankommt. Nur lokal vorhandene, noch
 * nicht gespeicherte Elemente kommen dann oben drauf.
 *
 * @param {Array} local aktueller eigener Stand
 * @param {Array} remote Stand des Servers (bereits normalisiert)
 * @param {Set<string>} pending lokal geändert, noch nicht gespeichert
 * @param {Set<string>} deleted lokal gelöscht, noch nicht gespeichert
 * @param {boolean} [keepLocalOrder]
 */
export function mergeCollection(local, remote, pending, deleted, keepLocalOrder = true) {
  const remoteById = new Map(remote.map(entry => [entry.id, entry]))
  const localById = new Map(local.map(entry => [entry.id, entry]))

  // Ein Element zusammenführen; null = verworfen
  function resolve(localEntry, incoming) {
    if (localEntry && pending.has(localEntry.id)) {
      // Eigene, noch nicht gespeicherte Fassung behalten
      return localEntry
    }
    if (localEntry && incoming) {
      // Bestehendes Objekt weiterverwenden statt zu ersetzen: Auswahl und eine
      // laufende Zeigeraktion verweisen darauf
      Object.assign(localEntry, incoming)
      return localEntry
    }
    if (incoming && !deleted.has(incoming.id)) return incoming
    // sonst: jemand anders hat es gelöscht (oder wir selbst)
    return null
  }

  const merged = []
  if (keepLocalOrder) {
    local.forEach(entry => {
      const result = resolve(entry, remoteById.get(entry.id))
      if (result) merged.push(result)
    })
    remote.forEach(entry => {
      if (!localById.has(entry.id)) {
        const result = resolve(null, entry)
        if (result) merged.push(result)
      }
    })
  } else {
    remote.forEach(entry => {
      const result = resolve(localById.get(entry.id) ?? null, entry)
      if (result) merged.push(result)
    })
    local.forEach(entry => {
      if (!remoteById.has(entry.id) && pending.has(entry.id)) merged.push(entry)
    })
  }
  return merged
}

/**
 * Feste Farbe je Person. Der goldene Winkel sorgt dafür, dass auch
 * aufeinanderfolgende Mitglieds-IDs weit auseinanderliegende Töne bekommen.
 */
export function presenceColor(memberId) {
  return `hsl(${Math.round((Number(memberId) * 137.508) % 360)} 65% 45%)`
}
