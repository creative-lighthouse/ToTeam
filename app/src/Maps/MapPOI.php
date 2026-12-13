<?php

namespace App\Maps;

use App\Rooms\Room;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;

/**
 * Index einer Raum-Fläche auf einem Board (Board + BoardItemID), damit Fotos sie markieren
 * können ({@see syncBoardAreas()}). Zeilen mit Parent sind Altdaten alter Lagepläne, die
 * {@see SitePlanBoardMigration} liest (und danach löscht bzw. als Index umhängt).
 *
 * @property ?string $Title
 * @property ?string $MarkerText
 * @property ?string $Description
 * @property bool $Active
 * @property ?string $Coordinates
 * @property ?string $Type
 * @property ?string $Shape
 * @property int $ParentID
 * @property int $RoomID
 * @method \App\Maps\MapLayer Parent()
 * @method \App\Rooms\Room Room()
 * @mixin \SilverStripe\Assets\AssetControlExtension
 * @mixin \SilverStripe\Assets\Shortcodes\FileLinkTracking
 * @mixin \SilverStripe\CMS\Model\SiteTreeLinkTracking
 * @mixin \SilverStripe\Versioned\RecursivePublishable
 * @mixin \SilverStripe\Versioned\VersionedStateExtension
 */
class MapPOI extends DataObject
{
    private static $db = [
        "Title" => "Varchar(255)",
        "MarkerText" => "Varchar(4)",
        "Description" => "Text",
        "Active" => "Boolean",
        "Coordinates" => "Varchar(100)",
        "Type" => "Enum('marker,room,area', 'marker')",
        // Altdaten: Eckpunkte einer Fläche auf einem alten Lageplan ([[lat, lng], …])
        "Shape" => "Text",
        // Index einer Raum-Fläche auf einem Board (Element `area` in Map.BoardContent):
        // die ID des Elements. Die Fläche selbst lebt im JSON; diese Zeile gibt es nur,
        // damit Fotos sie markieren können (Photo.MapAreas) — {@see syncBoardAreas()}
        "BoardItemID" => "Varchar(80)",
    ];

    private static $has_one = [
        // Altdaten: Ebene eines alten Lageplans (Marker und Flächen vor SitePlanBoardMigration)
        "Parent" => MapLayer::class,
        "Room" => Room::class,
        // Gesetzt bei Flächen-Index-Zeilen eines Boards (statt Parent)
        "Board" => Map::class,
    ];

    private static $indexes = [
        'BoardItem' => ['type' => 'index', 'columns' => ['BoardID', 'BoardItemID']],
    ];

    private static $field_labels = [
        "Title" => "Titel",
        "Description" => "Beschreibung",
        "Active" => "Aktiv",
        "Coordinates" => "Koordinaten",
        "Type" => "Markertyp",
        "Room" => "Raum",
    ];

    private static $defaults = [
        "Active" => true,
    ];

    private static $summary_fields = [
        "Title" => "Titel",
        "Active.Nice" => "Aktiv",
    ];

    private static $table_name = 'MapPOI';
    private static $singular_name = "POI";
    private static $plural_name = "POIs";

    public function getCMSFields()
    {
        $fields = parent::getCMSFields();
        $fields->removeByName('ParentID');
        return $fields;
    }

    /** @return array<array{0: float, 1: float}> Eckpunkte einer Fläche (leer bei anderen Typen) */
    public function getShapePoints(): array
    {
        $points = json_decode((string) $this->Shape, true);
        if (!is_array($points)) {
            return [];
        }
        return array_values(array_filter(array_map(
            fn ($p) => is_array($p) && count($p) === 2 && is_numeric($p[0]) && is_numeric($p[1]) ? [(float) $p[0], (float) $p[1]] : null,
            $points
        )));
    }

    /**
     * Index der Raum-Flächen eines Boards nachziehen: je Element `area` eine Zeile
     * (Titel = erste Textzeile, Coordinates = Mittelpunkt in Board-Pixeln "x,y"),
     * verschwundene Flächen verlieren ihre Zeile samt Foto-Markierungen.
     *
     * @param array<int, array<string, mixed>> $items gesäuberte Board-Elemente
     */
    public static function syncBoardAreas(Map $board, array $items): void
    {
        $existing = [];
        foreach (self::get()->filter('BoardID', $board->ID) as $row) {
            $existing[(string) $row->BoardItemID] = $row;
        }

        foreach ($items as $item) {
            if (($item['type'] ?? '') !== 'area') {
                continue;
            }
            $id = (string) $item['id'];
            $title = trim(strtok((string) ($item['text'] ?? ''), "\n") ?: '');
            $row = $existing[$id] ?? self::create(['BoardID' => $board->ID, 'BoardItemID' => $id, 'Type' => 'area']);
            unset($existing[$id]);
            $centerX = round((float) $item['x'] + (float) $item['width'] / 2, 1);
            $centerY = round((float) $item['y'] + (float) $item['height'] / 2, 1);
            $row->Title = mb_substr($title !== '' ? $title : 'Raum', 0, 255);
            $row->Description = (string) ($item['description'] ?? '');
            $row->Coordinates = $centerX . ',' . $centerY;
            if ($row->isChanged()) {
                $row->write();
            }
        }

        foreach ($existing as $row) {
            $row->delete();
        }
    }

    /** Gelöschter Raum: Fotos verlieren die Markierung (sonst zeigten sie einen Raum, den es nicht mehr gibt) */
    protected function onBeforeDelete()
    {
        parent::onBeforeDelete();
        if ($this->Type === 'area' && $this->ID) {
            DB::prepared_query('DELETE FROM "Photo_MapAreas" WHERE "MapPOIID" = ?', [$this->ID]);
        }
    }
}
