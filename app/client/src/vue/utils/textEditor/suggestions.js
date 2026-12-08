import { Extension } from '@tiptap/core'
import { PluginKey } from '@tiptap/pm/state'
import Suggestion from '@tiptap/suggestion'
import { VueRenderer } from '@tiptap/vue-3'
import TextSuggestionMenu from '@components/text/editor/TextSuggestionMenu.vue'
import {
  PilcrowIcon, Heading1Icon, Heading2Icon, Heading3Icon, ListIcon, ListOrderedIcon, ListChecksIcon, TableIcon,
  ImageIcon, LinkIcon, InfoIcon, TriangleAlertIcon, GavelIcon, QuoteIcon, CodeIcon, MinusIcon,
} from '@lucide/vue'
import { pageIcon } from '@utils/textIcons'

/**
 * Popup für @tiptap/suggestion: ein fest positioniertes Menü unter dem Cursor
 * (ohne Tippy/Floating-UI), Pfeiltasten/Enter gehen an TextSuggestionMenu.
 */
function renderMenu(emptyText) {
  return () => {
    let renderer = null
    let popup = null

    function place(clientRect) {
      const rect = clientRect?.()
      if (!rect || !popup) return
      const menuHeight = popup.offsetHeight || 280
      const below = rect.bottom + 6
      const top = below + menuHeight > window.innerHeight - 8 ? Math.max(8, rect.top - menuHeight - 6) : below
      const left = Math.min(rect.left, window.innerWidth - (popup.offsetWidth || 280) - 8)
      Object.assign(popup.style, { top: `${top}px`, left: `${Math.max(8, left)}px` })
    }

    return {
      onStart(props) {
        renderer = new VueRenderer(TextSuggestionMenu, {
          props: { items: props.items, command: props.command, emptyText },
          editor: props.editor,
        })
        popup = document.createElement('div')
        popup.className = 'text-suggestion-popup'
        popup.style.position = 'fixed'
        popup.style.zIndex = '1100'
        popup.appendChild(renderer.element)
        document.body.appendChild(popup)
        place(props.clientRect)
      },
      onUpdate(props) {
        renderer?.updateProps({ items: props.items, command: props.command })
        place(props.clientRect)
      },
      onKeyDown(props) {
        if (props.event.key === 'Escape') {
          popup?.remove()
          popup = null
          return true
        }
        return renderer?.ref?.onKeyDown(props.event) ?? false
      },
      onExit() {
        popup?.remove()
        popup = null
        renderer?.destroy()
        renderer = null
      },
    }
  }
}

/**
 * Befehle des Slash-Menüs. `run({ editor, range, ctx })` — ctx ist der
 * Editor-Kontext (z.B. Bild-Upload), siehe TextEditor.vue.
 */
export const SLASH_ITEMS = [
  { title: 'Text', icon: PilcrowIcon, keywords: 'absatz paragraph', run: ({ editor, range }) => editor.chain().focus().deleteRange(range).setParagraph().run() },
  { title: 'Überschrift 1', icon: Heading1Icon, keywords: 'heading titel', run: ({ editor, range }) => editor.chain().focus().deleteRange(range).setHeading({ level: 1 }).run() },
  { title: 'Überschrift 2', icon: Heading2Icon, keywords: 'heading', run: ({ editor, range }) => editor.chain().focus().deleteRange(range).setHeading({ level: 2 }).run() },
  { title: 'Überschrift 3', icon: Heading3Icon, keywords: 'heading', run: ({ editor, range }) => editor.chain().focus().deleteRange(range).setHeading({ level: 3 }).run() },
  { title: 'Aufzählung', icon: ListIcon, keywords: 'liste bullet', run: ({ editor, range }) => editor.chain().focus().deleteRange(range).toggleBulletList().run() },
  { title: 'Nummerierte Liste', icon: ListOrderedIcon, keywords: 'liste ordered nummer', run: ({ editor, range }) => editor.chain().focus().deleteRange(range).toggleOrderedList().run() },
  { title: 'Checkliste', icon: ListChecksIcon, keywords: 'todo aufgaben task', run: ({ editor, range }) => editor.chain().focus().deleteRange(range).toggleTaskList().run() },
  { title: 'Tabelle', icon: TableIcon, keywords: 'table', run: ({ editor, range }) => editor.chain().focus().deleteRange(range).insertTable({ rows: 3, cols: 3, withHeaderRow: true }).run() },
  { title: 'Bild', icon: ImageIcon, keywords: 'image foto upload', run: ({ editor, range, ctx }) => { editor.chain().focus().deleteRange(range).run(); ctx.pickImage?.() } },
  { title: 'Link auf Seite', icon: LinkIcon, keywords: 'seite page verweis', run: ({ editor, range }) => editor.chain().focus().deleteRange(range).insertContent('[[').run() },
  { title: 'Hinweis', icon: InfoIcon, keywords: 'callout info box', run: ({ editor, range }) => editor.chain().focus().deleteRange(range).setCallout({ kind: 'info' }).run() },
  { title: 'Warnung', icon: TriangleAlertIcon, keywords: 'callout warning', run: ({ editor, range }) => editor.chain().focus().deleteRange(range).setCallout({ kind: 'warning' }).run() },
  { title: 'Beschluss', icon: GavelIcon, keywords: 'decision protokoll', run: ({ editor, range }) => editor.chain().focus().deleteRange(range).setDecision().run() },
  { title: 'Zitat', icon: QuoteIcon, keywords: 'quote blockquote', run: ({ editor, range }) => editor.chain().focus().deleteRange(range).toggleBlockquote().run() },
  { title: 'Code', icon: CodeIcon, keywords: 'codeblock', run: ({ editor, range }) => editor.chain().focus().deleteRange(range).toggleCodeBlock().run() },
  { title: 'Trennlinie', icon: MinusIcon, keywords: 'hr divider linie', run: ({ editor, range }) => editor.chain().focus().deleteRange(range).setHorizontalRule().run() },
]

/** "/" am Zeilenanfang oder nach einem Leerzeichen öffnet das Befehlsmenü */
export const SlashCommand = Extension.create({
  name: 'slashCommand',

  addOptions() {
    return { ctx: {} }
  },

  addProseMirrorPlugins() {
    const ctx = this.options.ctx
    return [
      Suggestion({
        editor: this.editor,
        pluginKey: new PluginKey('slashCommand'),
        char: '/',
        startOfLine: false,
        allowSpaces: false,
        items: ({ query }) => {
          const q = query.toLowerCase()
          return SLASH_ITEMS.filter(item => !q || item.title.toLowerCase().includes(q) || item.keywords.includes(q))
        },
        command: ({ editor, range, props }) => props.run({ editor, range, ctx }),
        render: renderMenu('Kein Befehl gefunden'),
      }),
    ]
  },
})

/** "[[" sucht eine Seite und fügt einen Seitenlink ein */
export const PageLinkSuggestion = Extension.create({
  name: 'pageLinkSuggestion',

  addOptions() {
    return { pages: () => [] }
  },

  addProseMirrorPlugins() {
    const getPages = this.options.pages
    return [
      Suggestion({
        editor: this.editor,
        pluginKey: new PluginKey('pageLinkSuggestion'),
        char: '[[',
        allowSpaces: true,
        startOfLine: false,
        items: ({ query }) => {
          const q = query.toLowerCase().replace(/\]+$/, '')
          return getPages()
            .filter(p => !q || p.Title.toLowerCase().includes(q))
            .slice(0, 12)
            .map(p => ({ key: p.ID, title: p.Title, icon: pageIcon(p.Icon, p.Type), page: p }))
        },
        command: ({ editor, range, props }) => {
          editor.chain().focus().deleteRange(range)
            .insertContent([{ type: 'pageLink', attrs: { pageId: props.page.ID } }, { type: 'text', text: ' ' }])
            .run()
        },
        render: renderMenu('Keine Seite gefunden'),
      }),
    ]
  },
})
