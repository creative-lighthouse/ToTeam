<?php

namespace App\Tests\Maps;

use App\Auth\JwtHelper;
use App\Maps\Map;
use App\Teams\OrgEvent;
use App\Teams\Organization;
use App\Teams\OrganizationMembership;
use App\Teams\OrgRole;
use SilverStripe\Control\Director;
use SilverStripe\Dev\SapphireTest;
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
