// Gemeinsames Modell aller Board-Elemente.
//
// Ein Item ist immer {id, type, text, x, y, width, height, color, radius, rotation}.
// Die Form steckt allein im `type` — neue Typen brauchen hier einen Eintrag und in
// BoardItem.scss eine `.board-item--<key>`-Regel, sonst nichts. Farben werden als
// Schlüssel gespeichert ('yellow'), nicht als Hex-Wert, damit der Dunkelmodus
// eigene Töne setzen kann (siehe BoardItem.scss).

// Punktraster des Hintergrunds in Weltkoordinaten. Größen rasten darauf ein,
// deshalb sind auch alle Standardgrößen Vielfache davon.
export const GRID = 20

export const MIN_SIZE = 40
export const MAX_SIZE = 2000

// Rastpunkte der Schieber in der Werkzeugleiste
export const RADIUS_STEPS = [0, 4, 8, 12, 16, 24, 32, 48]
export const BORDER_WIDTH_STEPS = [0, 1, 2, 3, 4, 6, 8, 12]

export const MAX_BORDER_WIDTH = BORDER_WIDTH_STEPS[BORDER_WIDTH_STEPS.length - 1]

// Strichmuster des Rahmens. Die Längen wachsen mit der Strichstärke, sonst sähe
// ein gestrichelter 8px-Rahmen wieder wie eine durchgezogene Linie aus.
export const BORDER_STYLES = [
  { key: 'solid', label: 'Durchgehend', dash: () => null },
  { key: 'dashed', label: 'Gestrichelt', dash: width => `${Math.max(4, width * 3)} ${Math.max(3, width * 2.2)}` },
  { key: 'longdashed', label: 'Stark gestrichelt', dash: width => `${Math.max(16, width * 9)} ${Math.max(9, width * 5)}` },
]

export function borderDashArray(styleKey, width) {
  const style = BORDER_STYLES.find(entry => entry.key === styleKey) || BORDER_STYLES[0]
  return width > 0 ? style.dash(width) : null
}

// Textausrichtung — gilt für jedes Element, alle können Text tragen
export const ALIGN_X = [
  { key: 'left', label: 'Linksbündig' },
  { key: 'center', label: 'Zentriert' },
  { key: 'right', label: 'Rechtsbündig' },
]

export const ALIGN_Y = [
  { key: 'top', label: 'Oben' },
  { key: 'middle', label: 'Mittig' },
  { key: 'bottom', label: 'Unten' },
]

export const BOARD_COLORS = [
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

// `radius: false` blendet den Eckenrundungs-Knopf in der Werkzeugleiste aus —
// bei Ellipse und Raute hat eine Eckenrundung keine Bedeutung.
export const BOARD_ITEM_TYPES = [
  {
    key: 'text',
    label: 'Textkarte',
    hint: 'Karte mit Text — der Standard',
    radius: true,
    defaults: { width: 240, height: 140, color: 'default', radius: 12, borderWidth: 1, borderStyle: 'solid', alignX: 'center', alignY: 'middle' },
  },
  {
    key: 'sticky',
    label: 'Haftnotiz',
    hint: 'Kurze Notiz',
    radius: true,
    defaults: { width: 160, height: 160, color: 'yellow', radius: 4, borderWidth: 0, borderStyle: 'solid', alignX: 'left', alignY: 'top' },
  },
  {
    key: 'rect',
    label: 'Rechteck',
    hint: 'Fläche mit Rahmen',
    radius: true,
    defaults: { width: 200, height: 120, color: 'blue', radius: 8, borderWidth: 2, borderStyle: 'solid', alignX: 'center', alignY: 'middle' },
  },
  {
    key: 'ellipse',
    label: 'Ellipse',
    hint: 'Runde Fläche',
    radius: false,
    defaults: { width: 160, height: 160, color: 'green', radius: 0, borderWidth: 2, borderStyle: 'solid', alignX: 'center', alignY: 'middle' },
  },
  {
    key: 'diamond',
    label: 'Raute',
    hint: 'Entscheidung im Ablauf',
    radius: false,
    defaults: { width: 180, height: 140, color: 'orange', radius: 0, borderWidth: 3, borderStyle: 'solid', alignX: 'center', alignY: 'middle' },
  },
]

export const DEFAULT_TYPE = 'text'

export function boardType(key) {
  return BOARD_ITEM_TYPES.find(type => type.key === key) || BOARD_ITEM_TYPES[0]
}

export function supportsRadius(item) {
  return boardType(item?.type).radius
}

export function snapToGrid(value, grid = GRID) {
  return Math.round(value / grid) * grid
}

export function clampSize(value) {
  return Math.max(MIN_SIZE, Math.min(MAX_SIZE, value))
}

export function clampRadius(value) {
  const number = Number(value)
  if (!Number.isFinite(number)) return 0
  return Math.max(0, Math.min(RADIUS_STEPS[RADIUS_STEPS.length - 1], number))
}

export function clampBorderWidth(value) {
  const number = Number(value)
  if (!Number.isFinite(number)) return 0
  return Math.max(0, Math.min(MAX_BORDER_WIDTH, number))
}

/** Winkel immer als 0…359 speichern, damit gedrehte Items stabil vergleichbar bleiben. */
export function normalizeAngle(degrees) {
  const number = Number(degrees)
  if (!Number.isFinite(number)) return 0
  return ((number % 360) + 360) % 360
}

/** Dreht den Vektor (x, y) um `degrees` — Bildschirmachsen, y zeigt nach unten. */
export function rotateVector(x, y, degrees) {
  const rad = (degrees * Math.PI) / 180
  const cos = Math.cos(rad)
  const sin = Math.sin(rad)
  return { x: x * cos - y * sin, y: x * sin + y * cos }
}

/**
 * Achsenparalleles Rechteck um ein (ggf. gedrehtes) Item in Weltkoordinaten —
 * für die Werkzeugleiste über dem Item und zum Zentrieren der Ansicht.
 */
export function itemBounds(item) {
  const halfWidth = item.width / 2
  const halfHeight = item.height / 2
  const centerX = item.x + halfWidth
  const centerY = item.y + halfHeight
  if (!item.rotation) {
    return { x: item.x, y: item.y, width: item.width, height: item.height, centerX, centerY }
  }
  const corners = [
    rotateVector(-halfWidth, -halfHeight, item.rotation),
    rotateVector(halfWidth, -halfHeight, item.rotation),
    rotateVector(halfWidth, halfHeight, item.rotation),
    rotateVector(-halfWidth, halfHeight, item.rotation),
  ]
  const xs = corners.map(corner => corner.x)
  const ys = corners.map(corner => corner.y)
  const minX = centerX + Math.min(...xs)
  const minY = centerY + Math.min(...ys)
  return {
    x: minX,
    y: minY,
    width: Math.max(...xs) - Math.min(...xs),
    height: Math.max(...ys) - Math.min(...ys),
    centerX,
    centerY,
  }
}

export function newItemId() {
  return `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 8)}`
}

/** Neues Item, zentriert auf (x, y) in Weltkoordinaten. */
export function createItem(typeKey, x, y) {
  const type = boardType(typeKey)
  const { width, height, color, radius, borderWidth, borderStyle, alignX, alignY } = type.defaults
  return {
    id: newItemId(),
    type: type.key,
    text: '',
    // Schon beim Anlegen einrasten, damit Verschieben nichts verschiebt
    x: snapToGrid(x - width / 2),
    y: snapToGrid(y - height / 2),
    width,
    height,
    color,
    radius,
    borderWidth,
    borderStyle,
    alignX,
    alignY,
    rotation: 0,
  }
}

/** Gespeicherte Daten auf das vollständige Modell bringen (alte Boards kennen nur Textflächen). */
export function normalizeItem(raw) {
  const type = boardType(BOARD_ITEM_TYPES.some(entry => entry.key === raw?.type) ? raw.type : DEFAULT_TYPE)
  const defaults = type.defaults
  return {
    id: String(raw?.id ?? newItemId()),
    type: type.key,
    text: String(raw?.text ?? ''),
    x: Number(raw?.x) || 0,
    y: Number(raw?.y) || 0,
    width: clampSize(Number(raw?.width) || defaults.width),
    height: clampSize(Number(raw?.height) || defaults.height),
    color: BOARD_COLORS.some(entry => entry.key === raw?.color) ? raw.color : defaults.color,
    radius: clampRadius(raw?.radius ?? defaults.radius),
    borderWidth: clampBorderWidth(raw?.borderWidth ?? defaults.borderWidth),
    borderStyle: BORDER_STYLES.some(entry => entry.key === raw?.borderStyle) ? raw.borderStyle : defaults.borderStyle,
    alignX: ALIGN_X.some(entry => entry.key === raw?.alignX) ? raw.alignX : defaults.alignX,
    alignY: ALIGN_Y.some(entry => entry.key === raw?.alignY) ? raw.alignY : defaults.alignY,
    rotation: normalizeAngle(raw?.rotation ?? 0),
  }
}

/**
 * Die Form als SVG-Geometrie: `kind` ist das SVG-Element, `attrs` sind seine
 * Maße. Gezeichnet wird in einem viewBox, das genau der Elementgröße entspricht
 * — es wird also nichts skaliert, und Strichstärke, Strichmuster und
 * Eckenradius stimmen exakt. Deshalb kommt der Rahmen als SVG-Kontur und nicht
 * als CSS-`border`: nur so lassen sich Strichlängen überhaupt festlegen, und
 * die Raute braucht keine geklippten Hilfsflächen mehr.
 */
export function shapeGeometry(item) {
  const { width, height } = item
  // Die Kontur liegt mittig auf dem Rand und darf die Form nicht auffressen
  const stroke = Math.max(0, Math.min(item.borderWidth, Math.min(width, height) / 3))
  const inset = stroke / 2
  const dash = borderDashArray(item.borderStyle, stroke)

  if (item.type === 'ellipse') {
    return {
      kind: 'ellipse',
      stroke,
      dash,
      attrs: { cx: width / 2, cy: height / 2, rx: (width - stroke) / 2, ry: (height - stroke) / 2 },
    }
  }

  if (item.type === 'diamond') {
    // Eine um `inset` nach innen versetzte Raute ist wieder eine Raute — der
    // Faktor folgt aus dem Abstand der Kante zum Mittelpunkt.
    const a = width / 2
    const b = height / 2
    const factor = a > 0 && b > 0 ? Math.max(0, 1 - (inset * Math.hypot(a, b)) / (a * b)) : 0
    return {
      kind: 'polygon',
      stroke,
      dash,
      attrs: {
        points: `${a},${b - b * factor} ${a + a * factor},${b} ${a},${b + b * factor} ${a - a * factor},${b}`,
      },
    }
  }

  const innerWidth = width - stroke
  const innerHeight = height - stroke
  return {
    kind: 'rect',
    stroke,
    dash,
    attrs: {
      x: inset,
      y: inset,
      width: innerWidth,
      height: innerHeight,
      rx: Math.min(item.radius, innerWidth / 2, innerHeight / 2),
    },
  }
}
