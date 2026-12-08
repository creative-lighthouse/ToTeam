import { Extension } from '@tiptap/core'
import { Plugin, PluginKey } from '@tiptap/pm/state'
import { Decoration, DecorationSet } from '@tiptap/pm/view'

// Fundstellen der Suche anspringen: das n-te Vorkommen (0-basiert, Groß-/Klein-
// schreibung egal) eines Begriffs im Dokument finden und kurz aufleuchten lassen.
// Gezählt wird wie im Server (TextApiController::matches) in Dokument-Reihenfolge.

/** { from, to } des n-ten Vorkommens oder null */
export function findOccurrence(doc, term, occurrence = 0) {
  const needle = String(term || '').toLowerCase()
  if (!needle) return null
  let count = 0
  let found = null
  doc.descendants((node, pos) => {
    if (found) return false
    if (!node.isTextblock) return true
    // Text des Absatzes mit Zuordnung Zeichen → Dokumentposition
    let text = ''
    const positions = []
    node.forEach((child, offset) => {
      if (child.isText) {
        for (let i = 0; i < child.text.length; i++) positions.push(pos + 1 + offset + i)
        text += child.text
      } else {
        // Seitenlinks, Zeilenumbrüche: Trenner, der nichts matcht
        positions.push(pos + 1 + offset)
        text += '\u0000'
      }
    })
    const lower = text.toLowerCase()
    let index = lower.indexOf(needle)
    while (index !== -1) {
      if (count === occurrence) {
        found = { from: positions[index], to: positions[index + needle.length - 1] + 1 }
        return false
      }
      count++
      index = lower.indexOf(needle, index + Math.max(1, needle.length))
    }
    return false
  })
  return found
}

const flashKey = new PluginKey('textFindFlash')

/** Kurzes Aufleuchten einer Stelle (Decoration, wird nach einigen Sekunden entfernt) */
export const FindFlash = Extension.create({
  name: 'findFlash',

  addProseMirrorPlugins() {
    return [
      new Plugin({
        key: flashKey,
        state: {
          init: () => DecorationSet.empty,
          apply(tr, set) {
            const meta = tr.getMeta(flashKey)
            if (meta === 'clear') return DecorationSet.empty
            if (meta) return DecorationSet.create(tr.doc, [Decoration.inline(meta.from, meta.to, { class: 'text-find-flash' })])
            return set.map(tr.mapping, tr.doc)
          },
        },
        props: {
          decorations: state => flashKey.getState(state),
        },
      }),
    ]
  },
})

/**
 * Springt zur Fundstelle (scrollt sie in die Mitte) und lässt sie aufleuchten.
 * @returns {boolean} gefunden?
 */
export function jumpToOccurrence(editor, term, occurrence = 0) {
  if (!editor || editor.isDestroyed) return false
  const range = findOccurrence(editor.state.doc, term, occurrence) ?? (occurrence > 0 ? findOccurrence(editor.state.doc, term, 0) : null)
  if (!range) return false
  editor.view.dispatch(editor.state.tr.setMeta(flashKey, range))
  const dom = editor.view.domAtPos(range.from)
  const element = dom.node.nodeType === 1 ? dom.node : dom.node.parentElement
  element?.scrollIntoView({ behavior: 'smooth', block: 'center' })
  setTimeout(() => {
    if (!editor.isDestroyed) editor.view.dispatch(editor.state.tr.setMeta(flashKey, 'clear'))
  }, 3000)
  return true
}
