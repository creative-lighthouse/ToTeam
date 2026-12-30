// Gemeinsame Formatierer für Datum, Uhrzeit, Geld und Zahlen. Alles, was Daten
// anzeigt, geht hierüber, damit dasselbe Datum überall gleich aussieht.

const LOCALE = 'de-DE'

const DATE = { day: '2-digit', month: '2-digit', year: 'numeric' }
const TIME = { hour: '2-digit', minute: '2-digit' }

/**
 * Benannte Datumsstile. Statt eines Namens darf überall auch ein eigenes
 * Intl-Optionsobjekt übergeben werden (für Sonderfälle wie Kalenderköpfe).
 */
export const DATE_STYLES = {
  date: DATE,                                                                   // 30.10.2026
  short: { day: '2-digit', month: '2-digit', year: '2-digit' },                 // 30.10.26
  dayMonth: { day: '2-digit', month: '2-digit' },                               // 30.10.
  weekday: { weekday: 'short', day: '2-digit', month: '2-digit', year: '2-digit' }, // Fr., 30.10.26
  weekdayShort: { weekday: 'short', day: '2-digit', month: '2-digit' },         // Fr., 30.10.
  long: { weekday: 'long', ...DATE },                                           // Freitag, 30.10.2026
  written: { day: 'numeric', month: 'long', year: 'numeric' },                  // 30. Oktober 2026
  full: { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' },    // Freitag, 30. Oktober 2026
  dayMonthLong: { day: 'numeric', month: 'long' },                              // 30. Oktober
  monthYear: { month: 'long', year: 'numeric' },                                // Oktober 2026
}

const formatters = new Map()

function formatter(options, kind = 'DateTimeFormat') {
  const key = kind + JSON.stringify(options)
  if (!formatters.has(key)) formatters.set(key, new Intl[kind](LOCALE, options))
  return formatters.get(key)
}

function resolveStyle(style) {
  return typeof style === 'string' ? (DATE_STYLES[style] ?? DATE) : (style ?? DATE)
}

/**
 * Wert aus der API als Date: "2026-10-30" (lokaler Tag, nicht UTC),
 * "2026-10-30 18:00:00" (lokale Zeit), ISO-Strings, Zeitstempel oder Date.
 * Leer oder ungültig → null.
 */
export function parseDate(value) {
  if (value === null || value === undefined || value === '') return null
  if (value instanceof Date) return Number.isNaN(value.getTime()) ? null : value
  if (typeof value === 'number') return new Date(value)
  const text = String(value).trim()
  const day = /^(\d{4})-(\d{2})-(\d{2})$/.exec(text)
  const date = day
    ? new Date(Number(day[1]), Number(day[2]) - 1, Number(day[3]))
    : new Date(text.replace(/^(\d{4}-\d{2}-\d{2}) /, '$1T'))
  return Number.isNaN(date.getTime()) ? null : date
}

function fallback(value) {
  return value === null || value === undefined ? '' : String(value)
}

/** Datum, Standard "30.10.2026"; `style` = Name aus DATE_STYLES oder Intl-Optionen */
export function formatDate(value, style = 'date') {
  const date = parseDate(value)
  return date ? formatter(resolveStyle(style)).format(date) : fallback(value)
}

/** Datum und Uhrzeit, Standard "30.10.2026, 18:00" */
export function formatDateTime(value, style = 'date') {
  const date = parseDate(value)
  return date ? formatter({ ...resolveStyle(style), ...TIME }).format(date) : fallback(value)
}

/** Uhrzeit "18:00" — aus "18:00:00" oder einem Datum */
export function formatTime(value) {
  if (!value) return ''
  const time = /^(\d{1,2}):(\d{2})/.exec(String(value))
  if (time) return `${time[1].padStart(2, '0')}:${time[2]}`
  const date = parseDate(value)
  return date ? formatter(TIME).format(date) : ''
}

/** Tag mit "Heute", "Morgen" oder "Gestern", sonst das Datum im Stil `style` */
export function formatDay(value, style = 'long') {
  const date = parseDate(value)
  if (!date) return fallback(value)
  const day = new Date(date)
  day.setHours(0, 0, 0, 0)
  const today = new Date()
  today.setHours(0, 0, 0, 0)
  const diff = Math.round((day - today) / 86400000)
  if (diff === 0) return 'Heute'
  if (diff === 1) return 'Morgen'
  if (diff === -1) return 'Gestern'
  return formatDate(date, style)
}

const relativeFormat = new Intl.RelativeTimeFormat(LOCALE, { numeric: 'auto' })

/**
 * Wie lange etwas her ist: "gerade eben", "vor 5 Min.", "vor 3 Std.", "gestern",
 * "vor 3 Tagen", ab einer Woche das Datum. Zukünftiges ebenso ("in 3 Tagen").
 */
export function formatRelative(value, now = Date.now()) {
  const date = parseDate(value)
  if (!date) return ''
  const minutes = Math.trunc((date.getTime() - now) / 60000)
  const past = minutes <= 0
  const abs = Math.abs(minutes)
  if (abs < 1) return 'gerade eben'
  if (abs < 60) return past ? `vor ${abs} Min.` : `in ${abs} Min.`
  if (abs < 24 * 60) {
    const hours = Math.floor(abs / 60)
    return past ? `vor ${hours} Std.` : `in ${hours} Std.`
  }
  const today = new Date(now)
  today.setHours(0, 0, 0, 0)
  const day = new Date(date)
  day.setHours(0, 0, 0, 0)
  const days = Math.round((day - today) / 86400000)
  if (Math.abs(days) < 7) return relativeFormat.format(days, 'day')
  return formatDate(date)
}

/** "1.234,50 €"; mit `whole` ohne Cent ("1.235 €") */
export function formatCurrency(value, { whole = false } = {}) {
  const options = whole
    ? { style: 'currency', currency: 'EUR', maximumFractionDigits: 0 }
    : { style: 'currency', currency: 'EUR' }
  return formatter(options, 'NumberFormat').format(Number(value) || 0)
}

/** Zahl mit Tausenderpunkt, z. B. Kilometerstände ("12.345") */
export function formatNumber(value, maximumFractionDigits = 2) {
  return formatter({ maximumFractionDigits }, 'NumberFormat').format(Number(value) || 0)
}

/** "512 B", "34 KB", "1,2 MB" */
export function formatFileSize(bytes) {
  if (!bytes) return ''
  if (bytes < 1024) return `${bytes} B`
  if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`
  return `${formatNumber(bytes / 1024 / 1024, 1)} MB`
}

/** Datum als "YYYY-MM-DD" in lokaler Zeit (Standard: heute) */
export function toIsoDate(date = new Date()) {
  const d = parseDate(date)
  if (!d) return ''
  const pad = n => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
}
