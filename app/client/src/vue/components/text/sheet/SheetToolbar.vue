<template>
  <div class="sheet-toolbar" role="toolbar" aria-label="Tabellen-Formatierung">
    <button type="button" class="sheet-toolbar_btn" :disabled="!canUndo" title="Rückgängig (Strg+Z)" @click="$emit('undo')"><Undo2Icon :size="16" /></button>
    <button type="button" class="sheet-toolbar_btn" :disabled="!canRedo" title="Wiederholen (Strg+Y)" @click="$emit('redo')"><Redo2Icon :size="16" /></button>
    <span class="sheet-toolbar_sep" />

    <select class="sheet-toolbar_select" :value="styleState.f || 'auto'" title="Zahlenformat" @change="setFormat($event.target.value)">
      <option value="auto">Automatisch</option>
      <option value="number">Zahl (1.234,56)</option>
      <option value="currency">Währung (€)</option>
      <option value="percent">Prozent</option>
      <option value="date">Datum</option>
    </select>
    <span class="sheet-toolbar_sep" />

    <button
      v-for="b in flags"
      :key="b.key"
      type="button"
      class="sheet-toolbar_btn"
      :class="{ 'is-active': styleState[b.key] }"
      :title="b.title"
      @click="$emit('style', { [b.key]: styleState[b.key] ? null : 1 })"
    ><component :is="b.icon" :size="16" /></button>

    <div class="sheet-toolbar_color" @keydown.esc.stop="palette = null">
      <button type="button" class="sheet-toolbar_btn" title="Textfarbe" @click="toggle('c')">
        <BaselineIcon :size="16" />
        <span class="sheet-toolbar_swatch" :style="{ background: styleState.c || 'currentColor' }" />
      </button>
      <button type="button" class="sheet-toolbar_btn" title="Füllfarbe" @click="toggle('bg')">
        <PaintBucketIcon :size="16" />
        <span class="sheet-toolbar_swatch" :style="{ background: styleState.bg || 'transparent' }" />
      </button>
      <div v-if="palette" class="sheet-toolbar_palette" role="listbox" :aria-label="palette === 'c' ? 'Textfarbe' : 'Füllfarbe'">
        <button type="button" class="sheet-toolbar_reset" @click="pick(null)">Zurücksetzen</button>
        <div class="sheet-toolbar_colors">
          <button
            v-for="color in COLORS"
            :key="color"
            type="button"
            class="sheet-toolbar_color-option"
            :style="{ background: color }"
            :title="color"
            @click="pick(color)"
          />
        </div>
      </div>
    </div>
    <span class="sheet-toolbar_sep" />

    <button
      v-for="a in aligns"
      :key="a.key"
      type="button"
      class="sheet-toolbar_btn"
      :class="{ 'is-active': styleState.al === a.key }"
      :title="a.title"
      @click="$emit('style', { al: styleState.al === a.key ? null : a.key })"
    ><component :is="a.icon" :size="16" /></button>
    <button type="button" class="sheet-toolbar_btn" :class="{ 'is-active': styleState.wr }" title="Zeilenumbruch" @click="$emit('style', { wr: styleState.wr ? null : 1 })"><WrapTextIcon :size="16" /></button>
    <span class="sheet-toolbar_sep" />

    <button type="button" class="sheet-toolbar_btn" :class="{ 'is-active': freezeRows }" title="Erste Zeile fixieren" @click="$emit('freeze')"><SnowflakeIcon :size="16" /></button>
    <button type="button" class="sheet-toolbar_btn" title="Formatierung entfernen" @click="$emit('clear-format')"><EraserIcon :size="16" /></button>
  </div>
</template>

<script setup>
import { ref, onMounted, onBeforeUnmount } from 'vue'
import {
  Undo2Icon, Redo2Icon, BoldIcon, ItalicIcon, UnderlineIcon, StrikethroughIcon, BaselineIcon, PaintBucketIcon,
  AlignLeftIcon, AlignCenterIcon, AlignRightIcon, WrapTextIcon, SnowflakeIcon, EraserIcon,
} from '@lucide/vue'

// Werkzeugleiste der Tabellen-Seite (wie in Google Tabellen); styleState = Format der aktiven Zelle
defineProps({
  styleState: { type: Object, default: () => ({}) },
  canUndo: { type: Boolean, default: false },
  canRedo: { type: Boolean, default: false },
  freezeRows: { type: Number, default: 0 },
})
const emit = defineEmits(['undo', 'redo', 'style', 'clear-format', 'freeze'])

// Farbpalette angelehnt an Google Tabellen
const COLORS = [
  '#000000', '#434343', '#666666', '#999999', '#cccccc', '#efefef', '#f3f3f3', '#ffffff',
  '#980000', '#ff0000', '#ff9900', '#ffff00', '#00ff00', '#00ffff', '#4a86e8', '#9900ff',
  '#e6b8af', '#f4cccc', '#fce5cd', '#fff2cc', '#d9ead3', '#d0e0e3', '#c9daf8', '#d9d2e9',
  '#dd7e6b', '#ea9999', '#f9cb9c', '#ffe599', '#b6d7a8', '#a2c4c9', '#a4c2f4', '#b4a7d6',
  '#a61c00', '#cc0000', '#e69138', '#f1c232', '#6aa84f', '#45818e', '#3c78d8', '#674ea7',
]

const flags = [
  { key: 'b', title: 'Fett (Strg+B)', icon: BoldIcon },
  { key: 'i', title: 'Kursiv (Strg+I)', icon: ItalicIcon },
  { key: 'st', title: 'Durchgestrichen', icon: StrikethroughIcon },
  { key: 'u', title: 'Unterstrichen (Strg+U)', icon: UnderlineIcon },
]
const aligns = [
  { key: 'left', title: 'Links', icon: AlignLeftIcon },
  { key: 'center', title: 'Zentriert', icon: AlignCenterIcon },
  { key: 'right', title: 'Rechts', icon: AlignRightIcon },
]

const palette = ref(null)

function toggle(kind) {
  palette.value = palette.value === kind ? null : kind
}

function pick(color) {
  emit('style', { [palette.value]: color })
  palette.value = null
}

function setFormat(value) {
  emit('style', { f: value === 'auto' ? null : value })
}

function onDocumentClick(event) {
  if (palette.value && !event.target.closest('.sheet-toolbar_color')) palette.value = null
}
onMounted(() => document.addEventListener('mousedown', onDocumentClick))
onBeforeUnmount(() => document.removeEventListener('mousedown', onDocumentClick))
</script>
