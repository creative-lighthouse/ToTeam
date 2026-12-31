// Inhalt einer Zeitablauf-Seite (Seitentyp `timeline`) — dasselbe Format wie
// App\Text\TextTimeline im Backend, siehe docs/plan-zeitablauf.md.
//
// Gehört zur Seite ein Skript, sind die Charaktere dessen Rollen (`roleId`);
// angeglichen wird serverseitig, das Frontend reicht die Zuordnung nur durch.
//
// Zeiten sind immer Sekunden ab Beginn (0 … duration). `startTime` ("20:00")
// wird nur für die Anzeige dazugerechnet, nie gespeichert verrechnet.

import { BOARD_COLORS } from '@utils/boardItems'

export const TIMELINE_COLORS = BOARD_COLORS
/** Punktfarbe "wie die Ebene" */
export const LAYER_COLOR = 'layer'

export const MIN_DURATION = 10
export const MAX_DURATION = 24 * 60 * 60
export const DEFAULT_DURATION = 5 * 60
export const MAX_LAYERS = 60
export const MAX_POINTS = 1000
export const MAX_CHARACTERS = 40
export const MAX_WAYPOINTS = 200

const COLOR_KEYS = TIMELINE_COLORS.map(color => color.key)
/** Farben neuer Ebenen der Reihe nach, damit nicht alles gleich aussieht */
const LAYER_PALETTE = ['blue', 'red', 'green', 'purple', 'orange', 'teal', 'pink', 'yellow', 'gray']

export function emptyTimeline() {
  return {
    type: 'timeline',
    duration: DEFAULT_DURATION,
    startTime: null,
    startNote: '',
    endNote: '',
    layers: [{ id: 'l1', title: 'Ebene 1', color: 'blue', roomId: 0 }],
    points: [],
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
      color: COLOR_KEYS.includes(layer.color) ? layer.color : 'default',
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
      color: COLOR_KEYS.includes(point.color) ? point.color : LAYER_COLOR,
    }))
    .sort((a, b) => a.time - b.time)

  const characterIds = new Set()
  const characters = (Array.isArray(data.characters) ? data.characters : [])
    .slice(0, MAX_CHARACTERS)
    .filter(character => character && typeof character === 'object')
    .map((character, index) => ({
      id: uniqueId(character.id, `c${index + 1}`, characterIds),
      title: text(character.title),
      color: COLOR_KEYS.includes(character.color) ? character.color : 'default',
      // Rolle des zugeordneten Skripts (0 = eigener Charakter), siehe TextTimeline::withRoles()
      roleId: Math.max(0, parseInt(character.roleId, 10) || 0),
      waypoints: cleanWaypoints(character.waypoints, layerIds, duration),
    }))

  return {
    type: 'timeline',
    duration,
    startTime: parseClock(data.startTime) === null ? null : data.startTime.trim(),
    startNote: text(data.startNote),
    endNote: text(data.endNote),
    layers,
    points,
    characters,
  }
}

/**
 * Wegpunkte eines Charakters = die Stützpunkte seiner Linie: nur bekannte
 * Ebenen, Zeiten im Ablauf, nach Zeit sortiert. Zwei zur selben Zeit sagen
 * dasselbe, der spätere gewinnt — wie TextTimeline::cleanWaypoints(). Gleiche
 * Ebenen hintereinander bleiben: sie halten den Charakter dort, bis der
 * Übergang beginnt.
 */
export function cleanWaypoints(raw, layerIds, duration) {
  const sorted = (Array.isArray(raw) ? raw : [])
    .slice(0, MAX_WAYPOINTS)
    .filter(point => point && typeof point === 'object' && layerIds.has(point.layerId))
    .map(point => ({
      time: clamp(Math.round(Number(point.time) || 0), 0, duration),
      layerId: point.layerId,
    }))
    .sort((a, b) => a.time - b.time)

  const byTime = []
  for (const point of sorted) {
    if (byTime.length && byTime[byTime.length - 1].time === point.time) byTime[byTime.length - 1] = point
    else byTime.push(point)
  }
  return byTime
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
