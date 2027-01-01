<template>
  <div class="text-sheet-page" :class="{ 'text-sheet-page--editable': editable }">
    <SheetToolbar
      v-if="editable"
      :style-state="activeStyle"
      :can-undo="undoStack.length > 0"
      :can-redo="redoStack.length > 0"
      :freeze-rows="sheet.freezeRows"
      @undo="undo"
      @redo="redo"
      @style="applyStyle"
      @clear-format="clearFormat"
      @freeze="toggleFreeze"
    />

    <!-- Formelleiste: Zellbezug + Inhalt der aktiven Zelle -->
    <div class="sheet-formula-bar">
      <span class="sheet-formula-bar_ref">{{ selectionLabel }}</span>
      <span class="sheet-formula-bar_fx" aria-hidden="true">fx</span>
      <input
        ref="formulaInput"
        class="sheet-formula-bar_input"
        :value="editing ? editValue : activeRaw"
        :readonly="!editable"
        aria-label="Zellinhalt"
        @focus="onFormulaFocus"
        @input="editValue = $event.target.value"
        @keydown.enter.prevent="commitEdit(1, 0)"
        @keydown.tab.prevent="commitEdit(0, 1)"
        @keydown.esc.prevent="cancelEdit"
      />
    </div>

    <div
      ref="container"
      class="sheet-grid"
      tabindex="0"
      role="grid"
      :aria-rowcount="sheet.rows"
      :aria-colcount="sheet.cols"
      @keydown="onKeydown"
      @copy="onCopy"
      @paste="onPaste"
      @cut="onCut"
    >
      <div class="sheet-grid_corner" :style="{ width: `${ROW_HEADER_WIDTH}px`, height: `${HEADER_HEIGHT}px` }" @mousedown.prevent="selectAll" />

      <!-- Spaltenköpfe A, B, C … -->
      <div class="sheet-grid_colheads" :style="{ left: `${ROW_HEADER_WIDTH}px`, height: `${HEADER_HEIGHT}px` }">
        <div :style="{ transform: `translateX(${-scrollLeft}px)`, width: `${totalWidth}px` }" class="sheet-grid_colheads-inner">
          <div
            v-for="c in visibleCols"
            :key="c"
            class="sheet-grid_colhead"
            :class="{ 'is-active': c >= range.c1 && c <= range.c2 }"
            :style="{ left: `${colLeft(c)}px`, width: `${colWidth(c)}px` }"
            @mousedown.prevent="selectCol(c, $event)"
            v-context-menu.pointer="event => openMenu(event, 'col', c)"
          >
            {{ colName(c) }}
            <span v-if="editable" class="sheet-grid_resize" @mousedown.stop.prevent="startResize(c, $event)" />
          </div>
        </div>
      </div>

      <!-- Zeilennummern -->
      <div class="sheet-grid_rowheads" :style="{ top: `${HEADER_HEIGHT}px`, width: `${ROW_HEADER_WIDTH}px` }">
        <div class="sheet-grid_rowheads-inner">
          <div
            v-for="r in [...frozenRowList, ...visibleRows]"
            :key="r"
            class="sheet-grid_rowhead"
            :class="{ 'is-active': r >= range.r1 && r <= range.r2, 'is-frozen': r < sheet.freezeRows }"
            :style="{ top: `${rowHeadTop(r)}px`, height: `${ROW_HEIGHT}px` }"
            @mousedown.prevent="selectRow(r, $event)"
            v-context-menu.pointer="event => openMenu(event, 'row', r)"
          >{{ r + 1 }}</div>
        </div>
      </div>

      <!-- Zellen -->
      <div
        ref="body"
        class="sheet-grid_body"
        :style="{ top: `${HEADER_HEIGHT}px`, left: `${ROW_HEADER_WIDTH}px` }"
        @scroll="onScroll"
      >
        <!-- Fixierte Zeilen bleiben oben stehen -->
        <div
          v-if="sheet.freezeRows"
          class="sheet-grid_frozen"
          :style="{ height: `${frozenHeight}px`, width: `${totalWidth}px`, marginBottom: `${-frozenHeight}px` }"
        >
          <template v-for="r in frozenRowList" :key="`f${r}`">
            <div
              v-for="c in visibleCols"
              :key="c"
              class="sheet-cell"
              :class="cellClass(r, c)"
              :style="cellStyle(r, c)"
              @mousedown="onCellDown(r, c, $event)"
              @mouseenter="onCellEnter(r, c)"
              @dblclick="startEdit()"
              v-context-menu.pointer="event => openMenu(event, 'cell', r, c)"
            >{{ display(r, c) }}</div>
          </template>
        </div>
        <div class="sheet-grid_spacer" :style="{ width: `${totalWidth}px`, height: `${totalHeight}px` }">
          <template v-for="r in visibleRows" :key="`r${r}`">
            <div
              v-for="c in visibleCols"
              :key="c"
              class="sheet-cell"
              :class="cellClass(r, c)"
              :style="cellStyle(r, c)"
              @mousedown="onCellDown(r, c, $event)"
              @mouseenter="onCellEnter(r, c)"
              @dblclick="startEdit()"
              v-context-menu.pointer="event => openMenu(event, 'cell', r, c)"
            >{{ display(r, c) }}</div>
          </template>

          <!-- Auswahlrahmen -->
          <div class="sheet-selection" :style="selectionStyle" />

          <!-- Editor über der aktiven Zelle -->
          <textarea
            v-if="editing"
            ref="cellEditor"
            v-model="editValue"
            class="sheet-cell-editor"
            :style="editorStyle"
            @keydown="onEditorKeydown"
            @blur="onEditorBlur"
          />
        </div>

      </div>
    </div>

    <div v-if="editable" class="sheet-footer">
      <button type="button" class="sheet-footer_add" @click="addRows(100)"><PlusIcon :size="14" /> 100 weitere Zeilen</button>
      <button type="button" class="sheet-footer_add" @click="addCols(5)"><PlusIcon :size="14" /> 5 weitere Spalten</button>
      <span class="sheet-footer_size">{{ sheet.rows }} Zeilen · {{ sheet.cols }} Spalten</span>
    </div>

    <ContextMenu ref="contextMenu" />
  </div>
</template>

<script setup>
import { ref, reactive, computed, inject, watch, nextTick, onMounted, onBeforeUnmount } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { PlusIcon } from '@lucide/vue'
import { vContextMenu } from '@utils/contextMenu'
import ContextMenu from '@components/ui/ContextMenu.vue'
import SheetToolbar from '@components/text/sheet/SheetToolbar.vue'
import {
  ROW_HEIGHT, HEADER_HEIGHT, ROW_HEADER_WIDTH, DEFAULT_COL_WIDTH,
  colName, cellRef, normalizeSheet, shiftCells, parseTsv, toTsv,
} from '@utils/sheetModel'
import { evaluateSheet, formatValue, isFormulaError } from '@utils/sheetFormula'
import { toast } from '@utils/toast'

/**
 * Seitentyp "Tabelle", angelehnt an Google Tabellen: Raster mit Spaltenköpfen
 * und Zeilennummern, Formelleiste, Bereichsauswahl, Tastatur wie in Sheets,
 * Kopieren/Einfügen (TSV, kompatibel mit Excel/Sheets), Formeln, Formatierung,
 * Spaltenbreiten, fixierte Kopfzeilen. Gerendert werden nur die sichtbaren
 * Zeilen/Spalten. Jede Änderung geht als komplettes Tabellen-JSON an `change`
 * (Autosave in TextPageView) — mit berechneten Formelwerten (`c`) für Suche/Export.
 */
const props = defineProps({
  page: { type: Object, required: true },
  mode: { type: String, default: 'view' },
  // Tabellen laufen (noch) nicht live über Yjs — nur Anwesenheit (in TextPageView)
  collab: { type: Object, default: null },
})
const emit = defineEmits(['change'])

// Versionsvorschau (TextVersionPreview): { enabled, cells: Map ref → added|changed|removed }
const versionDiff = inject('textVersionDiff', null)
const editable = computed(() => props.page.CanEdit && props.mode === 'edit')

const sheet = reactive(normalizeSheet(props.page.Content))
const values = ref(evaluateSheet(sheet.cells))

const container = ref(null)
const body = ref(null)
const cellEditor = ref(null)
const formulaInput = ref(null)
const contextMenu = ref(null)

const scrollTop = ref(0)
const scrollLeft = ref(0)
const viewportHeight = ref(500)
const viewportWidth = ref(800)

// ── Geometrie ─────────────────────────────────────────────────────────
const colWidth = c => sheet.colWidths[c] ?? DEFAULT_COL_WIDTH
const colLefts = computed(() => {
  const lefts = [0]
  for (let c = 0; c < sheet.cols; c++) lefts.push(lefts[c] + colWidth(c))
  return lefts
})
const colLeft = c => colLefts.value[c]
const totalWidth = computed(() => colLefts.value[sheet.cols])
const totalHeight = computed(() => sheet.rows * ROW_HEIGHT)

const frozenRowList = computed(() => Array.from({ length: sheet.freezeRows }, (_, i) => i))
const frozenHeight = computed(() => sheet.freezeRows * ROW_HEIGHT)

const visibleRows = computed(() => {
  const first = Math.max(sheet.freezeRows, Math.floor(scrollTop.value / ROW_HEIGHT) - 5)
  const last = Math.min(sheet.rows - 1, Math.ceil((scrollTop.value + viewportHeight.value) / ROW_HEIGHT) + 5)
  const rows = []
  for (let r = first; r <= last; r++) rows.push(r)
  return rows
})

const visibleCols = computed(() => {
  const cols = []
  const from = scrollLeft.value - 200
  const to = scrollLeft.value + viewportWidth.value + 200
  for (let c = 0; c < sheet.cols; c++) {
    if (colLefts.value[c + 1] >= from && colLefts.value[c] <= to) cols.push(c)
  }
  return cols
})

// Zeilennummern: fixierte Zeilen stehen still, die übrigen scrollen mit
function rowHeadTop(r) {
  return r < sheet.freezeRows ? r * ROW_HEIGHT : r * ROW_HEIGHT - scrollTop.value
}

function onScroll() {
  scrollTop.value = body.value.scrollTop
  scrollLeft.value = body.value.scrollLeft
}

let resizeObserver = null
onMounted(() => {
  resizeObserver = new ResizeObserver(() => {
    if (!body.value) return
    viewportHeight.value = body.value.clientHeight
    viewportWidth.value = body.value.clientWidth
  })
  resizeObserver.observe(body.value)
  window.addEventListener('mouseup', onMouseUp)
})
onBeforeUnmount(() => {
  resizeObserver?.disconnect()
  window.removeEventListener('mouseup', onMouseUp)
  window.removeEventListener('mousemove', onResizeMove)
})

// ── Werte & Anzeige ───────────────────────────────────────────────────
const cellAt = (r, c) => sheet.cells[cellRef(r, c)]

function display(r, c) {
  const cell = cellAt(r, c)
  if (!cell?.v) return ''
  return formatValue(values.value.get(cellRef(r, c)) ?? cell.v, cell.s?.f)
}

function cellClass(r, c) {
  const cell = cellAt(r, c)
  const s = cell?.s || {}
  const value = values.value.get(cellRef(r, c))
  return {
    'is-bold': s.b,
    'is-italic': s.i,
    'is-underline': s.u,
    'is-strike': s.st,
    'is-wrap': s.wr,
    'is-number': !s.al && typeof value === 'number',
    'is-error': isFormulaError(value),
    'is-flash': flashRef.value === cellRef(r, c),
    // Versionsvorschau: geänderte Zellen
    [`is-diff-${versionDiff?.enabled && versionDiff.cells?.get(cellRef(r, c))}`]: !!(versionDiff?.enabled && versionDiff.cells?.has(cellRef(r, c))),
    'is-selected': r >= range.value.r1 && r <= range.value.r2 && c >= range.value.c1 && c <= range.value.c2 && !isSingle.value,
    [`is-align-${s.al}`]: !!s.al,
  }
}

function cellStyle(r, c) {
  const s = cellAt(r, c)?.s
  return {
    top: `${r * ROW_HEIGHT}px`,
    left: `${colLeft(c)}px`,
    width: `${colWidth(c)}px`,
    height: `${ROW_HEIGHT}px`,
    color: s?.c,
    background: s?.bg,
  }
}

// ── Auswahl ───────────────────────────────────────────────────────────
const anchor = reactive({ r: 0, c: 0 })
const focus = reactive({ r: 0, c: 0 })
const range = computed(() => ({
  r1: Math.min(anchor.r, focus.r),
  r2: Math.max(anchor.r, focus.r),
  c1: Math.min(anchor.c, focus.c),
  c2: Math.max(anchor.c, focus.c),
}))
const isSingle = computed(() => range.value.r1 === range.value.r2 && range.value.c1 === range.value.c2)
const selectionLabel = computed(() => (isSingle.value
  ? cellRef(anchor.r, anchor.c)
  : `${cellRef(range.value.r1, range.value.c1)}:${cellRef(range.value.r2, range.value.c2)}`))
const activeRaw = computed(() => cellAt(anchor.r, anchor.c)?.v ?? '')
const activeStyle = computed(() => cellAt(anchor.r, anchor.c)?.s || {})

const selectionStyle = computed(() => {
  const { r1, r2, c1, c2 } = range.value
  return {
    top: `${r1 * ROW_HEIGHT}px`,
    left: `${colLeft(c1)}px`,
    width: `${colLeft(c2 + 1) - colLeft(c1)}px`,
    height: `${(r2 - r1 + 1) * ROW_HEIGHT}px`,
  }
})

let selecting = false

function select(r, c, extend = false) {
  r = Math.max(0, Math.min(sheet.rows - 1, r))
  c = Math.max(0, Math.min(sheet.cols - 1, c))
  if (!extend) Object.assign(anchor, { r, c })
  Object.assign(focus, { r, c })
  scrollIntoView(focus.r, focus.c)
}

function onCellDown(r, c, event) {
  if (event.button === 2) {
    // Rechtsklick in die Auswahl behält sie
    if (r >= range.value.r1 && r <= range.value.r2 && c >= range.value.c1 && c <= range.value.c2) return
  }
  if (editing.value) commitEdit(0, 0, false)
  event.preventDefault()
  container.value?.focus({ preventScroll: true })
  tabStartCol = null
  select(r, c, event.shiftKey)
  selecting = true
}

function onCellEnter(r, c) {
  if (selecting) Object.assign(focus, { r, c })
}

function onMouseUp() {
  selecting = false
}

function selectRow(r, event) {
  container.value?.focus({ preventScroll: true })
  if (event.shiftKey) Object.assign(focus, { r, c: sheet.cols - 1 })
  else { Object.assign(anchor, { r, c: 0 }); Object.assign(focus, { r, c: sheet.cols - 1 }) }
}

function selectCol(c, event) {
  container.value?.focus({ preventScroll: true })
  if (event.shiftKey) Object.assign(focus, { r: sheet.rows - 1, c })
  else { Object.assign(anchor, { r: 0, c }); Object.assign(focus, { r: sheet.rows - 1, c }) }
}

function selectAll() {
  container.value?.focus({ preventScroll: true })
  Object.assign(anchor, { r: 0, c: 0 })
  Object.assign(focus, { r: sheet.rows - 1, c: sheet.cols - 1 })
}

function scrollIntoView(r, c) {
  const el = body.value
  if (!el) return
  const top = r * ROW_HEIGHT
  const visibleTop = el.scrollTop + frozenHeight.value
  if (r >= sheet.freezeRows) {
    if (top < visibleTop) el.scrollTop = top - frozenHeight.value
    else if (top + ROW_HEIGHT > el.scrollTop + el.clientHeight) el.scrollTop = top + ROW_HEIGHT - el.clientHeight
  }
  const left = colLeft(c)
  const right = colLeft(c + 1)
  if (left < el.scrollLeft) el.scrollLeft = left
  else if (right > el.scrollLeft + el.clientWidth) el.scrollLeft = right - el.clientWidth
}

// ── Bearbeiten ────────────────────────────────────────────────────────
const editing = ref(false)
const editValue = ref('')

const editorStyle = computed(() => ({
  top: `${anchor.r * ROW_HEIGHT}px`,
  left: `${colLeft(anchor.c)}px`,
  minWidth: `${colWidth(anchor.c)}px`,
  minHeight: `${ROW_HEIGHT}px`,
}))

async function startEdit(initial = null) {
  if (!editable.value) return
  Object.assign(focus, anchor)
  editValue.value = initial ?? (cellAt(anchor.r, anchor.c)?.v ?? '')
  editing.value = true
  await nextTick()
  const el = cellEditor.value
  if (el) {
    el.focus()
    el.setSelectionRange(el.value.length, el.value.length)
  }
}

function onFormulaFocus() {
  if (!editable.value || editing.value) return
  editValue.value = activeRaw.value
  editing.value = true
}

// Wie in Sheets: Tab, Tab, … Enter springt in der nächsten Zeile zurück in die Spalte, wo die Tab-Kette begann
let tabStartCol = null

function commitEdit(dr = 1, dc = 0, refocus = true) {
  if (!editing.value) return
  editing.value = false
  setCellValue(anchor.r, anchor.c, editValue.value)
  if (dc) {
    if (tabStartCol === null) tabStartCol = anchor.c
    select(anchor.r, anchor.c + dc)
  } else if (dr) {
    const col = dr > 0 && tabStartCol !== null ? tabStartCol : anchor.c
    tabStartCol = null
    select(anchor.r + dr, col)
  }
  if (refocus) container.value?.focus({ preventScroll: true })
}

function cancelEdit() {
  editing.value = false
  container.value?.focus({ preventScroll: true })
}

function onEditorBlur(event) {
  // Klick in die Formelleiste: dort weiter bearbeiten
  if (event.relatedTarget === formulaInput.value) return
  if (editing.value) commitEdit(0, 0, false)
}

function onEditorKeydown(event) {
  // Nicht zusätzlich beim Raster ankommen lassen (sonst wirken Tab/Enter doppelt)
  event.stopPropagation()
  if (event.key === 'Enter' && !event.altKey) {
    event.preventDefault()
    commitEdit(event.shiftKey ? -1 : 1, 0)
  } else if (event.key === 'Enter' && event.altKey) {
    // Alt+Enter: Zeilenumbruch in der Zelle (wie in Sheets)
    event.preventDefault()
    const el = event.target
    const pos = el.selectionStart
    editValue.value = editValue.value.slice(0, pos) + '\n' + editValue.value.slice(el.selectionEnd)
    nextTick(() => el.setSelectionRange(pos + 1, pos + 1))
  } else if (event.key === 'Tab') {
    event.preventDefault()
    commitEdit(0, event.shiftKey ? -1 : 1)
  } else if (event.key === 'Escape') {
    event.preventDefault()
    cancelEdit()
  }
}

// ── Änderungen, Undo/Redo, Speichern ──────────────────────────────────
const undoStack = ref([])
const redoStack = ref([])

function snapshot() {
  return JSON.stringify({ rows: sheet.rows, cols: sheet.cols, colWidths: sheet.colWidths, freezeRows: sheet.freezeRows, cells: sheet.cells })
}

function restore(json) {
  const data = JSON.parse(json)
  Object.assign(sheet, data)
  changed(false)
}

/** Vor jeder Änderung aufrufen (Undo-Schritt) */
function record() {
  undoStack.value.push(snapshot())
  if (undoStack.value.length > 100) undoStack.value.shift()
  redoStack.value = []
}

function undo() {
  if (!undoStack.value.length) return
  redoStack.value.push(snapshot())
  restore(undoStack.value.pop())
}

function redo() {
  if (!redoStack.value.length) return
  undoStack.value.push(snapshot())
  restore(redoStack.value.pop())
}

/** Nach jeder Änderung: neu rechnen und speichern (mit berechneten Formelwerten) */
function changed(emitChange = true) {
  values.value = evaluateSheet(sheet.cells)
  if (!emitChange && !editable.value) return
  const cells = {}
  for (const [ref, cell] of Object.entries(sheet.cells)) {
    const out = { ...cell }
    if (typeof cell.v === 'string' && cell.v.startsWith('=')) {
      out.c = formatValue(values.value.get(ref), cell.s?.f)
    } else {
      delete out.c
    }
    cells[ref] = out
  }
  emit('change', { type: 'sheet', rows: sheet.rows, cols: sheet.cols, colWidths: sheet.colWidths, freezeRows: sheet.freezeRows, freezeCols: 0, cells })
}

function setCellValue(r, c, value, withRecord = true) {
  const ref = cellRef(r, c)
  const current = sheet.cells[ref]
  const text = String(value ?? '')
  if ((current?.v ?? '') === text) return
  if (withRecord) record()
  if (text === '') {
    if (current?.s) sheet.cells[ref] = { s: current.s }
    else delete sheet.cells[ref]
  } else {
    sheet.cells[ref] = { ...(current || {}), v: text }
  }
  if (withRecord) changed()
}

function forEachInRange(fn) {
  const { r1, r2, c1, c2 } = range.value
  for (let r = r1; r <= r2; r++) {
    for (let c = c1; c <= c2; c++) fn(r, c)
  }
}

function clearRange() {
  record()
  const { r1, r2, c1, c2 } = range.value
  forEachInRangeExisting((ref, cell) => {
    if (cell.s) sheet.cells[ref] = { s: cell.s }
    else delete sheet.cells[ref]
  }, r1, r2, c1, c2)
  changed()
}

/** Nur vorhandene Zellen im Bereich (für große Bereiche wie ganze Spalten) */
function forEachInRangeExisting(fn, r1, r2, c1, c2) {
  for (const [ref, cell] of Object.entries(sheet.cells)) {
    const pos = refToPos(ref)
    if (pos && pos.r >= r1 && pos.r <= r2 && pos.c >= c1 && pos.c <= c2) fn(ref, cell)
  }
}

function refToPos(ref) {
  const m = /^([A-Z]+)(\d+)$/.exec(ref)
  if (!m) return null
  let c = 0
  for (const ch of m[1]) c = c * 26 + (ch.charCodeAt(0) - 64)
  return { r: Number(m[2]) - 1, c: c - 1 }
}

function applyStyle(patch) {
  if (!editable.value) return
  record()
  const { r1, r2, c1, c2 } = range.value
  // Ganze Zeilen/Spalten: nur vorhandene Zellen formatieren (sonst zehntausende leere)
  const huge = (r2 - r1 + 1) * (c2 - c1 + 1) > 5000
  const apply = (ref, cell) => {
    const s = { ...(cell?.s || {}) }
    for (const [key, value] of Object.entries(patch)) {
      if (value === null || value === false || value === undefined) delete s[key]
      else s[key] = value
    }
    const next = { ...(cell || {}) }
    if (Object.keys(s).length) next.s = s
    else delete next.s
    if (next.v === undefined && !next.s) delete sheet.cells[ref]
    else sheet.cells[ref] = next
  }
  if (huge) forEachInRangeExisting(apply, r1, r2, c1, c2)
  else forEachInRange((r, c) => apply(cellRef(r, c), sheet.cells[cellRef(r, c)]))
  changed()
}

function clearFormat() {
  record()
  const { r1, r2, c1, c2 } = range.value
  forEachInRangeExisting((ref, cell) => {
    if (cell.v !== undefined) sheet.cells[ref] = { v: cell.v }
    else delete sheet.cells[ref]
  }, r1, r2, c1, c2)
  changed()
}

function toggleFreeze() {
  record()
  sheet.freezeRows = sheet.freezeRows ? 0 : 1
  changed()
}

function addRows(n) {
  record()
  sheet.rows = Math.min(10000, sheet.rows + n)
  changed()
}

function addCols(n) {
  record()
  sheet.cols = Math.min(200, sheet.cols + n)
  changed()
}

// ── Spaltenbreite ─────────────────────────────────────────────────────
let resizing = null
function startResize(c, event) {
  resizing = { c, startX: event.clientX, startWidth: colWidth(c), recorded: false }
  window.addEventListener('mousemove', onResizeMove)
  window.addEventListener('mouseup', endResize, { once: true })
}
function onResizeMove(event) {
  if (!resizing) return
  if (!resizing.recorded) { record(); resizing.recorded = true }
  sheet.colWidths[resizing.c] = Math.max(30, Math.min(1000, resizing.startWidth + event.clientX - resizing.startX))
}
function endResize() {
  window.removeEventListener('mousemove', onResizeMove)
  if (resizing?.recorded) changed()
  resizing = null
}

// ── Zeilen/Spalten einfügen/löschen (Kontextmenü) ─────────────────────
function insert(axis, index, count = 1) {
  record()
  shiftCells(sheet, axis, index, count)
  changed()
}
function remove(axis, index, count = 1) {
  record()
  shiftCells(sheet, axis, index, -count)
  if (axis === 'row') select(Math.min(anchor.r, sheet.rows - 1), anchor.c)
  else select(anchor.r, Math.min(anchor.c, sheet.cols - 1))
  changed()
}

function openMenu(event, kind, index, col = null) {
  if (kind === 'cell' && !(index >= range.value.r1 && index <= range.value.r2 && col >= range.value.c1 && col <= range.value.c2)) {
    select(index, col)
  }
  const { r1, r2, c1, c2 } = range.value
  const rows = r2 - r1 + 1
  const cols = c2 - c1 + 1
  const items = [
    { label: 'Kopieren', onClick: () => copySelection() },
    editable.value && { label: 'Einfügen', onClick: () => pasteFromClipboard() },
    editable.value && { label: 'Inhalt löschen', onClick: clearRange },
  ]
  if (editable.value && (kind === 'row' || kind === 'cell')) {
    items.push(
      { label: `${rows} Zeile${rows > 1 ? 'n' : ''} oberhalb einfügen`, onClick: () => insert('row', r1, rows) },
      { label: `${rows} Zeile${rows > 1 ? 'n' : ''} unterhalb einfügen`, onClick: () => insert('row', r2 + 1, rows) },
      { label: `Zeile${rows > 1 ? 'n' : ''} ${r1 + 1}${rows > 1 ? `–${r2 + 1}` : ''} löschen`, onClick: () => remove('row', r1, rows), danger: true },
    )
  }
  if (editable.value && (kind === 'col' || kind === 'cell')) {
    items.push(
      { label: `${cols} Spalte${cols > 1 ? 'n' : ''} links einfügen`, onClick: () => insert('col', c1, cols) },
      { label: `${cols} Spalte${cols > 1 ? 'n' : ''} rechts einfügen`, onClick: () => insert('col', c2 + 1, cols) },
      { label: `Spalte${cols > 1 ? 'n' : ''} ${colName(c1)}${cols > 1 ? `–${colName(c2)}` : ''} löschen`, onClick: () => remove('col', c1, cols), danger: true },
    )
  }
  contextMenu.value?.open(event, items.filter(Boolean))
}

// ── Kopieren / Einfügen ───────────────────────────────────────────────
function selectionTsv() {
  const { r1, r2, c1, c2 } = range.value
  const rows = []
  for (let r = r1; r <= Math.min(r2, r1 + 5000); r++) {
    const row = []
    for (let c = c1; c <= c2; c++) row.push(cellAt(r, c)?.v ?? '')
    rows.push(row)
  }
  // Leere Zeilen am Ende (ganze Spalte markiert) weglassen
  while (rows.length > 1 && rows[rows.length - 1].every(v => v === '')) rows.pop()
  return toTsv(rows)
}

function copySelection() {
  navigator.clipboard?.writeText(selectionTsv())
}

function onCopy(event) {
  if (editing.value) return
  event.preventDefault()
  event.clipboardData.setData('text/plain', selectionTsv())
}

function onCut(event) {
  if (editing.value || !editable.value) return
  onCopy(event)
  clearRange()
}

function pasteText(text) {
  if (!editable.value || !text) return
  const rows = parseTsv(text)
  record()
  const needRows = anchor.r + rows.length
  const needCols = anchor.c + Math.max(...rows.map(r => r.length))
  if (needRows > sheet.rows) sheet.rows = Math.min(10000, needRows)
  if (needCols > sheet.cols) sheet.cols = Math.min(200, needCols)
  rows.forEach((row, i) => row.forEach((value, j) => {
    if (anchor.r + i < sheet.rows && anchor.c + j < sheet.cols) setCellValue(anchor.r + i, anchor.c + j, value, false)
  }))
  Object.assign(focus, { r: Math.min(sheet.rows - 1, anchor.r + rows.length - 1), c: Math.min(sheet.cols - 1, anchor.c + Math.max(...rows.map(r => r.length)) - 1) })
  changed()
}

function onPaste(event) {
  if (editing.value) return
  event.preventDefault()
  pasteText(event.clipboardData.getData('text/plain'))
}

async function pasteFromClipboard() {
  try {
    pasteText(await navigator.clipboard.readText())
  } catch {
    toast.info('Bitte mit Strg+V einfügen.')
  }
}

// ── Tastatur ──────────────────────────────────────────────────────────
function onKeydown(event) {
  const mod = event.ctrlKey || event.metaKey
  if (editing.value) {
    // Tasten, die ankommen, bevor das Eingabefeld den Fokus hat, nicht verlieren
    if (event.target === container.value && event.key.length === 1 && !mod) {
      event.preventDefault()
      editValue.value += event.key
    }
    return
  }
  const moves = { ArrowUp: [-1, 0], ArrowDown: [1, 0], ArrowLeft: [0, -1], ArrowRight: [0, 1] }
  if (moves[event.key]) {
    event.preventDefault()
    tabStartCol = null
    const [dr, dc] = moves[event.key]
    if (mod) {
      // Strg+Pfeil: an den Rand springen
      const r = dr ? (dr < 0 ? 0 : sheet.rows - 1) : focus.r
      const c = dc ? (dc < 0 ? 0 : sheet.cols - 1) : focus.c
      select(r, c, event.shiftKey)
    } else if (event.shiftKey) {
      select(focus.r + dr, focus.c + dc, true)
    } else {
      select(anchor.r + dr, anchor.c + dc)
    }
    return
  }
  if (event.key === 'Tab') {
    event.preventDefault()
    if (tabStartCol === null) tabStartCol = anchor.c
    select(anchor.r, anchor.c + (event.shiftKey ? -1 : 1))
    return
  }
  if (event.key === 'Enter') { event.preventDefault(); if (editable.value) startEdit(); else select(anchor.r + 1, anchor.c); return }
  if (event.key === 'F2') { event.preventDefault(); startEdit(); return }
  if (event.key === 'Home') { event.preventDefault(); select(mod ? 0 : anchor.r, 0); return }
  if (event.key === 'End') { event.preventDefault(); select(anchor.r, sheet.cols - 1); return }
  if (event.key === 'PageDown' || event.key === 'PageUp') {
    event.preventDefault()
    const step = Math.max(1, Math.floor(viewportHeight.value / ROW_HEIGHT) - 1)
    select(anchor.r + (event.key === 'PageDown' ? step : -step), anchor.c)
    return
  }
  if (!editable.value) return
  if (mod && event.key.toLowerCase() === 'z') { event.preventDefault(); event.shiftKey ? redo() : undo(); return }
  if (mod && event.key.toLowerCase() === 'y') { event.preventDefault(); redo(); return }
  if (mod && event.key.toLowerCase() === 'b') { event.preventDefault(); applyStyle({ b: activeStyle.value.b ? null : 1 }); return }
  if (mod && event.key.toLowerCase() === 'i') { event.preventDefault(); applyStyle({ i: activeStyle.value.i ? null : 1 }); return }
  if (mod && event.key.toLowerCase() === 'u') { event.preventDefault(); applyStyle({ u: activeStyle.value.u ? null : 1 }); return }
  if (event.key === 'Delete' || event.key === 'Backspace') { event.preventDefault(); clearRange(); return }
  // Tippen beginnt die Bearbeitung und ersetzt den Inhalt
  if (event.key.length === 1 && !mod && !event.altKey) {
    event.preventDefault()
    startEdit(event.key)
  }
}

// Ansicht → Bearbeiten: offene Bearbeitung beenden
watch(editable, value => { if (!value && editing.value) commitEdit(0, 0, false) })

// ── Fundstelle aus der Suche anspringen (?find=begriff&n=vorkommen) ─────
// Gezählt wird wie im Suchtext des Servers: Zeile für Zeile, Zelle für Zelle.
const route = useRoute()
const router = useRouter()
const flashRef = ref(null)

function jumpToFind() {
  const term = String(route.query.find || '').toLowerCase()
  if (!term) return
  const wanted = Number(route.query.n) || 0
  const refs = Object.keys(sheet.cells)
    .map(ref => ({ ref, ...refToPos(ref) }))
    .filter(cell => cell.r !== undefined)
    .sort((a, b) => a.r - b.r || a.c - b.c)
  let count = 0
  let target = null
  for (const cell of refs) {
    const text = display(cell.r, cell.c).toLowerCase()
    let index = text.indexOf(term)
    while (index !== -1 && !target) {
      if (count === wanted) target = cell
      count++
      index = text.indexOf(term, index + term.length)
    }
    if (target) break
  }
  target ??= refs.find(cell => display(cell.r, cell.c).toLowerCase().includes(term))
  if (target) {
    select(target.r, target.c)
    flashRef.value = target.ref
    setTimeout(() => { flashRef.value = null }, 3000)
    container.value?.scrollIntoView({ behavior: 'smooth', block: 'center' })
  }
  const { find: _f, n: _n, ...rest } = route.query
  router.replace({ query: rest })
}

watch(() => [route.query.find, route.query.n], () => nextTick(jumpToFind))
onMounted(() => nextTick(jumpToFind))

/** Inhalt von außen ersetzen (Konflikt, Version wiederhergestellt) */
function setContent(data) {
  Object.assign(sheet, normalizeSheet(data))
  undoStack.value = []
  redoStack.value = []
  values.value = evaluateSheet(sheet.cells)
}

defineExpose({ setContent })
</script>
