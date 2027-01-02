<?php

namespace App\Text;

/**
 * Inhalt einer Zeitablauf-Seite (Seitentyp `timeline`) als JSON:
 *
 *   {
 *     "type": "timeline",
 *     "duration": 300,                        // Länge der Zeitspanne in Sekunden
 *     "startTime": "20:00",                   // optionale Uhrzeit, nur für die Anzeige
 *     "startNote": "Nach erfolgter Freigabe", // Hinweise unter START und ENDE
 *     "endNote": "Warte auf Freigabe",
 *     "layers": [                             // Ebenen von oben nach unten (z.B. Räume)
 *       {"id": "l1", "title": "Eingang", "roomId": 12}
 *     ],
 *     "points": [                             // Punkte in der Zeit (Effekte)
 *       {"id": "p1", "layerId": "l1", "time": 150, "title": "Wand umstellen",
 *        "note": "", "color": "default"}
 *     ],
 *     "clips": [                              // Musik (`audio`, so lang wie die Datei) und Bilder
 *       {"id": "m1", "layerId": "l1", "kind": "audio",  // (`image`, über `length` Sekunden) in einer Ebene;
 *        "fileId": 5, "start": 30, "length": 184.5,     // `fileId` = TextAudio bzw. TextImage der Seite
 *        "title": "Theme"}
 *     ],
 *     "characters": [                         // Verläufe über die Ebenen hinweg
 *       {"id": "c1", "title": "Benito", "color": "blue", "lineWidth": "normal",
 *        "lineStyle": "solid", "roleId": 7,
 *        "tracks": [                          // ein Charakter kann mehrere Verläufe (Linien) haben
 *          {"id": "t1", "startArea": false, "startLabel": "",   // Bereich vom Beginn bis zum ersten Wegpunkt
 *           "waypoints": [
 *            {"time": 0, "layerId": "l1", "area": false, "label": ""},
 *            {"time": 35, "layerId": "l2", "area": true, "label": "PAUSE"}]}
 *        ]}
 *     ]
 *   }
 *
 * Ein Charakter hat beliebig viele Verläufe (`tracks`, z.B. Zuschauergruppen, die
 * versetzt durch die Räume gehen); Farbe und Strich gehören dem Charakter. Ein
 * älterer Inhalt mit `waypoints` direkt am Charakter wird zu einem Verlauf,
 * Verläufe ohne Wegpunkt fallen weg. Die Verläufe eines Charakters stehen in der
 * Reihenfolge ihrer Nummer ("Durchlauf 1, 2, …"): nach der Ebene ihres Starts
 * von oben nach unten, in derselben Ebene der frühere zuerst — darauf beziehen
 * sich die Zeitmarken im Skript (`run`, siehe TextContent). `area` an einem Wegpunkt macht die Strecke
 * bis zum nächsten (beim letzten: bis zum Ende) zu einem Bereich — ein breiter
 * Balken; `label` steht darin, solange er waagerecht liegt ("PAUSE").
 *
 * Die Wegpunkte eines Verlaufs sind die Stützpunkte seiner Linie: dazwischen
 * läuft sie geradlinig von Ebene zu Ebene (die Strecke dazwischen ist also der
 * Übergang und so lang wie der Abstand der beiden Zeiten), vor dem ersten und
 * nach dem letzten waagerecht bis zum Rand. Zwei Wegpunkte in derselben Ebene
 * sind deshalb sinnvoll — sie halten den Charakter dort, bis der Übergang
 * beginnt. Wegpunkte sind nach Zeit sortiert; zwei zur selben Zeit sagen
 * dasselbe, davon bleibt der spätere Eintrag.
 *
 * Zeiten sind immer relativ zum Beginn (Sekunde 0) — `startTime` wird nur
 * dazugerechnet, wenn der Ablauf mit Uhrzeiten angezeigt wird. Farben stehen als
 * Schlüssel der Board-Farben drin (nie als Hex), damit der Dunkelmodus eigene
 * Töne hat. Ebenen haben keine Farbe (früher schon; ein altes `color` fällt beim
 * Speichern weg, das frühere "wie die Ebene" eines Punkts wird zu `default`).
 *
 * Ist der Seite ein Skript zugeordnet (`TextPage.TimelineScript`), sind die
 * Charaktere dessen Rollen: `roleId` zeigt auf die {@see \App\Skript\ScriptRole},
 * und {@see self::withRoles()} hält beide Seiten gleich (siehe TimelineType).
 * Ohne Skript ist `roleId` überall 0.
 *
 * Geplant, aber noch nicht umgesetzt: Flächen zwischen zwei Verläufen
 * (Gehzeiten, siehe docs/plan-zeitablauf.md).
 */
class TextTimeline
{
    public const MIN_DURATION = 10;
    public const MAX_DURATION = 86400;
    public const DEFAULT_DURATION = 300;
    public const MAX_LAYERS = 60;
    public const MAX_POINTS = 1000;
    public const MAX_CHARACTERS = 40;
    public const MAX_WAYPOINTS = 200;
    public const MAX_TRACKS = 20;
    public const MAX_AREA_LABEL = 40;
    public const MAX_TITLE = 120;
    public const MAX_NOTE = 500;

    /** Farbschlüssel wie beim Board ($board-colors in base/variables.scss) */
    public const COLORS = [
        'default', 'gray', 'red', 'orange', 'yellow', 'green', 'teal', 'blue', 'purple', 'pink',
        // Satte Farben, nur im Zeitablauf (VIVID_COLORS in utils/timelineModel.js, Töne in timeline.scss)
        'vivid-black', 'vivid-gray', 'vivid-red', 'vivid-orange', 'vivid-yellow', 'vivid-green', 'vivid-teal',
        'vivid-blue', 'vivid-purple', 'vivid-pink',
    ];

    public const MAX_CLIPS = 300;

    /**
     * Arten von Clips: `audio` (Musik — eine Audiodatei ab einem Zeitpunkt, so
     * lang wie die Datei) und `image` (ein Bild über eine Zeitspanne). Sie
     * liegen wie Punkte in einer beliebigen Ebene.
     */
    public const CLIP_KINDS = ['audio', 'image'];

    /** Strichstärke und Strichart eines Verlaufs (wie LINE_WIDTHS/LINE_STYLES in utils/timelineModel.js) */
    public const LINE_WIDTHS = ['thin', 'normal', 'thick'];
    public const LINE_STYLES = ['solid', 'dashed', 'dotted'];

    /** Farben neuer Einträge der Reihe nach (wie LAYER_PALETTE in utils/timelineModel.js) */
    private const PALETTE = ['blue', 'red', 'green', 'purple', 'orange', 'teal', 'pink', 'yellow', 'gray'];

    public static function empty(): array
    {
        return [
            'type'      => 'timeline',
            'duration'  => self::DEFAULT_DURATION,
            'startTime' => null,
            'startNote' => '',
            'endNote'   => '',
            'layers'     => [['id' => 'l1', 'title' => 'Ebene 1', 'roomId' => 0]],
            'points'     => [],
            'clips'      => [],
            'characters' => [],
        ];
    }

    public static function decode(?string $json): array
    {
        $data = $json ? json_decode($json, true) : null;
        return is_array($data) && ($data['type'] ?? null) === 'timeline' ? self::sanitize($data) : self::empty();
    }

    /**
     * Allowlist-Bereinigung; Ungültiges fällt weg, was gar kein Zeitablauf ist,
     * wird zum leeren. Punkte ohne gültige Ebene fallen weg (wie Verbindungen
     * ohne Endpunkt am Board), statt das ganze Speichern abzulehnen.
     */
    /**
     * @param array{image: int[], audio: int[]}|null $files IDs der Dateien der Seite
     *   ({@see TextImage}, {@see TextAudio}), auf die Clips zeigen dürfen; null =
     *   nicht prüfen (gespeicherten Inhalt lesen)
     */
    public static function sanitize(array|string|null $data, ?array $files = null): array
    {
        if (is_string($data)) {
            $data = strlen($data) <= TextContent::MAX_BYTES ? json_decode($data, true) : null;
        }
        if (!is_array($data) || ($data['type'] ?? null) !== 'timeline') {
            return self::empty();
        }

        $duration = max(self::MIN_DURATION, min(self::MAX_DURATION, (int) ($data['duration'] ?? self::DEFAULT_DURATION)));

        $layers = [];
        $ids = [];
        foreach ((array) ($data['layers'] ?? []) as $index => $raw) {
            if (count($layers) >= self::MAX_LAYERS || !is_array($raw)) {
                continue;
            }
            $id = self::cleanId($raw['id'] ?? null, 'l' . ($index + 1), $ids);
            $layers[] = [
                'id'     => $id,
                'title'  => self::cleanText($raw['title'] ?? '', self::MAX_TITLE),
                'roomId' => max(0, (int) ($raw['roomId'] ?? 0)),
            ];
        }
        if (!$layers) {
            $layers = self::empty()['layers'];
        }
        $layerIds = array_column($layers, 'id');

        $clips = [];
        $clipIds = [];
        foreach ((array) ($data['clips'] ?? []) as $index => $raw) {
            if (count($clips) >= self::MAX_CLIPS || !is_array($raw)) {
                continue;
            }
            $layerId = (string) ($raw['layerId'] ?? '');
            $kind = $raw['kind'] ?? null;
            $fileId = (int) ($raw['fileId'] ?? 0);
            if (!in_array($layerId, $layerIds, true) || !in_array($kind, self::CLIP_KINDS, true) || $fileId <= 0) {
                continue;
            }
            if ($files !== null && !in_array($fileId, $files[$kind] ?? [], true)) {
                continue;
            }
            $start = max(0, min($duration, (int) round((float) ($raw['start'] ?? 0))));
            $length = round(max(1, min(self::MAX_DURATION, (float) ($raw['length'] ?? 1))), 1);
            // Ein Bild endet spätestens mit dem Ablauf; Musik ist so lang wie ihre Datei
            if ($kind === 'image') {
                $length = max(1, min($length, $duration - $start));
            }
            $clips[] = [
                'id'      => self::cleanId($raw['id'] ?? null, 'm' . ($index + 1), $clipIds),
                'layerId' => $layerId,
                'kind'    => $kind,
                'fileId'  => $fileId,
                'start'   => $start,
                'length'  => $length,
                'title'   => self::cleanText($raw['title'] ?? '', self::MAX_TITLE),
            ];
        }
        usort($clips, fn ($a, $b) => $a['start'] <=> $b['start']);

        $points = [];
        $pointIds = [];
        foreach ((array) ($data['points'] ?? []) as $index => $raw) {
            if (count($points) >= self::MAX_POINTS || !is_array($raw)) {
                continue;
            }
            $layerId = (string) ($raw['layerId'] ?? '');
            if (!in_array($layerId, $layerIds, true)) {
                continue;
            }
            $points[] = [
                'id'      => self::cleanId($raw['id'] ?? null, 'p' . ($index + 1), $pointIds),
                'layerId' => $layerId,
                'time'    => max(0, min($duration, (int) round((float) ($raw['time'] ?? 0)))),
                'title'   => self::cleanText($raw['title'] ?? '', self::MAX_TITLE),
                'note'    => self::cleanText($raw['note'] ?? '', self::MAX_NOTE),
                'color'   => in_array($raw['color'] ?? null, self::COLORS, true) ? $raw['color'] : 'default',
            ];
        }
        usort($points, fn ($a, $b) => $a['time'] <=> $b['time']);

        $characters = [];
        $characterIds = [];
        $trackIds = [];
        foreach ((array) ($data['characters'] ?? []) as $index => $raw) {
            if (count($characters) >= self::MAX_CHARACTERS || !is_array($raw)) {
                continue;
            }
            $characters[] = [
                'id'        => self::cleanId($raw['id'] ?? null, 'c' . ($index + 1), $characterIds),
                'title'     => self::cleanText($raw['title'] ?? '', self::MAX_TITLE),
                'color'     => in_array($raw['color'] ?? null, self::COLORS, true) ? $raw['color'] : 'default',
                'lineWidth' => in_array($raw['lineWidth'] ?? null, self::LINE_WIDTHS, true) ? $raw['lineWidth'] : 'normal',
                'lineStyle' => in_array($raw['lineStyle'] ?? null, self::LINE_STYLES, true) ? $raw['lineStyle'] : 'solid',
                // Rolle des verknüpften Skripts (0 = eigener Charakter), siehe withRoles()
                'roleId'    => max(0, (int) ($raw['roleId'] ?? 0)),
                'tracks'    => self::cleanTracks($raw, $layerIds, $duration, $trackIds),
            ];
        }

        return [
            'type'       => 'timeline',
            'duration'   => $duration,
            'startTime'  => self::cleanClock($data['startTime'] ?? null),
            'startNote'  => self::cleanText($data['startNote'] ?? '', self::MAX_TITLE),
            'endNote'    => self::cleanText($data['endNote'] ?? '', self::MAX_TITLE),
            'layers'     => $layers,
            'points'     => $points,
            'clips'      => $clips,
            'characters' => $characters,
        ];
    }

    /**
     * Verläufe eines Charakters (IDs über den ganzen Ablauf eindeutig); ein
     * älterer Inhalt mit `waypoints` am Charakter wird zu einem Verlauf.
     *
     * @param string[] $layerIds
     */
    private static function cleanTracks(array $character, array $layerIds, int $duration, array &$taken): array
    {
        $raw = is_array($character['tracks'] ?? null)
            ? $character['tracks']
            : (is_array($character['waypoints'] ?? null) ? [['waypoints' => $character['waypoints']]] : []);
        $tracks = [];
        foreach ($raw as $track) {
            if (count($tracks) >= self::MAX_TRACKS || !is_array($track)) {
                continue;
            }
            $waypoints = self::cleanWaypoints($track['waypoints'] ?? [], $layerIds, $duration);
            if (!$waypoints) {
                continue;
            }
            $tracks[] = [
                'id'         => self::cleanId($track['id'] ?? null, 't' . (count($taken) + 1), $taken),
                // Bereich vom Beginn des Ablaufs bis zum ersten Wegpunkt
                'startArea'  => !empty($track['startArea']),
                'startLabel' => !empty($track['startArea']) ? self::cleanText($track['startLabel'] ?? '', self::MAX_AREA_LABEL) : '',
                'waypoints'  => $waypoints,
            ];
        }
        // Nummeriert wird nach dem Start: von oben nach unten (Ebene des ersten
        // Wegpunkts), in derselben Ebene der frühere zuerst — "Durchlauf 1, 2, …"
        $order = array_flip($layerIds);
        $keys = array_keys($tracks);
        usort($keys, fn ($a, $b) => [$order[$tracks[$a]['waypoints'][0]['layerId']], $tracks[$a]['waypoints'][0]['time'], $a]
            <=> [$order[$tracks[$b]['waypoints'][0]['layerId']], $tracks[$b]['waypoints'][0]['time'], $b]);
        return array_map(fn ($key) => $tracks[$key], $keys);
    }

    /**
     * Wegpunkte eines Verlaufs: nur bekannte Ebenen, Zeiten im Ablauf, nach
     * Zeit sortiert. Zwei zur selben Zeit sagen dasselbe — der spätere bleibt.
     * Gleiche Ebenen hintereinander bleiben erhalten: sie halten den Charakter
     * dort, bis der Übergang zur nächsten Ebene beginnt.
     *
     * @param string[] $layerIds
     */
    private static function cleanWaypoints(mixed $raw, array $layerIds, int $duration): array
    {
        $points = [];
        foreach ((array) $raw as $entry) {
            if (count($points) >= self::MAX_WAYPOINTS || !is_array($entry)) {
                continue;
            }
            $layerId = (string) ($entry['layerId'] ?? '');
            if (!in_array($layerId, $layerIds, true)) {
                continue;
            }
            $points[] = [
                'time'    => max(0, min($duration, (int) round((float) ($entry['time'] ?? 0)))),
                'layerId' => $layerId,
                'area'    => !empty($entry['area']),
                'label'   => !empty($entry['area']) ? self::cleanText($entry['label'] ?? '', self::MAX_AREA_LABEL) : '',
            ];
        }
        usort($points, fn ($a, $b) => $a['time'] <=> $b['time']);

        // Gleiche Zeiten: der spätere Eintrag gewinnt (erneutes Bereinigen
        // ändert dann nichts mehr)
        $clean = [];
        foreach ($points as $point) {
            $last = $clean[count($clean) - 1] ?? null;
            if ($last && $last['time'] === $point['time']) {
                $clean[count($clean) - 1] = $point;
                continue;
            }
            $clean[] = $point;
        }
        return $clean;
    }

    // ── Rollen eines Skripts ────────────────────────────────────────────

    /**
     * Charaktere mit den Rollen eines Skripts abgleichen. Das Skript gibt vor,
     * wer vorkommt: jede Rolle wird zu einem Charakter (Name folgt der Rolle),
     * neue Rollen kommen dazu. Ein noch freier Charakter mit demselben Namen
     * übernimmt die Rolle, statt doppelt zu erscheinen — so lässt sich ein
     * bestehender Zeitablauf nachträglich an ein Skript hängen.
     *
     * Eigene Charaktere (ohne Rolle) bleiben unangetastet, und eine gelöschte
     * Rolle macht ihren Charakter wieder zu einem eigenen, statt seinen Weg
     * wegzuwerfen; wird die Rolle neu angelegt, findet er über den Namen zurück.
     *
     * @param array<int,string> $roles RollenID => Titel, in der Reihenfolge des Skripts
     */
    public static function withRoles(array $timeline, array $roles): array
    {
        $characters = array_values($timeline['characters'] ?? []);
        $taken = []; // RollenID => Index in $characters

        foreach ($characters as $index => $character) {
            $roleId = (int) ($character['roleId'] ?? 0);
            // Unbekannte (gelöschte) oder doppelte Rolle: wieder ein eigener Charakter
            $characters[$index]['roleId'] = $roleId && isset($roles[$roleId]) && !isset($taken[$roleId]) ? $roleId : 0;
            if ($characters[$index]['roleId']) {
                $taken[$roleId] = $index;
            }
        }

        foreach ($roles as $roleId => $title) {
            if (isset($taken[$roleId])) {
                continue;
            }
            $index = self::findByName($characters, $title);
            if ($index !== null) {
                $characters[$index]['roleId'] = $roleId;
                $taken[$roleId] = $index;
            }
        }

        $ids = array_fill_keys(array_column($characters, 'id'), true);
        foreach ($roles as $roleId => $title) {
            if (isset($taken[$roleId]) || count($characters) >= self::MAX_CHARACTERS) {
                continue;
            }
            $id = self::cleanId(null, 'c' . (count($ids) + 1), $ids);
            $characters[] = [
                'id'        => $id,
                'title'     => $title,
                'color'     => self::nextColor($characters),
                'lineWidth' => 'normal',
                'lineStyle' => 'solid',
                'roleId'    => $roleId,
                'tracks'    => [],
            ];
            $taken[$roleId] = count($characters) - 1;
        }

        // Der Name steht im Skript
        foreach ($taken as $roleId => $index) {
            $characters[$index]['title'] = $roles[$roleId];
        }

        $timeline['characters'] = $characters;
        return $timeline;
    }

    /** Ohne Skript gehört kein Charakter zu einer Rolle */
    public static function withoutRoles(array $timeline): array
    {
        foreach ($timeline['characters'] ?? [] as $index => $character) {
            $timeline['characters'][$index]['roleId'] = 0;
        }
        return $timeline;
    }

    /** Erster noch freier Charakter mit diesem Namen (Groß-/Kleinschreibung egal) */
    private static function findByName(array $characters, string $title): ?int
    {
        $needle = mb_strtolower(trim($title));
        if ($needle === '') {
            return null;
        }
        foreach ($characters as $index => $character) {
            if (!($character['roleId'] ?? 0) && mb_strtolower(trim((string) $character['title'])) === $needle) {
                return $index;
            }
        }
        return null;
    }

    /** Farbe des nächsten Eintrags (bisher ungenutzte zuerst, wie im Frontend) */
    private static function nextColor(array $entries): string
    {
        $used = array_column($entries, 'color');
        foreach (self::PALETTE as $color) {
            if (!in_array($color, $used, true)) {
                return $color;
            }
        }
        return self::PALETTE[count($entries) % count(self::PALETTE)];
    }

    /** Eindeutige, kurze ID; Unbrauchbares wird durch $fallback ersetzt */
    private static function cleanId(mixed $raw, string $fallback, array &$taken): string
    {
        $id = is_string($raw) && preg_match('/^[A-Za-z0-9_-]{1,40}$/', $raw) ? $raw : $fallback;
        while (isset($taken[$id])) {
            $id .= '_';
        }
        $taken[$id] = true;
        return $id;
    }

    private static function cleanText(mixed $value, int $max): string
    {
        if (!is_scalar($value)) {
            return '';
        }
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $value) ?? '';
        return mb_substr(trim($text), 0, $max);
    }

    /** "20:00" oder null */
    private static function cleanClock(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])$/', trim($value), $m)) {
            return null;
        }
        return $m[1] . ':' . $m[2];
    }

    // ── Anzeige ─────────────────────────────────────────────────────────

    /** 150 → "2:30", 3750 → "1:02:30" (wie formatTimelineTime() in utils/timelineModel.js) */
    public static function formatTime(int $seconds): string
    {
        $seconds = max(0, $seconds);
        $minutes = intdiv($seconds, 60);
        $rest = sprintf('%02d', $seconds % 60);
        return $minutes < 60
            ? $minutes . ':' . $rest
            : intdiv($minutes, 60) . ':' . sprintf('%02d', $minutes % 60) . ':' . $rest;
    }

    /** Ebene eines Punkts */
    public static function layerOf(array $timeline, string $layerId): ?array
    {
        foreach ($timeline['layers'] ?? [] as $layer) {
            if ($layer['id'] === $layerId) {
                return $layer;
            }
        }
        return null;
    }

    /**
     * Zeilen für CSV und Export: erst die Punkte (Zeit, Ebene, Titel, Notiz),
     * nach einer Leerzeile die Wege der Charaktere (Zeit, Ebene, Charakter, Bereich).
     */
    public static function toRows(array $timeline): array
    {
        $rows = [['Zeit', 'Ebene', 'Titel', 'Notiz']];
        foreach ($timeline['points'] ?? [] as $point) {
            $rows[] = [
                self::formatTime((int) $point['time']),
                (string) (self::layerOf($timeline, $point['layerId'])['title'] ?? ''),
                (string) $point['title'],
                (string) $point['note'],
            ];
        }

        $waypoints = [];
        foreach ($timeline['characters'] ?? [] as $character) {
            $tracks = $character['tracks'] ?? [];
            foreach ($tracks as $number => $track) {
                foreach ($track['waypoints'] as $waypoint) {
                    $waypoints[] = [
                        self::formatTime((int) $waypoint['time']),
                        (string) (self::layerOf($timeline, $waypoint['layerId'])['title'] ?? ''),
                        // Mehrere Verläufe eines Charakters auseinanderhalten
                        $character['title'] . (count($tracks) > 1 ? ' (' . ($number + 1) . ')' : ''),
                        $waypoint['area'] ? ($waypoint['label'] !== '' ? $waypoint['label'] : 'Bereich') : '',
                    ];
                }
            }
        }
        if ($waypoints) {
            $rows[] = ['', '', '', ''];
            $rows[] = ['Zeit', 'Ebene', 'Charakter', 'Bereich'];
            foreach ($waypoints as $row) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    /** Reiner Text für die Volltextsuche */
    public static function plainText(array $timeline): string
    {
        $parts = array_filter([
            (string) ($timeline['startNote'] ?? ''),
            (string) ($timeline['endNote'] ?? ''),
            implode(', ', array_filter(array_column($timeline['layers'] ?? [], 'title'))),
            implode(', ', array_filter(array_column($timeline['characters'] ?? [], 'title'))),
        ]);
        foreach ($timeline['clips'] ?? [] as $clip) {
            if ($clip['title'] !== '') {
                $parts[] = trim(self::formatTime((int) $clip['start']) . ' ' . $clip['title']);
            }
        }
        foreach ($timeline['points'] ?? [] as $point) {
            $layer = self::layerOf($timeline, $point['layerId']);
            $parts[] = trim(sprintf(
                '%s %s %s %s',
                self::formatTime((int) $point['time']),
                $layer['title'] ?? '',
                $point['title'],
                $point['note']
            ));
        }
        return implode("\n", $parts);
    }
}
