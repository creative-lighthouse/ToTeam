import { parseRef, cellRef, parseNumber } from '@utils/sheetModel'

// Formeln für Tabellen-Seiten, angelehnt an Google Tabellen: =A1+B2,
// =SUMME(A1:A10), =WENN(A1>3;"ja";"nein"), deutsche und englische
// Funktionsnamen, Argumente mit ";" oder ",". Fehler wie in Sheets (#DIV/0! …).

class FormulaError {
  constructor(code) { this.code = code }
  toString() { return this.code }
}
const ERR = code => new FormulaError(code)
const isErr = v => v instanceof FormulaError

// ── Tokenizer ──────────────────────────────────────────────────────────
function tokenize(src) {
  const tokens = []
  let i = 0
  while (i < src.length) {
    const ch = src[i]
    if (/\s/.test(ch)) { i++; continue }
    if (ch === '"') {
      let j = i + 1
      let str = ''
      while (j < src.length) {
        if (src[j] === '"' && src[j + 1] === '"') { str += '"'; j += 2; continue }
        if (src[j] === '"') break
        str += src[j++]
      }
      if (j >= src.length) throw ERR('#ERROR!')
      tokens.push({ t: 'str', v: str })
      i = j + 1
      continue
    }
    const num = /^\d+(\.\d+)?([eE][+-]?\d+)?/.exec(src.slice(i))
    if (num) { tokens.push({ t: 'num', v: Number(num[0]) }); i += num[0].length; continue }
    const word = /^\$?[A-Za-zÄÖÜäöü_][A-Za-zÄÖÜäöü0-9_.]*\$?\d*(:\$?[A-Za-z]{1,3}\$?\d+)?/.exec(src.slice(i))
    if (word) { tokens.push({ t: 'word', v: word[0] }); i += word[0].length; continue }
    const op = /^(<=|>=|<>|[-+*/^&=<>%(),;:])/.exec(src.slice(i))
    if (op) { tokens.push({ t: 'op', v: op[0] }); i += op[0].length; continue }
    throw ERR('#ERROR!')
  }
  return tokens
}

// ── Parser (rekursiver Abstieg) → AST ──────────────────────────────────
function parse(src) {
  const tokens = tokenize(src)
  let pos = 0
  const peek = () => tokens[pos]
  const isOp = v => peek()?.t === 'op' && peek().v === v
  const take = () => tokens[pos++]
  const expect = v => { if (!isOp(v)) throw ERR('#ERROR!'); take() }

  function expression() { return comparison() }
  function comparison() {
    let left = concat()
    while (peek()?.t === 'op' && ['=', '<>', '<', '>', '<=', '>='].includes(peek().v)) {
      const op = take().v
      left = { k: 'bin', op, left, right: concat() }
    }
    return left
  }
  function concat() {
    let left = additive()
    while (isOp('&')) { take(); left = { k: 'bin', op: '&', left, right: additive() } }
    return left
  }
  function additive() {
    let left = term()
    while (isOp('+') || isOp('-')) { const op = take().v; left = { k: 'bin', op, left, right: term() } }
    return left
  }
  function term() {
    let left = power()
    while (isOp('*') || isOp('/')) { const op = take().v; left = { k: 'bin', op, left, right: power() } }
    return left
  }
  function power() {
    let left = unary()
    while (isOp('^')) { take(); left = { k: 'bin', op: '^', left, right: unary() } }
    return left
  }
  function unary() {
    if (isOp('-')) { take(); return { k: 'neg', arg: unary() } }
    if (isOp('+')) { take(); return unary() }
    let node = primary()
    while (isOp('%')) { take(); node = { k: 'pct', arg: node } }
    return node
  }
  function primary() {
    const tok = take()
    if (!tok) throw ERR('#ERROR!')
    if (tok.t === 'num') return { k: 'num', v: tok.v }
    if (tok.t === 'str') return { k: 'str', v: tok.v }
    if (tok.t === 'op' && tok.v === '(') { const e = expression(); expect(')'); return e }
    if (tok.t === 'word') {
      const word = tok.v
      if (isOp('(')) {
        take()
        const args = []
        if (!isOp(')')) {
          args.push(expression())
          while (isOp(';') || isOp(',')) { take(); args.push(expression()) }
        }
        expect(')')
        return { k: 'fn', name: word.toUpperCase(), args }
      }
      const upper = word.toUpperCase()
      if (upper === 'TRUE' || upper === 'WAHR') return { k: 'bool', v: true }
      if (upper === 'FALSE' || upper === 'FALSCH') return { k: 'bool', v: false }
      if (word.includes(':')) {
        const [a, b] = word.split(':')
        const from = parseRef(a)
        const to = parseRef(b)
        if (!from || !to) throw ERR('#REF!')
        return { k: 'range', from, to }
      }
      const ref = parseRef(word)
      if (ref) return { k: 'ref', ref }
      throw ERR('#NAME?')
    }
    throw ERR('#ERROR!')
  }

  const ast = expression()
  if (pos < tokens.length) throw ERR('#ERROR!')
  return ast
}

// ── Auswertung ─────────────────────────────────────────────────────────
const toNumber = v => {
  if (isErr(v)) throw v
  if (typeof v === 'number') return v
  if (typeof v === 'boolean') return v ? 1 : 0
  if (v === '' || v === null || v === undefined) return 0
  const n = parseNumber(v)
  if (n === null) throw ERR('#VALUE!')
  return n
}
const toText = v => {
  if (isErr(v)) throw v
  if (typeof v === 'boolean') return v ? 'WAHR' : 'FALSCH'
  if (typeof v === 'number') return formatPlain(v)
  return String(v ?? '')
}
const toBool = v => (typeof v === 'boolean' ? v : typeof v === 'number' ? v !== 0 : String(v).toUpperCase() === 'WAHR' || String(v).toUpperCase() === 'TRUE')
const flatten = args => args.flat(Infinity)
const numbersOf = args => flatten(args).filter(v => {
  if (isErr(v)) throw v
  return typeof v === 'number'
})

// Kriterium wie in ZÄHLENWENN: ">3", "<>x", "x"
function matches(value, criterion) {
  const m = /^(<=|>=|<>|<|>|=)?(.*)$/.exec(String(criterion))
  const op = m[1] || '='
  const target = m[2]
  const tn = parseNumber(target)
  const vn = typeof value === 'number' ? value : parseNumber(value)
  // Zahlen-Kriterium: Text zählt nicht mit (außer bei "ungleich")
  if (tn !== null && vn === null) return op === '<>'
  const cmp = tn !== null && vn !== null ? vn - tn : String(value ?? '').toLowerCase().localeCompare(target.toLowerCase())
  return { '=': cmp === 0, '<>': cmp !== 0, '<': cmp < 0, '>': cmp > 0, '<=': cmp <= 0, '>=': cmp >= 0 }[op]
}

const FUNCTIONS = {
  SUM: args => numbersOf(args).reduce((a, b) => a + b, 0),
  AVERAGE: args => { const n = numbersOf(args); if (!n.length) throw ERR('#DIV/0!'); return n.reduce((a, b) => a + b, 0) / n.length },
  MIN: args => { const n = numbersOf(args); return n.length ? Math.min(...n) : 0 },
  MAX: args => { const n = numbersOf(args); return n.length ? Math.max(...n) : 0 },
  COUNT: args => numbersOf(args).length,
  COUNTA: args => flatten(args).filter(v => v !== '' && v !== null && v !== undefined).length,
  IF: (args, lazy) => (toBool(lazy.get(0)) ? lazy.get(1) : lazy.count > 2 ? lazy.get(2) : false),
  AND: args => flatten(args).every(toBool),
  OR: args => flatten(args).some(toBool),
  NOT: args => !toBool(args[0]),
  ROUND: args => { const f = 10 ** toNumber(args[1] ?? 0); return Math.round(toNumber(args[0]) * f) / f },
  ABS: args => Math.abs(toNumber(args[0])),
  CONCAT: args => flatten(args).map(toText).join(''),
  LEN: args => toText(args[0]).length,
  UPPER: args => toText(args[0]).toUpperCase(),
  LOWER: args => toText(args[0]).toLowerCase(),
  TODAY: () => new Date().toLocaleDateString('de-DE'),
  NOW: () => new Date().toLocaleString('de-DE'),
  COUNTIF: args => flatten([args[0]]).filter(v => matches(v, toText(args[1]))).length,
  SUMIF: args => {
    const range = flatten([args[0]])
    const sums = args.length > 2 ? flatten([args[2]]) : range
    return range.reduce((total, v, i) => (matches(v, toText(args[1])) ? total + (typeof sums[i] === 'number' ? sums[i] : 0) : total), 0)
  },
}
const ALIASES = {
  SUMME: 'SUM', MITTELWERT: 'AVERAGE', ANZAHL: 'COUNT', ANZAHL2: 'COUNTA', WENN: 'IF', UND: 'AND', ODER: 'OR',
  NICHT: 'NOT', RUNDEN: 'ROUND', CONCATENATE: 'CONCAT', VERKETTEN: 'CONCAT', 'LÄNGE': 'LEN', GROSS: 'UPPER',
  KLEIN: 'LOWER', HEUTE: 'TODAY', JETZT: 'NOW', 'ZÄHLENWENN': 'COUNTIF', SUMMEWENN: 'SUMIF',
}

/** Zahl ohne Formatierung als Text (deutsches Komma) */
function formatPlain(n) {
  if (!Number.isFinite(n)) return '#NUM!'
  return String(Math.round(n * 1e10) / 1e10).replace('.', ',')
}

/**
 * Berechnet alle Zellen einer Tabelle. Ergebnis: Map ref → Wert (Zahl, Text,
 * Bool oder FormulaError). Zirkelbezüge ergeben #REF!.
 */
export function evaluateSheet(cells) {
  const results = new Map()
  const visiting = new Set()
  const asts = new Map()

  function valueOf(ref) {
    if (results.has(ref)) return results.get(ref)
    const raw = cells[ref]?.v
    if (raw === undefined || raw === '') return ''
    if (typeof raw !== 'string' || !raw.startsWith('=')) {
      const n = parseNumber(raw)
      const constant = n === null ? raw : n
      results.set(ref, constant)
      return constant
    }
    if (visiting.has(ref)) return ERR('#REF!')
    visiting.add(ref)
    let result
    try {
      if (!asts.has(ref)) asts.set(ref, parse(raw.slice(1)))
      result = evalNode(asts.get(ref))
      if (Array.isArray(result)) result = result.flat()[0] ?? ''
      if (typeof result === 'number' && !Number.isFinite(result)) result = ERR('#DIV/0!')
    } catch (e) {
      result = isErr(e) ? e : ERR('#ERROR!')
    }
    visiting.delete(ref)
    results.set(ref, result)
    return result
  }

  function evalNode(node) {
    switch (node.k) {
      case 'num': case 'str': case 'bool': return node.v
      case 'ref': return valueOf(cellRef(node.ref.row, node.ref.col))
      case 'range': {
        const rows = []
        for (let r = Math.min(node.from.row, node.to.row); r <= Math.max(node.from.row, node.to.row); r++) {
          const row = []
          for (let c = Math.min(node.from.col, node.to.col); c <= Math.max(node.from.col, node.to.col); c++) {
            row.push(valueOf(cellRef(r, c)))
          }
          rows.push(row)
        }
        return rows
      }
      case 'neg': return -toNumber(evalNode(node.arg))
      case 'pct': return toNumber(evalNode(node.arg)) / 100
      case 'bin': {
        const l = evalNode(node.left)
        const r = evalNode(node.right)
        switch (node.op) {
          case '+': return toNumber(l) + toNumber(r)
          case '-': return toNumber(l) - toNumber(r)
          case '*': return toNumber(l) * toNumber(r)
          case '/': { const d = toNumber(r); if (d === 0) throw ERR('#DIV/0!'); return toNumber(l) / d }
          case '^': return toNumber(l) ** toNumber(r)
          case '&': return toText(l) + toText(r)
          default: {
            if (isErr(l)) throw l
            if (isErr(r)) throw r
            const a = typeof l === 'number' && typeof r === 'number' ? l - r : String(l).localeCompare(String(r))
            return { '=': a === 0, '<>': a !== 0, '<': a < 0, '>': a > 0, '<=': a <= 0, '>=': a >= 0 }[node.op]
          }
        }
      }
      case 'fn': {
        const name = ALIASES[node.name] ?? node.name
        const fn = FUNCTIONS[name]
        if (!fn) throw ERR('#NAME?')
        // WENN wertet nur den gewählten Zweig aus
        const lazy = { get: i => evalNode(node.args[i]), count: node.args.length }
        const args = name === 'IF' ? [] : node.args.map(evalNode)
        return fn(args, lazy)
      }
    }
    throw ERR('#ERROR!')
  }

  for (const ref of Object.keys(cells)) valueOf(ref)
  return results
}

/** Anzeige eines berechneten Werts mit Zahlenformat (s.f) */
export function formatValue(value, format) {
  if (isErr(value)) return value.code
  if (typeof value === 'boolean') return value ? 'WAHR' : 'FALSCH'
  if (typeof value !== 'number') {
    const n = format && format !== 'text' ? parseNumber(value) : null
    if (n === null) return String(value ?? '')
    value = n
  }
  switch (format) {
    case 'number': return value.toLocaleString('de-DE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
    case 'currency': return value.toLocaleString('de-DE', { style: 'currency', currency: 'EUR' })
    case 'percent': return value.toLocaleString('de-DE', { style: 'percent', maximumFractionDigits: 2 })
    case 'date': {
      // Seriennummer wie in Tabellenkalkulationen (Tage seit 30.12.1899)
      const date = new Date(Date.UTC(1899, 11, 30) + value * 86400000)
      return Number.isNaN(date.getTime()) ? String(value) : date.toLocaleDateString('de-DE', { timeZone: 'UTC' })
    }
    default: return value.toLocaleString('de-DE', { maximumFractionDigits: 10 })
  }
}

export const isFormulaError = isErr
