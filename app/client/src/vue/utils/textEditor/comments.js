import { Extension } from '@tiptap/core'
import { Plugin, PluginKey } from '@tiptap/pm/state'
import { Decoration, DecorationSet } from '@tiptap/pm/view'

/**
 * Kommentare im Notizen-Totem: verankert werden sie NICHT im Dokument (dann bräuchte
 * Kommentieren Schreibrecht und liefe durch Yjs/Allowlist), sondern über die
 * markierte Stelle als Text — `Quote` plus bis zu 60 Zeichen davor (`Prefix`) und
 * danach (`Suffix`). Beim Anzeigen wird die Stelle im aktuellen Text gesucht; gibt
 * es sie mehrfach, gewinnt die mit dem passendsten Umfeld. Ist sie ganz weg
 * (umgeschrieben, gelöscht), ist der Kommentar "losgelöst" und steht nur noch
 * in der Liste.
 */

export const CONTEXT_LENGTH = 60
const BLOCK_SEPARATOR = '\n'
const INLINE_NODE = '￼'

/**
 * Text des ganzen Dokuments mit Zuordnung Zeichen → Dokumentposition. Absätze
 * werden mit "\n" getrennt, damit eine Stelle nicht über Absatzgrenzen hinweg
 * "zufällig" passt; Inline-Knoten (Seitenlinks, Umbrüche) sind ein Platzhalter.
 */
export function buildTextIndex(doc) {
  let text = ''
  const positions = []
  doc.descendants((node, pos) => {
    if (!node.isTextblock) return true
    if (text) {
      text += BLOCK_SEPARATOR
      positions.push(pos)
    }
    node.forEach((child, offset) => {
      if (child.isText) {
        for (let i = 0; i < child.text.length; i++) positions.push(pos + 1 + offset + i)
        text += child.text
      } else {
        positions.push(pos + 1 + offset)
        text += INLINE_NODE
      }
    })
    return false
  })
  return { text, positions }
}

/** Index des ersten Zeichens, dessen Dokumentposition ≥ pos ist */
function charIndexAt(index, pos) {
  let lo = 0
  let hi = index.positions.length
  while (lo < hi) {
    const mid = (lo + hi) >> 1
    if (index.positions[mid] < pos) lo = mid + 1
    else hi = mid
  }
  return lo
}

/**
 * Anker aus einem Dokumentbereich: { quote, prefix, suffix } oder null, wenn
 * darin kein Text steht. Leerraum am Rand wird abgeschnitten (der Server trimmt
 * das Zitat ebenfalls).
 */
export function anchorFromRange(doc, from, to) {
  const index = buildTextIndex(doc)
  let start = charIndexAt(index, from)
  let end = charIndexAt(index, to)
  while (start < end && /\s/.test(index.text[start])) start++
  while (end > start && /\s/.test(index.text[end - 1])) end--
  if (start >= end) return null
  return {
    quote: index.text.slice(start, end),
    prefix: index.text.slice(Math.max(0, start - CONTEXT_LENGTH), start),
    suffix: index.text.slice(end, end + CONTEXT_LENGTH),
  }
}

/** Wie viele Zeichen von a's Ende mit b's Ende übereinstimmen */
function commonSuffix(a, b) {
  let n = 0
  while (n < a.length && n < b.length && a[a.length - 1 - n] === b[b.length - 1 - n]) n++
  return n
}

function commonPrefix(a, b) {
  let n = 0
  while (n < a.length && n < b.length && a[n] === b[n]) n++
  return n
}

/** Bereich { from, to } eines Kommentars im Index, oder null (losgelöst) */
export function resolveAnchor(index, comment) {
  const quote = comment.Quote || ''
  if (!quote) return null
  const prefix = comment.Prefix || ''
  const suffix = comment.Suffix || ''
  let best = -1
  let bestScore = -1
  let at = index.text.indexOf(quote)
  while (at !== -1) {
    const score = commonSuffix(index.text.slice(Math.max(0, at - prefix.length), at), prefix)
      + commonPrefix(index.text.slice(at + quote.length, at + quote.length + suffix.length), suffix)
    if (score > bestScore) {
      best = at
      bestScore = score
    }
    at = index.text.indexOf(quote, at + 1)
  }
  if (best === -1) return null
  return { from: index.positions[best], to: index.positions[best + quote.length - 1] + 1 }
}

/** Alle Kommentare auflösen: Map id → { from, to } (losgelöste fehlen) */
export function resolveAll(doc, comments) {
  const index = buildTextIndex(doc)
  const ranges = new Map()
  for (const comment of comments) {
    const range = resolveAnchor(index, comment)
    if (range) ranges.set(comment.ID, range)
  }
  return ranges
}

export const commentsKey = new PluginKey('textComments')

/**
 * Markierungen der kommentierten Stellen. Die Bereiche setzt TextEditor per
 * Meta ({ ranges: [{ id, from, to }], activeId }); zwischen zwei Neuberechnungen
 * wandern sie mit Änderungen am Dokument mit.
 */
export const CommentHighlights = Extension.create({
  name: 'commentHighlights',

  addProseMirrorPlugins() {
    const build = (doc, ranges, activeId) => DecorationSet.create(doc, ranges
      .filter(r => r.to > r.from && r.to <= doc.content.size)
      .map(r => Decoration.inline(r.from, r.to, {
        class: `text-comment-mark${r.id === activeId ? ' is-active' : ''}${r.id === 'draft' ? ' is-draft' : ''}`,
        'data-comment-id': String(r.id),
      })))

    return [
      new Plugin({
        key: commentsKey,
        state: {
          init: () => DecorationSet.empty,
          apply(tr, set) {
            const meta = tr.getMeta(commentsKey)
            if (meta) return build(tr.doc, meta.ranges, meta.activeId)
            return set.map(tr.mapping, tr.doc)
          },
        },
        props: {
          decorations: state => commentsKey.getState(state),
        },
      }),
    ]
  },
})
