# Plan: Zeitablauf (Seitentyp `timeline`)

Stand: 31.12.2026. Ziel: Ein Seitentyp **Zeitablauf** im Notizen-Totem, mit dem sich ein Ablauf
über eine festgelegte Zeitspanne planen lässt — waagerecht die Zeit, untereinander die Ebenen
(z.B. die Räume einer Show).

Vorbild ist die bisherige Showplanung als Grafik: oben die Minutenachse mit START/ENDE, darunter
je Raum eine Zeile, darin Effekt-Marker (`| Kiste wackelt 0:10`), Charakterlinien, die zwischen
Räumen wechseln, PAUSE-Balken und ganz unten eine Sound-Spur.

## Entscheidungen

- **Zeit ist relativ**: die Seite hat eine Dauer (Standard 5 Minuten), alles liegt bei
  0:00 … Dauer. Optional eine `startTime` ("20:00"), die nur zur **Anzeige** dazugerechnet wird —
  gespeichert bleibt die relative Sekunde, ein Verschieben der Startzeit verschiebt nichts.
- **Sekundengenau**, Dauer von 10 Sekunden bis 24 Stunden.
- **Ebene = frei benannt**, mit Farbe und optional einem `Room` der Organisation. Räume sind der
  Normalfall, aber eine Ebene „Technik" oder „Musik" muss auch gehen.
- **Eigene Rechte-Gruppe** `timelines` (`NOTES_TIMELINES_VIEW/EDIT`). Einmalig je Organisation
  erbt jede Rolle die Zeitablauf-Rechte aus ihren Dokument-Rechten, damit niemand etwas verliert.
- **Inhalt als eigenes JSON** (wie die Tabelle), nicht als TipTap-Dokument — gespeichert über
  denselben Autosave/Versions-Weg wie alle Seitentypen.

## Datenformat (`TextPage.Content`)

```json
{
  "type": "timeline",
  "duration": 300,
  "startTime": "20:00",
  "startNote": "Nach erfolgter Freigabe",
  "endNote": "Warte auf Freigabe",
  "layers": [ { "id": "l1", "title": "Eingang", "roomId": 12 } ],
  "points": [ { "id": "p1", "layerId": "l1", "time": 150, "title": "Wand umstellen",
                "note": "", "color": "default" } ],
  "characters": [ { "id": "c1", "title": "Benito", "color": "blue", "roleId": 7,
                    "tracks": [ {"id": "t1", "waypoints": [ {"time": 0, "layerId": "l1", "area": false, "label": ""} ] } ] } ]
}
```

- `color`: Schlüssel aus den Board-Farben (`TextTimeline::COLORS`), nie Hex — so bekommt der
  Dunkelmodus seine eigenen Töne. Punkte dürfen `"layer"` tragen = Farbe ihrer Ebene.
- `id`: vom Client vergeben (`[A-Za-z0-9_-]`), beim Speichern auf Eindeutigkeit geprüft.
- Punkte ohne gültige Ebene fallen beim Speichern weg (wie Verbindungen ohne Endpunkt am Board).

## Phase 1 (umgesetzt): Ebenen und Punkte

Ebenen (anlegen, umbenennen, Farbe, Raum verknüpfen, sortieren, löschen) und Punkte in Zeit und
Ebene (anlegen per Klick auf die Spur, verschieben per Ziehen **am Strich** — die Beschriftung
daneben öffnet den Dialog —, Titel/Zeit/Notiz/Farbe im Dialog). Zeitachse mit Zoom und Rasterung,
Dauer/Startzeit/START- und ENDE-Hinweis in den Einstellungen.

## Phase 2 (umgesetzt): Charakterverläufe

```json
"characters": [ { "id": "c1", "title": "Benito", "color": "blue",
                  "tracks": [ {"id": "t1", "waypoints": [ {"time": 0, "layerId": "l1"}, {"time": 35, "layerId": "l2", "area": true, "label": "PAUSE"} ] } ] } ]
```

Die Wegpunkte sind die **Stützpunkte der Linie**: dazwischen läuft sie geradlinig von Zeile zu
Zeile, die Strecke ist also der Übergang und so lang wie der Abstand der beiden Zeiten; vor dem
ersten und nach dem letzten läuft sie waagerecht bis zum Rand, und der Name steht ganz links, wo
sie die Zeitmarke 0:00 trifft (`components/text/timeline/TimelineTracks.vue`, eine SVG über den
Zeilen). Zwei Wegpunkte in derselben Ebene sind deshalb sinnvoll — sie halten den Charakter dort,
bis der Übergang beginnt. Beim Speichern wird aufgeräumt (`TextTimeline::cleanWaypoints()` =
`cleanWaypoints()` in `utils/timelineModel.js`): sortiert, Zeiten im Ablauf, nur bekannte Ebenen,
und von zwei zur selben Zeit bleibt der spätere. Erneutes Bereinigen ändert deshalb nichts mehr.

Bedient wird das über den Werkzeug-Umschalter „Punkte / Verläufe" (nur im Bearbeiten-Modus): ein
Klick auf eine Linie wählt ihren Charakter, ein Klick in eine Zeile setzt den nächsten Stützpunkt.
Punkte lassen sich ziehen (waagerecht die Zeit, senkrecht die Ebene) und über ein kleines X über
dem gewählten Punkt oder mit Entf entfernen; der Charakter-Dialog listet sie zusätzlich zum
genauen Eintippen.

Punkte, deren Beschriftungen sich ins Gehege kämen (weniger als 64px auseinander), stapeln sich
innerhalb ihrer Zeile in Spuren, statt sich zu überlagern — jeder bekommt die oberste freie Spur.
Drei Spuren passen in die normale Zeilenhöhe; braucht eine Ebene mehr, wächst sie mit. Gestapelt
steht der Text einzeilig (Titel und Zeit nebeneinander, Notiz nur noch im Hinweis am Zeiger).
Beim Hineinzoomen rücken die Punkte auseinander und die Spuren fallen von selbst wieder zusammen.

Die Seite füllt die Fläche unter der Kopfzeile ganz aus (`text-page--full` wie bei Plänen, deshalb
auch keine Unterseiten-Liste darunter); die Zeilenhöhe rechnet die Komponente so, dass möglichst
alle Ebenen hineinpassen. Strg/Cmd + Mausrad zoomt um den Zeiger herum.

## Rollen eines Skripts (Phase 3, umgesetzt)

Einem Zeitablauf lässt sich ein Skript zuordnen (`TextPage.TimelineScript`, eine Seite vom Typ
`script` derselben Organisation). Dann **sind** die Charaktere dessen Rollen: jeder Charakter
trägt `roleId`, und `TextTimeline::withRoles()` gleicht beide Seiten ab —

- jede Rolle wird zu einem Charakter, der Name folgt der Rolle (im Zeitablauf nicht änderbar),
- ein noch freier Charakter mit demselben Namen übernimmt die Rolle, statt doppelt zu erscheinen
  (so lässt sich ein bestehender Ablauf nachträglich anhängen),
- eigene Charaktere ohne Rolle (Technik, Statisten) bleiben unangetastet,
- eine gelöschte Rolle macht ihren Charakter wieder zu einem eigenen — der Weg bleibt erhalten,
  und wird die Rolle neu angelegt, findet er über den Namen zurück.

Abgeglichen wird an zwei Stellen: beim Speichern der Seite (`TimelineType::sanitizeContent()`,
also auch beim Zuordnen selbst in `applyBody()`) und bei jeder Änderung an einer Rolle
(`ScriptRole::onAfterWrite()`/`onAfterDelete()` → `TimelineType::syncForScript()`, das die
betroffenen Seiten direkt in der Tabelle anpasst, damit ein Umbenennen keine neue Version
erzeugt). Die Zuordnung selbst geht über `PUT text/update/$ID {ScriptPageID}` (0 = lösen) und
steht im Verlauf der Seite (`timeline_script_link`/`_unlink`).

Im Frontend zeigt die Kopfzeile das zugeordnete Skript (verlinkt, wenn man es sehen darf), und im
Werkzeug „Verläufe" öffnet „Skript zuordnen" `TimelineScriptModal` (direkt gespeichert). Der
Charakter-Dialog zeigt bei einer Rolle den Namen nur an und bietet kein Löschen.

Ein Zeitablauf hat immer den Ansichtsmodus **Rollen** (`text/timeline/TimelineRolesView`): dort
stehen seine Charaktere als Liste. Ohne zugeordnetes Skript sind es die eigenen — anlegen,
umbenennen (über den Charakter-Dialog) und löschen ändert den Inhalt der Seite. Mit Skript sind
es dessen Rollen, dann mit Beschreibung und Besetzung und genau in der Darstellung der
Skript-Seite: beide Listen teilen sich die Klassen (`scss/components/skript/script-roles.scss`)
und die Bausteine `ScriptRoleEditModal` und `ScriptRoleEventCasting`. `TimelineType::apiData()`
liefert dafür `Roles`/`CanManageRoles` des Skripts in derselben Form wie `ScriptType`; neue
Rollen entstehen im Skript, und nach jeder Rollenänderung lädt die Seite samt Inhalt neu, weil
der Server die Charaktere mitzieht. Eigene Charaktere stehen auch bei zugeordnetem Skript in der
Liste, gekennzeichnet als „Eigener Charakter".

## Später

- **Balken je Ebene** („Einlass", „Gehzeit", Sound-Themen). Auf der Charakterlinie gibt es sie
  inzwischen als Bereiche (`area`/`label` am Wegpunkt), ebenso mehrere Verläufe je Charakter (`tracks`).
- **Unschärfe**: Bereiche wie „Unterschiedlich lange Gehzeit" (Parallelogramm im Vorbild).
- **Sound-Spur** unter den Ebenen (im Vorbild „Wichtige Sounds / Gespieltes Theme").
- Verknüpfung mit Terminen/Events.
- Balken auf der Zeitachse, siehe oben.
- Zwei-Finger-Zoom auf Touchgeräten (bisher nur Strg/Cmd + Mausrad bzw. Trackpad-Geste).
