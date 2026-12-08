import { VueNodeViewRenderer } from '@tiptap/vue-3'
import { ScriptParagraph, ScriptHeading, ScriptBulletList, ScriptOrderedList } from '@shared/textSchema'
import ScriptBlockView from '@components/skript/ScriptBlockView.vue'

// Skript-Seiten: jeder Block der obersten Ebene (Absatz, Überschrift, Liste) ist
// ein "Absatz" des Skripts mit Zeilennummer und kann Sprecher-Rollen tragen
// (`roleIds`) oder eine Regieanweisung sein (`isDirection`). Die Attribute sind
// Teil des gemeinsamen Schemas (@shared/textSchema); hier kommt nur die
// Darstellung dazu. Gespeichert werden sie nur bei Seiten vom Typ `script`.
export const SCRIPT_BLOCK_TYPES = ['paragraph', 'heading', 'bulletList', 'orderedList']

function withScriptView(NodeType) {
  return NodeType.extend({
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

export const ScriptParagraphNode = withScriptView(ScriptParagraph)
export const ScriptHeadingNode = withScriptView(ScriptHeading)
export const ScriptBulletListNode = withScriptView(ScriptBulletList)
export const ScriptOrderedListNode = withScriptView(ScriptOrderedList)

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
