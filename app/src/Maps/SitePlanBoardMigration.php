<?php

namespace App\Maps;

use App\Rooms\Room;
use App\Teams\OrgEventItemPlacement;
use App\Teams\OrgPermissions;
use App\Teams\OrgRole;
use App\Text\TextPlanPages;
use SilverStripe\ORM\DB;

/**
 * Wandelt alte Lagepläne (Map ohne Typ board/seating: Hintergrundbild, MapLayer mit
 * MapPOI, Eckkoordinaten) in Boards um — Plan `docs/plan-board-lageplan.md`, Phase 6.
 * Läuft bei jedem dev/build und ist idempotent: umgewandelte Pläne sind danach Boards.
 *
 * Je Plan:
 *  - Maßstab (keine Begrenzung des Boards): das Hintergrundbild bekommt die längere Seite {@see FRAME_SIZE} Board-Pixel; Positionen
 *    "lat,lng" im Eckrahmen ({@see coordinateFrame()}) werden zu Board-Pixeln.
 *  - Hintergrund → gesperrtes Bild auf der untersten Ebene „Plan“, Ebenen-Bilder als Bild
 *    unten auf ihrer Ebene. Die Dateien bleiben vorerst lokal (`BoardImage.LegacyFile`);
 *    {@see MoveLegacyBoardImagesJob} zieht sie in den Bunny-Speicher der Organisation um.
 *  - MapLayer → Ebene (Hex-Farbe → Board-Farbschlüssel, inaktiv → standardmäßig aus),
 *    Marker/Raummarker → `marker`, Flächen → `area`. Die Flächen-Zeilen in MapPOI werden zum
 *    Index des Boards umgehängt (gleiche IDs, Fototags bleiben). Ausgeblendete Marker kommen
 *    auf eine eigene, standardmäßig ausgeblendete Ebene.
 *  - echte Eckkoordinaten → 4 Passpunkte an den Bildecken (affin, wie bisher gezeichnet).
 *  - platzierte Objekte (OrgEventItemPlacement) → "x,y" in Board-Pixeln.
 *  - Seitentyp siteplan → board.
 * Danach werden die alten MapLayer- und Marker-Zeilen gelöscht ({@see removeLegacyLayers()}).
 *
 * Rechte: NOTES_SITEPLANS_VIEW/EDIT gehen in NOTES_BOARDS_VIEW/EDIT auf.
 */
class SitePlanBoardMigration
{
    /** Längere Seite des Plans in Board-Pixeln (= größte erlaubte Elementgröße) */
    public const FRAME_SIZE = 2000;

    /** Marker: 40×40, Spitze unten in der Mitte (utils/boardItems.js markerTip()) */
    private const MARKER_SIZE = 40;
    private const MIN_SIZE = 40;

    /** Board-Farben mit Farbton (Grad) — Grau für ungesättigte Farben */
    private const HUES = [
        'red' => 0, 'orange' => 30, 'yellow' => 52, 'green' => 120,
        'teal' => 175, 'blue' => 215, 'purple' => 270, 'pink' => 325,
    ];

    /** @return array{plans: int, roles: int, layers: int} */
    public static function run(): array
    {
        $stats = ['plans' => 0, 'roles' => self::mergePermissions()];
        $maps = Map::get()->exclude('Type', [Map::TYPE_BOARD, Map::TYPE_SEATING]);
        foreach ($maps as $map) {
            self::migrate($map);
            $stats['plans']++;
        }
        $stats['layers'] = self::removeLegacyLayers();
        // Auch spätere Läufe: Organisationen, die inzwischen Speicher haben, ziehen um
        MoveLegacyBoardImagesJob::queue();
        return $stats;
    }

    /**
     * Alte Ebenen umgewandelter Pläne samt ihrer Marker löschen (steht alles im
     * BoardContent; Flächen sind vorher zu Index-Zeilen ohne Ebene geworden). Bilder bleiben,
     * sie hängen als LegacyFile an den Board-Bildern.
     */
    public static function removeLegacyLayers(): int
    {
        // Alles außer Ebenen noch nicht umgewandelter Pläne — auch verwaiste von gelöschten Plänen
        $pending = Map::get()->exclude('Type', [Map::TYPE_BOARD, Map::TYPE_SEATING])->column('ID');
        $layers = MapLayer::get()->exclude('ParentID', $pending ?: [0]);
        $count = 0;
        foreach ($layers as $layer) {
            $layer->delete();
            $count++;
        }
        // Verwaiste Marker (Ebene gibt es nicht mehr, kein Index eines Boards)
        foreach (MapPOI::get()->filter(['BoardID' => 0, 'ParentID:GreaterThan' => 0])->exclude('ParentID', MapLayer::get()->column('ID') ?: [0]) as $poi) {
            $poi->delete();
        }
        return $count;
    }

    /** Rechte des früheren Bereichs "Lagepläne" (die Konstanten gibt es nicht mehr) */
    public const LEGACY_VIEW = 'NOTES_SITEPLANS_VIEW';
    public const LEGACY_EDIT = 'NOTES_SITEPLANS_EDIT';

    /** NOTES_SITEPLANS_* → NOTES_BOARDS_* (Vereinigung je Rolle); liefert die Zahl geänderter Rollen */
    public static function mergePermissions(): int
    {
        $pairs = [
            self::LEGACY_VIEW => OrgPermissions::NOTES_BOARDS_VIEW,
            self::LEGACY_EDIT => OrgPermissions::NOTES_BOARDS_EDIT,
        ];
        $changed = 0;
        foreach (OrgRole::get() as $role) {
            $codes = $role->getPermissionCodes();
            if (!array_intersect(array_keys($pairs), $codes)) {
                continue;
            }
            $next = [];
            foreach ($codes as $code) {
                $next[] = $pairs[$code] ?? $code;
            }
            $next = array_values(array_unique($next));
            sort($next);
            DB::prepared_query('UPDATE "OrgRole" SET "Permissions" = ? WHERE "ID" = ?', [json_encode($next), $role->ID]);
            $changed++;
        }
        return $changed;
    }

    public static function migrate(Map $map): void
    {
        $frame = self::frame($map);
        [$width, $height] = $frame['size'];
        $toPixels = fn (?array $latLng) => $latLng ? self::toPixels($latLng, $frame) : null;

        $layers = [];
        $items = [];
        $usedRooms = array_map('intval', Room::get()->filter('OrganizationID', (int) $map->ParentID)->column('ID'));

        // Unterste Ebene "Plan" mit dem Hintergrundbild
        $background = $map->BackgroundImage();
        if ($background && $background->exists()) {
            $layers[] = self::layer('plan', 'Plan', 'gray', false, true);
            $items[] = self::imageItem('plan-image', self::legacyImage($map, $background), 'plan', $width, $height);
        }

        $hiddenLayer = null;
        foreach ($map->MapLayers() as $mapLayer) {
            $layerID = 'layer-' . $mapLayer->ID;
            $layers[] = self::layer($layerID, (string) $mapLayer->Title, self::colorKey((string) $mapLayer->LayerColor), !$mapLayer->Active, false);
            $layerImage = $mapLayer->Image();
            if ($layerImage && $layerImage->exists()) {
                $items[] = self::imageItem('layer-image-' . $mapLayer->ID, self::legacyImage($map, $layerImage), $layerID, $width, $height);
            }
            foreach ($mapLayer->POIs() as $poi) {
                $target = $layerID;
                if (!$poi->Active) {
                    $hiddenLayer ??= self::layer('hidden-markers', 'Ausgeblendete Marker', 'gray', true, false);
                    $target = $hiddenLayer['id'];
                }
                $item = $poi->Type === 'area'
                    ? self::areaItem($poi, $frame, $target, (int) $map->ID)
                    : self::markerItem($poi, $toPixels(self::parseCoordinates($poi->Coordinates)), $target, $usedRooms);
                if ($item) {
                    $items[] = $item;
                }
            }
        }
        if ($hiddenLayer) {
            $layers[] = $hiddenLayer;
        }
        if (!$layers) {
            $layers[] = self::layer('default', 'Ebene 1', 'blue', false, false);
        }

        $content = ['items' => $items, 'connections' => [], 'layers' => $layers, 'geo' => self::geo($map, $width, $height)];

        // Platzierte Objekte der Events: "lat,lng" → "x,y"
        foreach (OrgEventItemPlacement::get()->filter('MapID', $map->ID) as $placement) {
            $point = $toPixels(self::parseCoordinates($placement->Coordinates));
            $placement->Coordinates = $point ? round($point[0], 1) . ',' . round($point[1], 1) : null;
            if (!$point) {
                $placement->MapID = 0;
            }
            $placement->write();
        }

        TextPlanPages::$suspended = true;
        try {
            $map->Type = Map::TYPE_BOARD;
            $map->BoardContent = json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $map->BoardVersion = (int) $map->BoardVersion + 1;
            $map->write();
        } finally {
            TextPlanPages::$suspended = false;
        }
        DB::prepared_query('UPDATE "TextPage" SET "Type" = ? WHERE "MapID" = ? AND "Type" = ?', ['board', $map->ID, 'siteplan']);
        MapPOI::syncBoardAreas($map, $items);
    }

    /**
     * Rahmen des Plans: Größe in Board-Pixeln und die drei Ecken UL/UR/LL als [lat, lng].
     *
     * @return array{size: array{0: float, 1: float}, corners: array<int, array{0: float, 1: float}>}
     */
    private static function frame(Map $map): array
    {
        $corners = self::coordinateFrame($map) ?? [[0.5, -0.5], [0.5, 0.5], [-0.5, -0.5]];
        $image = $map->BackgroundImage();
        if ($image && $image->exists() && $image->getWidth() && $image->getHeight()) {
            $aspect = $image->getWidth() / $image->getHeight();
        } else {
            // Ohne Bild: Seitenverhältnis aus den Ecken (in Metern, Längengrade schrumpfen nach Norden)
            $scale = cos(deg2rad($corners[0][0]));
            $across = hypot(($corners[1][0] - $corners[0][0]), ($corners[1][1] - $corners[0][1]) * $scale);
            $down = hypot(($corners[2][0] - $corners[0][0]), ($corners[2][1] - $corners[0][1]) * $scale);
            $aspect = $down > 0 ? $across / $down : 1.0;
        }
        $width = $aspect >= 1 ? self::FRAME_SIZE : round(self::FRAME_SIZE * $aspect);
        $height = $aspect >= 1 ? round(self::FRAME_SIZE / $aspect) : self::FRAME_SIZE;
        return ['size' => [(float) max(self::MIN_SIZE, $width), (float) max(self::MIN_SIZE, $height)], 'corners' => $corners];
    }

    /**
     * Eckpunkte UL/UR/LL als [lat, lng] des Systems, in dem alte Lagepläne ihre Marker
     * speicherten: die vier Eckkoordinaten, sonst ein künstliches System um (0,0) aus dem
     * Seitenverhältnis des Hintergrundbilds (wie früher js/maprenderer.js). Null, wenn weder noch.
     *
     * @return array{0: float[], 1: float[], 2: float[]}|null
     */
    private static function coordinateFrame(Map $map): ?array
    {
        $parsed = array_map([self::class, 'parseCoordinates'], [
            'UL' => $map->CoordinatesUpperLeft,
            'UR' => $map->CoordinatesUpperRight,
            'LL' => $map->CoordinatesLowerLeft,
            'LR' => $map->CoordinatesLowerRight,
        ]);
        if (!in_array(null, $parsed, true)) {
            return [$parsed['UL'], $parsed['UR'], $parsed['LL']];
        }

        $image = $map->BackgroundImage();
        if (!$image || !$image->exists() || !$image->getWidth() || !$image->getHeight()) {
            return null;
        }
        $halfW = 0.5;
        $halfH = $halfW / ($image->getWidth() / $image->getHeight());
        return [[$halfH, -$halfW], [$halfH, $halfW], [-$halfH, -$halfW]];
    }

    /** "lat,lng" → [lat, lng] oder null */
    private static function parseCoordinates(?string $value): ?array
    {
        if (!$value || !preg_match('/^\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*$/', $value, $m)) {
            return null;
        }
        return [(float) $m[1], (float) $m[2]];
    }

    /** [lat, lng] im Eckrahmen → [x, y] in Board-Pixeln (P = UL + u·(UR−UL) + v·(LL−UL)) */
    private static function toPixels(array $point, array $frame): ?array
    {
        [$ul, $ur, $ll] = $frame['corners'];
        $ax = $ur[0] - $ul[0];
        $ay = $ur[1] - $ul[1];
        $bx = $ll[0] - $ul[0];
        $by = $ll[1] - $ul[1];
        $det = $ax * $by - $bx * $ay;
        if (abs($det) < 1e-18) {
            return null;
        }
        $px = $point[0] - $ul[0];
        $py = $point[1] - $ul[1];
        $u = ($px * $by - $bx * $py) / $det;
        $v = ($ax * $py - $px * $ay) / $det;
        return [$u * $frame['size'][0], $v * $frame['size'][1]];
    }

    /** Echte Eckkoordinaten → Passpunkte an den Bildecken */
    private static function geo(Map $map, float $width, float $height): ?array
    {
        $corners = [
            [0, 0, $map->CoordinatesUpperLeft],
            [$width, 0, $map->CoordinatesUpperRight],
            [0, $height, $map->CoordinatesLowerLeft],
            [$width, $height, $map->CoordinatesLowerRight],
        ];
        $points = [];
        foreach ($corners as $index => [$x, $y, $value]) {
            $latLng = self::parseCoordinates($value);
            if (!$latLng) {
                return null;
            }
            $points[] = ['id' => 'corner-' . ($index + 1), 'x' => $x, 'y' => $y, 'lat' => $latLng[0], 'lng' => $latLng[1]];
        }
        return ['mode' => 'affine', 'points' => $points];
    }

    private static function layer(string $id, string $title, string $color, bool $hidden, bool $locked): array
    {
        $title = mb_substr(trim($title), 0, 100);
        return [
            'id' => $id,
            'title' => $title !== '' ? $title : 'Ebene',
            'color' => $color,
            'hidden' => $hidden,
            'locked' => $locked,
            'eventId' => null,
        ];
    }

    /** Gemeinsame Felder eines Board-Elements (wie MapsApiController::saveboard sie speichert) */
    private static function baseItem(string $id, string $type, string $text, array $box, string $layerID, string $color): array
    {
        return [
            'id' => $id,
            'type' => $type,
            'text' => $text,
            'x' => round($box[0], 1),
            'y' => round($box[1], 1),
            'width' => round(max(self::MIN_SIZE, $box[2]), 1),
            'height' => round(max(self::MIN_SIZE, $box[3]), 1),
            'color' => $color,
            'radius' => 0,
            'borderStyle' => 'solid',
            'borderWidth' => 0,
            'alignX' => 'center',
            'alignY' => 'middle',
            'rotation' => 0,
            'borderColor' => 'auto',
            'layerId' => $layerID,
        ];
    }

    private static function imageItem(string $id, BoardImage $image, string $layerID, float $width, float $height): array
    {
        return self::baseItem($id, 'image', '', [0, 0, $width, $height], $layerID, 'default') + [
            'imageId' => (int) $image->ID,
            'crop' => ['x' => 0, 'y' => 0, 'w' => 1, 'h' => 1],
        ];
    }

    /** Bild des alten Plans als Board-Bild, das (vorerst) auf die lokale Datei zeigt */
    private static function legacyImage(Map $map, \SilverStripe\Assets\Image $file): BoardImage
    {
        $image = BoardImage::get()->filter(['MapID' => $map->ID, 'LegacyFileID' => $file->ID])->first()
            ?? BoardImage::create([
                'MapID' => $map->ID,
                'LegacyFileID' => $file->ID,
                'Width' => (int) $file->getWidth(),
                'Height' => (int) $file->getHeight(),
                'FileSize' => (int) $file->getAbsoluteSize(),
                'UploadedByID' => (int) $map->AuthorID,
            ]);
        $image->write();
        return $image;
    }

    private static function markerItem(MapPOI $poi, ?array $tip, string $layerID, array $roomIDs): ?array
    {
        if (!$tip) {
            return null;
        }
        $roomID = $poi->Type === 'room' ? (int) $poi->RoomID : 0;
        $box = [$tip[0] - self::MARKER_SIZE / 2, $tip[1] - self::MARKER_SIZE, self::MARKER_SIZE, self::MARKER_SIZE];
        return self::baseItem('poi-' . $poi->ID, 'marker', (string) $poi->Title, $box, $layerID, 'layer') + [
            'markerText' => mb_substr(trim((string) $poi->getField('MarkerText')), 0, 4),
            'description' => mb_substr(trim((string) $poi->Description), 0, 2000),
            'roomId' => in_array($roomID, $roomIDs, true) ? $roomID : null,
        ];
    }

    /** Fläche → `area`; die MapPOI-Zeile wird Index des Boards (Fototags bleiben an ihr) */
    private static function areaItem(MapPOI $poi, array $frame, string $layerID, int $boardID): ?array
    {
        $points = array_values(array_filter(array_map(
            fn (array $point) => self::toPixels($point, $frame),
            $poi->getShapePoints()
        )));
        if (count($points) < 3) {
            return null;
        }
        $xs = array_column($points, 0);
        $ys = array_column($points, 1);
        $width = max(self::MIN_SIZE, max($xs) - min($xs));
        $height = max(self::MIN_SIZE, max($ys) - min($ys));
        // Zu schmale Flächen bekommen eine Mindestbox, die Form bleibt mittig darin
        $left = (min($xs) + max($xs)) / 2 - $width / 2;
        $top = (min($ys) + max($ys)) / 2 - $height / 2;
        $id = 'area-' . $poi->ID;

        $poi->BoardID = $boardID;
        $poi->BoardItemID = $id;
        $poi->ParentID = 0;
        $poi->write();

        return self::baseItem($id, 'area', (string) $poi->Title, [$left, $top, $width, $height], $layerID, 'layer') + [
            'description' => mb_substr(trim((string) $poi->Description), 0, 2000),
            'points' => array_map(fn (array $p) => [
                round(($p[0] - $left) / $width, 5),
                round(($p[1] - $top) / $height, 5),
            ], $points),
        ];
    }

    /** Hex-Farbe einer alten Ebene → nächster Board-Farbschlüssel (nach Farbton) */
    public static function colorKey(string $hex): string
    {
        if (!preg_match('/^#?([0-9a-f]{6})$/i', trim($hex), $m)) {
            return 'blue';
        }
        [$r, $g, $b] = array_map(fn ($part) => hexdec($part) / 255, str_split($m[1], 2));
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $delta = $max - $min;
        $lightness = ($max + $min) / 2;
        $saturation = $delta == 0 ? 0 : $delta / (1 - abs(2 * $lightness - 1));
        if ($saturation < 0.2 || $lightness < 0.12 || $lightness > 0.95) {
            return 'gray';
        }
        $hue = match (true) {
            $max == $r => 60 * fmod(($g - $b) / $delta, 6),
            $max == $g => 60 * (($b - $r) / $delta + 2),
            default => 60 * (($r - $g) / $delta + 4),
        };
        $hue = fmod($hue + 360, 360);
        $best = 'blue';
        $bestDistance = 361;
        foreach (self::HUES as $key => $target) {
            $distance = min(abs($hue - $target), 360 - abs($hue - $target));
            if ($distance < $bestDistance) {
                $best = $key;
                $bestDistance = $distance;
            }
        }
        return $best;
    }
}
