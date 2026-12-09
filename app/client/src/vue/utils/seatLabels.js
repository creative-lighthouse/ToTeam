// Platzangaben zusammenfassen: aufeinanderfolgende Nummern derselben Reihe werden zu
// einem Bereich ("Reihe 2, Platz 5–6"). Nur reine Zahlen am Ende werden zusammengezogen,
// Lücken trennen. Gleiche Logik wie TicketBooking::groupSeatLabels() in PHP.

export function groupSeatLabels(labels) {
  const groups = new Map()
  for (const raw of labels ?? []) {
    const label = String(raw)
    const match = label.match(/^(.*\D)?(\d+)$/)
    if (match) {
      const prefix = match[1] ?? ''
      const key = `n:${prefix}`
      if (!groups.has(key)) groups.set(key, { prefix, numbers: [] })
      groups.get(key).numbers.push(Number(match[2]))
    } else {
      groups.set(`t:${label}`, { text: label })
    }
  }
  const result = []
  for (const group of groups.values()) {
    if (group.text !== undefined) {
      result.push(group.text)
      continue
    }
    const numbers = [...new Set(group.numbers)].sort((a, b) => a - b)
    let start = null
    let previous = null
    for (const number of [...numbers, null]) {
      if (number !== null && previous !== null && number === previous + 1) {
        previous = number
        continue
      }
      if (start !== null) result.push(`${group.prefix}${start === previous ? start : `${start}–${previous}`}`)
      start = number
      previous = number
    }
  }
  return result
}
