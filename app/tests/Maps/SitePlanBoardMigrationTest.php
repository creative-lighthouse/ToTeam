<?php

namespace App\Tests\Maps;

use App\Maps\Map;
use App\Maps\MapLayer;
use App\Maps\MapPOI;
use App\Maps\SitePlanBoardMigration;
use App\Rooms\Room;
use App\Teams\OrgEvent;
use App\Teams\OrgEventItemPlacement;
use App\Teams\Organization;
use App\Teams\OrgPermissions;
use App\Teams\OrgRole;
use App\Text\TextPage;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DB;

class SitePlanBoardMigrationTest extends SapphireTest
{
    protected $usesDatabase = true;

    public function testSitePlanBecomesBoardWithLayersMarkersAreasAndGeo(): void
    {
        $org = Organization::create(['Title' => 'Migrationsverein']);
        $org->write();
        $room = Room::create(['Title' => 'Werkstatt', 'OrganizationID' => $org->ID]);
        $room->write();
        $event = OrgEvent::create(['Title' => 'Sommerfest', 'OrganizationID' => $org->ID]);
        $event->write();

        // Rahmen: UL (1,0), UR (1,2), LL (0,0) → 2:1, Board 2000×1000
        $map = Map::create([
            'Title' => 'Gelände',
            'Type' => 'map',
            'ParentID' => $org->ID,
            'EventID' => $event->ID,
            'CoordinatesUpperLeft' => '1,0',
            'CoordinatesUpperRight' => '1,2',
            'CoordinatesLowerLeft' => '0,0',
            'CoordinatesLowerRight' => '0,2',
        ]);
        $map->write();
        // Alte Pläne bekommen gleich eine Board-Seite (den Typ siteplan gibt es nicht mehr)
        $this->assertSame('board', TextPage::get()->filter('MapID', $map->ID)->first()->Type);

        $layer = MapLayer::create(['Title' => 'Technik', 'LayerColor' => '#e53935', 'ParentID' => $map->ID, 'Active' => true]);
        $layer->write();
        $marker = MapPOI::create(['Title' => 'Strom', 'MarkerText' => 'S', 'Coordinates' => '0.5,1', 'ParentID' => $layer->ID]);
        $marker->write();
        $roomMarker = MapPOI::create(['Title' => 'Werkstatt', 'Type' => 'room', 'RoomID' => $room->ID, 'Coordinates' => '1,0', 'ParentID' => $layer->ID]);
        $roomMarker->write();
        $hidden = MapPOI::create(['Title' => 'Alt', 'Active' => false, 'Coordinates' => '0,2', 'ParentID' => $layer->ID]);
        $hidden->write();
        $area = MapPOI::create([
            'Title' => 'Bühne', 'Type' => 'area', 'ParentID' => $layer->ID,
            'Shape' => json_encode([[1, 0], [1, 1], [0.5, 1], [0.5, 0]]),
        ]);
        $area->write();
        $placement = OrgEventItemPlacement::create(['EventID' => $event->ID, 'ItemID' => 99, 'MapID' => $map->ID, 'Coordinates' => '0,1']);
        $placement->write();

        $role = OrgRole::create(['Title' => 'Planer', 'OrganizationID' => $org->ID]);
        $role->write();
        DB::prepared_query('UPDATE "OrgRole" SET "Permissions" = ? WHERE "ID" = ?', [
            json_encode([SitePlanBoardMigration::LEGACY_VIEW, SitePlanBoardMigration::LEGACY_EDIT]),
            $role->ID,
        ]);

        $stats = SitePlanBoardMigration::run();
        $this->assertSame(1, $stats['plans']);

        $map = Map::get()->byID($map->ID);
        $this->assertTrue($map->isBoard());
        $this->assertSame('board', TextPage::get()->filter('MapID', $map->ID)->first()->Type);
        $content = json_decode($map->BoardContent, true);

        $this->assertSame(['layer-' . $layer->ID, 'hidden-markers'], array_column($content['layers'], 'id'));
        $this->assertSame('red', $content['layers'][0]['color']);
        $this->assertTrue($content['layers'][1]['hidden']);

        $items = array_column($content['items'], null, 'id');
        // Spitze des Markers bei (0.5,1) = Mitte des Plans → (1000, 500)
        $strom = $items['poi-' . $marker->ID];
        $this->assertEqualsWithDelta(1000, $strom['x'] + 20, 0.5);
        $this->assertEqualsWithDelta(500, $strom['y'] + 40, 0.5);
        $this->assertSame('S', $strom['markerText']);
        $this->assertSame((int) $room->ID, $items['poi-' . $roomMarker->ID]['roomId']);
        $this->assertSame('hidden-markers', $items['poi-' . $hidden->ID]['layerId']);

        $stage = $items['area-' . $area->ID];
        $this->assertEqualsWithDelta(0, $stage['x'], 0.5);
        $this->assertEqualsWithDelta(0, $stage['y'], 0.5);
        $this->assertEqualsWithDelta(1000, $stage['width'], 0.5);
        $this->assertEqualsWithDelta(500, $stage['height'], 0.5);
        // Die Flächen-Zeile ist jetzt Index des Boards (gleiche ID → Fototags bleiben)
        $index = MapPOI::get()->byID($area->ID);
        $this->assertSame((int) $map->ID, (int) $index->BoardID);
        $this->assertSame('area-' . $area->ID, $index->BoardItemID);

        $this->assertSame('affine', $content['geo']['mode']);
        $this->assertSame([2000.0, 0.0, 1.0, 2.0], array_map('floatval', array_values(array_intersect_key(
            $content['geo']['points'][1],
            array_flip(['x', 'y', 'lat', 'lng'])
        ))));

        $this->assertSame('1000,1000', OrgEventItemPlacement::get()->byID($placement->ID)->Coordinates);

        $codes = OrgRole::get()->byID($role->ID)->getPermissionCodes();
        $this->assertContains(OrgPermissions::NOTES_BOARDS_EDIT, $codes);
        $this->assertNotContains(SitePlanBoardMigration::LEGACY_EDIT, $codes);

        // Alte Ebenen und Marker-Zeilen sind weg, die Flächen-Zeile bleibt als Index
        $this->assertNull(MapLayer::get()->byID($layer->ID));
        $this->assertNull(MapPOI::get()->byID($marker->ID));
        $this->assertNotNull(MapPOI::get()->byID($area->ID));

        // Zweiter Lauf ändert nichts mehr
        $this->assertSame(0, SitePlanBoardMigration::run()['plans']);
    }

    public function testLayerColoursMapToBoardKeys(): void
    {
        $this->assertSame('red', SitePlanBoardMigration::colorKey('#ff0000'));
        $this->assertSame('green', SitePlanBoardMigration::colorKey('#2e7d32'));
        $this->assertSame('blue', SitePlanBoardMigration::colorKey('#1e88e5'));
        $this->assertSame('gray', SitePlanBoardMigration::colorKey('#999999'));
        $this->assertSame('blue', SitePlanBoardMigration::colorKey('kaputt'));
    }
}
