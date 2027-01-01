// Hocuspocus-Dienst für die Echtzeit-Bearbeitung im Notizen-Totem von ToTeam.
//
// - Browser verbinden sich per WebSocket mit dem Dokument "page-<ID>" und schicken
//   ihr ToTeam-Access-Token (JWT). Ob sie lesen/bearbeiten dürfen, entscheidet
//   ToTeam (POST /api/v1/textcollab/auth).
// - Laufende Verbindungen werden jede Minute nachgeprüft: wer die Seite nicht mehr
//   sehen darf, fliegt raus; wer nicht mehr bearbeiten darf, wird schreibgeschützt.
// - Laden/Speichern über ToTeam: Yjs-Stand (base64) + TipTap-JSON (für Suche,
//   Versionen, Export). Seiten ohne Yjs-Stand werden einmalig aus ihrem JSON
//   umgewandelt — mit demselben Schema wie im Browser (shared/textSchema.js).
// - POST /recheck/page-<ID> (mit Geheimnis): Rechte sofort nachprüfen, z.B. nach
//   dem Sperren einer Seite (sonst erst bei der nächsten Runde).
// - POST /reset/page-<ID> (mit Geheimnis): ToTeam hat den Inhalt selbst geändert;
//   das Dokument wird ohne Speichern geschlossen und beim nächsten Verbinden neu geladen.
//
// Umgebungsvariablen: PORT (1234), TOTEAM_URL (wie der Dienst ToTeam erreicht),
// TEXT_COLLAB_SECRET (gleicher Wert wie in ToTeams .env), ACCESS_CHECK_SECONDS (60).

import { Server } from '@hocuspocus/server'
import * as Y from 'yjs'
import { getSchema } from '@tiptap/core'
import { prosemirrorJSONToYXmlFragment, yXmlFragmentToProsemirrorJSON } from '@tiptap/y-tiptap'
import { textSchemaExtensions, YJS_FIELD } from './shared/textSchema.js'

const PORT = Number(process.env.PORT || 1234)
const TOTEAM_URL = (process.env.TOTEAM_URL || 'http://localhost').replace(/\/$/, '')
const SECRET = process.env.TEXT_COLLAB_SECRET || ''
const ACCESS_CHECK_SECONDS = Number(process.env.ACCESS_CHECK_SECONDS || 60)

if (SECRET.length < 16) {
  console.error('TEXT_COLLAB_SECRET fehlt oder ist zu kurz (mindestens 16 Zeichen).')
  process.exit(1)
}

const schema = getSchema(textSchemaExtensions())

// Dokumente, deren Inhalt nicht live läuft (Tabellen: nur Anwesenheit)
const notLive = new Set()
// Dokumente, die ToTeam zurückgesetzt hat: nicht mehr speichern
const resetting = new Set()

async function toteam(action, body) {
  const response = await fetch(`${TOTEAM_URL}/api/v1/textcollab/${action}`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-Collab-Secret': SECRET },
    body: JSON.stringify(body),
  })
  const data = await response.json().catch(() => ({}))
  if (!response.ok) {
    const error = new Error(`ToTeam ${action}: ${response.status}`)
    error.status = response.status
    error.data = data
    throw error
  }
  return data
}

const pageIdOf = documentName => {
  const match = /^page-(\d+)$/.exec(documentName)
  return match ? Number(match[1]) : 0
}

const toBase64 = bytes => Buffer.from(bytes).toString('base64')
const fromBase64 = text => new Uint8Array(Buffer.from(text, 'base64'))

const server = new Server({
  name: 'toteam-text',
  port: PORT,
  quiet: true,
  // Nach der letzten Änderung so lange warten, spätestens aber nach maxDebounce speichern
  debounce: 3000,
  maxDebounce: 15000,

  async onAuthenticate({ token, documentName, connectionConfig }) {
    const pageId = pageIdOf(documentName)
    if (!pageId || !token) throw new Error('Nicht angemeldet')
    let result
    try {
      result = await toteam('auth', { token, pageId })
    } catch {
      throw new Error('Kein Zugriff')
    }
    connectionConfig.readOnly = !result.canEdit
    return { pageId, user: result.user, memberId: result.user.id }
  },

  async onLoadDocument({ document, documentName }) {
    const pageId = pageIdOf(documentName)
    const data = await toteam('load', { pageId })
    if (!data.live) {
      notLive.add(documentName)
      return document
    }
    notLive.delete(documentName)
    if (data.state) {
      Y.applyUpdate(document, fromBase64(data.state))
    } else if (data.content) {
      // Einmalige Umwandlung des bisherigen JSON-Inhalts
      prosemirrorJSONToYXmlFragment(schema, data.content, document.getXmlFragment(YJS_FIELD))
    }
    return document
  },

  async onStoreDocument({ document, documentName, lastContext }) {
    if (notLive.has(documentName) || resetting.has(documentName)) return
    const content = yXmlFragmentToProsemirrorJSON(document.getXmlFragment(YJS_FIELD))
    await toteam('store', {
      pageId: pageIdOf(documentName),
      state: toBase64(Y.encodeStateAsUpdate(document)),
      content,
      memberId: lastContext?.memberId ?? null,
    })
  },

  async afterUnloadDocument({ documentName }) {
    resetting.delete(documentName)
    notLive.delete(documentName)
  },

  async onRequest({ request, response, instance }) {
    const url = new URL(request.url, 'http://localhost')
    if (url.pathname === '/health') {
      response.writeHead(200, { 'Content-Type': 'application/json' })
      response.end(JSON.stringify({ ok: true, documents: instance.getDocumentsCount(), connections: instance.getConnectionsCount() }))
      throw null // eslint-disable-line no-throw-literal -- Hocuspocus: Anfrage ist beantwortet
    }
    // POST /recheck/page-<ID>: Rechte sofort nachprüfen (ToTeam hat die Seite gesperrt/entsperrt)
    const recheck = /^\/recheck\/(page-\d+)$/.exec(url.pathname)
    if (recheck && request.method === 'POST') {
      if (request.headers['x-collab-secret'] !== SECRET) {
        response.writeHead(403)
        response.end()
        throw null // eslint-disable-line no-throw-literal
      }
      const document = instance.documents.get(recheck[1])
      if (document) await checkAccess(recheck[1], document)
      response.writeHead(200, { 'Content-Type': 'application/json' })
      response.end(JSON.stringify({ ok: true }))
      throw null // eslint-disable-line no-throw-literal
    }
    const reset = /^\/reset\/(page-\d+)$/.exec(url.pathname)
    if (reset && request.method === 'POST') {
      if (request.headers['x-collab-secret'] !== SECRET) {
        response.writeHead(403)
        response.end()
        throw null // eslint-disable-line no-throw-literal
      }
      const name = reset[1]
      const document = instance.documents.get(name)
      if (document) {
        resetting.add(name)
        // Code 4000: Browser verwerfen ihr Y.Doc und laden frisch (sonst verschmelzen alter und neuer Inhalt)
        for (const connection of [...document.connections.keys()]) {
          connection.close({ code: 4000, reason: 'reset' })
        }
        if (instance.documents.has(name)) await instance.unloadDocument(document)
      }
      response.writeHead(200, { 'Content-Type': 'application/json' })
      response.end(JSON.stringify({ ok: true }))
      throw null // eslint-disable-line no-throw-literal
    }
  },
})

// Rechte der Verbindungen eines Dokuments bei ToTeam nachprüfen: wer die Seite nicht
// mehr sehen darf, fliegt raus; wer nicht mehr bearbeiten darf (z.B. Seite gesperrt),
// wird schreibgeschützt
async function checkAccess(name, document) {
  const connections = [...document.connections.keys()]
  const memberIds = [...new Set(connections.map(c => c.context?.memberId).filter(Boolean))]
  if (!memberIds.length) return
  try {
    const { access } = await toteam('access', { pageId: pageIdOf(name), memberIds })
    for (const connection of connections) {
      const rights = access[String(connection.context?.memberId)]
      if (!rights?.canView) {
        connection.close({ code: 4403, reason: 'Kein Zugriff mehr' })
      } else {
        connection.readOnly = !rights.canEdit
      }
    }
  } catch (error) {
    console.error(`Rechteprüfung ${name}: ${error.message}`)
  }
}

// Regelmäßig alle offenen Dokumente (deckt auch zeitgesteuerte Sperren ab)
setInterval(async () => {
  for (const [name, document] of server.hocuspocus.documents) {
    await checkAccess(name, document)
  }
}, ACCESS_CHECK_SECONDS * 1000)

server.listen().then(() => {
  console.log(`Hocuspocus für ToTeam läuft auf Port ${PORT} (ToTeam: ${TOTEAM_URL})`)
})

const shutdown = async () => {
  await server.destroy()
  process.exit(0)
}
process.on('SIGTERM', shutdown)
process.on('SIGINT', shutdown)
