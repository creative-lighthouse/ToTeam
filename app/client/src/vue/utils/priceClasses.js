import { groupSeatLabels } from '@utils/seatLabels'
import { seatDisplay } from '@utils/seatingItems'

// Preisklassen der Ticketbuchung (TicketPriceClass). Farben = Schlüssel, die Töne
// stehen als --PriceClass<Name> in base/variables.scss.

export const PRICE_CLASS_COLORS = [
  { key: 'red', label: 'Rot' },
  { key: 'orange', label: 'Orange' },
  { key: 'amber', label: 'Gelb' },
  { key: 'green', label: 'Grün' },
  { key: 'teal', label: 'Türkis' },
  { key: 'blue', label: 'Blau' },
  { key: 'purple', label: 'Lila' },
  { key: 'pink', label: 'Pink' },
  { key: 'gray', label: 'Grau' },
  { key: 'black', label: 'Schwarz' },
]

const priceFormat = new Intl.NumberFormat('de-DE', { style: 'currency', currency: 'EUR' })

/** 25 → "25,00 €" */
export function formatPrice(value) {
  return priceFormat.format(Number(value) || 0)
}

/** "Parkett · 25,00 €", ohne Klasse "Weitere Plätze" */
export function priceGroupTitle(group) {
  const title = group.Title ?? 'Weitere Plätze'
  return group.Price !== null && group.Price !== undefined ? `${title} · ${formatPrice(group.Price)}` : title
}

/**
 * Sitz-id → Farbschlüssel, für SeatingViewer `seat-classes`. Gibt es Preisklassen,
 * bekommen Plätze ohne Klasse `none` (grauer Rand), damit sie auffallen.
 */
export function seatClassColors(plan) {
  const classes = plan?.priceClasses ?? []
  if (!classes.length) return {}
  const colors = new Map(classes.map(entry => [entry.ID, entry.Color]))
  const seatClasses = plan.seatClasses ?? {}
  const result = {}
  ;(plan.items ?? []).forEach((item) => {
    if (item.type !== 'seat') return
    result[item.id] = colors.get(seatClasses[item.id]) ?? 'none'
  })
  return result
}

/**
 * Gewählte Plätze nach Preisklasse gruppieren — wie TicketBooking::priceGroupsFor():
 * Klassen in ihrer Reihenfolge, Plätze ohne Klasse zuletzt. Null, wenn das Event
 * keine Preisklassen hat. Je Gruppe { key, Title, Color, Price, Count, SeatGroups, Subtotal }.
 */
export function groupSeatsByClass(seats, plan) {
  const classes = plan?.priceClasses ?? []
  if (!classes.length) return null
  const seatClasses = plan.seatClasses ?? {}
  const groups = new Map(classes.map(entry => [entry.ID, { key: entry.ID, Title: entry.Title, Color: entry.Color, Price: entry.Price, labels: [] }]))
  groups.set(0, { key: 0, Title: null, Color: null, Price: null, labels: [] })
  seats.forEach((seat) => {
    const classId = seatClasses[seat.id]
    ;(groups.get(groups.has(classId) ? classId : 0)).labels.push(seatDisplay(seat.row, seat.label))
  })
  return [...groups.values()]
    .filter(group => group.labels.length)
    .map(group => ({
      ...group,
      Count: group.labels.length,
      SeatGroups: groupSeatLabels(group.labels),
      Subtotal: group.Price !== null && group.Price !== undefined ? group.Price * group.labels.length : null,
    }))
}

/** Summe der Gruppen mit Preis; null, wenn keine einen Preis hat */
export function totalOf(groups) {
  const priced = (groups ?? []).filter(group => group.Price !== null && group.Price !== undefined)
  return priced.length ? priced.reduce((sum, group) => sum + group.Price * (group.Count ?? group.Seats?.length ?? 0), 0) : null
}
