# Hocuspocus — Echtzeit-Bearbeitung im Notizen-Totem

Eigener Node-Dienst ([Hocuspocus](https://tiptap.dev/docs/hocuspocus), Yjs), über den
mehrere Leute gleichzeitig an Dokumenten und Skripten schreiben. ToTeam bleibt die
Quelle für Rechte und Daten:

```
Browser ──wss://<domain>/collab──▶ Nginx ──▶ Hocuspocus (127.0.0.1:1234)
                                                 │  POST /api/v1/textcollab/{auth,access,load,store}
                                                 ▼  (Header X-Collab-Secret)
                                               ToTeam ──POST /reset/page-<ID>──▶ Hocuspocus
```

- **Anmeldung:** Der Browser schickt sein ToTeam-Access-Token (JWT). Hocuspocus fragt
  ToTeam (`auth`), wer das ist und ob die Person lesen oder bearbeiten darf
  (Sichtbarkeit pro Seite, `TEXT_EDIT`, Totem aktiv).
- **Rechteänderungen:** Alle `ACCESS_CHECK_SECONDS` werden offene Verbindungen
  nachgeprüft (`access`): Wer die Seite nicht mehr sehen darf, fliegt raus (Code 4403),
  wer nicht mehr bearbeiten darf, wird schreibgeschützt.
- **Speichern:** Der Yjs-Stand liegt in ToTeam (`TextPage.YjsState`). Beim Speichern
  schickt der Dienst zusätzlich das TipTap-JSON; ToTeam bereinigt es (Allowlist) und
  pflegt daraus Suchtext, Versionen und Export (`store`).
- **Umwandlung:** Seiten ohne Yjs-Stand werden beim ersten Öffnen einmalig aus ihrem
  JSON umgewandelt — mit demselben Schema wie im Browser (`shared/textSchema.js`, das
  Frontend importiert es als `@shared/textSchema`).
- **Sperre:** Gesperrte Seiten darf niemand bearbeiten. Nach dem Sperren/Entsperren ruft
  ToTeam `POST /recheck/page-<ID>`, damit offene Verbindungen sofort schreibgeschützt
  werden; zeitgesteuerte Sperren greifen bei der nächsten regelmäßigen Prüfung.
- **Reset:** Ändert ToTeam den Inhalt selbst (Version wiederherstellen, Dokument ⇄ Skript,
  Speichern ohne Echtzeit), verwirft es den Yjs-Stand und ruft `POST /reset/page-<ID>`.
  Der Dienst schließt die Verbindungen (Code 4000) ohne zu speichern; die Browser bauen
  ein frisches Dokument auf.
- Tabellen-Seiten laufen (noch) nicht live, nur die Anwesenheit (Profilbilder).
- Ohne `TEXT_COLLAB_URL` in ToTeam ist alles aus und der Editor speichert wie vorher
  (mit Konfliktwarnung).

## Umgebungsvariablen

**ToTeam** (`.env` im Projekt):

| Variable | Beispiel | Bedeutung |
| --- | --- | --- |
| `TEXT_COLLAB_URL` | `wss://toteam.example.de/collab` | Adresse für die Browser; leer = Echtzeit aus |
| `TEXT_COLLAB_INTERNAL_URL` | `http://127.0.0.1:1234` | Wie ToTeam den Dienst für `/reset` erreicht |
| `TEXT_COLLAB_SECRET` | `openssl rand -hex 32` | Gemeinsames Geheimnis (mind. 16 Zeichen) |

**Hocuspocus** (`hocuspocus/.env`, Vorlage `.env.example`):

| Variable | Beispiel | Bedeutung |
| --- | --- | --- |
| `TOTEAM_URL` | `https://toteam.example.de` | Wie der Dienst ToTeam erreicht |
| `TEXT_COLLAB_SECRET` | wie oben | Gleicher Wert wie in ToTeam |
| `ACCESS_CHECK_SECONDS` | `60` | Intervall der Rechteprüfung |
| `PORT` | `1234` | Port im Container (in `docker-compose.yml` gesetzt) |

## Produktivserver (Ploi)

1. `hocuspocus/.env` aus `.env.example` anlegen (Geheimnis wie in ToTeams `.env`).
2. ToTeams `.env` um die drei `TEXT_COLLAB_*`-Werte ergänzen.
3. Dienst starten: `cd hocuspocus && docker compose up -d --build`
4. Nginx: Inhalt von `nginx-collab.conf.example` in die Site-Konfiguration, Nginx neu laden.
5. Im Deploy-Skript nach dem Pull (nur nötig, wenn sich `hocuspocus/` geändert hat):
   `cd hocuspocus && docker compose up -d --build`
6. Prüfen: `curl http://127.0.0.1:1234/health` auf dem Server, dann eine Seite in zwei
   Browsern öffnen — oben rechts steht „Live“ und das Profilbild der anderen Person.

Speicherbedarf: einige zehn MB plus offene Dokumente; der Dienst entlädt Dokumente,
sobald niemand mehr verbunden ist.

## Lokal (DDEV)

`.ddev/docker-compose.hocuspocus.yaml` startet den Dienst mit `ddev start`
(Browser: `wss://<projekt>.ddev.site:1235`, ToTeam intern: `http://hocuspocus:1234`).
Die passenden Werte für ToTeams `.env` stehen in `.env.example`. Nach Änderungen an
`server.js`: `docker restart ddev-<projekt>-hocuspocus`.
