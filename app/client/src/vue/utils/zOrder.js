// Stapelreihenfolge auf Whiteboards und Sitzplänen: Die Reihenfolge im
// items-Array ist die Zeichenreihenfolge — das letzte Element liegt oben.
// Diese Hilfen ordnen die Auswahl darin um, ohne die Objekte selbst zu
// ersetzen (Auswahl und laufende Zeigeraktionen verweisen auf sie).

/** Befehle für Werkzeugleisten und Tastenkürzel */
export const Z_ORDER_ACTIONS = [
  { key: 'front', label: 'Ganz nach vorne', shortcut: 'Strg+Umschalt+]' },
  { key: 'forward', label: 'Eine Ebene nach vorne', shortcut: 'Strg+]' },
  { key: 'backward', label: 'Eine Ebene nach hinten', shortcut: 'Strg+[' },
  { key: 'back', label: 'Ganz nach hinten', shortcut: 'Strg+Umschalt+[' },
]

/**
 * Tastenkürzel → Befehl oder null. Nach dem Zeichen, nicht nach der Taste:
 * Auf deutschen Tastaturen liegen [ und ] auf AltGr+8/9 (AltGr meldet sich
 * als Strg+Alt), und die physische ]-Taste der US-Belegung ist hier das +,
 * dessen Strg+ zum Zoomen des Browsers bleiben soll. Mit Umschalt werden
 * [ ] auf US-Tastaturen zu { }.
 */
export function zOrderShortcut(event) {
  if (!(event.ctrlKey || event.metaKey)) return null
  if (event.key === ']' || event.key === '}') return event.shiftKey || event.key === '}' ? 'front' : 'forward'
  if (event.key === '[' || event.key === '{') return event.shiftKey || event.key === '{' ? 'back' : 'backward'
  return null
}

/** Achsenparalleles Rechteck um ein (ggf. um seine Mitte gedrehtes) Element mit x/y = linke obere Ecke. */
function bounds(item) {
  const angle = ((item.rotation || 0) * Math.PI) / 180
  const cos = Math.abs(Math.cos(angle))
  const sin = Math.abs(Math.sin(angle))
  const halfWidth = (item.width * cos + item.height * sin) / 2
  const halfHeight = (item.width * sin + item.height * cos) / 2
  const centerX = item.x + item.width / 2
  const centerY = item.y + item.height / 2
  return { minX: centerX - halfWidth, maxX: centerX + halfWidth, minY: centerY - halfHeight, maxY: centerY + halfHeight }
}

function overlaps(a, b) {
  const boxA = bounds(a)
  const boxB = bounds(b)
  return boxA.minX < boxB.maxX && boxB.minX < boxA.maxX && boxA.minY < boxB.maxY && boxB.minY < boxA.maxY
}

/**
 * Ausgewählte Elemente umordnen.
 *
 * "Eine Ebene" heißt: an dem nächsten nicht ausgewählten Element vorbei, das
 * das Element überlappt — an einem weit entfernten vorbeizuschieben würde man
 * nicht sehen, und der Befehl wirkte kaputt. Überlappt keins, bleibt es, wo es ist.
 *
 * `groupOf` hält Gruppen getrennt, die ohnehin in eigenen Schichten gezeichnet
 * werden (Sitzplan: Grundriss-Bilder immer unter allem anderen): Jede Gruppe
 * behält ihre Plätze im Array, umgeordnet wird nur innerhalb.
 *
 * @param {Array} list Elemente in Stapelreihenfolge (unten → oben)
 * @param {Set<string>} ids ausgewählte ids
 * @param {'front'|'back'|'forward'|'backward'} action
 * @param {(item) => string} [groupOf]
 * @returns {Array|null} neue Reihenfolge, oder null, wenn sich nichts ändert
 */
export function reorderItems(list, ids, action, groupOf = () => '') {
  const slots = new Map()
  list.forEach((item, index) => {
    const group = groupOf(item)
    if (!slots.has(group)) slots.set(group, [])
    slots.get(group).push(index)
  })

  const result = [...list]
  slots.forEach(indices => {
    const sequence = reorderSequence(indices.map(index => list[index]), ids, action)
    indices.forEach((index, position) => { result[index] = sequence[position] })
  })

  return result.some((item, index) => item !== list[index]) ? result : null
}

function reorderSequence(sequence, ids, action) {
  const isSelected = item => ids.has(item.id)
  if (action === 'front') return [...sequence.filter(item => !isSelected(item)), ...sequence.filter(isSelected)]
  if (action === 'back') return [...sequence.filter(isSelected), ...sequence.filter(item => !isSelected(item))]

  const result = [...sequence]
  if (action === 'forward') {
    // Von oben nach unten, damit ein vorgezogenes Element kein anderes der Auswahl überholt
    for (let index = result.length - 1; index >= 0; index--) {
      const item = result[index]
      if (!isSelected(item)) continue
      const target = result.findIndex((other, at) => at > index && !isSelected(other) && overlaps(item, other))
      if (target === -1) continue
      result.splice(index, 1)
      result.splice(target, 0, item)
    }
  } else if (action === 'backward') {
    for (let index = 0; index < result.length; index++) {
      const item = result[index]
      if (!isSelected(item)) continue
      let target = -1
      for (let at = index - 1; at >= 0; at--) {
        if (!isSelected(result[at]) && overlaps(item, result[at])) { target = at; break }
      }
      if (target === -1) continue
      result.splice(index, 1)
      result.splice(target, 0, item)
    }
  }
  return result
}
