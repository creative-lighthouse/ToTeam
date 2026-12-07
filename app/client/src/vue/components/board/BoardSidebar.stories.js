import { onMounted } from 'vue'
import BoardSidebar from './BoardSidebar.vue'
import BoardItem from './BoardItem.vue'
import BoardItemToolbar from './BoardItemToolbar.vue'
import { createItem } from '@utils/boardItems'

// Elemente-Leiste und alle Element-Typen des Whiteboards (views/Board.vue)

const frame = 'position: relative; height: 420px; background-color: var(--ColorWhite); background-image: radial-gradient(var(--ColorLightGray) 1px, transparent 1px); background-size: 20px 20px;'

export default {
  title: 'Board/BoardSidebar',
  component: BoardSidebar,
}

// Mit aufgeklappten Formen
export const Sidebar = {
  render: () => ({
    components: { BoardSidebar },
    setup() {
      onMounted(() => document.querySelector('.board-sidebar [aria-label="Formen"]')?.click())
      return { frame }
    },
    template: `<div :style="frame"><BoardSidebar style="top: 12px" /></div>`,
  }),
}

// Ein Bild als Daten-URL, damit die Story ohne Bunny auskommt
const demoImage = `data:image/svg+xml,${encodeURIComponent(
  '<svg xmlns="http://www.w3.org/2000/svg" width="320" height="200"><defs><linearGradient id="g" x2="1" y2="1"><stop offset="0" stop-color="#3f567c"/><stop offset="1" stop-color="#e67e22"/></linearGradient></defs><rect width="320" height="200" fill="url(#g)"/><circle cx="250" cy="60" r="28" fill="#fff3c4"/></svg>'
)}`

const types = ['text', 'sticky', 'rect', 'ellipse', 'diamond', 'triangle', 'heart', 'cloud']
const items = types.map((type, index) => {
  const item = createItem(type, 130 + (index % 4) * 240, 110 + Math.floor(index / 4) * 210)
  item.text = { text: 'Textkarte', sticky: 'Notiz', triangle: 'Dreieck', heart: 'Herz', cloud: 'Wolke' }[type] ?? ''
  return item
})
const image = { ...createItem('image', 1090, 210), width: 240, height: 150, radius: 12, borderWidth: 3, imageId: 1 }

export const Elements = {
  render: () => ({
    components: { BoardItem },
    setup() {
      return { items, image, demoImage, frame }
    },
    template: `
      <div :style="frame + 'height: 460px'">
        <BoardItem v-for="item in items" :key="item.id" :item="item" />
        <BoardItem :item="image" :image-url="demoImage" />
        <BoardItem :item="{ ...image, id: 'u', y: 330 }" :image-url="demoImage" uploading />
      </div>`,
  }),
}

// Bild beim Zuschneiden: Ausschnitt hell, der Rest blass dahinter, Leiste mit Zoom
const croppedImage = {
  ...createItem('image', 520, 230), width: 200, height: 160, radius: 8, imageId: 1,
  crop: { x: 0.45, y: 0.1, w: 0.4, h: 0.6 },
}

export const Cropping = {
  render: () => ({
    components: { BoardItem, BoardItemToolbar },
    setup() {
      return { croppedImage, demoImage, frame }
    },
    template: `
      <div :style="frame + 'height: 460px'">
        <BoardItem :item="croppedImage" :image-url="demoImage" selected can-edit cropping />
        <BoardItem :item="{ ...croppedImage, id: 'done', x: 900 }" :image-url="demoImage" />
        <BoardItemToolbar :item="croppedImage" cropping :position="{ left: '520px', top: '120px', transform: 'translate(-50%, -100%)' }" />
      </div>`,
  }),
}

// Rahmen-Panel mit Rahmenfarben
export const BorderPanel = {
  render: () => ({
    components: { BoardItem, BoardItemToolbar },
    setup() {
      const card = { ...items[2], x: 360, y: 300, borderColor: 'dark', borderWidth: 3 }
      onMounted(() => document.querySelector('[aria-label="Rahmen"]')?.click())
      return { card, frame }
    },
    template: `
      <div :style="frame + 'height: 460px'">
        <BoardItem :item="card" />
        <BoardItemToolbar :item="card" :position="{ left: '460px', top: '20px', transform: 'translateX(-50%)' }" />
      </div>`,
  }),
}
