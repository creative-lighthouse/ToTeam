import { Extension } from '@tiptap/core'
import { Plugin, PluginKey } from '@tiptap/pm/state'
import { Decoration, DecorationSet } from '@tiptap/pm/view'
import { buildTextIndex } from '@utils/textEditor/comments'

/**
 * Änderungen zwischen zwei Versionen einer Text-Seite hervorheben: wortweiser
 * Vergleich des reinen Texts (Absätze getrennt), angezeigt in der neueren
 * Fassung — Eingefügtes grün hinterlegt, Gelöschtes rot durchgestrichen an der
 * Stelle, an der es stand. Formatierungen, Bilder und Tabellenaufbau zählen
 * nicht als Änderung (nur ihr Text).
 */

// Wörter, Leerraum und einzelne Satzzeichen sind je ein Token
const TOKEN = /\n|[^\S\n]+|[\p{L}\p{N}_]+|[^\s\p{L}\p{N}_]/gu

function tokenize(text) {
  const tokens = []
  for (const match of text.matchAll(TOKEN)) tokens.push({ text: match[0], start: match.index })
  return tokens
}

// Mehr Unterschiede werden nicht einzeln gesucht (Myers' Speicherbedarf wächst mit D)
const MAX_EDIT_DISTANCE = 1500

/**
 * Myers-Diff zweier String-Arrays. Liefert die Operationen als
 * [{ type: 'equal'|'insert'|'delete', a: [start, end), b: [start, end) }].
 */
export function diffTokens(a, b) {
  // Gemeinsamer Anfang und gemeinsames Ende vorweg (der Normalfall bei kleinen Änderungen)
  let start = 0
  while (start < a.length && start < b.length && a[start] === b[start]) start++
  let endA = a.length
  let endB = b.length
  while (endA > start && endB > start && a[endA - 1] === b[endB - 1]) {
    endA--
    endB--
  }

  const ops = []
  const push = (type, a0, a1, b0, b1) => {
    if (a1 <= a0 && b1 <= b0) return
    const last = ops[ops.length - 1]
    if (last && last.type === type && last.a[1] === a0 && last.b[1] === b0) {
      last.a[1] = a1
      last.b[1] = b1
    } else {
      ops.push({ type, a: [a0, a1], b: [b0, b1] })
    }
  }
  push('equal', 0, start, 0, start)

  const n = endA - start
  const m = endB - start
  // k läuft nur über -D…D: Speicher hängt an der Zahl der Unterschiede, nicht an der Textlänge
  const maxD = Math.min(n + m, MAX_EDIT_DISTANCE)
  const offset = maxD + 1
  let v = new Int32Array(2 * maxD + 3)
  const trace = []
  let found = n === 0 && m === 0

  for (let d = 0; d <= maxD && !found; d++) {
    trace.push(v.slice())
    for (let k = -d; k <= d; k += 2) {
      let x = k === -d || (k !== d && v[offset + k - 1] < v[offset + k + 1])
        ? v[offset + k + 1]
        : v[offset + k - 1] + 1
      let y = x - k
      while (x < n && y < m && a[start + x] === b[start + y]) {
        x++
        y++
      }
      v[offset + k] = x
      if (x >= n && y >= m) {
        found = true
        break
      }
    }
  }

  if (!found) {
    // Zu verschieden: Mittelteil als ersetzt werten
    push('delete', start, endA, start, start)
    push('insert', endA, endA, start, endB)
  } else {
    // Weg rückwärts nachgehen
    const steps = []
    let x = n
    let y = m
    for (let d = trace.length - 1; d >= 0 && (x > 0 || y > 0); d--) {
      v = trace[d]
      const k = x - y
      const prevK = k === -d || (k !== d && v[offset + k - 1] < v[offset + k + 1]) ? k + 1 : k - 1
      const prevX = v[offset + prevK]
      const prevY = prevX - prevK
      while (x > prevX && y > prevY) {
        steps.push(['equal', x - 1, y - 1])
        x--
        y--
      }
      if (d > 0) {
        if (x === prevX) steps.push(['insert', x, y - 1])
        else steps.push(['delete', x - 1, y])
      }
      x = prevX
      y = prevY
    }
    for (let i = steps.length - 1; i >= 0; i--) {
      const [type, sx, sy] = steps[i]
      const ax = start + sx
      const by = start + sy
      if (type === 'equal') push('equal', ax, ax + 1, by, by + 1)
      else if (type === 'insert') push('insert', ax, ax, by, by + 1)
      else push('delete', ax, ax + 1, by, by)
    }
  }

  push('equal', endA, a.length, endB, b.length)
  return ops
}

/**
 * Änderungen von `oldDoc` zu `newDoc` als Bereiche in `newDoc`:
 * { inserts: [{ from, to }], deletes: [{ pos, text }], counts: { inserted, deleted } }
 * (counts in Wörtern).
 */
export function computeDocDiff(oldDoc, newDoc) {
  const oldIndex = buildTextIndex(oldDoc)
  const newIndex = buildTextIndex(newDoc)
  const oldTokens = tokenize(oldIndex.text)
  const newTokens = tokenize(newIndex.text)
  const ops = diffTokens(oldTokens.map(t => t.text), newTokens.map(t => t.text))

  const isWord = text => /[\p{L}\p{N}]/u.test(text)
  const charOf = i => (i < newTokens.length ? newTokens[i].start : newIndex.text.length)
  const positionOfChar = i => newIndex.positions[i]
  const isSeparator = i => newIndex.text[i] === '\n'

  /** Inline-Position für gelöschten Text vor Zeichen i der neuen Fassung */
  function deletionPos(i) {
    if (i < newIndex.text.length && !isSeparator(i)) return positionOfChar(i)
    if (i > 0 && !isSeparator(i - 1)) return positionOfChar(i - 1) + 1
    if (i + 1 < newIndex.text.length) return positionOfChar(i + 1)
    return null
  }

  const inserts = []
  const deletes = []
  const counts = { inserted: 0, deleted: 0 }
  for (const op of ops) {
    if (op.type === 'insert') {
      const words = newTokens.slice(op.b[0], op.b[1])
      counts.inserted += words.filter(t => isWord(t.text)).length
      // Nur sichtbare Teile markieren (Absatzwechsel selbst nicht)
      let runStart = null
      for (let i = op.b[0]; i <= op.b[1]; i++) {
        const token = i < op.b[1] ? newTokens[i] : null
        if (token && token.text !== '\n') {
          if (runStart === null) runStart = token.start
          continue
        }
        if (runStart !== null) {
          const endChar = token ? token.start : charOf(op.b[1])
          inserts.push({ from: positionOfChar(runStart), to: positionOfChar(endChar - 1) + 1 })
          runStart = null
        }
      }
    } else if (op.type === 'delete') {
      const removed = oldTokens.slice(op.a[0], op.a[1])
      counts.deleted += removed.filter(t => isWord(t.text)).length
      const text = removed.map(t => (t.text === '\n' ? ' ¶ ' : t.text)).join('').trim()
      if (!text) continue
      const pos = deletionPos(charOf(op.b[0]))
      if (pos !== null) deletes.push({ pos, text })
    }
  }
  return { inserts, deletes, counts }
}

export const versionDiffKey = new PluginKey('textVersionDiff')

/** Markierungen der Änderungen; gesetzt per Meta ({ inserts, deletes } oder null) */
export const VersionDiffHighlights = Extension.create({
  name: 'versionDiffHighlights',

  addProseMirrorPlugins() {
    const build = (doc, diff) => {
      if (!diff) return DecorationSet.empty
      const size = doc.content.size
      const decorations = [
        ...diff.inserts
          .filter(r => r.to > r.from && r.to <= size)
          .map(r => Decoration.inline(r.from, r.to, { class: 'text-diff-ins' })),
        ...diff.deletes
          .filter(d => d.pos >= 0 && d.pos <= size)
          .map((d, i) => Decoration.widget(d.pos, () => {
            const el = document.createElement('del')
            el.className = 'text-diff-del'
            el.textContent = d.text
            return el
          }, { side: -1, key: `del-${i}-${d.pos}`, ignoreSelection: true })),
      ]
      return DecorationSet.create(doc, decorations)
    }

    return [
      new Plugin({
        key: versionDiffKey,
        state: {
          init: () => DecorationSet.empty,
          apply(tr, set) {
            const meta = tr.getMeta(versionDiffKey)
            if (meta !== undefined) return build(tr.doc, meta)
            return set.map(tr.mapping, tr.doc)
          },
        },
        props: {
          decorations: state => versionDiffKey.getState(state),
        },
      }),
    ]
  },
})

/**
 * Zellen einer Tabelle, die sich gegenüber der vorherigen Fassung geändert
 * haben: Map ref → 'added' | 'changed' | 'removed' (nur Inhalt, nicht Format).
 */
export function diffSheetCells(oldContent, newContent) {
  const oldCells = oldContent?.cells || {}
  const newCells = newContent?.cells || {}
  const value = cell => (cell?.v === undefined || cell?.v === null ? '' : String(cell.v))
  const changes = new Map()
  for (const ref of new Set([...Object.keys(oldCells), ...Object.keys(newCells)])) {
    const before = value(oldCells[ref])
    const after = value(newCells[ref])
    if (before === after) continue
    changes.set(ref, !before ? 'added' : !after ? 'removed' : 'changed')
  }
  return changes
}
