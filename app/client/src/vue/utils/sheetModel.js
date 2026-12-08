// Hilfen für Tabellen-Seiten (Seitentyp "sheet", Format siehe App\Text\TextSheet)

export const ROW_HEIGHT = 25
export const DEFAULT_COL_WIDTH = 110
export const HEADER_HEIGHT = 25
export const ROW_HEADER_WIDTH = 46

/** Spaltenindex (0-basiert) → Buchstaben (0 = A, 26 = AA) */
export function colName(index) {
  let name = ''
  for (let n = index + 1; n > 0; n = Math.floor((n - 1) / 26)) {
    name = String.fromCharCode(65 + ((n - 1) % 26)) + name
  }
  return name
}

export function cellRef(row, col) {
  return `${colName(col)}${row + 1}`
}

/** "B3" → { row: 2, col: 1 } oder null */
export function parseRef(ref) {
  const m = /^\$?([A-Z]{1,3})\$?([1-9][0-9]{0,5})$/.exec(String(ref).toUpperCase())
  if (!m) return null
  let col = 0
  for (const ch of m[1]) col = col * 26 + (ch.charCodeAt(0) - 64)
  return { row: Number(m[2]) - 1, col: col - 1 }
}

export function emptySheet() {
  return { type: 'sheet', rows: 100, cols: 26, colWidths: {}, freezeRows: 0, freezeCols: 0, cells: {} }
}

/** Normalisiert, was vom Server kommt (leere Objekte statt Arrays usw.) */
export function normalizeSheet(data) {
  const sheet = data && data.type === 'sheet' ? data : emptySheet()
  return {
    type: 'sheet',
    rows: sheet.rows || 100,
    cols: sheet.cols || 26,
    colWidths: Array.isArray(sheet.colWidths) ? {} : { ...(sheet.colWidths || {}) },
    freezeRows: sheet.freezeRows || 0,
    freezeCols: 0,
    cells: Array.isArray(sheet.cells) ? {} : JSON.parse(JSON.stringify(sheet.cells || {})),
  }
}

/**
 * Zahl aus einer Eingabe lesen — deutsch ("1.234,5", "12,5 %", "3 €") und
 * englisch ("1234.5"). null, wenn es keine Zahl ist.
 */
export function parseNumber(input) {
  if (typeof input === 'number') return input
  let s = String(input ?? '').trim().replace(/ /g, ' ')
  if (!s) return null
  let factor = 1
  if (s.endsWith('%')) {
    factor = 0.01
    s = s.slice(0, -1).trim()
  }
  s = s.replace(/^€\s*|\s*€$/g, '').replace(/\s/g, '')
  if (/^[+-]?\d{1,3}(\.\d{3})+(,\d+)?$/.test(s) || /^[+-]?\d+,\d+$/.test(s)) {
    s = s.replace(/\./g, '').replace(',', '.')
  } else if (/^[+-]?\d{1,3}(,\d{3})+(\.\d+)?$/.test(s)) {
    s = s.replace(/,/g, '')
  }
  if (!/^[+-]?(\d+\.?\d*|\.\d+)(e[+-]?\d+)?$/i.test(s)) return null
  return Number(s) * factor
}

/**
 * Zeilen/Spalten einfügen oder löschen: verschiebt die Zellen und Spaltenbreiten.
 * axis: 'row' | 'col', index: ab wo, delta: +n einfügen, -n löschen
 */
export function shiftCells(sheet, axis, index, delta) {
  const cells = {}
  for (const [ref, cell] of Object.entries(sheet.cells)) {
    const pos = parseRef(ref)
    if (!pos) continue
    const value = axis === 'row' ? pos.row : pos.col
    if (delta < 0 && value >= index && value < index - delta) continue
    const moved = value >= index ? value + delta : value
    cells[axis === 'row' ? cellRef(moved, pos.col) : cellRef(pos.row, moved)] = cell
  }
  sheet.cells = cells
  if (axis === 'row') {
    sheet.rows = Math.max(1, sheet.rows + delta)
  } else {
    const widths = {}
    for (const [i, w] of Object.entries(sheet.colWidths)) {
      const n = Number(i)
      if (delta < 0 && n >= index && n < index - delta) continue
      widths[n >= index ? n + delta : n] = w
    }
    sheet.colWidths = widths
    sheet.cols = Math.max(1, sheet.cols + delta)
  }
}

/** Tab-getrennter Text (aus Excel/Sheets kopiert) → Zeilen; Anführungszeichen wie in TSV */
export function parseTsv(text) {
  const rows = []
  let row = []
  let field = ''
  let quoted = false
  const s = String(text).replace(/\r\n?/g, '\n').replace(/\n$/, '')
  for (let i = 0; i < s.length; i++) {
    const ch = s[i]
    if (quoted) {
      if (ch === '"' && s[i + 1] === '"') { field += '"'; i++ }
      else if (ch === '"') quoted = false
      else field += ch
    } else if (ch === '"' && field === '') quoted = true
    else if (ch === '\t') { row.push(field); field = '' }
    else if (ch === '\n') { row.push(field); rows.push(row); row = []; field = '' }
    else field += ch
  }
  row.push(field)
  rows.push(row)
  return rows
}

export function toTsv(rows) {
  return rows.map(r => r.map(v => (/[\t\n"]/.test(v) ? `"${String(v).replace(/"/g, '""')}"` : v)).join('\t')).join('\n')
}
