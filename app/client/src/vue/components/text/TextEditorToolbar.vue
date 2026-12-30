<template>
  <div class="text-editor-toolbar" role="toolbar" aria-label="Formatierung">
    <button v-for="b in marks" :key="b.name" type="button" class="text-editor-toolbar_btn" :class="{ 'text-editor-toolbar_btn--active': editor.isActive(b.name) }" :title="b.title" @click="b.run()">
      <component :is="b.icon" :size="16" />
    </button>
    <button type="button" class="text-editor-toolbar_btn" :class="{ 'text-editor-toolbar_btn--active': editor.isActive('link') }" title="Link" @click="setLink">
      <LinkIcon :size="16" />
    </button>

    <span class="text-editor-toolbar_sep" />

    <select class="text-editor-toolbar_select" :value="blockType" title="Absatzformat" @change="setBlock($event.target.value)">
      <option value="paragraph">Text</option>
      <option value="h1">Überschrift 1</option>
      <option value="h2">Überschrift 2</option>
      <option value="h3">Überschrift 3</option>
      <option value="h4">Überschrift 4</option>
    </select>

    <button v-for="b in blocks" :key="b.title" type="button" class="text-editor-toolbar_btn" :class="{ 'text-editor-toolbar_btn--active': b.active?.() }" :title="b.title" @click="b.run()">
      <component :is="b.icon" :size="16" />
    </button>

    <span class="text-editor-toolbar_sep" />

    <button type="button" class="text-editor-toolbar_btn" title="Bild einfügen" @click="$emit('pick-image')"><ImageIcon :size="16" /></button>
    <button type="button" class="text-editor-toolbar_btn" title="Tabelle einfügen" @click="editor.chain().focus().insertTable({ rows: 3, cols: 3, withHeaderRow: true }).run()"><TableIcon :size="16" /></button>

    <template v-if="editor.isActive('table')">
      <span class="text-editor-toolbar_sep" />
      <button type="button" class="text-editor-toolbar_btn text-editor-toolbar_btn--text" title="Zeile darunter" @click="editor.chain().focus().addRowAfter().run()">+ Zeile</button>
      <button type="button" class="text-editor-toolbar_btn text-editor-toolbar_btn--text" title="Spalte rechts" @click="editor.chain().focus().addColumnAfter().run()">+ Spalte</button>
      <button type="button" class="text-editor-toolbar_btn text-editor-toolbar_btn--text" title="Zeile löschen" @click="editor.chain().focus().deleteRow().run()">− Zeile</button>
      <button type="button" class="text-editor-toolbar_btn text-editor-toolbar_btn--text" title="Spalte löschen" @click="editor.chain().focus().deleteColumn().run()">− Spalte</button>
      <button type="button" class="text-editor-toolbar_btn text-editor-toolbar_btn--text" title="Tabelle löschen" @click="editor.chain().focus().deleteTable().run()">Tabelle löschen</button>
    </template>
  </div>
</template>

<script setup>
import { promptDialog } from '@utils/prompt'
import { computed } from 'vue'
import {
  BoldIcon, ItalicIcon, UnderlineIcon, StrikethroughIcon, HighlighterIcon, CodeIcon, LinkIcon,
  ListIcon, ListOrderedIcon, ListChecksIcon, QuoteIcon, ImageIcon, TableIcon,
  AlignLeftIcon, AlignCenterIcon, AlignRightIcon,
} from '@lucide/vue'

const props = defineProps({
  editor: { type: Object, required: true },
})
defineEmits(['pick-image'])

const chain = () => props.editor.chain().focus()

const marks = [
  { name: 'bold', title: 'Fett (Strg+B)', icon: BoldIcon, run: () => chain().toggleBold().run() },
  { name: 'italic', title: 'Kursiv (Strg+I)', icon: ItalicIcon, run: () => chain().toggleItalic().run() },
  { name: 'underline', title: 'Unterstrichen (Strg+U)', icon: UnderlineIcon, run: () => chain().toggleUnderline().run() },
  { name: 'strike', title: 'Durchgestrichen', icon: StrikethroughIcon, run: () => chain().toggleStrike().run() },
  { name: 'highlight', title: 'Markieren', icon: HighlighterIcon, run: () => chain().toggleHighlight().run() },
  { name: 'code', title: 'Code', icon: CodeIcon, run: () => chain().toggleCode().run() },
]

const blocks = [
  { title: 'Aufzählung', icon: ListIcon, active: () => props.editor.isActive('bulletList'), run: () => chain().toggleBulletList().run() },
  { title: 'Nummerierte Liste', icon: ListOrderedIcon, active: () => props.editor.isActive('orderedList'), run: () => chain().toggleOrderedList().run() },
  { title: 'Checkliste', icon: ListChecksIcon, active: () => props.editor.isActive('taskList'), run: () => chain().toggleTaskList().run() },
  { title: 'Zitat', icon: QuoteIcon, active: () => props.editor.isActive('blockquote'), run: () => chain().toggleBlockquote().run() },
  { title: 'Links', icon: AlignLeftIcon, active: () => props.editor.isActive({ textAlign: 'left' }), run: () => chain().setTextAlign('left').run() },
  { title: 'Zentriert', icon: AlignCenterIcon, active: () => props.editor.isActive({ textAlign: 'center' }), run: () => chain().setTextAlign('center').run() },
  { title: 'Rechts', icon: AlignRightIcon, active: () => props.editor.isActive({ textAlign: 'right' }), run: () => chain().setTextAlign('right').run() },
]

const blockType = computed(() => {
  for (const level of [1, 2, 3, 4]) {
    if (props.editor.isActive('heading', { level })) return `h${level}`
  }
  return 'paragraph'
})

function setBlock(value) {
  if (value === 'paragraph') chain().setParagraph().run()
  else chain().setHeading({ level: Number(value.slice(1)) }).run()
}

async function setLink() {
  const previous = props.editor.getAttributes('link').href || ''
  const url = await promptDialog({
    title: previous ? 'Link bearbeiten' : 'Link einfügen',
    label: 'Adresse',
    value: previous,
    placeholder: 'https://…',
    text: previous ? 'Leer lassen, um den Link zu entfernen.' : '',
    inputmode: 'url',
  })
  if (url === null) return
  if (url.trim() === '') {
    chain().extendMarkRange('link').unsetLink().run()
    return
  }
  chain().extendMarkRange('link').setLink({ href: url.trim() }).run()
}
</script>
