/**
 * Verortung eines Boards: Passpunkte Board-Pixel ↔ lat/lng und die Abbildung dazwischen.
 *
 * Die Elemente eines Boards liegen immer in Board-Pixeln; die Verortung ist nur eine
 * Abbildung darauf (`BoardContent.geo`), ein Neu-Verorten verschiebt also nichts.
 * Gespeichert: `{ mode, points: [{ id, x, y, lat, lng }] }` (Gegenstück:
 * `MapsApiController::cleanBoardGeo()`).
 *
 * Gerechnet wird in Web-Mercator-Metern mit nach unten zeigender y-Achse (wie die
 * Board-Pixel) — so braucht ein nach Norden ausgerichteter Plan keine Spiegelung, und
 * alle drei Arten passen in dieselbe 3×3-Matrix (Homographie):
 *  - `similarity`: verschieben, drehen, gleichmäßig skalieren (ab 2 Punkten, Standard)
 *  - `affine`: zusätzlich scheren/ungleich skalieren (ab 3 Punkten)
 *  - `projective`: perspektivisch, für abfotografierte Pläne (ab 4 Punkten)
 * Bei mehr Punkten als nötig wird ausgeglichen (kleinste Quadrate); fehlen Punkte für
 * die gewählte Art, fällt die Rechnung auf die nächst einfachere zurück.
 */

export const GEO_MODES = [
  { key: 'similarity', label: 'Standard', minPoints: 2, hint: 'Verschieben, Drehen, Maßstab' },
  { key: 'affine', label: 'Verzerrt', minPoints: 3, hint: 'Zusätzlich gestreckt oder geschert' },
  { key: 'projective', label: 'Perspektivisch', minPoints: 4, hint: 'Plan ist schräg abfotografiert' },
]
export const MAX_GEO_POINTS = 20

const EARTH_RADIUS = 6378137
// Abweichung eines Passpunkts, ab der er als auffällig gilt (Meter)
export const RESIDUAL_WARN_METERS = 5

export function emptyGeo() {
  return { mode: 'similarity', points: [] }
}

export function normalizeGeo(geo) {
  const mode = GEO_MODES.some(entry => entry.key === geo?.mode) ? geo.mode : 'similarity'
  const points = (Array.isArray(geo?.points) ? geo.points : [])
    .filter(point => point && [point.x, point.y, point.lat, point.lng].every(Number.isFinite))
    .slice(0, MAX_GEO_POINTS)
    .map(point => ({
      id: String(point.id || newGeoPointId()),
      x: point.x,
      y: point.y,
      lat: point.lat,
      lng: point.lng,
    }))
  return { mode, points }
}

export function newGeoPointId() {
  return `geo-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 7)}`
}

/** "53.55, 9.99" (auch mit Semikolon, Leerzeichen oder °) → { lat, lng } oder null */
export function parseLatLng(text) {
  const numbers = String(text ?? '').replace(/°/g, ' ').match(/-?\d+(?:[.,]\d+)?/g)
  if (!numbers || numbers.length < 2) return null
  // Komma als Dezimaltrenner nur, wenn die Zahlen nicht ohnehin per Komma getrennt sind
  const [lat, lng] = numbers.slice(0, 2).map(value => Number(value.replace(',', '.')))
  if (!Number.isFinite(lat) || !Number.isFinite(lng) || Math.abs(lat) > 85 || Math.abs(lng) > 180) return null
  return { lat, lng }
}

export function formatLatLng(point) {
  return `${point.lat.toFixed(6)}, ${point.lng.toFixed(6)}`
}

// ── Mercator ────────────────────────────────────────────────────────────────

function toMercator(lat, lng) {
  const phi = (Math.max(-85, Math.min(85, lat)) * Math.PI) / 180
  return {
    x: (EARTH_RADIUS * lng * Math.PI) / 180,
    // nach unten zeigend, wie Board-Pixel
    y: -EARTH_RADIUS * Math.log(Math.tan(Math.PI / 4 + phi / 2)),
  }
}

function fromMercator(x, y) {
  return {
    lat: ((2 * Math.atan(Math.exp(-y / EARTH_RADIUS)) - Math.PI / 2) * 180) / Math.PI,
    lng: ((x / EARTH_RADIUS) * 180) / Math.PI,
  }
}

/** Entfernung zweier Punkte in Metern (Haversine). */
export function distanceMeters(a, b) {
  const rad = Math.PI / 180
  const dLat = (b.lat - a.lat) * rad
  const dLng = (b.lng - a.lng) * rad
  const h = Math.sin(dLat / 2) ** 2 + Math.cos(a.lat * rad) * Math.cos(b.lat * rad) * Math.sin(dLng / 2) ** 2
  return 2 * EARTH_RADIUS * Math.asin(Math.min(1, Math.sqrt(h)))
}

// ── Lineare Algebra ─────────────────────────────────────────────────────────

/** Gauß-Elimination mit Spaltenpivot; null bei (fast) singulärer Matrix. */
function solve(matrix, vector) {
  const n = vector.length
  const a = matrix.map((row, i) => [...row, vector[i]])
  for (let col = 0; col < n; col++) {
    let pivot = col
    for (let row = col + 1; row < n; row++) if (Math.abs(a[row][col]) > Math.abs(a[pivot][col])) pivot = row
    if (Math.abs(a[pivot][col]) < 1e-12) return null
    ;[a[col], a[pivot]] = [a[pivot], a[col]]
    for (let row = 0; row < n; row++) {
      if (row === col) continue
      const factor = a[row][col] / a[col][col]
      for (let k = col; k <= n; k++) a[row][k] -= factor * a[col][k]
    }
  }
  return a.map((row, i) => row[n] / row[i])
}

/** Kleinste Quadrate: Zeilen `rows` (je Gleichung Koeffizienten), rechte Seite `rhs`. */
function leastSquares(rows, rhs) {
  const n = rows[0].length
  const normal = Array.from({ length: n }, () => new Array(n).fill(0))
  const right = new Array(n).fill(0)
  rows.forEach((row, r) => {
    for (let i = 0; i < n; i++) {
      right[i] += row[i] * rhs[r]
      for (let j = 0; j < n; j++) normal[i][j] += row[i] * row[j]
    }
  })
  return solve(normal, right)
}

function multiply(a, b) {
  return a.map((row, i) => row.map((_, j) => a[i][0] * b[0][j] + a[i][1] * b[1][j] + a[i][2] * b[2][j]))
}

function invert(m) {
  const [[a, b, c], [d, e, f], [g, h, i]] = m
  const A = e * i - f * h
  const B = -(d * i - f * g)
  const C = d * h - e * g
  const det = a * A + b * B + c * C
  if (Math.abs(det) < 1e-18) return null
  return [
    [A / det, -(b * i - c * h) / det, (b * f - c * e) / det],
    [B / det, (a * i - c * g) / det, -(a * f - c * d) / det],
    [C / det, -(a * h - b * g) / det, (a * e - b * d) / det],
  ]
}

export function applyHomography(m, x, y) {
  const w = m[2][0] * x + m[2][1] * y + m[2][2]
  return { x: (m[0][0] * x + m[0][1] * y + m[0][2]) / w, y: (m[1][0] * x + m[1][1] * y + m[1][2]) / w, w }
}

/** Exakte Homographie aus genau 4 Punktpaaren (from → to); null wenn entartet. */
export function homographyFromPoints(from, to) {
  const rows = []
  const rhs = []
  from.forEach((p, i) => {
    const q = to[i]
    rows.push([p.x, p.y, 1, 0, 0, 0, -p.x * q.x, -p.y * q.x])
    rhs.push(q.x)
    rows.push([0, 0, 0, p.x, p.y, 1, -p.x * q.y, -p.y * q.y])
    rhs.push(q.y)
  })
  const h = solve(rows, rhs)
  return h ? [[h[0], h[1], h[2]], [h[3], h[4], h[5]], [h[6], h[7], 1]] : null
}

/** CSS-`matrix3d()` zu einer Homographie (Ursprung des Elements oben links). */
export function homographyToCss(m) {
  const [[a, b, c], [d, e, f], [g, h, i]] = m
  return `matrix3d(${a / i}, ${d / i}, 0, ${g / i}, ${b / i}, ${e / i}, 0, ${h / i}, 0, 0, 1, 0, ${c / i}, ${f / i}, 0, 1)`
}

// ── Anpassung ───────────────────────────────────────────────────────────────

/**
 * Zentrieren und auf Einheitsgröße bringen (bessere Kondition): liefert die Matrix,
 * die Punkte normalisiert, und die normalisierten Punkte.
 */
function normalization(points) {
  const cx = points.reduce((sum, p) => sum + p.x, 0) / points.length
  const cy = points.reduce((sum, p) => sum + p.y, 0) / points.length
  const spread = points.reduce((sum, p) => sum + Math.hypot(p.x - cx, p.y - cy), 0) / points.length || 1
  const s = Math.SQRT2 / spread
  return {
    matrix: [[s, 0, -s * cx], [0, s, -s * cy], [0, 0, 1]],
    points: points.map(p => ({ x: (p.x - cx) * s, y: (p.y - cy) * s })),
  }
}

function fitSimilarity(src, dst) {
  // X = a·x − b·y + tx, Y = b·x + a·y + ty
  const rows = []
  const rhs = []
  src.forEach((p, i) => {
    rows.push([p.x, -p.y, 1, 0])
    rhs.push(dst[i].x)
    rows.push([p.y, p.x, 0, 1])
    rhs.push(dst[i].y)
  })
  const h = leastSquares(rows, rhs)
  return h ? [[h[0], -h[1], h[2]], [h[1], h[0], h[3]], [0, 0, 1]] : null
}

function fitAffine(src, dst) {
  const rows = src.map(p => [p.x, p.y, 1])
  const hx = leastSquares(rows, dst.map(p => p.x))
  const hy = leastSquares(rows, dst.map(p => p.y))
  return hx && hy ? [hx, hy, [0, 0, 1]] : null
}

function fitProjective(src, dst) {
  if (src.length === 4) return homographyFromPoints(src, dst)
  const rows = []
  const rhs = []
  src.forEach((p, i) => {
    const q = dst[i]
    rows.push([p.x, p.y, 1, 0, 0, 0, -p.x * q.x, -p.y * q.x])
    rhs.push(q.x)
    rows.push([0, 0, 0, p.x, p.y, 1, -p.x * q.y, -p.y * q.y])
    rhs.push(q.y)
  })
  const h = leastSquares(rows, rhs)
  return h ? [[h[0], h[1], h[2]], [h[3], h[4], h[5]], [h[6], h[7], 1]] : null
}

const FITTERS = { similarity: fitSimilarity, affine: fitAffine, projective: fitProjective }

/** Liegen die Punkte (fast) auf einer Linie? Verhältnis der Hauptachsen der Punktwolke. */
function isNearlyCollinear(points) {
  if (points.length < 3) return false
  const cx = points.reduce((sum, p) => sum + p.x, 0) / points.length
  const cy = points.reduce((sum, p) => sum + p.y, 0) / points.length
  let sxx = 0, syy = 0, sxy = 0
  points.forEach(p => {
    sxx += (p.x - cx) ** 2
    syy += (p.y - cy) ** 2
    sxy += (p.x - cx) * (p.y - cy)
  })
  const trace = sxx + syy
  const root = Math.sqrt(((sxx - syy) / 2) ** 2 + sxy ** 2)
  const large = trace / 2 + root
  const small = trace / 2 - root
  return large > 0 && small / large < 0.01
}

/**
 * Abbildung aus der Verortung berechnen. Liefert null, solange weniger als zwei
 * vollständige Passpunkte da sind, sonst:
 * {
 *   mode,                      // tatsächlich verwendete Art (ggf. zurückgefallen)
 *   toGeo(x, y) → {lat, lng},  // Board-Pixel → Geo
 *   toWorld(lat, lng) → {x, y},
 *   metersPerUnit(x, y),       // Meter je Board-Pixel an dieser Stelle (Mittel beider Achsen)
 *   residuals: { [id]: Meter },
 *   warnings: [Text],
 * }
 */
export function createGeoTransform(geo) {
  const points = normalizeGeo(geo).points
  if (points.length < 2) return null
  const wanted = geo?.mode ?? 'similarity'
  const usable = GEO_MODES.filter(entry => entry.minPoints <= points.length)
  const mode = usable.some(entry => entry.key === wanted) ? wanted : usable[usable.length - 1].key

  const world = normalization(points.map(p => ({ x: p.x, y: p.y })))
  const merc = normalization(points.map(p => toMercator(p.lat, p.lng)))
  const fitted = FITTERS[mode](world.points, merc.points)
  const mercInverse = fitted && invert(merc.matrix)
  if (!fitted || !mercInverse) return null
  // Welt → Mercator = N_merc⁻¹ · H · N_welt
  const forward = multiply(multiply(mercInverse, fitted), world.matrix)
  const backward = invert(forward)
  if (!backward) return null

  const toGeo = (x, y) => {
    const m = applyHomography(forward, x, y)
    return fromMercator(m.x, m.y)
  }
  const toWorld = (lat, lng) => {
    const m = toMercator(lat, lng)
    const w = applyHomography(backward, m.x, m.y)
    return { x: w.x, y: w.y }
  }
  const metersPerUnit = (x, y) => {
    const center = toGeo(x, y)
    const step = 10
    return (distanceMeters(center, toGeo(x + step, y)) + distanceMeters(center, toGeo(x, y + step))) / (2 * step)
  }

  const residuals = {}
  points.forEach(point => {
    residuals[point.id] = distanceMeters(point, toGeo(point.x, point.y))
  })

  const warnings = []
  if (mode !== wanted) {
    const needed = GEO_MODES.find(entry => entry.key === wanted)?.minPoints
    warnings.push(`Für „${GEO_MODES.find(entry => entry.key === wanted)?.label}“ braucht es mindestens ${needed} Punkte — bis dahin wird einfacher gerechnet.`)
  }
  if (isNearlyCollinear(points.map(p => ({ x: p.x, y: p.y })))) {
    warnings.push('Die Punkte liegen fast auf einer Linie. Setze einen Punkt seitlich davon, sonst wird die Lage quer dazu ungenau.')
  }
  const spread = Math.max(...points.map(p => Math.hypot(p.x - points[0].x, p.y - points[0].y)))
  for (let i = 0; i < points.length; i++) {
    for (let j = i + 1; j < points.length; j++) {
      if (Math.hypot(points[i].x - points[j].x, points[i].y - points[j].y) < spread * 0.05) {
        warnings.push('Zwei Punkte liegen sehr dicht beieinander. Weit auseinanderliegende Punkte (z.B. gegenüberliegende Ecken) machen die Verortung genauer.')
        i = points.length
        break
      }
    }
  }
  if (points.length > (GEO_MODES.find(entry => entry.key === mode)?.minPoints ?? 2)
      && Object.values(residuals).some(value => value > RESIDUAL_WARN_METERS)) {
    warnings.push(`Mindestens ein Punkt weicht mehr als ${RESIDUAL_WARN_METERS} m ab — vielleicht falsch gesetzt, oder der Plan ist verzerrt.`)
  }

  return { mode, toGeo, toWorld, metersPerUnit, residuals, warnings }
}

/** Liegt der Mittelpunkt der Passpunkte im Bereich der Kartendaten (BBox [minLon, minLat, maxLon, maxLat])? */
export function geoInsideTiles(geo, tiles) {
  const points = normalizeGeo(geo).points
  if (!points.length || !Array.isArray(tiles?.BBox)) return false
  const lat = points.reduce((sum, p) => sum + p.lat, 0) / points.length
  const lng = points.reduce((sum, p) => sum + p.lng, 0) / points.length
  const [minLon, minLat, maxLon, maxLat] = tiles.BBox
  return lng >= minLon && lng <= maxLon && lat >= minLat && lat <= maxLat
}

/** Runde Maßstabslänge (1, 2, 5 · 10ⁿ Meter), die höchstens `maxPixels` lang ist. */
export function scaleBar(metersPerPixel, maxPixels = 110) {
  if (!(metersPerPixel > 0)) return null
  const maxMeters = metersPerPixel * maxPixels
  const power = 10 ** Math.floor(Math.log10(maxMeters))
  const meters = [5, 2, 1].map(f => f * power).find(value => value <= maxMeters) ?? power
  return {
    meters,
    pixels: meters / metersPerPixel,
    label: meters >= 1000 ? `${meters / 1000} km` : meters >= 1 ? `${meters} m` : `${Math.round(meters * 100)} cm`,
  }
}
