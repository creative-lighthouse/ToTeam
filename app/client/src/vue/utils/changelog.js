// Changelog aus CHANGELOG.md im Repository (beim Build eingebunden). Die oberste
// "## x.y.z – Datum"-Überschrift ist die Versionsnummer der App (APP_VERSION).
//
// Bewusst nur das Markdown, das der Changelog braucht — so entsteht kein HTML
// und es braucht kein v-html:
//   ## Version – Datum    → Release
//   ### Titel             → Zwischenüberschrift
//   - Eintrag             → Liste (eingerückte Folgezeilen gehören dazu)
//   Text                  → Absatz (Folgezeilen gehören dazu)
//   **fett**              → fett (in allen Texten)
// HTML-Kommentare (die Pflegehinweise oben in der Datei) werden ignoriert.
import source from '../../../../../CHANGELOG.md?raw'

/** "**Neu**: Text" → [{ text: 'Neu', bold: true }, { text: ': Text', bold: false }] */
export function parseInline(text) {
  return text
    .split(/(\*\*[^*]+\*\*)/)
    .filter(Boolean)
    .map(part => (part.startsWith('**') && part.endsWith('**') && part.length > 4
      ? { text: part.slice(2, -2), bold: true }
      : { text: part, bold: false }))
}

/** Liefert [{ version, date, blocks: [{ type: 'heading'|'paragraph', text } | { type: 'list', items }] }] */
export function parseChangelog(markdown) {
  const releases = []
  let release = null
  let block = null // offener Absatz oder offene Liste

  const lines = markdown.replace(/<!--[\s\S]*?-->/g, '').split(/\r?\n/)
  for (const raw of lines) {
    const line = raw.trimEnd()
    const trimmed = line.trim()

    if (!trimmed) {
      block = null
      continue
    }
    if (/^#\s/.test(trimmed)) continue // Dateititel

    const releaseMatch = trimmed.match(/^##\s+(.+)$/)
    if (releaseMatch && !trimmed.startsWith('###')) {
      const [version, ...rest] = releaseMatch[1].split(/\s+[–—-]\s+/)
      release = { version: version.trim(), date: rest.join(' – ').trim(), blocks: [] }
      releases.push(release)
      block = null
      continue
    }
    if (!release) continue

    const headingMatch = trimmed.match(/^###\s+(.+)$/)
    if (headingMatch) {
      release.blocks.push({ type: 'heading', text: headingMatch[1] })
      block = null
      continue
    }

    const itemMatch = trimmed.match(/^[-*]\s+(.+)$/)
    if (itemMatch) {
      if (block?.type !== 'list') {
        block = { type: 'list', items: [] }
        release.blocks.push(block)
      }
      block.items.push(itemMatch[1])
      continue
    }

    // Eingerückte Folgezeile eines Listeneintrags bzw. Folgezeile eines Absatzes
    if (block?.type === 'list' && /^\s+/.test(line)) {
      block.items[block.items.length - 1] += ` ${trimmed}`
    } else if (block?.type === 'paragraph') {
      block.text += ` ${trimmed}`
    } else {
      block = { type: 'paragraph', text: trimmed }
      release.blocks.push(block)
    }
  }

  return releases
}

export const RELEASES = parseChangelog(source)
export const APP_VERSION = RELEASES[0]?.version ?? '0.0.0'
