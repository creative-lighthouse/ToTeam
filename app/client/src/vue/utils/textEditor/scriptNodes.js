import Paragraph from '@tiptap/extension-paragraph'
import Heading from '@tiptap/extension-heading'
import { BulletList, OrderedList } from '@tiptap/extension-list'
import { VueNodeViewRenderer } from '@tiptap/vue-3'
import ScriptBlockView from '@components/skript/ScriptBlockView.vue'

// Skript-Seiten: jeder Block der obersten Ebene (Absatz, Überschrift, Liste) ist
// ein "Absatz" des Skripts mit Zeilennummer und kann Sprecher-Rollen tragen
// (`roleIds`) oder eine Regieanweisung sein (`isDirection`). Beides speichert der
// Server nur bei Seiten vom Typ `script` (App\Text\TextContent).
export const SCRIPT_BLOCK_TYPES = ['paragraph', 'heading', 'bulletList', 'orderedList']

function withScriptAttributes(NodeType) {
  return NodeType.extend({
    addAttributes() {
      return {
        ...this.parent?.(),
        // keepOnSplit: false — Enter mitten im Absatz soll die Rollen nicht auf den neuen Absatz kopieren
        roleIds: {
          default: [],
          keepOnSplit: false,
          parseHTML: el => (el.getAttribute('data-role-ids') || '').split(',').filter(Boolean).map(Number),
          renderHTML: attrs => (attrs.roleIds?.length ? { 'data-role-ids': attrs.roleIds.join(',') } : {}),
        },
        isDirection: {
          default: false,
          keepOnSplit: false,
          parseHTML: el => el.getAttribute('data-is-direction') === '1',
          renderHTML: attrs => (attrs.isDirection ? { 'data-is-direction': '1' } : {}),
        },
      }
    },
    addNodeView() {
      return VueNodeViewRenderer(ScriptBlockView, {
        // Ändert sich nur die Überschriften-Ebene, rendert die Node-View ein anderes
        // Element (<h2>/<h3>) — ProseMirror würde sonst ins alte, ausgehängte schreiben.
        update: ({ oldNode, newNode, updateProps }) => {
          if (oldNode.type !== newNode.type || oldNode.attrs.level !== newNode.attrs.level) {
            return false
          }
          updateProps()
          return true
        },
      })
    },
  })
}

export const ScriptParagraphNode = withScriptAttributes(Paragraph)
export const ScriptHeadingNode = withScriptAttributes(Heading)
export const ScriptBulletListNode = withScriptAttributes(BulletList)
export const ScriptOrderedListNode = withScriptAttributes(OrderedList)

/** Zählt der Block bei den Zeilennummern? (Regieanweisungen und Überschriften nicht) */
export function countsTowardsNumbering(node) {
  return SCRIPT_BLOCK_TYPES.includes(node.type.name) && !node.attrs.isDirection && node.type.name !== 'heading'
}

/** Überschriften der obersten Ebene fürs Inhaltsverzeichnis: { index, level, text } */
export function scriptTocEntries(doc) {
  const entries = []
  doc.forEach((node, _pos, index) => {
    if (node.type.name === 'heading') {
      entries.push({ index, level: node.attrs.level, text: node.textContent })
    }
  })
  return entries
}
