// Inhalt einer Zeitablauf-Seite (Seitentyp `timeline`) — dasselbe Format wie
// App\Text\TextTimeline im Backend, siehe docs/plan-zeitablauf.md.
//
// Gehört zur Seite ein Skript, sind die Charaktere dessen Rollen (`roleId`);
// angeglichen wird serverseitig, das Frontend reicht die Zuordnung nur durch.
//
// Zeiten sind immer Sekunden ab Beginn (0 … duration). `startTime` ("20:00")
// wird nur für die Anzeige dazugerechnet, nie gespeichert verrechnet.

import { BOARD_COLORS } from '@utils/boardItems'

/**
 * Satte Farben zusätzlich zu den (blassen) Board-Farben — nur im Zeitablauf,
 * Schlüssel `vivid-<name>` (wie TextTimeline::COLORS, Töne in timeline.scss).
 */
export const VIVID_COLORS = [
  { key: 'vivid-black', label: 'Schwarz' },
  { key: 'vivid-gray', label: 'Dunkelgrau' },
  { key: 'vivid-red', label: 'Kräftiges Rot' },
  { key: 'vivid-orange', label: 'Kräftiges Orange' },
  { key: 'vivid-yellow', label: 'Kräftiges Gelb' },
  { key: 'vivid-green', label: 'Kräftiges Grün' },
  { key: 'vivid-teal', label: 'Kräftiges Türkis' },
  { key: 'vivid-blue', label: 'Kräftiges Blau' },
  { key: 'vivid-purple', label: 'Kräftiges Lila' },
  { key: 'vivid-pink', label: 'Kräftiges Pink' },
]

/** Zwei Reihen für die Farbwahl: blass (wie am Board) und satt */
export const TIMELINE_COLOR_ROWS = [BOARD_COLORS, VIVID_COLORS]
export const TIMELINE_COLORS = [...BOARD_COLORS, ...VIVID_COLORS]

export const MIN_DURATION = 10
export const MAX_DURATION = 24 * 60 * 60
export const DEFAULT_DURATION = 5 * 60
export const MAX_LAYERS = 60
export const MAX_POINTS = 1000
export const MAX_CHARACTERS = 40
export const MAX_WAYPOINTS = 200
/** Verläufe je Charakter (z.B. Zuschauergruppen, die versetzt durch die Räume gehen) */
export const MAX_TRACKS = 20
/** Längste Beschriftung eines Bereichs ("PAUSE") */
export const MAX_AREA_LABEL = 40

const COLOR_KEYS = TIMELINE_COLORS.map(color => color.key)
/** Strichstärke eines Verlaufs (Schlüssel wie TextTimeline::LINE_WIDTHS, Breite in px) */
export const LINE_WIDTHS = [
  { key: 'thin', label: 'Dünn', width: 1.5 },
  { key: 'normal', label: 'Normal', width: 2.5 },
  { key: 'thick', label: 'Dick', width: 4.5 },
]

/** Strichart eines Verlaufs (Schlüssel wie TextTimeline::LINE_STYLES) */
export const LINE_STYLES = [
  { key: 'solid', label: 'Durchgezogen' },
  { key: 'dashed', label: 'Gestrichelt' },
  { key: 'dotted', label: 'Gepunktet' },
]

/**
 * Strichstärke und Strichelung eines Charakters für SVG-Linien. Die Längen
 * wachsen mit der Stärke; gepunktet sind es Striche der Länge 0 mit runden Enden.
 * @returns {{ strokeWidth: number, strokeDasharray: string|undefined }}
 */
export function lineAttrs(character) {
  const width = (LINE_WIDTHS.find(entry => entry.key === character?.lineWidth) ?? LINE_WIDTHS[1]).width
  const dash = {
    dashed: `${width * 3} ${width * 3}`,
    dotted: `0.01 ${width * 2.4}`,
  }[character?.lineStyle]
  return { strokeWidth: width, strokeDasharray: dash }
}

/** Farben neuer Charaktere der Reihe nach, damit nicht alles gleich aussieht */
const LAYER_PALETTE = ['blue', 'red', 'green', 'purple', 'orange', 'teal', 'pink', 'yellow', 'gray']

export function emptyTimeline() {
  return {
    type: 'timeline',
    duration: DEFAULT_DURATION,
    startTime: null,
    startNote: '',
    endNote: '',
    layers: [{ id: 'l1', title: 'Ebene 1', roomId: 0 }],
    points: [],
    clips: [],
    characters: [],
  }
}

/** Gespeicherten Inhalt lesbar machen; Unbrauchbares wird zum leeren Ablauf */
export function normalizeTimeline(data) {
  if (!data || data.type !== 'timeline') return emptyTimeline()

  const duration = clamp(Math.round(Number(data.duration) || DEFAULT_DURATION), MIN_DURATION, MAX_DURATION)
  const taken = new Set()
  const layers = (Array.isArray(data.layers) ? data.layers : [])
    .slice(0, MAX_LAYERS)
    .filter(layer => layer && typeof layer === 'object')
    .map((layer, index) => ({
      id: uniqueId(layer.id, `l${index + 1}`, taken),
      title: text(layer.title),
      roomId: Math.max(0, parseInt(layer.roomId, 10) || 0),
    }))
  if (!layers.length) layers.push(...emptyTimeline().layers)

  const layerIds = new Set(layers.map(layer => layer.id))

  const pointIds = new Set()
  const points = (Array.isArray(data.points) ? data.points : [])
    .slice(0, MAX_POINTS)
    .filter(point => point && typeof point === 'object' && layerIds.has(point.layerId))
    .map((point, index) => ({
      id: uniqueId(point.id, `p${index + 1}`, pointIds),
      layerId: point.layerId,
      time: clamp(Math.round(Number(point.time) || 0), 0, duration),
      title: text(point.title),
      note: text(point.note),
      // Ebenen haben keine Farbe mehr: das frühere "wie die Ebene" ("layer") wird neutral
      color: COLOR_KEYS.includes(point.color) ? point.color : 'default',
    }))
    .sort((a, b) => a.time - b.time)

  // Musik und Bilder: Dateien der Seite (page.Audio / page.Images) in einer Ebene
  const clipIds = new Set()
  const clips = (Array.isArray(data.clips) ? data.clips : [])
    .slice(0, MAX_CLIPS)
    .filter(clip => clip && typeof clip === 'object' && layerIds.has(clip.layerId) && CLIP_KINDS.includes(clip.kind) && Number(clip.fileId) > 0)
    .map((clip, index) => {
      const start = clamp(Math.round(Number(clip.start) || 0), 0, duration)
      const length = Math.max(1, Math.round((Number(clip.length) || 1) * 10) / 10)
      return {
        id: uniqueId(clip.id, `m${index + 1}`, clipIds),
        layerId: clip.layerId,
        kind: clip.kind,
        fileId: Number(clip.fileId),
        start,
        // Ein Bild endet spätestens mit dem Ablauf; Musik ist so lang wie ihre Datei
        length: clip.kind === 'image' ? Math.max(1, Math.min(length, duration - start)) : length,
        title: text(clip.title),
      }
    })
    .sort((a, b) => a.start - b.start)

  const characterIds = new Set()
  const trackIds = new Set()
  const characters = (Array.isArray(data.characters) ? data.characters : [])
    .slice(0, MAX_CHARACTERS)
    .filter(character => character && typeof character === 'object')
    .map((character, index) => ({
      id: uniqueId(character.id, `c${index + 1}`, characterIds),
      title: text(character.title),
      color: COLOR_KEYS.includes(character.color) ? character.color : 'default',
      lineWidth: LINE_WIDTHS.some(entry => entry.key === character.lineWidth) ? character.lineWidth : 'normal',
      lineStyle: LINE_STYLES.some(entry => entry.key === character.lineStyle) ? character.lineStyle : 'solid',
      // Rolle des zugeordneten Skripts (0 = eigener Charakter), siehe TextTimeline::withRoles()
      roleId: Math.max(0, parseInt(character.roleId, 10) || 0),
      tracks: cleanTracks(character, layerIds, duration, trackIds),
    }))

  return {
    type: 'timeline',
    duration,
    startTime: parseClock(data.startTime) === null ? null : data.startTime.trim(),
    startNote: text(data.startNote),
    endNote: text(data.endNote),
    layers,
    points,
    clips,
    characters,
  }
}

/**
 * Verläufe eines Charakters: jeder ist eine eigene Linie mit eigenen Wegpunkten
 * (IDs über den ganzen Ablauf eindeutig). Ein älterer Inhalt mit `waypoints`
 * direkt am Charakter wird zu einem Verlauf; Verläufe ohne Wegpunkt fallen weg.
 */
export function cleanTracks(character, layerIds, duration, taken = new Set()) {
  const raw = Array.isArray(character.tracks)
    ? character.tracks
    : (Array.isArray(character.waypoints) ? [{ waypoints: character.waypoints }] : [])
  return raw
    .filter(track => track && typeof track === 'object')
    .slice(0, MAX_TRACKS)
    .map(track => ({
      id: track.id,
      // Bereich vom Beginn des Ablaufs bis zum ersten Wegpunkt (dort gibt es keinen Wegpunkt, an dem er hängen könnte)
      startArea: !!track.startArea,
      startLabel: track.startArea ? text(track.startLabel).trim().slice(0, MAX_AREA_LABEL) : '',
      waypoints: cleanWaypoints(track.waypoints, layerIds, duration),
    }))
    .filter(track => track.waypoints.length)
    .map(track => ({ ...track, id: uniqueId(track.id, `t${taken.size + 1}`, taken) }))
    .sort(trackOrder([...layerIds]))
}

/**
 * Reihenfolge der Verläufe eines Charakters = ihre Nummer ("Durchlauf 1, 2, …"):
 * nach der Ebene ihres Starts von oben nach unten, in derselben Ebene der
 * frühere zuerst (wie TextTimeline::cleanTracks()). Darauf beziehen sich die
 * Zeitmarken im Skript.
 */
export function trackOrder(layerIds) {
  const row = track => layerIds.indexOf(track.waypoints[0]?.layerId)
  return (a, b) => row(a) - row(b) || (a.waypoints[0]?.time ?? 0) - (b.waypoints[0]?.time ?? 0)
}

/** Alle Linien eines Ablaufs: je Verlauf `{ id, character, track }` */
export function trackLines(characters) {
  return characters.flatMap(character => character.tracks.map(track => ({ id: track.id, character, track })))
}

/**
 * Wegpunkte eines Verlaufs = die Stützpunkte seiner Linie: nur bekannte
 * Ebenen, Zeiten im Ablauf, nach Zeit sortiert. Zwei zur selben Zeit sagen
 * dasselbe, der spätere gewinnt — wie TextTimeline::cleanWaypoints(). Gleiche
 * Ebenen hintereinander bleiben: sie halten den Charakter dort, bis der
 * Übergang beginnt. `area` macht die Strecke bis zum nächsten Wegpunkt (beim
 * letzten: bis zum Ende) zu einem Bereich — ein breiter Balken, `label` steht
 * darin, solange er waagerecht liegt ("PAUSE").
 */
export function cleanWaypoints(raw, layerIds, duration) {
  const sorted = (Array.isArray(raw) ? raw : [])
    .slice(0, MAX_WAYPOINTS)
    .filter(point => point && typeof point === 'object' && layerIds.has(point.layerId))
    .map(point => ({
      time: clamp(Math.round(Number(point.time) || 0), 0, duration),
      layerId: point.layerId,
      area: !!point.area,
      label: point.area ? text(point.label).trim().slice(0, MAX_AREA_LABEL) : '',
    }))
    .sort((a, b) => a.time - b.time)

  const byTime = []
  for (const point of sorted) {
    if (byTime.length && byTime[byTime.length - 1].time === point.time) byTime[byTime.length - 1] = point
    else byTime.push(point)
  }
  return byTime
}

/** Arten von Clips (wie TextTimeline::CLIP_KINDS): Musik und Bilder in einer Ebene */
export const CLIP_KINDS = ['audio', 'image']
export const MAX_CLIPS = 300
/** Höhe eines Clips samt Abstand: das Band oben in der Zeile ist je Spur so hoch (px) */
export const CLIP_LANE = 32

/**
 * Clips je Ebene auf Spuren verteilen, damit sich gleichzeitige nicht verdecken
 * (früheste zuerst, oberste freie Spur).
 * @returns {Object<string, { entries: { clip: object, lane: number }[], lanes: number }>}
 */
export function clipLanes(layers, clips) {
  const groups = Object.fromEntries(layers.map(layer => [layer.id, { entries: [], lanes: 0 }]))
  const ends = {}
  for (const clip of [...clips].sort((a, b) => a.start - b.start)) {
    const group = groups[clip.layerId]
    if (!group) continue
    const lanes = (ends[clip.layerId] ??= [])
    let lane = lanes.findIndex(end => end <= clip.start)
    if (lane < 0) lane = lanes.length
    lanes[lane] = clip.start + clip.length
    group.entries.push({ clip, lane })
    group.lanes = lanes.length
  }
  return groups
}

/** Senkrechter Abstand zweier Verläufe in derselben Ebene (px) */
export const TRACK_GAP = 20

/**
 * Verteilt die Verläufe auf Spuren je Ebene, damit sich Linien (und ihre Namen
 * am Anfang) nicht überlagern. Ein "Aufenthalt" ist die Zeit, die ein Charakter
 * am Stück in einer Ebene ist — vom ersten Wegpunkt dort bis zum letzten, der
 * erste Aufenthalt reicht bis zum Beginn, der letzte bis zum Ende. Aufenthalte,
 * die sich zeitlich überschneiden (mit etwas Luft für die Übergänge), bekommen
 * verschiedene Spuren; nacheinander dürfen sie dieselbe nutzen.
 *
 * @param lines Linien aus trackLines() — jeder Verlauf eines Charakters zählt für sich
 * @returns {{ counts: Object<string, number>, slots: Object<string, number[]> }}
 *   `counts`: Spuren je Ebene, `slots`: je Verlauf (ID) die Spur jedes Wegpunkts
 */
export function trackLayout(layers, lines, duration) {
  const known = new Set(layers.map(layer => layer.id))
  const stays = []
  const slots = {}
  lines.forEach((line, order) => {
    slots[line.id] = []
    let stay = null
    line.track.waypoints.forEach((waypoint, index) => {
      if (!known.has(waypoint.layerId)) {
        stay = null
        return
      }
      if (stay && stay.layerId === waypoint.layerId) {
        stay.end = waypoint.time
        stay.indices.push(index)
        return
      }
      stay = { layerId: waypoint.layerId, start: stays.some(entry => entry.order === order) ? waypoint.time : 0, end: waypoint.time, order, lineId: line.id, indices: [index] }
      stays.push(stay)
    })
    if (stay) stay.end = duration
  })

  const pad = duration / 50
  const counts = Object.fromEntries(layers.map(layer => [layer.id, 0]))
  const ends = {} // Ebene → je Spur das Ende des letzten Aufenthalts
  stays.sort((a, b) => a.start - b.start || a.order - b.order)
  for (const stay of stays) {
    const lanes = (ends[stay.layerId] ??= [])
    let slot = lanes.findIndex(end => end + pad < stay.start)
    if (slot < 0) slot = lanes.length
    lanes[slot] = stay.end
    counts[stay.layerId] = lanes.length
    for (const index of stay.indices) slots[stay.lineId][index] = slot
  }
  return { counts, slots }
}

function text(value) {
  return typeof value === 'string' ? value : value == null ? '' : String(value)
}

function clamp(value, min, max) {
  return Math.min(max, Math.max(min, Number.isFinite(value) ? value : min))
}

function uniqueId(raw, fallback, taken) {
  let id = typeof raw === 'string' && /^[A-Za-z0-9_-]{1,40}$/.test(raw) ? raw : fallback
  while (taken.has(id)) id += '_'
  taken.add(id)
  return id
}

/** Neue, eindeutige ID ('l' für Ebenen, 'p' für Punkte) */
export function timelineId(prefix, existing = []) {
  const taken = new Set(existing)
  let id
  do {
    id = `${prefix}${Math.random().toString(36).slice(2, 9)}`
  } while (taken.has(id))
  return id
}

/** Farbe des nächsten neuen Eintrags (reihum, bisher ungenutzte zuerst) */
export function nextLayerColor(entries) {
  const used = new Set(entries.map(entry => entry.color))
  return LAYER_PALETTE.find(color => !used.has(color)) ?? LAYER_PALETTE[entries.length % LAYER_PALETTE.length]
}

// ── Zeiten ────────────────────────────────────────────────────────────

/** 150 → "2:30", 3750 → "1:02:30" (wie TextTimeline::formatTime() im Backend) */
export function formatTimelineTime(seconds) {
  const total = Math.max(0, Math.round(seconds || 0))
  const minutes = Math.floor(total / 60)
  const rest = String(total % 60).padStart(2, '0')
  if (minutes < 60) return `${minutes}:${rest}`
  return `${Math.floor(minutes / 60)}:${String(minutes % 60).padStart(2, '0')}:${rest}`
}

/** "2:30", "1:02:30", "150" (Sekunden) oder "" → Sekunden bzw. null */
export function parseTimelineTime(value) {
  const raw = String(value ?? '').trim()
  if (!raw) return null
  if (/^\d+$/.test(raw)) return parseInt(raw, 10)
  const parts = raw.split(':')
  if (parts.length > 3 || parts.some(part => !/^\d{1,2}$/.test(part.trim()))) return null
  const numbers = parts.map(part => parseInt(part, 10))
  return numbers.reduce((total, part) => total * 60 + part, 0)
}

/** "20:00" → Sekunden seit Mitternacht; alles andere → null */
export function parseClock(value) {
  const match = /^([01]\d|2[0-3]):([0-5]\d)$/.exec(String(value ?? '').trim())
  return match ? Number(match[1]) * 3600 + Number(match[2]) * 60 : null
}

/** Uhrzeit an Sekunde x, wenn der Ablauf eine Startzeit hat (sonst null) */
export function clockAt(startTime, seconds) {
  const start = parseClock(startTime)
  if (start === null) return null
  const total = Math.floor((start + Math.max(0, seconds)) % 86400)
  return `${String(Math.floor(total / 3600)).padStart(2, '0')}:${String(Math.floor((total % 3600) / 60)).padStart(2, '0')}`
}

// ── Achse ─────────────────────────────────────────────────────────────

/** Mögliche Abstände zwischen zwei Beschriftungen bzw. Rasterpunkten (Sekunden) */
const STEPS = [1, 2, 5, 10, 15, 30, 60, 120, 300, 600, 900, 1800, 3600, 7200, 10800, 21600]

/** Abstand der beschrifteten Striche, sodass sie mindestens `minPx` auseinanderliegen */
export function tickStep(pxPerSecond, minPx = 70) {
  return STEPS.find(step => step * pxPerSecond >= minPx) ?? STEPS[STEPS.length - 1]
}

/** Raster beim Ziehen: etwa ein Fünftel eines Achsenabschnitts, mindestens 1 s */
export function snapStep(pxPerSecond) {
  return STEPS.find(step => step * pxPerSecond >= 12) ?? 1
}

/** Zeit auf das Raster runden (mit gedrückter Alt-Taste: nicht runden) */
export function snapTime(seconds, pxPerSecond, free = false) {
  if (free) return Math.round(seconds)
  const step = snapStep(pxPerSecond)
  return Math.round(seconds / step) * step
}
