// Ziel einer Kachel in "Pläne & Boards" je nach Typ (GET /maps liefert `type`)
const ROUTE_NAMES = { map: 'MapDetail', board: 'Board', seating: 'SeatingPlan' }

export function planRoute(type, id) {
  return { name: ROUTE_NAMES[type] ?? ROUTE_NAMES.map, params: { id } }
}
