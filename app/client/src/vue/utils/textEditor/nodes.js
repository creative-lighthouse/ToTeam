import { VueNodeViewRenderer } from '@tiptap/vue-3'
import { TextImage as BaseImage, PageLink as BasePageLink, Callout as BaseCallout, Decision } from '@shared/textSchema'
import TextImageView from '@components/text/editor/TextImageView.vue'
import TextPageLinkView from '@components/text/editor/TextPageLinkView.vue'
import TextCalloutView from '@components/text/editor/TextCalloutView.vue'

// Die eigenen Nodes des Text-Totems mit ihrer Darstellung im Browser. Das Schema
// (Name, Attribute, Inhalt) kommt aus @shared/textSchema und ist dasselbe wie im
// Hocuspocus-Server — hier nur Node-Views ergänzen, nichts am Schema ändern.

export const TextImage = BaseImage.extend({
  addNodeView() {
    return VueNodeViewRenderer(TextImageView)
  },
})

export const PageLink = BasePageLink.extend({
  addNodeView() {
    return VueNodeViewRenderer(TextPageLinkView)
  },
})

export const Callout = BaseCallout.extend({
  addNodeView() {
    return VueNodeViewRenderer(TextCalloutView)
  },
})

export { Decision }
