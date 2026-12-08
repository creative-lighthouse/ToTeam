import { Node, mergeAttributes } from '@tiptap/core'
import { VueNodeViewRenderer } from '@tiptap/vue-3'
import TextImageView from '@components/text/editor/TextImageView.vue'
import TextPageLinkView from '@components/text/editor/TextPageLinkView.vue'
import TextCalloutView from '@components/text/editor/TextCalloutView.vue'

// Eigene Nodes des Text-Totems. Was hier dazukommt, muss auch in die Allowlist
// des Servers (App\Text\TextContent::NODES), sonst verschwindet es beim Speichern.

/**
 * Bild aus dem Bunny-Speicher der Organisation. Im Inhalt steht nur die ID
 * (`imageId`), nie eine URL — die (signierten, ablaufenden) URLs liefert die API
 * separat (`page.Images`), die Node-View löst sie auf.
 */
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

  addNodeView() {
    return VueNodeViewRenderer(TextImageView)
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

  addNodeView() {
    return VueNodeViewRenderer(TextPageLinkView)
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

  addNodeView() {
    return VueNodeViewRenderer(TextCalloutView)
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
