import { Node, mergeAttributes } from '@tiptap/core'
import StarterKit from '@tiptap/starter-kit'
import Paragraph from '@tiptap/extension-paragraph'
import Heading from '@tiptap/extension-heading'
import { BulletList, OrderedList, TaskList, TaskItem } from '@tiptap/extension-list'
import TextAlign from '@tiptap/extension-text-align'
import Highlight from '@tiptap/extension-highlight'
import { TableKit } from '@tiptap/extension-table'

/**
 * Das Schema der Text-Seiten (TipTap/ProseMirror) — ohne Vue, damit es auch
 * der Hocuspocus-Server nutzen kann (Umwandlung JSON ⇄ Yjs). Das Frontend
 * erweitert diese Erweiterungen nur um Darstellung (Node-Views, Slash-Menü,
 * Collaboration), am Schema selbst ändert es nichts — sonst passen Browser und
 * Server nicht mehr zusammen.
 *
 * Was hier dazukommt, muss auch in die Allowlist des Servers
 * (App\Text\TextContent::NODES).
 */

/** Skript-Attribute: Sprecher-Rollen und Regieanweisung an Blöcken der obersten Ebene */
export function withScriptAttributes(NodeType) {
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
  })
}

export const ScriptParagraph = withScriptAttributes(Paragraph)
export const ScriptHeading = withScriptAttributes(Heading)
export const ScriptBulletList = withScriptAttributes(BulletList)
export const ScriptOrderedList = withScriptAttributes(OrderedList)

/** Bild aus dem Bunny-Speicher: im Inhalt nur die ID, nie eine URL */
export const TextImage = Node.create({
  name: 'image',
  group: 'block',
  atom: true,
  draggable: true,
  addAttributes() {
    return {
      imageId: { default: null, parseHTML: el => Number(el.getAttribute('data-image-id')) || null },
      alt: { default: null },
      width: { default: null },
    }
  },
  parseHTML() {
    return [{ tag: 'figure[data-image-id]' }]
  },
  renderHTML({ HTMLAttributes }) {
    return ['figure', mergeAttributes({ 'data-image-id': HTMLAttributes.imageId })]
  },
  addCommands() {
    return {
      insertTextImage: attrs => ({ commands }) => commands.insertContent({ type: this.name, attrs }),
    }
  },
})

/** Link auf eine andere Seite (Titel und Icon werden live aufgelöst) */
export const PageLink = Node.create({
  name: 'pageLink',
  group: 'inline',
  inline: true,
  atom: true,
  selectable: true,
  addAttributes() {
    return {
      pageId: { default: null, parseHTML: el => Number(el.getAttribute('data-page-id')) || null },
    }
  },
  parseHTML() {
    return [{ tag: 'span[data-page-id]' }]
  },
  renderHTML({ HTMLAttributes }) {
    return ['span', mergeAttributes({ 'data-page-id': HTMLAttributes.pageId })]
  },
  renderText({ node }) {
    return `[[${node.attrs.pageId}]]`
  },
})

/** Hinweisbox (info/warning/success/danger) mit beliebigem Inhalt */
export const Callout = Node.create({
  name: 'callout',
  group: 'block',
  content: 'block+',
  defining: true,
  addAttributes() {
    return {
      kind: { default: 'info', parseHTML: el => el.getAttribute('data-kind') || 'info' },
    }
  },
  parseHTML() {
    return [{ tag: 'div[data-callout]' }]
  },
  renderHTML({ HTMLAttributes }) {
    return ['div', mergeAttributes({ 'data-callout': '', 'data-kind': HTMLAttributes.kind }), 0]
  },
  addCommands() {
    return {
      setCallout: attrs => ({ commands }) => commands.wrapIn(this.name, attrs),
    }
  },
})

/** Beschluss (v.a. in Protokollen) — eine hervorgehobene Box mit eigenem Inhalt */
export const Decision = Node.create({
  name: 'decision',
  group: 'block',
  content: 'block+',
  defining: true,
  parseHTML() {
    return [{ tag: 'div[data-decision]' }]
  },
  renderHTML() {
    return ['div', { 'data-decision': '', class: 'text-decision' }, 0]
  },
  addCommands() {
    return {
      setDecision: () => ({ commands }) => commands.wrapIn(this.name),
    }
  },
})

/**
 * Alle Schema-Erweiterungen. `overrides` ersetzt einzelne Nodes durch
 * erweiterte Fassungen (z.B. mit Node-View im Browser), `collaboration`
 * schaltet das eigene Undo/Redo ab (das übernimmt dann Yjs).
 *
 * @param {{ overrides?: Record<string, any>, collaboration?: boolean, link?: object }} options
 */
export function textSchemaExtensions({ overrides = {}, collaboration = false, link = {} } = {}) {
  const node = (name, fallback) => overrides[name] ?? fallback
  return [
    StarterKit.configure({
      paragraph: false,
      heading: false,
      bulletList: false,
      orderedList: false,
      undoRedo: collaboration ? false : undefined,
      link: {
        openOnClick: true,
        autolink: true,
        defaultProtocol: 'https',
        protocols: ['mailto', 'tel'],
        isAllowedUri: (url, helpers) => /^(https?:|mailto:|tel:|\/(?!\/)|#)/i.test(url) && helpers.defaultValidate(url),
        HTMLAttributes: { rel: 'noopener noreferrer nofollow', target: '_blank' },
        ...link,
      },
    }),
    node('paragraph', ScriptParagraph),
    node('heading', ScriptHeading).configure({ levels: [1, 2, 3, 4] }),
    node('bulletList', ScriptBulletList),
    node('orderedList', ScriptOrderedList),
    TextAlign.configure({ types: ['heading', 'paragraph'] }),
    Highlight,
    TaskList,
    TaskItem.configure({ nested: true }),
    TableKit.configure({ table: { resizable: true } }),
    node('image', TextImage),
    node('pageLink', PageLink),
    node('callout', Callout),
    Decision,
  ]
}

/** Feld im Y.Doc, in dem der Inhalt liegt (TipTap-Collaboration-Standard) */
export const YJS_FIELD = 'default'
