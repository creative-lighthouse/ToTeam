// Verbindungen zwischen zwei Board-Elementen.
//
// Eine Verbindung hängt nicht an Koordinaten, sondern an zwei Elementen und je
// einer ihrer vier Seiten — deshalb bleibt sie beim Verschieben bestehen und
// wird bei jedem Zeichnen neu geführt. Gezeichnet wird rechtwinklig mit
// gerundeten Ecken (wie in Whimsical): von jedem Anschluss geht erst ein kurzes
// Stück nach außen, dazwischen liegt ein Knie.

import {
  BOARD_COLORS,
  BORDER_STYLES,
  clampBorderWidth,
  newItemId,
  rotateVector,
} from './boardItems'

export const CONNECTION_SIDES = ['n', 'e', 's', 'w']

export const CONNECTION_SHAPES = [
  { key: 'elbow', label: 'Eckig' },
  { key: 'curved', label: 'Geschwungen' },
]

// Pfeilspitzen als vier Kombinationen statt zwei einzelner Schalter — so ist in
// der Werkzeugleiste auf einen Blick zu sehen, was eingestellt ist.
export const CONNECTION_ARROWS = [
  { key: 'none', label: 'Ohne Pfeil', start: false, end: false },
  { key: 'start', label: 'Pfeil am Anfang', start: true, end: false },
  { key: 'end', label: 'Pfeil am Ende', start: false, end: true },
  { key: 'both', label: 'Pfeil an beiden Enden', start: true, end: true },
]

export function arrowKey(connection) {
  const match = CONNECTION_ARROWS.find(
    entry => entry.start === Boolean(connection.arrowStart) && entry.end === Boolean(connection.arrowEnd)
  )
  return (match || CONNECTION_ARROWS[2]).key
}

export function arrowFlags(key) {
  const entry = CONNECTION_ARROWS.find(item => item.key === key) || CONNECTION_ARROWS[2]
  return { arrowStart: entry.start, arrowEnd: entry.end }
}

/** Vorgaben einer neuen Verbindung — die zuletzt benutzten überschreiben sie. */
export const CONNECTION_DEFAULTS = {
  color: 'default',
  borderWidth: 2,
  borderStyle: 'solid',
  shape: 'elbow',
  arrowStart: false,
  arrowEnd: true,
}

const SIDE_VECTORS = {
  n: { x: 0, y: -1 },
  e: { x: 1, y: 0 },
  s: { x: 0, y: 1 },
  w: { x: -1, y: 0 },
}

const STUB = 24 // Weltpixel, die eine Verbindung gerade aus dem Element herausführt
const CORNER_RADIUS = 10
const CURVE_MIN = STUB * 1.5 // Mindestauslenkung der geschwungenen Form

// Wo die Form ihren Rahmen nicht berührt, rückt der Anschlusspunkt nach innen
// auf die Kontur — Anteil der halben Breite bzw. Höhe
const SIDE_INSETS = {
  triangle: { e: 0.5, w: 0.5 },
  heart: { n: 0.36 },
}

/** Anschlusspunkt auf der Kante — folgt der Drehung des Elements. */
export function anchorPoint(item, side) {
  const halfWidth = item.width / 2
  const halfHeight = item.height / 2
  const vector = SIDE_VECTORS[side] || SIDE_VECTORS.n
  const reach = 1 - (SIDE_INSETS[item.type]?.[side] ?? 0)
  const rotated = rotateVector(vector.x * halfWidth * reach, vector.y * halfHeight * reach, item.rotation || 0)
  return { x: item.x + halfWidth + rotated.x, y: item.y + halfHeight + rotated.y }
}

/**
 * Richtung aus dem Element heraus, auf die nächste Achse gerundet: bei gedrehten
 * Elementen ist "nach rechts" keine Weltachse mehr, die Führung soll aber
 * rechtwinklig bleiben.
 */
export function outwardDirection(item, side) {
  const vector = SIDE_VECTORS[side] || SIDE_VECTORS.n
  const rotated = rotateVector(vector.x, vector.y, item.rotation || 0)
  return Math.abs(rotated.x) >= Math.abs(rotated.y)
    ? { x: Math.sign(rotated.x) || 1, y: 0 }
    : { x: 0, y: Math.sign(rotated.y) || 1 }
}

/** Seite, deren Anschlusspunkt am dichtesten an `point` liegt. */
export function nearestSide(item, point) {
  let best = CONNECTION_SIDES[0]
  let bestDistance = Infinity
  CONNECTION_SIDES.forEach(side => {
    const anchor = anchorPoint(item, side)
    const distance = Math.hypot(anchor.x - point.x, anchor.y - point.y)
    if (distance < bestDistance) {
      bestDistance = distance
      best = side
    }
  })
  return best
}

function distance(a, b) {
  return Math.hypot(b.x - a.x, b.y - a.y)
}

/** Punkt im Abstand `length` von `from` in Richtung `to`. */
function towards(from, to, length) {
  const total = distance(from, to)
  if (total === 0) return { ...from }
  return { x: from.x + ((to.x - from.x) / total) * length, y: from.y + ((to.y - from.y) / total) * length }
}

/** Doppelte und auf einer Linie liegende Punkte entfernen — sonst entstünden Ecken ohne Knick. */
function simplify(points) {
  const result = []
  points.forEach(point => {
    const last = result[result.length - 1]
    if (last && Math.abs(last.x - point.x) < 0.5 && Math.abs(last.y - point.y) < 0.5) return
    result.push(point)
  })
  for (let index = result.length - 2; index > 0; index -= 1) {
    const [before, corner, after] = [result[index - 1], result[index], result[index + 1]]
    const cross = (corner.x - before.x) * (after.y - before.y) - (corner.y - before.y) * (after.x - before.x)
    if (Math.abs(cross) < 0.5) result.splice(index, 1)
  }
  return result
}

/**
 * Stützpunkte der rechtwinkligen Führung von einem Element zum anderen.
 *
 * Läuft die Verbindung an beiden Enden in dieselbe Richtung (z.B. rechts raus,
 * links rein), entsteht ein Zwischenabschnitt, dessen Lage frei ist — der liegt
 * normalerweise mittig, kann aber verschoben sein (`offset`), um an anderen
 * Elementen vorbeizuführen. `offsetAxis` sagt, worauf sich der Wert bezieht; bei
 * einer anderen Achse (z.B. nach dem Drehen eines Elements) wird er verworfen.
 */
function routePoints(fromItem, fromSide, toItem, toSide, offset = null, offsetAxis = null) {
  const start = anchorPoint(fromItem, fromSide)
  const end = anchorPoint(toItem, toSide)
  const startDirection = outwardDirection(fromItem, fromSide)
  const endDirection = outwardDirection(toItem, toSide)
  const afterStart = { x: start.x + startDirection.x * STUB, y: start.y + startDirection.y * STUB }
  const beforeEnd = { x: end.x + endDirection.x * STUB, y: end.y + endDirection.y * STUB }

  const startIsHorizontal = startDirection.x !== 0
  const endIsHorizontal = endDirection.x !== 0
  const middle = []
  if (startIsHorizontal && endIsHorizontal) {
    const midX = offsetAxis === 'x' && offset !== null ? offset : (afterStart.x + beforeEnd.x) / 2
    middle.push({ x: midX, y: afterStart.y }, { x: midX, y: beforeEnd.y })
  } else if (!startIsHorizontal && !endIsHorizontal) {
    const midY = offsetAxis === 'y' && offset !== null ? offset : (afterStart.y + beforeEnd.y) / 2
    middle.push({ x: afterStart.x, y: midY }, { x: beforeEnd.x, y: midY })
  } else if (startIsHorizontal) {
    middle.push({ x: beforeEnd.x, y: afterStart.y })
  } else {
    middle.push({ x: afterStart.x, y: beforeEnd.y })
  }

  return simplify([start, afterStart, ...middle, beforeEnd, end])
}

/** Stützpunkte als Pfad mit abgerundeten Ecken. */
export function roundedPath(points) {
  if (points.length < 2) return ''
  let path = `M ${points[0].x.toFixed(1)} ${points[0].y.toFixed(1)}`
  for (let index = 1; index < points.length - 1; index += 1) {
    const [before, corner, after] = [points[index - 1], points[index], points[index + 1]]
    const radius = Math.min(CORNER_RADIUS, distance(before, corner) / 2, distance(corner, after) / 2)
    const entry = towards(corner, before, radius)
    const exit = towards(corner, after, radius)
    path += ` L ${entry.x.toFixed(1)} ${entry.y.toFixed(1)}`
    path += ` Q ${corner.x.toFixed(1)} ${corner.y.toFixed(1)} ${exit.x.toFixed(1)} ${exit.y.toFixed(1)}`
  }
  const last = points[points.length - 1]
  return `${path} L ${last.x.toFixed(1)} ${last.y.toFixed(1)}`
}

/**
 * Die Führung in einzelne Abschnitte zerlegt. Verschieben lässt sich nur, was
 * zwischen zwei Knicken liegt — die äußeren Abschnitte hängen an einem festen
 * Anschlusspunkt und könnten ihn sonst verlassen.
 */
function buildSegments(points) {
  const segments = []
  for (let index = 0; index < points.length - 1; index += 1) {
    const [a, b] = [points[index], points[index + 1]]
    segments.push({
      index,
      // 'x' = senkrechter Abschnitt (festes x), Ziehen ändert also x
      axis: Math.abs(a.x - b.x) < 0.5 ? 'x' : 'y',
      draggable: index > 0 && index < points.length - 2,
      midpoint: { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 },
      path: `M ${a.x.toFixed(1)} ${a.y.toFixed(1)} L ${b.x.toFixed(1)} ${b.y.toFixed(1)}`,
    })
  }
  return segments
}

/** Pfeilspitze an `point`, zeigend in Richtung `angle` (Bogenmaß). */
function arrowHead(point, angle, width) {
  const size = Math.max(9, width * 3.2)
  const spread = 0.42
  const left = { x: point.x - size * Math.cos(angle - spread), y: point.y - size * Math.sin(angle - spread) }
  const right = { x: point.x - size * Math.cos(angle + spread), y: point.y - size * Math.sin(angle + spread) }
  return `M ${point.x.toFixed(1)} ${point.y.toFixed(1)} L ${left.x.toFixed(1)} ${left.y.toFixed(1)} L ${right.x.toFixed(1)} ${right.y.toFixed(1)} Z`
}

function angleBetween(from, to) {
  return Math.atan2(to.y - from.y, to.x - from.x)
}

/** Punkt auf halber Länge eines Streckenzugs. */
function polylineMidpoint(points) {
  const total = points.slice(1).reduce((sum, point, index) => sum + distance(points[index], point), 0)
  let walked = 0
  for (let index = 1; index < points.length; index += 1) {
    const segment = distance(points[index - 1], points[index])
    if (walked + segment >= total / 2) {
      return towards(points[index - 1], points[index], total / 2 - walked)
    }
    walked += segment
  }
  return points[points.length - 1]
}

/**
 * Vollständige Geometrie einer Verbindung: Pfad, Stützpunkte (fürs umgebende
 * Rechteck), Mittelpunkt für die Werkzeugleiste und die beiden Pfeilspitzen.
 *
 * Eckig und geschwungen unterscheiden sich nur hier; beide liefern denselben
 * Satz Werte, inklusive der Richtung, in die ein Pfeil am jeweiligen Ende
 * zeigen muss.
 */
export function connectionGeometry(connection, fromItem, toItem) {
  const start = anchorPoint(fromItem, connection.fromSide)
  const end = anchorPoint(toItem, connection.toSide)
  const startDirection = outwardDirection(fromItem, connection.fromSide)
  const endDirection = outwardDirection(toItem, connection.toSide)

  let path
  let points
  let midpoint
  let startAngle
  let endAngle

  if (connection.shape === 'curved') {
    // Kubische Bézier-Kurve, die senkrecht aus beiden Anschlüssen herausläuft
    const strength = Math.max(CURVE_MIN, distance(start, end) * 0.4)
    const control1 = { x: start.x + startDirection.x * strength, y: start.y + startDirection.y * strength }
    const control2 = { x: end.x + endDirection.x * strength, y: end.y + endDirection.y * strength }
    path =
      `M ${start.x.toFixed(1)} ${start.y.toFixed(1)}` +
      ` C ${control1.x.toFixed(1)} ${control1.y.toFixed(1)}` +
      ` ${control2.x.toFixed(1)} ${control2.y.toFixed(1)}` +
      ` ${end.x.toFixed(1)} ${end.y.toFixed(1)}`
    // Die Kurve liegt immer innerhalb ihrer Kontrollpunkte, die reichen fürs Rechteck
    points = [start, control1, control2, end]
    midpoint = {
      x: (start.x + 3 * control1.x + 3 * control2.x + end.x) / 8,
      y: (start.y + 3 * control1.y + 3 * control2.y + end.y) / 8,
    }
    startAngle = angleBetween(control1, start)
    endAngle = angleBetween(control2, end)
  } else {
    points = routePoints(
      fromItem,
      connection.fromSide,
      toItem,
      connection.toSide,
      connection.offset ?? null,
      connection.offsetAxis ?? null
    )
    path = roundedPath(points)
    midpoint = polylineMidpoint(points)
    startAngle = angleBetween(points[1] ?? end, start)
    endAngle = angleBetween(points[points.length - 2] ?? start, end)
  }

  return {
    path,
    points,
    // Geschwungene Verbindungen haben keine Abschnitte zum Anfassen
    segments: connection.shape === 'curved' ? [] : buildSegments(points),
    midpoint,
    startArrow: connection.arrowStart ? arrowHead(start, startAngle, connection.borderWidth) : null,
    endArrow: connection.arrowEnd ? arrowHead(end, endAngle, connection.borderWidth) : null,
  }
}

/** `style` sind die zuletzt benutzten Einstellungen (siehe Board.vue). */
export function createConnection(fromId, fromSide, toId, toSide, style = {}) {
  return {
    id: newItemId(),
    fromId,
    fromSide,
    toId,
    toSide,
    ...CONNECTION_DEFAULTS,
    ...connectionStyle({ ...CONNECTION_DEFAULTS, ...style }),
    offset: null,
    offsetAxis: null,
  }
}

/** Verschobener Zwischenabschnitt — nur gültig mit passender Achse. */
function normalizeOffset(raw) {
  const axis = raw?.offsetAxis === 'x' || raw?.offsetAxis === 'y' ? raw.offsetAxis : null
  const offset = Number(raw?.offset)
  return axis !== null && Number.isFinite(offset)
    ? { offset, offsetAxis: axis }
    : { offset: null, offsetAxis: null }
}

/** Nur die übertragbaren Einstellungen einer Verbindung, geprüft. */
export function connectionStyle(source) {
  return {
    color: BOARD_COLORS.some(entry => entry.key === source?.color) ? source.color : CONNECTION_DEFAULTS.color,
    borderWidth: Math.max(1, clampBorderWidth(source?.borderWidth ?? CONNECTION_DEFAULTS.borderWidth)),
    borderStyle: BORDER_STYLES.some(entry => entry.key === source?.borderStyle)
      ? source.borderStyle
      : CONNECTION_DEFAULTS.borderStyle,
    shape: CONNECTION_SHAPES.some(entry => entry.key === source?.shape) ? source.shape : CONNECTION_DEFAULTS.shape,
    arrowStart: Boolean(source?.arrowStart),
    arrowEnd: Boolean(source?.arrowEnd),
  }
}

export function normalizeConnection(raw) {
  return {
    id: String(raw?.id ?? newItemId()),
    fromId: String(raw?.fromId ?? ''),
    fromSide: CONNECTION_SIDES.includes(raw?.fromSide) ? raw.fromSide : 'e',
    toId: String(raw?.toId ?? ''),
    toSide: CONNECTION_SIDES.includes(raw?.toSide) ? raw.toSide : 'w',
    // Verbindungen aus der ersten Fassung kannten weder Form noch Pfeilseiten
    ...connectionStyle({ ...CONNECTION_DEFAULTS, ...raw }),
    ...normalizeOffset(raw),
  }
}
