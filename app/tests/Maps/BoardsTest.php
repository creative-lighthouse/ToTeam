<?php

namespace App\Tests\Maps;

use App\Auth\JwtHelper;
use App\Maps\BoardImage;
use App\Maps\Map;
use App\Teams\OrgEvent;
use App\Teams\Organization;
use App\Teams\OrganizationMembership;
use App\Teams\OrgPermissions;
use App\Teams\OrgRole;
use SilverStripe\Control\Director;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DB;
use SilverStripe\Security\Member;

class BoardsTest extends SapphireTest
{
    protected $usesDatabase = true;

    private Organization $org;
    private Member $admin;
    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::create(['Title' => 'Board-Testverein']);
        $this->org->write();
        $roles = OrgRole::get()->filter('OrganizationID', $this->org->ID);

        $this->admin = $this->createOrgMember('Admin', $roles->filter('Title', 'Administrator')->first());
        $this->member = $this->createOrgMember('Mitglied', $roles->filter('Title', 'Mitglied')->first());
    }

    public function testOrganizationBoardPersistsTextAreas(): void
    {
        $created = $this->api($this->admin, 'POST', 'createboard', [
            'title' => 'Ideen',
            'organizationId' => $this->org->ID,
        ]);
        $this->assertSame(200, $created['_status']);
        $boardID = (int) $created['data']['boardId'];
        $board = Map::get()->byID($boardID);
        $this->assertSame('board', $board->Type);
        $this->assertSame((int) $this->org->ID, (int) $board->ParentID);

        $saved = $this->api($this->admin, 'POST', 'saveboard/' . $boardID, [
            'title' => 'Ideen 2027',
            'items' => [[
                'id' => 'note-1',
                'text' => 'Sommerfest planen',
                'x' => 420,
                'y' => 215,
                'width' => 320,
                'height' => 190,
            ]],
        ]);
        $this->assertSame(200, $saved['_status']);

        $view = $this->api($this->member, 'GET', 'view/' . $boardID);
        $this->assertSame('Ideen 2027', $view['map']['title']);
        $this->assertSame('Sommerfest planen', $view['map']['boardItems'][0]['text']);
        $this->assertSame(320, $view['map']['boardItems'][0]['width']);
        $this->assertSame('text', $view['map']['boardItems'][0]['type']);
        $this->assertSame('default', $view['map']['boardItems'][0]['color']);
        $this->assertSame('center', $view['map']['boardItems'][0]['alignX']);
        $this->assertSame([], $view['map']['boardConnections']);
    }

    public function testItemTypeColourAndShapeAreStored(): void
    {
        $created = $this->api($this->admin, 'POST', 'createboard', [
            'title' => 'Formen',
            'organizationId' => $this->org->ID,
        ]);
        $boardID = (int) $created['data']['boardId'];

        $saved = $this->api($this->admin, 'POST', 'saveboard/' . $boardID, [
            'title' => 'Formen',
            'items' => [
                [
                    'id' => 'sticky-1',
                    'type' => 'sticky',
                    'text' => 'Technik klären',
                    'x' => 40, 'y' => 60, 'width' => 160, 'height' => 160,
                    'color' => 'yellow', 'radius' => 4, 'rotation' => 374.5,
                    'borderStyle' => 'longdashed', 'borderWidth' => 3,
                    'alignX' => 'right', 'alignY' => 'bottom',
                ],
                // Unbekannter Typ und unbekannte Farbe fallen auf den Standard zurück,
                // statt das ganze Board zu verwerfen
                [
                    'id' => 'odd-1',
                    'type' => 'hexagon',
                    'text' => '',
                    'x' => 0, 'y' => 0, 'width' => 10, 'height' => 10,
                    'color' => 'neon', 'radius' => 999, 'rotation' => -90,
                    'borderStyle' => 'wavy', 'borderWidth' => 99,
                ],
            ],
        ]);
        $this->assertSame(200, $saved['_status']);

        $items = $this->api($this->member, 'GET', 'view/' . $boardID)['map']['boardItems'];
        $this->assertSame('sticky', $items[0]['type']);
        $this->assertSame('yellow', $items[0]['color']);
        $this->assertEqualsWithDelta(4, $items[0]['radius'], 0.01);
        $this->assertEqualsWithDelta(14.5, $items[0]['rotation'], 0.01);
        $this->assertSame('longdashed', $items[0]['borderStyle']);
        $this->assertSame(['right', 'bottom'], [$items[0]['alignX'], $items[0]['alignY']]);
        $this->assertEqualsWithDelta(3, $items[0]['borderWidth'], 0.01);

        $this->assertSame('text', $items[1]['type']);
        $this->assertSame('default', $items[1]['color']);
        $this->assertEqualsWithDelta(48, $items[1]['radius'], 0.01);
        $this->assertEqualsWithDelta(270, $items[1]['rotation'], 0.01);
        $this->assertSame('solid', $items[1]['borderStyle']);
        // Unbekannter Typ wird zur Textkarte, deren Text steht mittig
        $this->assertSame(['center', 'middle'], [$items[1]['alignX'], $items[1]['alignY']]);
        $this->assertEqualsWithDelta(12, $items[1]['borderWidth'], 0.01);
        // Kleinstmaß, damit Elemente nicht unsichtbar klein gespeichert werden
        $this->assertEqualsWithDelta(40, $items[1]['width'], 0.01);
    }

    public function testEventBoardIsAttachedToItsEvent(): void
    {
        $event = OrgEvent::create([
            'Title' => 'Sommerfest',
            'OrganizationID' => $this->org->ID,
        ]);
        $event->write();

        $created = $this->api($this->admin, 'POST', 'createboard', [
            'title' => 'Ablauf',
            'eventId' => $event->ID,
        ]);
        $this->assertSame(200, $created['_status']);

        $board = Map::get()->byID((int) $created['data']['boardId']);
        $this->assertSame((int) $event->ID, (int) $board->EventID);
        $this->assertSame((int) $this->org->ID, (int) $board->ParentID);
    }

    public function testConnectionsAreStoredAndPrunedWithTheirItems(): void
    {
        $created = $this->api($this->admin, 'POST', 'createboard', [
            'title' => 'Ablauf',
            'organizationId' => $this->org->ID,
        ]);
        $boardID = (int) $created['data']['boardId'];

        $items = [
            ['id' => 'a', 'type' => 'rect', 'text' => 'Start', 'x' => 0, 'y' => 0, 'width' => 200, 'height' => 120],
            ['id' => 'b', 'type' => 'rect', 'text' => 'Ende', 'x' => 400, 'y' => 0, 'width' => 200, 'height' => 120],
        ];
        $saved = $this->api($this->admin, 'POST', 'saveboard/' . $boardID, [
            'title' => 'Ablauf',
            'items' => $items,
            'connections' => [
                [
                    'id' => 'c1', 'fromId' => 'a', 'fromSide' => 'e', 'toId' => 'b', 'toSide' => 'w',
                    'color' => 'blue', 'borderStyle' => 'dashed', 'borderWidth' => 4,
                    'shape' => 'curved', 'arrowStart' => true, 'arrowEnd' => false,
                    'offset' => 320, 'offsetAxis' => 'x',
                ],
                // Zeigt ins Leere, auf sich selbst bzw. hat eine doppelte ID — alle drei fliegen still raus
                ['id' => 'c2', 'fromId' => 'a', 'toId' => 'ghost'],
                ['id' => 'c3', 'fromId' => 'a', 'toId' => 'a'],
                ['id' => 'c1', 'fromId' => 'b', 'toId' => 'a'],
            ],
        ]);
        $this->assertSame(200, $saved['_status']);

        $view = $this->api($this->member, 'GET', 'view/' . $boardID);
        $this->assertCount(1, $view['map']['boardConnections']);
        $connection = $view['map']['boardConnections'][0];
        $this->assertSame(['c1', 'a', 'e', 'b', 'w', 'blue', 'dashed'], [
            $connection['id'], $connection['fromId'], $connection['fromSide'],
            $connection['toId'], $connection['toSide'], $connection['color'], $connection['borderStyle'],
        ]);
        $this->assertEqualsWithDelta(4, $connection['borderWidth'], 0.01);
        $this->assertSame('curved', $connection['shape']);
        $this->assertTrue($connection['arrowStart']);
        $this->assertFalse($connection['arrowEnd']);
        $this->assertEqualsWithDelta(320, $connection['offset'], 0.01);
        $this->assertSame('x', $connection['offsetAxis']);

        // Element gelöscht: seine Verbindung wird beim nächsten Speichern verworfen
        $withoutB = $this->api($this->admin, 'POST', 'saveboard/' . $boardID, [
            'title' => 'Ablauf',
            'items' => [$items[0]],
            'connections' => [['id' => 'c1', 'fromId' => 'a', 'fromSide' => 'e', 'toId' => 'b', 'toSide' => 'w']],
        ]);
        $this->assertSame(200, $withoutB['_status']);
        $this->assertSame([], $this->api($this->member, 'GET', 'view/' . $boardID)['map']['boardConnections']);
    }

    public function testConnectionFallsBackToDefaultsAndAutomaticRouting(): void
    {
        $created = $this->api($this->admin, 'POST', 'createboard', [
            'title' => 'Vorgaben',
            'organizationId' => $this->org->ID,
        ]);
        $boardID = (int) $created['data']['boardId'];

        $this->api($this->admin, 'POST', 'saveboard/' . $boardID, [
            'title' => 'Vorgaben',
            'items' => [
                ['id' => 'a', 'text' => '', 'x' => 0, 'y' => 0, 'width' => 200, 'height' => 120],
                ['id' => 'b', 'text' => '', 'x' => 400, 'y' => 0, 'width' => 200, 'height' => 120],
            ],
            'connections' => [[
                'id' => 'c1', 'fromId' => 'a', 'toId' => 'b',
                // Unbekannte Form und eine Verschiebung ohne Achse
                'shape' => 'zigzag', 'offset' => 500,
            ]],
        ]);

        $connection = $this->api($this->member, 'GET', 'view/' . $boardID)['map']['boardConnections'][0];
        $this->assertSame('elbow', $connection['shape']);
        $this->assertFalse($connection['arrowStart']);
        $this->assertTrue($connection['arrowEnd']);
        // Ohne gültige Achse wird wieder automatisch geführt
        $this->assertNull($connection['offset']);
        $this->assertNull($connection['offsetAxis']);
    }

    public function testStaleSaveIsRejectedWithTheCurrentState(): void
    {
        $boardID = (int) $this->api($this->admin, 'POST', 'createboard', [
            'title' => 'Gemeinsam',
            'organizationId' => $this->org->ID,
        ])['data']['boardId'];

        $item = ['id' => 'a', 'text' => 'Erst', 'x' => 0, 'y' => 0, 'width' => 200, 'height' => 120];
        $first = $this->api($this->admin, 'POST', 'saveboard/' . $boardID, [
            'title' => 'Gemeinsam',
            'items' => [$item],
            'version' => 0,
        ]);
        $this->assertSame(1, $first['data']['version']);

        // Zweiter Client speichert auf einem veralteten Stand
        $stale = $this->api($this->admin, 'POST', 'saveboard/' . $boardID, [
            'title' => 'Gemeinsam',
            'items' => [['id' => 'b', 'text' => 'Parallel', 'x' => 0, 'y' => 0, 'width' => 200, 'height' => 120]],
            'version' => 0,
        ]);
        $this->assertSame(409, $stale['_status']);
        $this->assertTrue($stale['conflict']);
        $this->assertSame(1, $stale['version']);
        // Er bekommt den aktuellen Stand zum Zusammenführen zurück
        $this->assertSame('Erst', $stale['items'][0]['text']);

        // Ohne Versionsangabe (alte Clients) wird weiterhin einfach gespeichert
        $this->assertSame(200, $this->api($this->admin, 'POST', 'saveboard/' . $boardID, [
            'title' => 'Gemeinsam',
            'items' => [$item],
        ])['_status']);
    }

    public function testBoardSyncReportsOthersAndSendsContentOnlyWhenChanged(): void
    {
        $boardID = (int) $this->api($this->admin, 'POST', 'createboard', [
            'title' => 'Zeiger',
            'organizationId' => $this->org->ID,
        ])['data']['boardId'];

        $this->api($this->admin, 'POST', 'saveboard/' . $boardID, [
            'title' => 'Zeiger',
            'items' => [['id' => 'a', 'text' => 'Da', 'x' => 0, 'y' => 0, 'width' => 200, 'height' => 120]],
        ]);

        // Der Admin meldet sich mit Zeigerposition an
        $this->api($this->admin, 'POST', 'boardsync/' . $boardID, [
            'version' => 1,
            'cursor' => ['x' => 120.5, 'y' => -40],
        ]);

        // Das Mitglied sieht ihn — und bekommt den Inhalt, weil sein Stand alt ist
        $view = $this->api($this->member, 'POST', 'boardsync/' . $boardID, ['version' => 0]);
        $this->assertSame(1, $view['version']);
        $this->assertCount(1, $view['presence']);
        $this->assertSame((int) $this->admin->ID, $view['presence'][0]['memberId']);
        $this->assertEqualsWithDelta(120.5, $view['presence'][0]['cursor']['x'], 0.01);
        $this->assertSame('Da', $view['items'][0]['text']);

        // Auf aktuellem Stand kommt nur noch die Anwesenheit zurück
        $again = $this->api($this->member, 'POST', 'boardsync/' . $boardID, ['version' => 1]);
        $this->assertArrayNotHasKey('items', $again);
        $this->assertCount(1, $again['presence']);

        // Nach dem Abmelden ist der Admin weg
        $this->api($this->admin, 'POST', 'boardsync/' . $boardID, ['leave' => true]);
        $this->assertSame([], $this->api($this->member, 'POST', 'boardsync/' . $boardID, ['version' => 1])['presence']);
    }

    public function testLayersAreCleanedAndItemsKeepAValidLayer(): void
    {
        $boardID = $this->createBoard('Ebenen');
        $saved = $this->api($this->admin, 'POST', 'saveboard/' . $boardID, [
            'items' => [
                ['id' => 'a', 'text' => 'Plan', 'layerId' => 'base'],
                ['id' => 'b', 'text' => 'Bühne', 'layerId' => 'top'],
                ['id' => 'c', 'text' => 'Ohne Ebene'],
                ['id' => 'd', 'text' => 'Weg', 'layerId' => 'gibt-es-nicht'],
            ],
            'layers' => [
                ['id' => 'base', 'title' => 'Grundriss', 'color' => 'gray', 'locked' => true],
                ['id' => 'top', 'title' => '', 'color' => 'neon', 'hidden' => true],
                ['id' => 'base', 'title' => 'Doppelt'],
                'kaputt',
            ],
        ]);
        $this->assertSame(200, $saved['_status']);

        $view = $this->api($this->member, 'GET', 'view/' . $boardID);
        $layers = $view['map']['boardLayers'];
        $this->assertCount(2, $layers);
        $this->assertSame(['base', 'top'], array_column($layers, 'id'));
        $this->assertTrue($layers[0]['locked']);
        $this->assertSame('gray', $layers[0]['color']);
        // Leerer Titel bekommt einen Namen, unbekannte Farbe die Vorgabe
        $this->assertSame('Ebene 2', $layers[1]['title']);
        $this->assertSame('blue', $layers[1]['color']);
        $this->assertTrue($layers[1]['hidden']);
        $this->assertSame(['base', 'top', 'base', 'base'], array_column($view['map']['boardItems'], 'layerId'));

        // Ohne `layers` im Aufruf bleiben die gespeicherten Ebenen
        $this->api($this->admin, 'POST', 'saveboard/' . $boardID, [
            'items' => [['id' => 'b', 'text' => 'Bühne', 'layerId' => 'top']],
        ]);
        $again = $this->api($this->member, 'GET', 'view/' . $boardID);
        $this->assertSame(['base', 'top'], array_column($again['map']['boardLayers'], 'id'));
        $this->assertSame('top', $again['map']['boardItems'][0]['layerId']);
    }

    public function testGeoReferenceIsCleanedKeptAndRemovable(): void
    {
        $boardID = $this->createBoard('Verortet');
        $saved = $this->api($this->admin, 'POST', 'saveboard/' . $boardID, [
            'items' => [],
            'geo' => [
                'mode' => 'schief',
                'points' => [
                    ['id' => 'p1', 'x' => 0, 'y' => 0, 'lat' => 53.55, 'lng' => 9.99],
                    ['id' => 'p2', 'x' => 1000, 'y' => 0, 'lat' => 53.551, 'lng' => 9.995],
                    ['id' => 'p2', 'x' => 5, 'y' => 5, 'lat' => 1, 'lng' => 1],
                    ['id' => 'p3', 'x' => 5, 'y' => 5, 'lat' => 95, 'lng' => 1],
                    ['id' => 'p4', 'x' => 'a', 'y' => 5, 'lat' => 1, 'lng' => 1],
                ],
            ],
        ]);
        $this->assertSame(200, $saved['_status']);

        $view = $this->api($this->member, 'GET', 'view/' . $boardID);
        $geo = $view['map']['boardGeo'];
        // Unbekannte Art → Standard, doppelte/ungültige Punkte fallen weg
        $this->assertSame('similarity', $geo['mode']);
        $this->assertSame(['p1', 'p2'], array_column($geo['points'], 'id'));
        $this->assertArrayHasKey('tiles', $view['map']);

        // Ohne `geo` im Aufruf bleibt die Verortung, mit `geo: null` ist sie weg
        $this->api($this->admin, 'POST', 'saveboard/' . $boardID, ['items' => []]);
        $this->assertCount(2, $this->api($this->member, 'GET', 'view/' . $boardID)['map']['boardGeo']['points']);
        $this->api($this->admin, 'POST', 'saveboard/' . $boardID, ['items' => [], 'geo' => null]);
        $this->assertNull($this->api($this->member, 'GET', 'view/' . $boardID)['map']['boardGeo']);
    }

    public function testLinkedEventMayOnlyChangeItsOwnLayers(): void
    {
        $event = OrgEvent::create(['Title' => 'Halloween', 'OrganizationID' => $this->org->ID]);
        $event->write();
        $planner = OrgRole::create(['Title' => 'Eventplanung', 'OrganizationID' => $this->org->ID]);
        $planner->setPermissionCodes([OrgPermissions::CALENDAR_MANAGE, ...OrgPermissions::notesViewCodes()]);
        $planner->write();
        $eventManager = $this->createOrgMember('Planer', $planner);

        $boardID = $this->createBoard('Gelände');
        $this->api($this->admin, 'POST', 'saveboard/' . $boardID, [
            'items' => [['id' => 'haus', 'text' => 'Haus', 'layerId' => 'base']],
            'layers' => [['id' => 'base', 'title' => 'Gebäude']],
        ]);

        // Verknüpfen (keine Kopie): danach Teil der Pläne des Events
        $linked = $this->api($eventManager, 'POST', 'eventPlanLink/' . $event->ID, ['MapID' => $boardID]);
        $this->assertSame(200, $linked['_status']);
        $this->assertContains($boardID, array_column($linked['data']['plans'], 'ID'));
        $this->assertTrue($linked['data']['plans'][0]['Linked']);

        $view = $this->api($eventManager, 'GET', 'view/' . $boardID . '?event=' . $event->ID);
        $this->assertFalse($view['map']['canEdit']);
        $this->assertSame((int) $event->ID, $view['map']['event']['ID']);
        $this->assertTrue($view['map']['linkedEvents'][0]['CanManage']);
        $version = $view['map']['boardVersion'];
        $baseLayer = $view['map']['boardLayers'][0];
        $this->assertNull($baseLayer['eventId']);

        // Eigene Event-Ebene mit Element: erlaubt
        $eventLayer = ['id' => 'deko', 'title' => 'Deko', 'eventId' => $event->ID];
        $saved = $this->api($eventManager, 'POST', 'saveboard/' . $boardID, [
            'title' => 'Gelände',
            'items' => [
                ['id' => 'haus', 'text' => 'Haus', 'layerId' => 'base'],
                ['id' => 'kürbis', 'text' => 'Kürbis', 'layerId' => 'deko'],
            ],
            'layers' => [$baseLayer, $eventLayer],
            'version' => $version,
        ]);
        $this->assertSame(200, $saved['_status']);

        // Grundplan ändern: verboten
        $denied = $this->api($eventManager, 'POST', 'saveboard/' . $boardID, [
            'title' => 'Gelände',
            'items' => [
                ['id' => 'haus', 'text' => 'Haus umbenannt', 'layerId' => 'base'],
                ['id' => 'kürbis', 'text' => 'Kürbis', 'layerId' => 'deko'],
            ],
            'layers' => [$baseLayer, $eventLayer],
            'version' => $saved['data']['version'],
        ]);
        $this->assertSame(403, $denied['_status']);

        // Ohne Kontext sieht man die Event-Ebene weiterhin im Inhalt (der Client blendet sie aus)
        $plain = $this->api($this->admin, 'GET', 'view/' . $boardID . '?event=0');
        $this->assertArrayNotHasKey('event', $plain['map']);
        $this->assertSame((int) $event->ID, $plain['map']['boardLayers'][1]['eventId']);

        // Lösen: Plan gehört nicht mehr zum Event
        $unlinked = $this->api($eventManager, 'POST', 'eventPlanUnlink/' . $event->ID, ['MapID' => $boardID]);
        $this->assertSame(200, $unlinked['_status']);
        $this->assertNotContains($boardID, array_column($unlinked['data']['plans'], 'ID'));
        $this->assertSame(403, $this->api($eventManager, 'POST', 'saveboard/' . $boardID, ['items' => []])['_status']);
    }

    public function testMarkersAndAreasAreCleanedAndAreasIndexed(): void
    {
        $room = \App\Rooms\Room::create(['Title' => 'Werkstatt', 'OrganizationID' => $this->org->ID]);
        $room->write();
        $otherOrg = Organization::create(['Title' => 'Anderer Verein']);
        $otherOrg->write();
        $foreignRoom = \App\Rooms\Room::create(['Title' => 'Fremd', 'OrganizationID' => $otherOrg->ID]);
        $foreignRoom->write();
        $boardID = $this->createBoard('Gelände');

        $saved = $this->api($this->admin, 'POST', 'saveboard/' . $boardID, [
            'items' => [
                ['id' => 'm1', 'type' => 'marker', 'text' => 'Eingang', 'markerText' => 'EINGANG', 'color' => 'layer',
                    'description' => 'Hier rein', 'roomId' => $room->ID],
                ['id' => 'm2', 'type' => 'marker', 'text' => '', 'roomId' => $foreignRoom->ID, 'color' => 'neon'],
                ['id' => 'a1', 'type' => 'area', 'text' => "Bühne\nmit Vorhang", 'x' => 100, 'y' => 200,
                    'width' => 300, 'height' => 100, 'points' => [[0, 0], [1, 0], [2, 1]]],
                ['id' => 'a2', 'type' => 'area', 'text' => 'Kasse', 'points' => [[0, 0]]],
                ['id' => 't1', 'type' => 'text', 'text' => 'Karte', 'color' => 'layer'],
            ],
        ]);
        $this->assertSame(200, $saved['_status']);

        $items = array_column($this->api($this->member, 'GET', 'view/' . $boardID)['map']['boardItems'], null, 'id');
        $this->assertSame('EING', $items['m1']['markerText']);
        $this->assertSame('layer', $items['m1']['color']);
        $this->assertSame($room->ID, $items['m1']['roomId']);
        // Raum einer anderen Organisation und unbekannte Farbe fallen weg
        $this->assertNull($items['m2']['roomId']);
        $this->assertSame('layer', $items['m2']['color']);
        // Punkte werden auf den Kasten begrenzt; zu wenige ergeben ein Rechteck
        $this->assertSame([[0, 0], [1, 0], [1, 1]], $items['a1']['points']);
        $this->assertCount(4, $items['a2']['points']);
        // Nur Plan-Elemente dürfen die Ebenenfarbe tragen
        $this->assertSame('default', $items['t1']['color']);

        $index = \App\Maps\MapPOI::get()->filter('BoardID', $boardID)->sort('BoardItemID');
        $this->assertSame(['a1', 'a2'], $index->column('BoardItemID'));
        $this->assertSame('Bühne', $index->first()->Title);
        $this->assertSame('250,250', $index->first()->Coordinates);

        // Fläche gelöscht → ihre Index-Zeile auch
        $this->api($this->admin, 'POST', 'saveboard/' . $boardID, [
            'items' => [['id' => 'a1', 'type' => 'area', 'text' => 'Hauptbühne', 'points' => [[0, 0], [1, 0], [0, 1]]]],
        ]);
        $index = \App\Maps\MapPOI::get()->filter('BoardID', $boardID);
        $this->assertSame(['a1'], $index->column('BoardItemID'));
        $this->assertSame('Hauptbühne', $index->first()->Title);

        // Board gelöscht → Index weg
        Map::get()->byID($boardID)->delete();
        $this->assertSame(0, \App\Maps\MapPOI::get()->filter('BoardID', $boardID)->count());
    }

    public function testNewShapesAreStored(): void
    {
        $boardID = $this->createBoard('Formen 2');
        $this->api($this->admin, 'POST', 'saveboard/' . $boardID, [
            'title' => 'Formen 2',
            'items' => [
                ['id' => 't', 'type' => 'triangle', 'text' => 'Spitze', 'x' => 0, 'y' => 0, 'width' => 180, 'height' => 160],
                ['id' => 'h', 'type' => 'heart', 'text' => '', 'x' => 200, 'y' => 0, 'width' => 160, 'height' => 140],
                ['id' => 'c', 'type' => 'cloud', 'text' => 'Idee', 'x' => 400, 'y' => 0, 'width' => 220, 'height' => 140],
            ],
        ]);

        $items = $this->api($this->member, 'GET', 'view/' . $boardID)['map']['boardItems'];
        $this->assertSame(['triangle', 'heart', 'cloud'], array_column($items, 'type'));
    }

    public function testImageItemsNeedAnImageOfThisBoard(): void
    {
        $boardID = $this->createBoard('Bilder');
        $otherBoardID = $this->createBoard('Anderes Board');
        $own = $this->createBoardImage($boardID);
        $foreign = $this->createBoardImage($otherBoardID);

        $this->api($this->admin, 'POST', 'saveboard/' . $boardID, [
            'title' => 'Bilder',
            'items' => [
                ['id' => 'ok', 'type' => 'image', 'imageId' => $own->ID, 'text' => 'wird verworfen',
                    'x' => 0, 'y' => 0, 'width' => 320, 'height' => 240],
                ['id' => 'foreign', 'type' => 'image', 'imageId' => $foreign->ID, 'text' => '',
                    'x' => 0, 'y' => 0, 'width' => 320, 'height' => 240],
                // Noch im Hochladen: ohne imageId
                ['id' => 'pending', 'type' => 'image', 'text' => '', 'x' => 0, 'y' => 0, 'width' => 320, 'height' => 240],
            ],
        ]);

        $map = $this->api($this->member, 'GET', 'view/' . $boardID)['map'];
        $this->assertSame(['ok'], array_column($map['boardItems'], 'id'));
        $this->assertSame((int) $own->ID, $map['boardItems'][0]['imageId']);
        $this->assertSame('', $map['boardItems'][0]['text']);
        // Ohne Bunny-Speicher gibt es keinen Link, aber die Maße
        $this->assertNull($map['boardImages'][(string) $own->ID]['url']);
        $this->assertSame(800, $map['boardImages'][(string) $own->ID]['width']);
        $this->assertFalse($map['imageStorage']['configured']);
        // Einrichten darf nur, wer die Organisation verwalten darf
        $this->assertFalse($map['imageStorage']['canManage']);
        $this->assertTrue($this->api($this->admin, 'GET', 'view/' . $boardID)['map']['imageStorage']['canManage']);
    }

    public function testBorderColourAndImageCropAreStoredAndClamped(): void
    {
        $boardID = $this->createBoard('Ausschnitt');
        $image = $this->createBoardImage($boardID);

        $this->api($this->admin, 'POST', 'saveboard/' . $boardID, [
            'title' => 'Ausschnitt',
            'items' => [
                ['id' => 'card', 'text' => '', 'x' => 0, 'y' => 0, 'width' => 200, 'height' => 120, 'borderColor' => 'dark'],
                ['id' => 'odd', 'text' => '', 'x' => 0, 'y' => 0, 'width' => 200, 'height' => 120, 'borderColor' => 'neon'],
                ['id' => 'img', 'type' => 'image', 'imageId' => $image->ID, 'text' => '',
                    'x' => 0, 'y' => 0, 'width' => 320, 'height' => 240,
                    'borderColor' => 'blue', 'crop' => ['x' => 0.25, 'y' => 0.1, 'w' => 0.5, 'h' => 0.5]],
                // Ausschnitt über den Bildrand hinaus wird auf das Bild begrenzt
                ['id' => 'img2', 'type' => 'image', 'imageId' => $image->ID, 'text' => '',
                    'x' => 0, 'y' => 0, 'width' => 320, 'height' => 240,
                    'crop' => ['x' => 0.9, 'y' => -1, 'w' => 0.5, 'h' => 0.001]],
            ],
        ]);

        $items = array_column($this->api($this->member, 'GET', 'view/' . $boardID)['map']['boardItems'], null, 'id');
        $this->assertSame('dark', $items['card']['borderColor']);
        $this->assertSame('auto', $items['odd']['borderColor']);
        $this->assertArrayNotHasKey('crop', $items['card']);
        $this->assertSame('blue', $items['img']['borderColor']);
        $this->assertEqualsWithDelta(['x' => 0.25, 'y' => 0.1, 'w' => 0.5, 'h' => 0.5], $items['img']['crop'], 0.0001);
        $this->assertEqualsWithDelta(['x' => 0.5, 'y' => 0.0, 'w' => 0.5, 'h' => 0.02], $items['img2']['crop'], 0.0001);
    }

    public function testUnusedImagesArePrunedAfterTheGracePeriod(): void
    {
        $boardID = $this->createBoard('Aufräumen');
        $used = $this->createBoardImage($boardID, BoardImage::UNUSED_GRACE_SECONDS + 60);
        $oldUnused = $this->createBoardImage($boardID, BoardImage::UNUSED_GRACE_SECONDS + 60);
        $freshUnused = $this->createBoardImage($boardID);

        $this->api($this->admin, 'POST', 'saveboard/' . $boardID, [
            'title' => 'Aufräumen',
            'items' => [['id' => 'img', 'type' => 'image', 'imageId' => $used->ID, 'text' => '',
                'x' => 0, 'y' => 0, 'width' => 320, 'height' => 240]],
        ]);

        $remaining = BoardImage::get()->filter('MapID', $boardID)->column('ID');
        $this->assertEqualsCanonicalizing([$used->ID, $freshUnused->ID], $remaining);
        $this->assertNull(BoardImage::get()->byID($oldUnused->ID));

        // Mit dem Board verschwinden alle Bilder
        Map::get()->byID($boardID)->delete();
        $this->assertSame(0, BoardImage::get()->filter('MapID', $boardID)->count());
    }

    public function testUploadWithoutStorageAsksForSetup(): void
    {
        $boardID = $this->createBoard('Ohne Speicher');
        $response = $this->api($this->admin, 'POST', 'boardimage/' . $boardID);
        $this->assertSame(409, $response['_status']);
        $this->assertTrue($response['needsStorage']);

        $this->assertSame(403, $this->api($this->member, 'POST', 'boardimage/' . $boardID)['_status']);
    }

    private function createBoard(string $title): int
    {
        return (int) $this->api($this->admin, 'POST', 'createboard', [
            'title' => $title,
            'organizationId' => $this->org->ID,
        ])['data']['boardId'];
    }

    private function createBoardImage(int $boardID, int $ageSeconds = 0): BoardImage
    {
        $image = BoardImage::create([
            'MapID' => $boardID,
            'StoragePath' => 'boards/test/' . uniqid() . '.jpg',
            'Hash' => sha1(uniqid()),
            'Width' => 800,
            'Height' => 600,
        ]);
        $image->write();
        if ($ageSeconds) {
            DB::prepared_query(
                'UPDATE "BoardImage" SET "Created" = ? WHERE "ID" = ?',
                [date('Y-m-d H:i:s', time() - $ageSeconds), $image->ID]
            );
        }
        return $image;
    }

    public function testRegularMemberCannotEditBoard(): void
    {
        $created = $this->api($this->admin, 'POST', 'createboard', [
            'title' => 'Nur Admins',
            'organizationId' => $this->org->ID,
        ]);
        $boardID = (int) $created['data']['boardId'];

        $response = $this->api($this->member, 'POST', 'saveboard/' . $boardID, [
            'title' => 'Unerlaubte Änderung',
            'items' => [],
        ]);
        $this->assertSame(403, $response['_status']);
    }

    private function createOrgMember(string $name, OrgRole $role): Member
    {
        $member = Member::create([
            'FirstName' => $name,
            'Surname' => 'Test',
            'Email' => strtolower($name) . '@example.com',
        ]);
        $member->write();

        $membership = OrganizationMembership::create([
            'MemberID' => $member->ID,
            'OrganizationID' => $this->org->ID,
            'Role' => 'member',
        ]);
        $membership->write();
        $membership->Roles()->add($role);

        return $member;
    }

    private function api(Member $as, string $method, string $path, array $json = []): array
    {
        $response = Director::test(
            'api/v1/maps/' . $path,
            [],
            null,
            $method,
            json_encode($json),
            ['Authorization' => 'Bearer ' . JwtHelper::issueAccessToken((int) $as->ID)]
        );
        $data = json_decode((string) $response->getBody(), true) ?? [];
        $data['_status'] = $response->getStatusCode();
        return $data;
    }
}
