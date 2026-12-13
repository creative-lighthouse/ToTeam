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

// Rahmenfarbe: 'auto' nimmt den Rahmenton der Füllfarbe (das bisherige
// Verhalten), sonst der Rahmenton einer Board-Farbe oder 'dark' für eine
// kräftige, dunkle Linie. Gespeichert wird wie bei `color` nur der Schlüssel.
export const BORDER_COLORS = [
  { key: 'auto', label: 'Passend zur Füllung' },
  ...BOARD_COLORS.map(color => ({ key: color.key, label: color.label })),
  { key: 'dark', label: 'Dunkel' },
]

// `radius: false` blendet den Eckenrundungs-Knopf in der Werkzeugleiste aus —
// bei Ellipse und Raute hat eine Eckenrundung keine Bedeutung.
// `group` ordnet den Typ in der Elemente-Leiste ein: 'main' steht direkt in
// der Leiste, 'shape' im Formen-Ausklapper, 'image' entsteht nur über
// Hochladen, Ziehen oder Einfügen eines Bilds. `text: false` = trägt keinen Text.
export const BOARD_ITEM_TYPES = [
  {
    key: 'text',
    label: 'Textkarte',
    hint: 'Karte mit Text — der Standard',
    group: 'main',
    text: true,
    radius: true,
    defaults: { width: 240, height: 140, color: 'default', radius: 12, borderWidth: 1, borderStyle: 'solid', alignX: 'center', alignY: 'middle' },
  },
  {
    key: 'sticky',
    label: 'Haftnotiz',
    hint: 'Kurze Notiz',
    group: 'main',
    text: true,
    radius: true,
    defaults: { width: 160, height: 160, color: 'yellow', radius: 4, borderWidth: 0, borderStyle: 'solid', alignX: 'left', alignY: 'top' },
  },
  {
    key: 'rect',
    label: 'Rechteck',
    hint: 'Fläche mit Rahmen',
    group: 'shape',
    text: true,
    radius: true,
    defaults: { width: 200, height: 120, color: 'blue', radius: 8, borderWidth: 2, borderStyle: 'solid', alignX: 'center', alignY: 'middle' },
  },
  {
    key: 'ellipse',
    label: 'Ellipse',
    hint: 'Runde Fläche',
    group: 'shape',
    text: true,
    radius: false,
    defaults: { width: 160, height: 160, color: 'green', radius: 0, borderWidth: 2, borderStyle: 'solid', alignX: 'center', alignY: 'middle' },
  },
  {
    key: 'diamond',
    label: 'Raute',
    hint: 'Entscheidung im Ablauf',
    group: 'shape',
    text: true,
    radius: false,
    defaults: { width: 180, height: 140, color: 'orange', radius: 0, borderWidth: 3, borderStyle: 'solid', alignX: 'center', alignY: 'middle' },
  },
  {
    key: 'triangle',
    label: 'Dreieck',
    hint: 'Spitze nach oben',
    group: 'shape',
    text: true,
    radius: false,
    defaults: { width: 180, height: 160, color: 'teal', radius: 0, borderWidth: 2, borderStyle: 'solid', alignX: 'center', alignY: 'bottom' },
  },
  {
    key: 'heart',
    label: 'Herz',
    hint: 'Für Lieblingsideen',
    group: 'shape',
    text: true,
    radius: false,
    defaults: { width: 160, height: 140, color: 'red', radius: 0, borderWidth: 2, borderStyle: 'solid', alignX: 'center', alignY: 'middle' },
  },
  {
    key: 'cloud',
    label: 'Wolke',
    hint: 'Gedanken und Ideen',
    group: 'shape',
    text: true,
    radius: false,
    defaults: { width: 220, height: 140, color: 'default', radius: 0, borderWidth: 2, borderStyle: 'solid', alignX: 'center', alignY: 'middle' },
  },
  // Plan-Elemente (früher Lageplan): Farbe 'layer' = die ihrer Ebene.
  // Marker zeichnen sich in fester Bildschirmgröße (wie die Griffe); ihr Kasten
  // ist nur der Anfasser, die Spitze sitzt unten in der Mitte (markerTip()).
  {
    key: 'marker',
    label: 'Marker',
    hint: 'Punkt auf dem Plan, z.B. Eingang oder Erste Hilfe',
    group: 'plan',
    text: false,
    radius: false,
    border: false,
    resize: false,
    rotate: false,
    connect: false,
    defaults: { width: 40, height: 40, color: 'layer', radius: 0, borderWidth: 0, borderStyle: 'solid', alignX: 'center', alignY: 'middle' },
  },
  {
    key: 'area',
    label: 'Raum',
    hint: 'Raum als Fläche — Eckpunkte auf den Plan klicken',
    group: 'plan',
    text: true,
    radius: false,
    defaults: { width: 200, height: 160, color: 'layer', radius: 0, borderWidth: 2, borderStyle: 'solid', alignX: 'center', alignY: 'middle' },
  },
  {
    key: 'image',
    label: 'Bild',
    hint: 'Bild aus dem Bunny-Speicher der Organisation',
    group: 'image',
    text: false,
    radius: true,
    defaults: { width: 320, height: 240, color: 'default', radius: 0, borderWidth: 0, borderStyle: 'solid', alignX: 'center', alignY: 'middle' },
  },
]

export const DEFAULT_TYPE = 'text'

export function boardType(key) {
  return BOARD_ITEM_TYPES.find(type => type.key === key) || BOARD_ITEM_TYPES[0]
}

export function supportsRadius(item) {
  return boardType(item?.type).radius
}

export function supportsText(item) {
  return boardType(item?.type).text
}

/** Fähigkeiten eines Typs (Standard: alles erlaubt) */
export function supports(item, capability) {
  return boardType(item?.type)[capability] !== false
}

/** Farbe 'layer' bei Plan-Elementen: die Farbe ihrer Ebene */
export const LAYER_COLOR = 'layer'

export function isPlanItem(item) {
  return boardType(item?.type).group === 'plan'
}

/** Tatsächliche Farbe eines Elements — 'layer' aufgelöst über die Ebenenfarbe */
export function resolvedColor(item, layerColor) {
  return item.color === LAYER_COLOR ? (layerColor || 'blue') : item.color
}

/** Spitze eines Markers in Weltkoordinaten: unten in der Mitte seines Kastens */
export function markerTip(item) {
  return { x: item.x + item.width / 2, y: item.y + item.height }
}

const DEFAULT_AREA_POINTS = [[0, 0], [1, 0], [1, 1], [0, 1]]

/** Eckpunkte einer Fläche als Anteile ihres Kastens (0…1), mindestens drei */
export function normalizePoints(raw) {
  const points = (Array.isArray(raw) ? raw : [])
    .filter(point => Array.isArray(point) && Number.isFinite(Number(point[0])) && Number.isFinite(Number(point[1])))
    .map(point => [Math.max(0, Math.min(1, Number(point[0]))), Math.max(0, Math.min(1, Number(point[1])))])
  return points.length >= 3 ? points.slice(0, 200) : DEFAULT_AREA_POINTS.map(point => [...point])
}

/** Eckpunkte einer Fläche in Weltkoordinaten (folgen der Drehung) */
export function areaWorldPoints(item) {
  const centerX = item.x + item.width / 2
  const centerY = item.y + item.height / 2
  return item.points.map(([px, py]) => {
    const local = rotateVector((px - 0.5) * item.width, (py - 0.5) * item.height, item.rotation || 0)
    return { x: centerX + local.x, y: centerY + local.y }
  })
}

/**
 * Kasten und Anteile neu aus Eckpunkten im Eigensystem der Fläche (Pixel ab
 * ihrer linken oberen Ecke, ungedreht). Der Kasten umschließt die Punkte genau;
 * seine Lage im Raum folgt der Drehung. Zu schmale Flächen werden mittig auf
 * die Mindestgröße gebracht.
 */
export function fitAreaToLocalPoints(item, localPoints) {
  const xs = localPoints.map(point => point.x)
  const ys = localPoints.map(point => point.y)
  let minX = Math.min(...xs)
  let maxX = Math.max(...xs)
  let minY = Math.min(...ys)
  let maxY = Math.max(...ys)
  if (maxX - minX < MIN_SIZE) {
    const mid = (minX + maxX) / 2
    minX = mid - MIN_SIZE / 2
    maxX = mid + MIN_SIZE / 2
  }
  if (maxY - minY < MIN_SIZE) {
    const mid = (minY + maxY) / 2
    minY = mid - MIN_SIZE / 2
    maxY = mid + MIN_SIZE / 2
  }
  const width = Math.min(MAX_SIZE, maxX - minX)
  const height = Math.min(MAX_SIZE, maxY - minY)
  // Neuer Mittelpunkt: Verschiebung im Eigensystem in die Welt drehen
  const shift = rotateVector((minX + maxX) / 2 - item.width / 2, (minY + maxY) / 2 - item.height / 2, item.rotation || 0)
  const centerX = item.x + item.width / 2 + shift.x
  const centerY = item.y + item.height / 2 + shift.y
  item.points = localPoints.map(point => [
    Math.max(0, Math.min(1, (point.x - minX) / width)),
    Math.max(0, Math.min(1, (point.y - minY) / height)),
  ])
  item.width = width
  item.height = height
  item.x = centerX - width / 2
  item.y = centerY - height / 2
}

/** Neue Fläche aus Eckpunkten in Weltkoordinaten (ungedreht) */
export function createAreaItem(worldPoints) {
  const xs = worldPoints.map(point => point.x)
  const ys = worldPoints.map(point => point.y)
  const item = {
    ...createItem('area', 0, 0),
    x: Math.min(...xs),
    y: Math.min(...ys),
    width: Math.max(...xs) - Math.min(...xs),
    height: Math.max(...ys) - Math.min(...ys),
    description: '',
    points: [],
  }
  fitAreaToLocalPoints(item, worldPoints.map(point => ({ x: point.x - item.x, y: point.y - item.y })))
  return item
}

// Größte Kante eines neu eingefügten Bilds in Weltpixeln
const IMAGE_START_MAX = 480

/**
 * Neues Bild-Element, zentriert auf (x, y), im Seitenverhältnis des Bilds.
 * `imageId` fehlt, solange es noch hochlädt — gespeichert wird es erst danach.
 */
export function createImageItem(x, y, width, height) {
  const factor = Math.min(1, IMAGE_START_MAX / Math.max(width, height, 1))
  const itemWidth = clampSize(Math.round(width * factor))
  const itemHeight = clampSize(Math.round(height * factor))
  return {
    ...createItem('image', x, y),
    x: snapToGrid(x - itemWidth / 2),
    y: snapToGrid(y - itemHeight / 2),
    width: itemWidth,
    height: itemHeight,
    imageId: null,
    crop: { ...FULL_CROP },
  }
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
    borderColor: 'auto',
    ...(type.key === 'marker' ? { markerText: '', description: '', roomId: null } : {}),
    ...(type.key === 'area' ? { description: '', points: DEFAULT_AREA_POINTS.map(point => [...point]) } : {}),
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
    color: BOARD_COLORS.some(entry => entry.key === raw?.color) || (type.group === 'plan' && raw?.color === LAYER_COLOR)
      ? raw.color
      : defaults.color,
    radius: clampRadius(raw?.radius ?? defaults.radius),
    borderWidth: clampBorderWidth(raw?.borderWidth ?? defaults.borderWidth),
    borderStyle: BORDER_STYLES.some(entry => entry.key === raw?.borderStyle) ? raw.borderStyle : defaults.borderStyle,
    alignX: ALIGN_X.some(entry => entry.key === raw?.alignX) ? raw.alignX : defaults.alignX,
    alignY: ALIGN_Y.some(entry => entry.key === raw?.alignY) ? raw.alignY : defaults.alignY,
    rotation: normalizeAngle(raw?.rotation ?? 0),
    borderColor: BORDER_COLORS.some(entry => entry.key === raw?.borderColor) ? raw.borderColor : 'auto',
    // Ebene (utils/boardLayers.js) — unbekannte setzt assignLayers() auf die unterste
    layerId: raw?.layerId ? String(raw.layerId) : null,
    ...(type.key === 'image' ? { imageId: Number(raw?.imageId) || null, crop: normalizeCrop(raw?.crop) } : {}),
    ...(type.key === 'marker'
      ? { markerText: String(raw?.markerText ?? '').slice(0, 4), description: String(raw?.description ?? ''), roomId: Number(raw?.roomId) || null }
      : {}),
    ...(type.key === 'area' ? { description: String(raw?.description ?? ''), points: normalizePoints(raw?.points) } : {}),
  }
}

// ── Bildausschnitt ─────────────────────────────────────────────────────────
// Ein Bild zeigt immer nur den Ausschnitt `crop` = {x, y, w, h} als Anteile
// des Originals (0…1), gestreckt auf die Elementgröße. Das Original bleibt
// unverändert; Zuschneiden und Hineinzoomen ändern nur diese vier Werte.

export const FULL_CROP = Object.freeze({ x: 0, y: 0, w: 1, h: 1 })
// Kleinster Ausschnitt — stärker lässt sich nicht hineinzoomen
export const MIN_CROP = 0.02

const clamp01 = value => Math.max(0, Math.min(1, value))

export function normalizeCrop(raw) {
  const w = Math.max(MIN_CROP, Math.min(1, Number(raw?.w) || 1))
  const h = Math.max(MIN_CROP, Math.min(1, Number(raw?.h) || 1))
  return {
    x: Math.min(clamp01(Number(raw?.x) || 0), 1 - w),
    y: Math.min(clamp01(Number(raw?.y) || 0), 1 - h),
    w,
    h,
  }
}

export function isCropped(crop) {
  return !!crop && (crop.x > 0 || crop.y > 0 || crop.w < 1 || crop.h < 1)
}

/**
 * Position des ganzen Bilds relativ zum Element, in Prozent der Elementgröße —
 * für das <img> im Element (abgeschnitten) und die Vorschau beim Zuschneiden.
 */
export function cropImageStyle(crop) {
  const { x, y, w, h } = crop ?? FULL_CROP
  return {
    width: `${100 / w}%`,
    height: `${100 / h}%`,
    left: `${(-x / w) * 100}%`,
    top: `${(-y / h) * 100}%`,
  }
}

/**
 * Hinein- bzw. herauszoomen um `factor` (> 1 = näher heran), um die Mitte des
 * Ausschnitts. Das Seitenverhältnis des Ausschnitts bleibt, das Element auch;
 * weiter als bis zum ganzen Bild geht es nicht heraus.
 */
export function zoomCrop(crop, factor) {
  const largest = Math.max(crop.w, crop.h)
  const smallest = Math.min(crop.w, crop.h)
  const applied = Math.min(Math.max(factor, largest), smallest / MIN_CROP)
  const w = crop.w / applied
  const h = crop.h / applied
  const centerX = crop.x + crop.w / 2
  const centerY = crop.y + crop.h / 2
  return normalizeCrop({ x: centerX - w / 2, y: centerY - h / 2, w, h })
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

  if (item.type === 'area' && Array.isArray(item.points)) {
    const innerWidth = width - stroke
    const innerHeight = height - stroke
    const d = item.points
      .map(([px, py], index) => `${index ? 'L' : 'M'} ${(inset + px * innerWidth).toFixed(1)} ${(inset + py * innerHeight).toFixed(1)}`)
      .join(' ')
    return { kind: 'path', stroke, dash, attrs: { d: `${d} Z` } }
  }

  if (UNIT_PATHS[item.type]) {
    return { kind: 'path', stroke, dash, attrs: { d: unitPath(UNIT_PATHS[item.type], inset, width - stroke, height - stroke) } }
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

// Formen, die sich nicht aus Rechteck, Ellipse oder Raute ergeben, als Pfad im
// Einheitsquadrat (0…1). unitPath() bildet ihn auf die Innenfläche des Elements
// ab — Koordinaten statt eines SVG-transform, damit die Kontur nicht mitskaliert.
const UNIT_PATHS = {
  triangle: [['M', 0.5, 0], ['L', 1, 1], ['L', 0, 1], ['Z']],
  heart: [
    ['M', 0.5, 1],
    ['C', 0.2, 0.78, 0, 0.56, 0, 0.3],
    ['C', 0, 0.12, 0.13, 0, 0.28, 0],
    ['C', 0.4, 0, 0.47, 0.07, 0.5, 0.18],
    ['C', 0.53, 0.07, 0.6, 0, 0.72, 0],
    ['C', 0.87, 0, 1, 0.12, 1, 0.3],
    ['C', 1, 0.56, 0.8, 0.78, 0.5, 1],
    ['Z'],
  ],
  cloud: [
    ['M', 0.25, 1],
    ['C', 0.1, 1, 0, 0.857, 0, 0.675],
    ['C', 0, 0.494, 0.1, 0.364, 0.23, 0.364],
    ['C', 0.24, 0.13, 0.38, -0.026, 0.55, 0],
    ['C', 0.68, 0.013, 0.78, 0.13, 0.8, 0.312],
    ['C', 0.92, 0.325, 1, 0.468, 1, 0.649],
    ['C', 1, 0.844, 0.89, 1, 0.75, 1],
    ['Z'],
  ],
}

function unitPath(commands, inset, width, height) {
  return commands
    .map(([command, ...values]) => {
      const coords = values.map((value, index) =>
        (inset + value * (index % 2 === 0 ? width : height)).toFixed(1)
      )
      return [command, ...coords].join(' ')
    })
    .join(' ')
}
