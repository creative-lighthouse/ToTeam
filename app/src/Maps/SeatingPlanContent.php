<?php

namespace App\Maps;

use App\Photos\PhotoStorageConfig;

/**
 * Inhalt eines Sitzplans (`Map.Type` = seating, JSON in `Map.BoardContent`):
 *
 *   {
 *     items:    [{id, type, x, y, width, height, rotation, …}],
 *     walls:    [{id, points: [[x, y], …], thickness}],
 *     settings: {lockImages: bool}
 *   }
 *
 * Elementtypen (Gegenstück: app/client/src/vue/utils/seatingItems.js):
 *  - seat:  Sitz mit Lehne, `shape` round|square, `row` (Reihe oder Gruppe, z.B. "A"
 *           oder "Tisch 4") und `label` (Platz). Ungedreht schaut der Sitz nach oben
 *           (zur Bühne), die Lehne liegt unten — gedreht wird über `rotation`.
 *  - table: Tisch, `shape` round|oval|rect, bei rect mit Eckenrundung `radius`.
 *  - label: Beschriftung oder Bereich (z.B. "Bühne"), `color` = Board-Farbe oder 'none'.
 *  - image: Grundriss im Hintergrund (`imageId` → BoardImage), `opacity`.
 *
 * Die `id` eines Sitzes ist seine feste Kennung: Buchungen (TicketBookingSeat.SeatID)
 * verweisen darauf. Wer einen Sitz löscht und neu anlegt, bekommt einen neuen Platz.
 */
class SeatingPlanContent
{
    public const ITEM_TYPES = ['seat', 'table', 'label', 'image'];

    public const SEAT_SHAPES = ['round', 'square'];

    public const TABLE_SHAPES = ['round', 'oval', 'rect'];

    /** Board-Farben wie in MapsApiController::BOARD_ITEM_COLORS, dazu 'none' = nur Text */
    public const LABEL_COLORS = ['none', 'default', 'gray', 'red', 'orange', 'yellow', 'green', 'teal', 'blue', 'purple', 'pink'];

    public const MAX_ITEMS = 3000;
    public const MAX_WALLS = 500;
    public const MAX_WALL_POINTS = 200;
    public const MIN_SIZE = 10;
    public const MAX_SIZE = 4000;
    public const MAX_TABLE_RADIUS = 400;
    public const MIN_WALL_THICKNESS = 2;
    public const MAX_WALL_THICKNESS = 60;
    private const COORDINATE_LIMIT = 100000;

    /**
     * Gespeicherten Inhalt lesen. Fehlende oder kaputte Teile ergeben leere Listen.
     *
     * @return array{items: array<int, array>, walls: array<int, array>, settings: array}
     */
    public static function decode(Map $map): array
    {
        $decoded = json_decode((string) $map->BoardContent, true);
        if (!is_array($decoded) || array_is_list($decoded)) {
            return ['items' => [], 'walls' => [], 'settings' => self::cleanSettings([])];
        }

        return [
            'items' => array_values(array_filter((array) ($decoded['items'] ?? []), 'is_array')),
            'walls' => array_values(array_filter((array) ($decoded['walls'] ?? []), 'is_array')),
            'settings' => self::cleanSettings($decoded['settings'] ?? []),
        ];
    }

    /**
     * Vom Client geschickten Inhalt prüfen und bereinigen. Unbekannte Typen,
     * Formen oder Farben fallen auf den Standard zurück; Bilder, die nicht zu
     * diesem Plan gehören, und Wände mit weniger als zwei Punkten fallen weg.
     *
     * @param array<int, int> $imageIDs Bilder dieses Plans (BoardImage)
     * @return array{items: array, walls: array, settings: array, usedImageIDs: array<int, int>}|string Fehlermeldung
     */
    public static function clean(mixed $items, mixed $walls, mixed $settings, array $imageIDs): array|string
    {
        if (!is_array($items) || count($items) > self::MAX_ITEMS) {
            return 'Ungültige oder zu viele Elemente.';
        }
        if (!is_array($walls) || count($walls) > self::MAX_WALLS) {
            return 'Ungültige oder zu viele Wände.';
        }

        $cleanItems = [];
        $ids = [];
        $usedImageIDs = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                return 'Ungültiges Element.';
            }
            $id = self::cleanID($item['id'] ?? '');
            if ($id === '' || isset($ids[$id])) {
                return 'Ungültige oder doppelte Element-ID.';
            }
            $type = in_array($item['type'] ?? '', self::ITEM_TYPES, true) ? (string) $item['type'] : 'seat';
            $clean = [
                'id' => $id,
                'type' => $type,
                'x' => self::coordinate($item['x'] ?? 0),
                'y' => self::coordinate($item['y'] ?? 0),
                'width' => self::size($item['width'] ?? 40),
                'height' => self::size($item['height'] ?? 40),
                'rotation' => fmod(fmod((float) ($item['rotation'] ?? 0), 360) + 360, 360),
            ];

            switch ($type) {
                case 'seat':
                    $clean['shape'] = in_array($item['shape'] ?? '', self::SEAT_SHAPES, true) ? $item['shape'] : 'square';
                    $clean['row'] = self::text($item['row'] ?? '', 40);
                    $clean['label'] = self::text($item['label'] ?? '', 20);
                    break;
                case 'table':
                    $clean['shape'] = in_array($item['shape'] ?? '', self::TABLE_SHAPES, true) ? $item['shape'] : 'rect';
                    $clean['radius'] = max(0, min(self::MAX_TABLE_RADIUS, (float) ($item['radius'] ?? 0)));
                    $clean['label'] = self::text($item['label'] ?? '', 60);
                    break;
                case 'label':
                    $clean['color'] = in_array($item['color'] ?? '', self::LABEL_COLORS, true) ? $item['color'] : 'none';
                    $clean['label'] = self::text($item['label'] ?? '', 200);
                    $clean['fontSize'] = max(8, min(200, (float) ($item['fontSize'] ?? 18)));
                    break;
                case 'image':
                    $imageID = (int) ($item['imageId'] ?? 0);
                    // Bild fehlt (noch im Hochladen oder fremd): Element still weglassen
                    if (!in_array($imageID, $imageIDs, true)) {
                        continue 2;
                    }
                    $usedImageIDs[$imageID] = $imageID;
                    $clean['imageId'] = $imageID;
                    $clean['opacity'] = max(0.1, min(1.0, (float) ($item['opacity'] ?? 1)));
                    break;
            }

            $ids[$id] = true;
            $cleanItems[] = $clean;
        }

        $cleanWalls = [];
        $wallIDs = [];
        foreach ($walls as $wall) {
            if (!is_array($wall)) {
                continue;
            }
            $id = self::cleanID($wall['id'] ?? '');
            if ($id === '' || isset($wallIDs[$id]) || isset($ids[$id])) {
                continue;
            }
            $points = [];
            foreach (array_slice((array) ($wall['points'] ?? []), 0, self::MAX_WALL_POINTS) as $point) {
                if (is_array($point) && is_numeric($point[0] ?? null) && is_numeric($point[1] ?? null)) {
                    $points[] = [self::coordinate($point[0]), self::coordinate($point[1])];
                }
            }
            if (count($points) < 2) {
                continue;
            }
            $wallIDs[$id] = true;
            $cleanWalls[] = [
                'id' => $id,
                'points' => $points,
                'thickness' => max(self::MIN_WALL_THICKNESS, min(self::MAX_WALL_THICKNESS, (float) ($wall['thickness'] ?? 8))),
            ];
        }

        return [
            'items' => $cleanItems,
            'walls' => $cleanWalls,
            'settings' => self::cleanSettings($settings),
            'usedImageIDs' => array_values($usedImageIDs),
        ];
    }

    /**
     * Kopie eines Sitzplans anlegen — z.B. einen vorbereiteten Saal (Sitzplan einer
     * Organisation) für ein Event. Sitze behalten ihre ids; Buchungen hängen an den
     * Vorstellungen des Events und damit an der Kopie, nie an der Vorlage.
     *
     * Grundriss-Bilder werden als eigene Datei in den Bunny-Speicher der Ziel-
     * Organisation kopiert (nicht geteilt): so kann das Löschen der Kopie die Datei
     * der Vorlage nicht mitnehmen, und es klappt auch zwischen Organisationen.
     * Fehlt ein Speicher oder schlägt das Kopieren fehl, fällt das Bild weg
     * (`droppedImages`).
     *
     * @return array{plan: Map, droppedImages: int}
     */
    public static function copy(Map $source, int $organizationID, int $eventID, string $title, int $authorID): array
    {
        $content = self::decode($source);
        $plan = Map::create([
            'Title' => $title,
            'Type' => Map::TYPE_SEATING,
            'ShortText' => $source->ShortText,
            'BoardContent' => '[]',
            'ParentID' => $organizationID,
            'EventID' => $eventID,
            'AuthorID' => $authorID,
            'Active' => true,
        ]);
        $plan->write();

        $images = self::copyImages($source, $plan, $content['items'], $authorID);
        $items = [];
        $dropped = 0;
        foreach ($content['items'] as $item) {
            if (($item['type'] ?? '') === 'image') {
                $newID = $images[(int) ($item['imageId'] ?? 0)] ?? null;
                if (!$newID) {
                    $dropped++;
                    continue;
                }
                $item['imageId'] = $newID;
            }
            $items[] = $item;
        }

        $plan->BoardContent = json_encode([
            'items' => $items,
            'walls' => $content['walls'],
            'settings' => $content['settings'],
        ]);
        $plan->write();

        return ['plan' => $plan, 'droppedImages' => $dropped];
    }

    /**
     * Die von `items` benutzten Bilder der Vorlage in den Speicher des neuen Plans kopieren.
     *
     * @return array<int, int> alte BoardImage-ID => neue
     */
    private static function copyImages(Map $source, Map $target, array $items, int $authorID): array
    {
        $usedIDs = [];
        foreach ($items as $item) {
            if (($item['type'] ?? '') === 'image' && (int) ($item['imageId'] ?? 0) > 0) {
                $usedIDs[(int) $item['imageId']] = true;
            }
        }
        if (!$usedIDs) {
            return [];
        }
        $from = PhotoStorageConfig::forOrganization((int) $source->ParentID);
        $to = PhotoStorageConfig::forOrganization((int) $target->ParentID);
        if (!$from || !$from->isComplete() || !$to || !$to->isComplete()) {
            return [];
        }

        $map = [];
        $images = BoardImage::get()->filter(['MapID' => $source->ID, 'ID' => array_keys($usedIDs)]);
        foreach ($images as $image) {
            $extension = pathinfo((string) $image->StoragePath, PATHINFO_EXTENSION) ?: 'jpg';
            $copy = BoardImage::create([
                'MapID' => $target->ID,
                'UploadedByID' => $authorID,
                'StoragePath' => sprintf('boards/%d/%d/%s.%s', $target->ParentID, $target->ID, bin2hex(random_bytes(16)), $extension),
                'Hash' => $image->Hash,
                'Width' => $image->Width,
                'Height' => $image->Height,
                'FileSize' => $image->FileSize,
            ]);
            $tmp = tempnam(sys_get_temp_dir(), 'seating');
            try {
                file_put_contents($tmp, $from->client()->download($image->StoragePath));
                $mime = mime_content_type($tmp) ?: 'image/jpeg';
                $to->client()->upload($tmp, $copy->StoragePath, $mime);
                $copy->write();
                $map[(int) $image->ID] = (int) $copy->ID;
            } catch (\RuntimeException) {
                // Bild fällt weg, der Rest des Plans wird trotzdem kopiert
            } finally {
                @unlink($tmp);
            }
        }
        return $map;
    }

    /**
     * Alle Sitze des Plans: id => ['id', 'row', 'label', 'display'].
     *
     * @return array<string, array{id: string, row: string, label: string, display: string}>
     */
    public static function seats(Map $map): array
    {
        $seats = [];
        foreach (self::decode($map)['items'] as $item) {
            if (($item['type'] ?? '') !== 'seat' || !isset($item['id'])) {
                continue;
            }
            $id = (string) $item['id'];
            $row = (string) ($item['row'] ?? '');
            $label = (string) ($item['label'] ?? '');
            $seats[$id] = ['id' => $id, 'row' => $row, 'label' => $label, 'display' => self::seatDisplay($row, $label)];
        }
        return $seats;
    }

    /**
     * "Reihe A, Platz 12". Kurze Reihenangaben (bis 3 Zeichen, z.B. "A", "12") gelten
     * als Reihe, längere stehen für sich ("Tisch 4, Platz 2", "Loge links, Platz 1").
     * Ohne Reihe "Platz 12", ganz ohne Angaben "Platz ohne Nummer".
     * Gegenstück: seatDisplay() in app/client/src/vue/utils/seatingItems.js
     */
    public static function seatDisplay(string $row, string $label): string
    {
        $row = trim($row);
        $label = trim($label);
        if ($row === '' && $label === '') {
            return 'Platz ohne Nummer';
        }
        if ($row === '') {
            return 'Platz ' . $label;
        }
        $group = mb_strlen($row) <= 3 ? 'Reihe ' . $row : $row;
        return $group . ($label === '' ? '' : ', Platz ' . $label);
    }

    /** Zahl der Sitze im Plan (für die Übersicht) */
    public static function seatCount(Map $map): int
    {
        return count(self::seats($map));
    }

    /** Für die Kachel in der Übersicht: nur Geometrie, ohne Beschriftungen, gekappt */
    public static function preview(Map $map, int $maxItems = 400): array
    {
        $content = self::decode($map);
        $keys = ['id', 'type', 'shape', 'x', 'y', 'width', 'height', 'rotation', 'radius', 'color'];
        $items = [];
        foreach ($content['items'] as $item) {
            if (($item['type'] ?? '') === 'image') {
                continue;
            }
            $items[] = array_intersect_key($item, array_flip($keys));
            if (count($items) >= $maxItems) {
                break;
            }
        }
        return ['items' => $items, 'walls' => array_slice($content['walls'], 0, 100)];
    }

    private static function cleanSettings(mixed $settings): array
    {
        $settings = is_array($settings) ? $settings : [];
        return ['lockImages' => (bool) ($settings['lockImages'] ?? false)];
    }

    private static function cleanID(mixed $value): string
    {
        return mb_substr(trim((string) $value), 0, 80);
    }

    private static function coordinate(mixed $value): float
    {
        return max(-self::COORDINATE_LIMIT, min(self::COORDINATE_LIMIT, (float) $value));
    }

    private static function size(mixed $value): float
    {
        return max(self::MIN_SIZE, min(self::MAX_SIZE, (float) $value));
    }

    private static function text(mixed $value, int $max): string
    {
        return mb_substr(trim((string) $value), 0, $max);
    }
}
