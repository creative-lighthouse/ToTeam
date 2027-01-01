# Plan: Lagepläne und Boards zusammenführen

Stand: 13.12.2026. Ziel: Ein Seitentyp **Board** im Notizen-Totem, der auch alles kann, was heute der
Lageplan kann (Ebenen, Marker, Räume als Flächen, Event-Objekte, Umgebungskarte, Standort),
plus ein interaktives Werkzeug **Verorten** mit Passpunkten.

## Entscheidungen

- **Ein gemeinsamer Typ** `board`. Der Typ `siteplan` verschwindet mit der Migration; die
  Rechte `NOTES_SITEPLANS_VIEW/EDIT` gehen in `NOTES_BOARDS_VIEW/EDIT` auf (Vereinigung je Rolle).
  Bis zur Migration bestehen beide Typen weiter, neue Lagepläne entstehen ab Phase 3 als Board.
- **Ebenen für alle Elemente**: jedes Element (Karte, Form, Bild, Marker, Raum, Verbindung)
  liegt auf genau einer Ebene. Das Panel sitzt **rechts** im Stil des Notizen-Totems (wie
  Kommentare/Versionen, gemeinsames `text-side-panel`).
- **Umstellung automatisch, wenn fertig**: alte Lagepläne laufen bis Phase 5 im heutigen
  Editor (`MapDetail.vue`), dann werden alle in einem Schritt umgewandelt.
- **Event-Inhalte wie Vorstellungen beim Sitzplan** (Rückmeldung 13.12.2026): ein Plan wird
  nicht je Event kopiert. Derselbe Plan (z.B. das Gelände) wird von mehreren Events genutzt;
  was nur für ein Event gilt, hängt am Event — siehe Phase 4.
- Weltkoordinaten = Board-Pixel. Geokoordinaten sind nur noch eine Abbildung darauf
  (Verortung), nie die Speicherform der Elemente — ein Neu-Verorten verschiebt nichts.

## Datenformat (`Map.BoardContent`)

```json
{
  "items": [ { "id", "type", "layerId", "x", "y", "width", "height", "rotation", … } ],
  "connections": [ { "id", "fromId", … } ],
  "layers": [ { "id", "title", "color", "hidden", "locked" } ],
  "geo": { "mode": "similarity|affine|projective",
           "points": [ { "id", "x", "y", "lat", "lng" } ] }
}
```

- Verbindungen haben keine eigene Ebene: sichtbar, wenn beide Enden sichtbar sind.
- `layers`: Reihenfolge = Stapelreihenfolge (erste = unten). Fehlt die Liste, gibt es eine
  Standard-Ebene `default` („Ebene 1“). `hidden` = standardmäßig ausgeblendet (Betrachter
  schalten lokal um, gemerkt pro Gerät und Board), `locked` = Elemente nicht auswähl-/verschiebbar.
  Farbe = Board-Farbschlüssel (Markerfarbe der Ebene).
- Gezeichnet wird nach Ebene, innerhalb der Ebene nach Position in `items`. „Anordnen“ wirkt
  nur innerhalb der Ebene.
- Elemente ohne gültige `layerId` landen auf der untersten Ebene (alte Boards bleiben gültig).
- Neue Elementtypen (Phase 2):
  - `marker`: Stecknadel in **konstanter Bildschirmgröße**; `text` = Titel, `markerText`
    (≤ 4 Zeichen), `description`, `color` (`layer` = Farbe der Ebene), optional `roomId`
    (Raummarker → Link zum Raum).
  - `area`: Raum als Fläche; `points` = Eckpunkte als Anteile der Box (Einheitsquadrat), so
    funktionieren Verschieben/Skalieren/Drehen wie bei Formen; Eckpunkte im Bearbeiten-Modus ziehbar.
- `geo` (Phase 3): Passpunkte Board-Pixel ↔ lat/lng. Daraus Transformation Welt → Geo:
  `similarity` (Standard, Ausgleich über alle Punkte), `affine`, `projective` (Schalter
  „Plan ist abfotografiert/verzerrt“, genau/≥ 4 Punkte). Residuen je Punkt in Metern.
  Gerechnet wird in Web-Mercator mit y nach unten, alle Arten als eine 3×3-Matrix
  (`utils/boardGeo.js`); fehlen Punkte für die gewählte Art, wird einfacher gerechnet.
  `saveboard` übernimmt `geo` nur, wenn der Schlüssel mitkommt (`null` löscht).

## Bezüge außerhalb des JSON

- **Fotos ↔ Räume** (`Photo.MapAreas` → `MapPOI`): `MapPOI` bleibt als **Index** der
  Flächen eines Boards. `saveboard` gleicht ab: je `area`-Element eine Zeile
  (`MapPOI.Map` + `BoardItemID`, Titel, Mittelpunkt); gelöschte Flächen löschen ihre Zeile.
  Fototags, Suche (`raum:`), `GuestMerger` bleiben unverändert.
- **Event-Objekte** (`OrgEventItemPlacement`): bleiben DB-Zeilen (eindeutig je Event und Objekt,
  Notiz, `InventoryRental::swapItem()`), aber `Coordinates` werden Board-Pixel. Sie bilden eine
  virtuelle Ebene „Objekte“ (nicht im JSON), gespeichert über `eventPlacementSave`.
- **Raummarker** (`MapPOI.Room`): im Element als `roomId`.

## Phasen

1. **Ebenen** (Fundament) — ✅ umgesetzt 13.12.2026 („Auf Ebene verschieben“ sitzt im Panel
   statt in der Werkzeugleiste)
   - Server: `layers`/`layerId` in `saveboard`/`boardsync`/Konflikt säubern und liefern.
   - Client: `normalizeLayers()`, Merge der Ebenen im Abgleich (`utils/boardSync.js`),
     Zeichnen nach Ebene, gesperrte/ausgeblendete Ebenen, aktive Ebene für neue Elemente,
     „Auf Ebene verschieben“.
   - Panel rechts (`TextBoardLayersPanel`): Zeilen wie im Seitenbaum (Griff zum Sortieren,
     Farbpunkt, Name, Auge, Schloss, Anzahl), aufklappbar mit den Elementen der Ebene
     (Klick wählt aus und zentriert), Umschalter „Ebenen“ in der Topbar, schließt
     Kommentare/Versionen und umgekehrt, auf dem Handy als Bottom Sheet.
2. **Planelemente** — ✅ umgesetzt 13.12.2026 (Marker-Positionen für Objekte auf Boards: "x,y";
   Räume ohne Drehen/Größengriffe, nur Eckpunkte): `marker` (konstante Größe wie die Griffe, `1/zoom`), Raummarker,
   `area` mit Eckpunkt-Bearbeitung und „Raum zeichnen“-Werkzeug, Detail-Popup
   (Beschreibung, Raum, Fotos zur Fläche), `MapPOI`-Index, Ebene „Objekte“ mit Platzieren,
   Notiz und Markertext.
3. **Verorten** — ✅ umgesetzt 13.12.2026 (Abdeckung prüft der Client: Mittel der Passpunkte
   in der `BBox` der Kartendaten; „Neu → Lageplan legt Board an“ wandert in die Migration, weil
   bis zur Rechte-Zusammenführung Lageplan-Bearbeiter sonst Boards anlegten, die sie nicht
   bearbeiten dürfen): Werkzeug mit Passpunkten (Plan anklicken → Karte anklicken oder lat,lng
   einfügen), Live-Vorschau mit Deckkraft-Regler, Warnung bei kollinearen/eng liegenden
   Punkten, Residuen; Umgebungskarte unter dem Board (MapLibre, CSS `matrix3d`), Standortpunkt,
   Nordpfeil und Maßstab; Server prüft Kachel-Abdeckung (Grenzen aus `geo` + Inhalt).
   Ab hier legt „Neu → Lageplan“ ein Board an.
4. **Event-Kontext** — ✅ umgesetzt 13.12.2026 (Abweichungen: Event-Ebenen liegen immer über
   dem Grundplan und lassen sich nur innerhalb ihres Abschnitts sortieren; Event-Verwalter ohne
   Bearbeitungsrecht an der Seite bekommen im Board „Event-Ebenen bearbeiten“; Fototags umfassen
   alle Räume mitbenutzter Pläne, auch die auf Ebenen anderer Events; dazu die Umgebungskarte als
   unterste Zeile im Ebenen-Panel) — (statt Kopien je Event, wie Vorstellungen beim Sitzplan):
   - Ein Plan (meist der Organisation, z.B. „Gelände“) wird mit beliebig vielen Events
     verknüpft: `OrgEvent` many_many `Map` (`Plans`). Event-Seite „Hinzufügen → Lageplan“
     bietet „vorhandenen Plan verwenden“ oder „neu anlegen“; die Plan-Karte der Event-Seite
     öffnet den Plan gleich im Kontext des Events (`?event=ID`).
   - Grundplan = alles ohne Event (Gebäude, Räume, feste Marker). Ebenen können einem Event
     gehören (`layer.eventId`): „Bühnenaufbau Halloween“ gibt es nur im Kontext dieses Events.
     Ausgeliehene Objekte hängen schon heute an Event + Plan (`OrgEventItemPlacement`).
   - Im Board oben ein Umschalter „Grundplan | Halloween 2026 | Sommerfest …“ (vergangene
     Events eingeklappt). Mit gewähltem Event: Grundplan + Ebenen und Objekte des Events;
     neue Ebenen gehören dann dem Event. Im Ebenen-Panel getrennt: „Grundplan“ / „Event“.
   - Rechte: Event-Ebenen und Objekte darf bearbeiten, wer das Event verwalten darf; den
     Grundplan nur, wer den Plan bearbeiten darf (Server prüft je Ebene beim Speichern).
   - Fototags: Räume gehören zum Grundplan → Räume aller mit dem Event verknüpften Pläne.
   - Bestehende Event-Pläne (`Map.Event`) bleiben Pläne nur dieses Events (alles Grundplan),
     werden aber automatisch auch als verknüpft geführt.
5. **Mobile Ansicht** — ✅ umgesetzt 13.12.2026 (dazu Doppeltippen zum Vergrößern; Marker und
   Objekte skalieren über die CSS-Variable `--BoardInverseZoom` statt über eine Prop, nur das
   ausgewählte Element bekommt `zoom` für seine Griffe; Verorten-Panel und Ebenen als Blatt unten,
   das Ebenen-Blatt klappt nach dem Antippen eines Elements zu): Pinch-Zoom, Ein-Finger-Verschieben, Tippen öffnet Detail,
   Ebenen-Sheet, Leistung bei vielen Markern.
6. **Migration** — ✅ umgesetzt 13.12.2026 (`App\Maps\SitePlanBoardMigration`, läuft bei
   `dev/build` aus `TextPage::requireDefaultRecords()` nach `TextPlanPages::migrateAll()`, idempotent).
   Abweichungen: Bilder werden nicht beim `dev/build` hochgeladen, sondern bekommen eine
   `BoardImage`-Zeile mit `LegacyFile` (lokales Bild, so lange ausgeliefert);
   `MoveLegacyBoardImagesJob` (queuedjobs) verschiebt sie in den Bunny-Speicher, sobald die
   Organisation einen hat (eingeplant bei jedem `dev/build` und beim Speichern der
   Speicher-Einstellungen; die lokale Datei bleibt bis Phase 7 liegen). Board-Bearbeiter sehen
   solange einen Hinweis mit „Speicher einrichten“. Das alte Hintergrundbild wird mit
   2000 px an der längeren Seite eingesetzt (nur Maßstab der Umrechnung, das Board bleibt unbegrenzt); Eckkoordinaten werden immer `affine` mit 4 Passpunkten. Inaktive
   Marker landen auf einer ausgeblendeten Ebene „Ausgeblendete Marker“. Die Kopier-Funktion für
   Event-Pläne entfällt (stattdessen mitbenutzen); „Hinzufügen → Board“ auf der Event-Seite legt
   ein leeres Board an und öffnet die Textseite mit `?edit=1`. Der Rechte-Bereich `siteplans`
   ist mit `boards` zusammengelegt („Boards & Lagepläne“), `siteplan` lässt sich nicht mehr
   anlegen (`TextPageType::creatable()`). `MapLayer`/`MapPOI`-Marker bleiben bis Phase 7 in der DB.
   - Hintergrund und Ebenen-Bilder → gesperrte Bild-Elemente auf der Ebene „Plan“ bzw. der Ebene.
   - `MapLayer` → `layers` (Hex-Farbe → nächster Board-Farbschlüssel), `MapPOI` → `marker`/`area`
     (bestehende Flächen-Zeilen werden zum Index umgehängt, damit Fototags bleiben).
   - Eckkoordinaten → Passpunkte, Platzierungen lat/lng → Board-Pixel.
   - Seitentyp `siteplan` → `board`, Rechte zusammenführen, `Map.Type` → `board`.
7. **Aufräumen** — ✅ umgesetzt 13.12.2026: entfernt sind `MapDetail.vue`, `MapLayerEdit.vue`,
   `Map.vue` (alte Übersicht) samt `maps/MapListTile`, `MapEventPlanLink`, `BoardPreview`,
   `MapBasemap`, `MapCreateModal`, `MapEventItems`, `MapPOIModal`, `MapLayerCreateModal`,
   `utils/mapLinks.js`, `js/maprenderer.js`, der alte `MapController` mit Templates, die Endpunkte
   `index`/`createmap`/`updatemap`/`uploadbackgroundimage`/`savelayer`/`deletelayer`/
   `uploadlayerimage`/`createlayer`/`reorderlayers`, der Seitentyp `siteplan` (`SitePlanType`,
   `creatable()`), `NOTES_SITEPLANS_*`, `Map::TYPE_MAP`/`isSitePlan()`/`apiType()`/
   `copyForEvent()`/`changeCorners()` und die Benachrichtigung „Neuer Lageplan“. Die Migration
   löscht danach die alten `MapLayer`-Zeilen samt Markern (auch verwaiste), und nach dem Umzug
   zu Bunny die lokalen Altbilder. Bleiben als Altdaten nur für die Migration: `MapLayer` (ohne
   Logik), `Map.BackgroundImage`/`Coordinates*`/`ShortText`, `MapPOI.Parent`/`Shape`. Die alten
   Adressen `/map/:id` (auch `/map/:id/layer/:id/edit`) leiten weiter auf die Textseite.
