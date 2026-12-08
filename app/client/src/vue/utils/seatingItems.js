// Gemeinsames Modell der Sitzplan-Elemente (Editor views/SeatingPlan.vue, Anzeige
// components/seating/SeatingViewer.vue, Vorschau components/maps/SeatingPreview.vue).
// Gegenstück auf dem Server: App\Maps\SeatingPlanContent.
//
// Ein Element ist {id, type, x, y, width, height, rotation, …}: (x, y) ist die linke
// obere Ecke des ungedrehten Kastens, gedreht wird um dessen Mitte — wie auf dem
// Whiteboard. Wände sind eigene Objekte {id, points: [[x, y], …], thickness}.
//
// Ein Sitz schaut ungedreht nach oben (zur Bühne), seine Lehne liegt unten. Reihen
// laufen deshalb entlang der lokalen x-Achse, weitere Reihen nach hinten (+y).

import { newItemId, rotateVector, normalizeAngle } from '@utils/boardItems'

// Raster in Weltkoordinaten: feiner als auf dem Board, weil Sitze klein sind
export const GRID = 10
export const MIN_SIZE = 10
export const MAX_SIZE = 4000

export const SEAT_SHAPES = [
  { key: 'square', label: 'Eckig' },
  { key: 'round', label: 'Rund' },
]

export const TABLE_SHAPES = [
  { key: 'round', label: 'Rund' },
  { key: 'oval', label: 'Oval' },
  { key: 'rect', label: 'Eckig' },
]

// Krümmung eckiger Tische — Rastpunkte des Schiebers
export const TABLE_RADIUS_STEPS = [0, 4, 8, 12, 20, 30, 40, 60]

export const WALL_THICKNESS_STEPS = [2, 4, 6, 8, 12, 16, 24, 32]
export const DEFAULT_WALL_THICKNESS = 8

// Farben der Beschriftungen/Bereiche: Board-Farben (Töne aus base/variables.scss) oder keine
export const LABEL_COLORS = [
  { key: 'none', label: 'Ohne Fläche' },
  { key: 'default', label: 'Weiß' },
  { key: 'gray', label: 'Grau' },
  { key: 'red', label: 'Rot' },
  { key: 'orange', label: 'Orange' },
  { key: 'yellow', label: 'Gelb' },
  { key: 'green', label: 'Grün' },
  { key: 'teal', label: 'Türkis' },
  { key: 'blue', label: 'Blau' },
  { key: 'purple', label: 'Lila' },
  { key: 'pink', label: 'Pink' },
]

// Einträge der Elemente-Leiste: `type` + Vorgaben für ein neues Element
export const SEATING_PALETTE = [
  { key: 'seat-square', label: 'Sitz eckig', type: 'seat', defaults: { shape: 'square', width: 40, height: 40 } },
  { key: 'seat-round', label: 'Sitz rund', type: 'seat', defaults: { shape: 'round', width: 40, height: 40 } },
  { key: 'table-round', label: 'Tisch rund', type: 'table', defaults: { shape: 'round', width: 120, height: 120 } },
  { key: 'table-oval', label: 'Tisch oval', type: 'table', defaults: { shape: 'oval', width: 200, height: 120 } },
  { key: 'table-rect', label: 'Tisch eckig', type: 'table', defaults: { shape: 'rect', width: 160, height: 80, radius: 8 } },
  { key: 'label', label: 'Beschriftung / Bereich', type: 'label', defaults: { color: 'gray', width: 200, height: 60, label: 'Bühne' } },
]

export function paletteEntry(key) {
  return SEATING_PALETTE.find(entry => entry.key === key) ?? SEATING_PALETTE[0]
}

export function snap(value, grid = GRID) {
  return Math.round(value / grid) * grid
}

export function clampSize(value) {
  return Math.max(MIN_SIZE, Math.min(MAX_SIZE, value))
}

/** Fehlende Felder eines gespeicherten Elements auffüllen. */
export function normalizeItem(raw) {
  const type = ['seat', 'table', 'label', 'image'].includes(raw?.type) ? raw.type : 'seat'
  const item = {
    id: String(raw?.id ?? newItemId()),
    type,
    x: Number(raw?.x) || 0,
    y: Number(raw?.y) || 0,
    width: clampSize(Number(raw?.width) || 40),
    height: clampSize(Number(raw?.height) || 40),
    rotation: normalizeAngle(raw?.rotation ?? 0),
  }
  if (type === 'seat') {
    item.shape = raw?.shape === 'round' ? 'round' : 'square'
    item.row = String(raw?.row ?? '')
    item.label = String(raw?.label ?? '')
  } else if (type === 'table') {
    item.shape = ['round', 'oval', 'rect'].includes(raw?.shape) ? raw.shape : 'rect'
    item.radius = Math.max(0, Number(raw?.radius) || 0)
    item.label = String(raw?.label ?? '')
  } else if (type === 'label') {
    item.color = LABEL_COLORS.some(c => c.key === raw?.color) ? raw.color : 'none'
    item.label = String(raw?.label ?? '')
    item.fontSize = Math.max(8, Math.min(200, Number(raw?.fontSize) || 18))
  } else {
    item.imageId = Number(raw?.imageId) || null
    item.opacity = Math.max(0.1, Math.min(1, Number(raw?.opacity ?? 1)))
  }
  return item
}

export function normalizeWall(raw) {
  return {
    id: String(raw?.id ?? newItemId()),
    points: (raw?.points ?? []).map(point => [Number(point[0]) || 0, Number(point[1]) || 0]),
    thickness: Math.max(2, Math.min(60, Number(raw?.thickness) || DEFAULT_WALL_THICKNESS)),
  }
}

/** Neues Element aus der Leiste, zentriert auf (x, y). */
export function createItem(paletteKey, x, y) {
  const entry = paletteEntry(paletteKey)
  const item = normalizeItem({ type: entry.type, ...entry.defaults })
  item.x = snap(x - item.width / 2)
  item.y = snap(y - item.height / 2)
  return item
}

export function createImageItem(x, y, width, height) {
  // Grundrisse dürfen groß sein — auf 1600px Breite begrenzen, Seitenverhältnis bleibt
  const scale = Math.min(1, 1600 / Math.max(width, height))
  const w = clampSize(Math.round(width * scale))
  const h = clampSize(Math.round(height * scale))
  return normalizeItem({ type: 'image', x: snap(x - w / 2), y: snap(y - h / 2), width: w, height: h, opacity: 0.6 })
}

/**
 * "Reihe A, Platz 12". Kurze Reihenangaben (bis 3 Zeichen) gelten als Reihe,
 * längere stehen für sich ("Tisch 4, Platz 2"). Wie SeatingPlanContent::seatDisplay().
 */
export function seatDisplay(row, label) {
  const r = String(row ?? '').trim()
  const l = String(label ?? '').trim()
  if (!r && !l) return 'Platz ohne Nummer'
  if (!r) return `Platz ${l}`
  const group = r.length <= 3 ? `Reihe ${r}` : r
  return l ? `${group}, Platz ${l}` : group
}

/** Kurzbeschriftung im Sitz selbst: Platznummer, sonst die Reihe */
export function seatShortLabel(item) {
  return item.label || item.row || ''
}

export function itemCenter(item) {
  return { x: item.x + item.width / 2, y: item.y + item.height / 2 }
}

/** Achsenparalleles Rechteck um ein (ggf. gedrehtes) Element. */
export function itemBounds(item) {
  const center = itemCenter(item)
  const corners = [
    [-item.width / 2, -item.height / 2], [item.width / 2, -item.height / 2],
    [item.width / 2, item.height / 2], [-item.width / 2, item.height / 2],
  ].map(([cx, cy]) => {
    const p = rotateVector(cx, cy, item.rotation || 0)
    return { x: center.x + p.x, y: center.y + p.y }
  })
  const xs = corners.map(p => p.x)
  const ys = corners.map(p => p.y)
  return { minX: Math.min(...xs), minY: Math.min(...ys), maxX: Math.max(...xs), maxY: Math.max(...ys) }
}

export function wallBounds(wall) {
  const half = wall.thickness / 2
  const xs = wall.points.map(p => p[0])
  const ys = wall.points.map(p => p[1])
  return { minX: Math.min(...xs) - half, minY: Math.min(...ys) - half, maxX: Math.max(...xs) + half, maxY: Math.max(...ys) + half }
}

/** Umgebendes Rechteck mehrerer Elemente und Wände — null, wenn leer. */
export function contentBounds(items, walls = []) {
  const boxes = [...items.map(itemBounds), ...walls.filter(w => w.points.length).map(wallBounds)]
  if (!boxes.length) return null
  const minX = Math.min(...boxes.map(b => b.minX))
  const minY = Math.min(...boxes.map(b => b.minY))
  const maxX = Math.max(...boxes.map(b => b.maxX))
  const maxY = Math.max(...boxes.map(b => b.maxY))
  return { minX, minY, maxX, maxY, width: maxX - minX, height: maxY - minY, centerX: (minX + maxX) / 2, centerY: (minY + maxY) / 2 }
}

// ── Zeichnen ───────────────────────────────────────────────────────────────
// Alle Formen werden um (0, 0) gezeichnet; die Verschiebung und Drehung setzt
// die Gruppe drumherum (itemTransform()).

export function itemTransform(item) {
  const c = itemCenter(item)
  return `translate(${c.x} ${c.y}) rotate(${item.rotation || 0})`
}

/**
 * Geometrie eines Sitzes: Sitzfläche und Lehne (unten). Liefert Teile für <rect>,
 * <circle> und <path>, damit Editor, Buchungsseite und Vorschau gleich aussehen.
 */
export function seatGeometry(item) {
  const w = item.width
  const h = item.height
  if (item.shape === 'round') {
    const r = Math.min(w, h) * 0.38
    const cy = -h * 0.06
    // Lehne als Bogen unter der Sitzfläche (von 30° bis 150°, y zeigt nach unten)
    const br = Math.min(w, h) * 0.46
    const stroke = Math.max(2, Math.min(w, h) * 0.13)
    const a1 = (30 * Math.PI) / 180
    const a2 = (150 * Math.PI) / 180
    const p1 = { x: br * Math.cos(a1), y: cy + br * Math.sin(a1) }
    const p2 = { x: br * Math.cos(a2), y: cy + br * Math.sin(a2) }
    return {
      kind: 'round',
      cushion: { cx: 0, cy, r },
      back: { d: `M ${p1.x} ${p1.y} A ${br} ${br} 0 0 1 ${p2.x} ${p2.y}`, strokeWidth: stroke },
      labelY: cy,
      fontSize: Math.max(6, r * 0.8),
    }
  }
  const backHeight = Math.max(3, h * 0.2)
  const gap = Math.max(1, h * 0.06)
  const cushionHeight = h - backHeight - gap
  return {
    kind: 'square',
    cushion: {
      x: -w / 2 + w * 0.05,
      y: -h / 2,
      width: w * 0.9,
      height: cushionHeight,
      rx: Math.min(w, h) * 0.14,
    },
    back: {
      x: -w / 2,
      y: h / 2 - backHeight,
      width: w,
      height: backHeight,
      rx: backHeight / 2,
    },
    labelY: -h / 2 + cushionHeight / 2,
    fontSize: Math.max(6, Math.min(w * 0.4, cushionHeight * 0.55)),
  }
}

/** Geometrie eines Tischs: Ellipse (rund/oval) oder Rechteck mit Krümmung. */
export function tableGeometry(item) {
  const w = item.width
  const h = item.height
  if (item.shape === 'round' || item.shape === 'oval') {
    return { kind: 'ellipse', rx: w / 2, ry: h / 2 }
  }
  return { kind: 'rect', x: -w / 2, y: -h / 2, width: w, height: h, rx: Math.min(item.radius || 0, w / 2, h / 2) }
}

export function wallPath(wall) {
  return wall.points.map((p, i) => `${i ? 'L' : 'M'} ${p[0]} ${p[1]}`).join(' ')
}

// ── Erzeugen von Reihen, Blöcken und Tischbestuhlung ───────────────────────

/** "A" → "B", "Z" → "AA", "7" → "8"; anderes bleibt gleich */
export function nextRowName(row) {
  const value = String(row ?? '').trim()
  if (/^\d+$/.test(value)) return String(Number(value) + 1)
  if (/^[A-Z]+$/.test(value)) {
    const chars = value.split('')
    let i = chars.length - 1
    while (i >= 0) {
      if (chars[i] !== 'Z') {
        chars[i] = String.fromCharCode(chars[i].charCodeAt(0) + 1)
        return chars.join('')
      }
      chars[i] = 'A'
      i--
    }
    return 'A' + chars.join('')
  }
  if (/^[a-z]$/.test(value)) return value === 'z' ? 'aa' : String.fromCharCode(value.charCodeAt(0) + 1)
  return value
}

/**
 * Block aus Sitzen nach dem Vorbild von `template`: `rows` Reihen à `perRow`
 * Plätze. Reihen laufen entlang der Blickrichtung des Vorbilds nach hinten;
 * `template` selbst wird zum ersten Platz der ersten Reihe. Liefert nur die
 * neuen Sitze (ohne das Vorbild).
 */
export function generateSeatBlock(template, { rows = 1, perRow = 10, gapX = 10, gapY = 30, startRow = 'A', startNumber = 1, rightToLeft = false }) {
  const created = []
  const stepX = template.width + gapX
  const stepY = template.height + gapY
  const origin = itemCenter(template)
  let rowName = startRow
  for (let r = 0; r < rows; r++) {
    for (let s = 0; s < perRow; s++) {
      const number = rightToLeft ? startNumber + perRow - 1 - s : startNumber + s
      const offset = rotateVector(s * stepX, r * stepY, template.rotation || 0)
      const seat = {
        ...template,
        id: r === 0 && s === 0 ? template.id : newItemId(),
        x: origin.x + offset.x - template.width / 2,
        y: origin.y + offset.y - template.height / 2,
        row: rowName,
        label: String(number),
      }
      created.push(seat)
    }
    rowName = nextRowName(rowName)
  }
  return created
}

/**
 * Stühle rund um einen Tisch, mit der Sitzfläche zum Tisch. Runde und ovale
 * Tische gleichmäßig auf einer Ellipse, eckige verteilt auf die Seiten
 * (lange Seiten zuerst). Reihe = Beschriftung des Tischs, Plätze 1…n.
 */
export function generateTableSeats(table, { count = 6, shape = 'square', size = 40, gap = 8, row = '' }) {
  const seats = []
  const local = []
  const dist = gap + size / 2
  if (table.shape === 'round' || table.shape === 'oval') {
    const rx = table.width / 2 + dist
    const ry = table.height / 2 + dist
    for (let k = 0; k < count; k++) {
      const angle = -Math.PI / 2 + (k * 2 * Math.PI) / count
      // Blickrichtung zur Tischmitte: Sitz ungedreht schaut nach -y
      local.push({ x: rx * Math.cos(angle), y: ry * Math.sin(angle), rotation: (angle * 180) / Math.PI - 90 })
    }
  } else {
    const w = table.width
    const h = table.height
    const horizontal = Math.max(0, Math.round((count * w) / (2 * (w + h))))
    let top = Math.ceil(horizontal)
    let bottom = Math.min(count - top, horizontal)
    let rest = count - top - bottom
    let left = Math.ceil(rest / 2)
    let right = rest - left
    if (count === 1) { top = 1; bottom = 0; left = 0; right = 0 }
    const along = (n, length) => Array.from({ length: n }, (_, i) => -length / 2 + (length * (i + 0.5)) / n)
    along(top, w).forEach(x => local.push({ x, y: -h / 2 - dist, rotation: 180 }))
    along(right, h).forEach(y => local.push({ x: w / 2 + dist, y, rotation: -90 }))
    along(bottom, w).reverse().forEach(x => local.push({ x, y: h / 2 + dist, rotation: 0 }))
    along(left, h).reverse().forEach(y => local.push({ x: -w / 2 - dist, y, rotation: 90 }))
  }
  const center = itemCenter(table)
  local.forEach((p, index) => {
    const pos = rotateVector(p.x, p.y, table.rotation || 0)
    seats.push(normalizeItem({
      type: 'seat',
      shape,
      width: size,
      height: size,
      x: center.x + pos.x - size / 2,
      y: center.y + pos.y - size / 2,
      rotation: normalizeAngle(p.rotation + (table.rotation || 0)),
      row,
      label: String(index + 1),
    }))
  })
  return seats
}

/**
 * Ausgewählte Sitze neu nummerieren: sortiert entlang der Blickachse des
 * ersten Sitzes (links → rechts aus Sicht der Bühne bzw. umgekehrt).
 */
export function renumberSeats(seats, { row, startNumber = 1, rightToLeft = false }) {
  if (!seats.length) return
  const axis = rotateVector(1, 0, seats[0].rotation || 0)
  const sorted = [...seats].sort((a, b) => {
    const pa = itemCenter(a)
    const pb = itemCenter(b)
    return (pa.x * axis.x + pa.y * axis.y) - (pb.x * axis.x + pb.y * axis.y)
  })
  if (rightToLeft) sorted.reverse()
  sorted.forEach((seat, index) => {
    if (row !== undefined) seat.row = row
    seat.label = String(startNumber + index)
  })
}

/** Nächste freie Platznummer einer Reihe (für neue Einzelsitze) */
export function nextSeatNumber(items, row = '') {
  const numbers = items
    .filter(item => item.type === 'seat' && item.row === row && /^\d+$/.test(item.label))
    .map(item => Number(item.label))
  return numbers.length ? Math.max(...numbers) + 1 : 1
}
