import { Placeholder } from '@tiptap/extensions'
import { textSchemaExtensions } from '@shared/textSchema'
import { TextImage, PageLink, Callout } from '@utils/textEditor/nodes'
import { SlashCommand, PageLinkSuggestion } from '@utils/textEditor/suggestions'
import { FindFlash } from '@utils/textEditor/findInDoc'
import {
  ScriptParagraphNode,
  ScriptHeadingNode,
  ScriptBulletListNode,
  ScriptOrderedListNode,
  ScriptTimecodeNode,
} from '@utils/textEditor/scriptNodes'

/**
 * Alle Erweiterungen des Text-Editors: das gemeinsame Schema (@shared/textSchema,
 * dasselbe wie im Hocuspocus-Server) plus Darstellung und Bedienung im Browser.
 *
 * @param {object} options
 * @param {object} options.ctx   Editor-Kontext (Bild-Upload usw., siehe TextEditor.vue)
 * @param {() => Array} options.pages  Seiten für "[[" (Seitenlinks)
 * @param {boolean} options.script  Skript-Seite: Blöcke mit Rollen/Regieanweisung und Zeilennummern
 * @param {boolean} options.collaboration  Echtzeit (Yjs): Undo/Redo übernimmt die Collaboration-Erweiterung
 * @param {Array} options.extra  zusätzliche Erweiterungen (z.B. Collaboration)
 */
export function buildTextExtensions({ ctx = {}, pages = () => [], script = false, placeholder = 'Schreibe etwas oder tippe „/“ für Befehle…', collaboration = false, extra = [] } = {}) {
  const overrides = { image: TextImage, pageLink: PageLink, callout: Callout }
  if (script) {
    Object.assign(overrides, {
      paragraph: ScriptParagraphNode,
      heading: ScriptHeadingNode,
      bulletList: ScriptBulletListNode,
      orderedList: ScriptOrderedListNode,
      timecode: ScriptTimecodeNode,
    })
  }
  return [
    ...textSchemaExtensions({ overrides, collaboration }),
    Placeholder.configure({ placeholder, includeChildren: false }),
    SlashCommand.configure({ ctx }),
    PageLinkSuggestion.configure({ pages }),
    FindFlash,
    ...extra,
  ]
}
