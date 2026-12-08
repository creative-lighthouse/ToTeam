import StarterKit from '@tiptap/starter-kit'
import TextAlign from '@tiptap/extension-text-align'
import Highlight from '@tiptap/extension-highlight'
import { TableKit } from '@tiptap/extension-table'
import { TaskList, TaskItem } from '@tiptap/extension-list'
import { Placeholder } from '@tiptap/extensions'
import { TextImage, PageLink, Callout, Decision } from '@utils/textEditor/nodes'
import { SlashCommand, PageLinkSuggestion } from '@utils/textEditor/suggestions'
import {
  ScriptParagraphNode,
  ScriptHeadingNode,
  ScriptBulletListNode,
  ScriptOrderedListNode,
} from '@utils/textEditor/scriptNodes'

/**
 * Alle Erweiterungen des Text-Editors. Was der Editor erzeugen kann, muss der
 * Server erlauben (App\Text\TextContent) — neue Nodes/Marks/Attribute also dort
 * eintragen.
 *
 * @param {object} options
 * @param {object} options.ctx   Editor-Kontext (Bild-Upload usw., siehe TextEditor.vue)
 * @param {() => Array} options.pages  Seiten für "[[" (Seitenlinks)
 * @param {boolean} options.script  Skript-Seite: Blöcke mit Rollen/Regieanweisung und Zeilennummern
 * @param {boolean} options.collaboration  Echtzeit (Yjs): eigenes Undo/Redo der Collaboration-Erweiterung
 * @param {Array} options.extra  zusätzliche Erweiterungen (z.B. Collaboration)
 */
export function buildTextExtensions({ ctx = {}, pages = () => [], script = false, placeholder = 'Schreibe etwas oder tippe „/“ für Befehle…', collaboration = false, extra = [] } = {}) {
  return [
    StarterKit.configure({
      heading: script ? false : { levels: [1, 2, 3, 4] },
      paragraph: script ? false : undefined,
      bulletList: script ? false : undefined,
      orderedList: script ? false : undefined,
      undoRedo: collaboration ? false : undefined,
      link: {
        openOnClick: true,
        autolink: true,
        defaultProtocol: 'https',
        protocols: ['mailto', 'tel'],
        isAllowedUri: (url, helpers) => /^(https?:|mailto:|tel:|\/(?!\/)|#)/i.test(url) && helpers.defaultValidate(url),
        HTMLAttributes: { rel: 'noopener noreferrer nofollow', target: '_blank' },
      },
    }),
    ...(script
      ? [ScriptParagraphNode, ScriptHeadingNode.configure({ levels: [1, 2, 3, 4] }), ScriptBulletListNode, ScriptOrderedListNode]
      : []),
    TextAlign.configure({ types: ['heading', 'paragraph'] }),
    Highlight,
    TaskList,
    TaskItem.configure({ nested: true }),
    TableKit.configure({ table: { resizable: true } }),
    TextImage,
    PageLink,
    Callout,
    Decision,
    Placeholder.configure({ placeholder, includeChildren: false }),
    SlashCommand.configure({ ctx }),
    PageLinkSuggestion.configure({ pages }),
    ...extra,
  ]
}
