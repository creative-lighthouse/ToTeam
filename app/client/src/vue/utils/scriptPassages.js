// Zeitmarken eines Skripts für den Rollen-Player: aus der Folge von Marken und
// Textstücken (TextContent::timecodeTokens() im Backend) werden die Abschnitte
// EINER Rolle. Zeitmarken gelten je Rolle: eine Marke zählt nur im Player der
// Rolle(n), in deren Absatz sie steht — jede Rolle hat ihr eigenes Tempo, und
// ihre Texte stehen oft an ganz verschiedenen Stellen des Skripts.

/**
 * @param tokens   [{ t: 'mark', time, run, block, roles } | { t: 'text', block, roles, direction, heading, text }]
 * @param roleId   Rolle, deren Abschnitte gesucht sind; 0 = der Text in Absätzen ohne Rolle
 *                 (Erzählung, Regie)
 * @param run      Durchlauf des Ablaufs (1, 2, …): von den eigenen Marken gelten die für
 *                 alle (run 0) und die für diesen. `null` = alle Durchläufe zusammen.
 *                 Der Durchlauf gilt für die ganze Show — z.B. die n-te Gästegruppe —,
 *                 nicht nur für den n-ten Verlauf der Rolle: auch eine Rolle mit einem
 *                 einzigen Verlauf kann Marken für Durchlauf 3 haben.
 * @param duration Ende des Ablaufs (Sekunden) — so lange gilt der letzte Abschnitt
 * @returns [{ time, end, pieces: [{ block, roles, direction, heading, text }] }], nach Zeit sortiert
 *
 * Ein Abschnitt beginnt an einer eigenen Marke und reicht im Skript bis zur
 * nächsten eigenen. Text anderer Rollen dazwischen gehört zum Mitlesen dazu —
 * außer er hat eine eigene Marke, deren Zeit nicht in diesen Abschnitt fällt:
 * dann spielt er zu einer anderen Zeit, und der Abschnitt endet dort. Auch an
 * einer Überschrift (neue Szene) endet er. Text vor der ersten eigenen Marke
 * gehört zu keinem Abschnitt.
 */
export function scriptPassages(tokens, roleId, run, duration) {
  const own = roles => (roleId ? !!roles?.includes(roleId) : !roles?.length)
  // 1. Eigene Abschnitte mit ihren Teilen; ein Teil beginnt an einer fremden Marke (`at` = deren Zeit)
  const passages = []
  let current = null
  for (const token of tokens ?? []) {
    if (token.t === 'mark') {
      if (own(token.roles)) {
        // Eigene Marke eines anderen Durchlaufs: überlesen, der Text läuft weiter
        if (run !== null && token.run && token.run !== run) continue
        current = { time: token.time, end: duration, parts: [{ at: null, pieces: [] }] }
        passages.push(current)
      } else if (current) {
        current.parts.push({ at: token.time, pieces: [] })
      }
      continue
    }
    if (!current) continue
    if (token.heading) {
      current = null
      continue
    }
    const pieces = current.parts.at(-1).pieces
    const last = pieces.at(-1)
    // Derselbe Block, nur durch eine Marke getrennt: ein Stück
    if (last && last.block === token.block) last.text += ` ${token.text}`
    else pieces.push({ ...token })
  }

  // 2. Zeitlich ordnen; jeder Abschnitt gilt bis zum nächsten
  const sorted = passages.sort((a, b) => a.time - b.time)
  sorted.forEach((passage, index) => {
    passage.end = Math.max(passage.time, sorted[index + 1]?.time ?? duration)
  })

  // 3. Fremd getakteter Text zählt nur, solange seine Zeit in den Abschnitt fällt
  return sorted
    .map((passage) => {
      const pieces = []
      for (const part of passage.parts) {
        if (part.at !== null && (part.at < passage.time || part.at >= passage.end)) break
        for (const piece of part.pieces) {
          const last = pieces.at(-1)
          if (last && last.block === piece.block) last.text += ` ${piece.text}`
          else pieces.push(piece)
        }
      }
      return { time: passage.time, end: passage.end, pieces }
    })
    .filter(passage => passage.pieces.length)
}

/** Index des Abschnitts, der zur Zeit `at` gilt (-1 vor dem ersten) */
export function passageAt(passages, at) {
  return passages.findLastIndex(passage => passage.time <= at)
}
