// Ebenen eines Boards. Jedes Element liegt auf genau einer Ebene (`item.layerId`);
// die Reihenfolge der Ebenen ist die Stapelfolge (erste = unten), innerhalb einer
// Ebene entscheidet die Position im items-Array. Gegenstück auf dem Server:
// MapsApiController::cleanBoardLayers().
//
// `hidden` ist die Vorgabe des Boards ("standardmäßig ausgeblendet"); jede Person
// kann Ebenen für sich ein- und ausblenden (gemerkt pro Gerät und Board).
// `locked` sperrt die Elemente der Ebene gegen Auswählen und Verschieben.

import { BOARD_COLORS, newItemId } from './boardItems'

export const DEFAULT_LAYER_ID = 'default'
export const MAX_LAYERS = 50
const VISIBILITY_KEY = 'toteam_board_layers_'

// Farben neuer Ebenen der Reihe nach — Weiß und Grau sind als Markerfarbe zu blass
const LAYER_COLOR_CYCLE = ['blue', 'red', 'green', 'orange', 'purple', 'teal', 'pink', 'yellow']

export function normalizeLayer(raw, index = 0) {
  const title = String(raw?.title ?? '').trim()
  return {
    id: String(raw?.id || newLayerId()),
    title: title || `Ebene ${index + 1}`,
    color: BOARD_COLORS.some(entry => entry.key === raw?.color) ? raw.color : LAYER_COLOR_CYCLE[index % LAYER_COLOR_CYCLE.length],
    hidden: Boolean(raw?.hidden),
    locked: Boolean(raw?.locked),
    // Ebene eines Events, das den Plan mitbenutzt (Event-Kontext) — null = Grundplan
    eventId: Number(raw?.eventId) || null,
  }
}

/** Gespeicherte Ebenen; ohne welche gibt es eine Standard-Ebene. */
export function normalizeLayers(list) {
  const seen = new Set()
  const layers = (Array.isArray(list) ? list : [])
    .map((raw, index) => normalizeLayer(raw, index))
    .filter(layer => !seen.has(layer.id) && seen.add(layer.id))
  return layers.length ? layers : [normalizeLayer({ id: DEFAULT_LAYER_ID, title: 'Ebene 1', color: 'blue' })]
}

export function newLayerId() {
  return `layer-${newItemId()}`
}

/** Neue Ebene mit fortlaufendem Namen und der nächsten freien Farbe. */
export function createLayer(existing, eventId = null) {
  const titles = new Set(existing.map(layer => layer.title))
  let number = existing.length + 1
  while (titles.has(`Ebene ${number}`)) number += 1
  const used = new Set(existing.map(layer => layer.color))
  const color = LAYER_COLOR_CYCLE.find(key => !used.has(key)) ?? LAYER_COLOR_CYCLE[existing.length % LAYER_COLOR_CYCLE.length]
  return { id: newLayerId(), title: `Ebene ${number}`, color, hidden: false, locked: false, eventId }
}

/**
 * Ebenen, die im Kontext eines Events gelten: erst der Grundplan, darüber die Ebenen
 * dieses Events (in ihrer gespeicherten Reihenfolge). Ebenen anderer Events fallen weg.
 */
export function layersInContext(layers, eventId) {
  return [
    ...layers.filter(layer => !layer.eventId),
    ...(eventId ? layers.filter(layer => layer.eventId === eventId) : []),
  ]
}

/** Elemente auf eine vorhandene Ebene bringen — sonst landen sie auf der untersten. */
export function assignLayers(items, layers) {
  const known = new Set(layers.map(layer => layer.id))
  const fallback = layers[0]?.id ?? DEFAULT_LAYER_ID
  items.forEach(item => {
    if (!known.has(item.layerId)) item.layerId = fallback
  })
  return items
}

/** Elemente in Zeichenreihenfolge: nach Ebene, innerhalb der Ebene nach Position (stabil). */
export function sortByLayer(items, layers) {
  const order = new Map(layers.map((layer, index) => [layer.id, index]))
  return items
    .map((item, index) => ({ item, index, layer: order.get(item.layerId) ?? 0 }))
    .sort((a, b) => a.layer - b.layer || a.index - b.index)
    .map(entry => entry.item)
}

/** Ob eine Ebene für diese Person sichtbar ist: eigene Einstellung vor der Vorgabe des Boards. */
export function isLayerVisible(layer, overrides) {
  return Object.prototype.hasOwnProperty.call(overrides, layer.id) ? overrides[layer.id] : !layer.hidden
}

export function readVisibility(boardId) {
  try {
    const parsed = JSON.parse(localStorage.getItem(VISIBILITY_KEY + boardId) || '{}')
    return parsed && typeof parsed === 'object' ? parsed : {}
  } catch {
    return {}
  }
}

export function writeVisibility(boardId, overrides) {
  try {
    localStorage.setItem(VISIBILITY_KEY + boardId, JSON.stringify(overrides))
  } catch {
    // Gilt dann nur für diese Sitzung
  }
}
