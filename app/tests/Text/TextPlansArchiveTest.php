<?php

namespace App\Tests\Text;

use App\Maps\Map;
use App\Teams\OrgEvent;
use App\Teams\OrgPermissions;
use App\Teams\OrgRole;
use App\Text\TextPage;
use App\Text\TextPermissionMigration;
use App\Text\TextPlanPages;
use SilverStripe\Security\Member;

/**
 * Rechte je Seitentyp, Pläne (Lageplan/Board/Sitzplan) als Text-Seiten und das
 * Archiv geschlossener Notizbücher.
 */
class TextPlansArchiveTest extends TextApiTestCase
{
    private function memberWith(string $name, array $codes): Member
    {
        $role = OrgRole::create(['Title' => $name, 'OrganizationID' => $this->org->ID]);
        $role->setPermissionCodes($codes);
        $role->write();
        return $this->createOrgMember($name, 'Test', $this->org, $role);
    }

    public function testRightsPerPageType(): void
    {
        $doc = $this->createPage('Konzept');
        $sheet = $this->createPage('Einkaufsliste', 0, 'sheet');

        $planner = $this->memberWith('Plana', [OrgPermissions::NOTES_BOARDS_EDIT]);
        $sheetReader = $this->memberWith('Tabea', [OrgPermissions::NOTES_SHEETS_VIEW]);
        $nobody = $this->memberWith('Nora', [OrgPermissions::CALENDAR_MANAGE]);

        // Nur Tabellen sehen
        $this->assertSame(404, $this->api($sheetReader, 'GET', 'page/' . $doc['ID'])['_status']);
        $this->apiOk($sheetReader, 'GET', 'page/' . $sheet['ID']);
        $tree = array_column($this->apiOk($sheetReader, 'GET', '')['pages'], 'Title');
        // Das Testnotizbuch (Typ nicht sichtbar) steht nur als Platzhalter darüber
        $this->assertSame(['Einkaufsliste'], array_values(array_diff($tree, ['Testnotizbuch'])));

        // Ohne irgendein Text-Recht kein Totem
        $this->assertSame([], $this->apiOk($nobody, 'GET', '')['organizations']);
        $this->assertFalse($nobody->getEnabledTotems()['notes']);
        $this->assertTrue($sheetReader->getEnabledTotems()['notes']);

        // Anlegen nur für die eigenen Typen; Lagepläne gar nicht mehr (sind jetzt Boards)
        $this->assertSame(403, $this->api($this->editor, 'POST', 'store', [
            'OrganizationID' => $this->org->ID, 'Title' => 'Halle', 'Type' => 'board',
        ])['_status']);
        // Den Typ Lageplan gibt es nicht mehr
        $this->assertSame(400, $this->api($this->admin, 'POST', 'store', [
            'OrganizationID' => $this->org->ID, 'Title' => 'Halle', 'Type' => 'siteplan',
        ])['_status']);
        $this->assertSame(403, $this->api($planner, 'POST', 'store', [
            'OrganizationID' => $this->org->ID, 'Title' => 'Notiz', 'Type' => 'document',
        ])['_status']);
        $types = array_column($this->apiOk($planner, 'GET', '')['types'], 'CanCreate', 'Key');
        $this->assertTrue($types['board']);
        $this->assertFalse($types['document']);
        $this->assertFalse($types['seating']);
        $this->assertFalse($types['siteplan'] ?? false);
    }

    public function testPlanPageCreatesMapAndSyncsTitle(): void
    {
        $page = $this->createPage('Halle', 0, 'board', $this->admin);
        $mapID = $page['TypeData']['MapID'];
        $this->assertNotNull($mapID);
        $map = Map::get()->byID($mapID);
        $this->assertSame(Map::TYPE_BOARD, $map->Type);
        $this->assertSame('Halle', $map->Title);

        // Titel der Seite → Plan
        $this->apiOk($this->admin, 'PUT', 'update/' . $page['ID'], ['Title' => 'Große Halle']);
        $this->assertSame('Große Halle', Map::get()->byID($mapID)->Title);

        // Titel des Plans (Board-Editor, Karten-API) → Seite
        $this->apiOk($this->admin, 'POST', 'saveboard/' . $mapID, ['title' => 'Saal', 'version' => 0, 'items' => []], 'maps');
        $this->assertSame('Saal', TextPage::get()->byID($page['ID'])->Title);

        // Lesen über die Karten-API: wer die Seite sieht
        $this->apiOk($this->reader, 'GET', 'view/' . $mapID, null, 'maps');
        $this->assertSame(403, $this->api($this->outsider, 'GET', 'view/' . $mapID, null, 'maps')['_status']);
        $sheetsOnly = $this->memberWith('Tabea', [OrgPermissions::NOTES_SHEETS_VIEW]);
        $this->assertSame(403, $this->api($sheetsOnly, 'GET', 'view/' . $mapID, null, 'maps')['_status']);

        // Leser dürfen nicht bearbeiten, eine Sperre hält auch Admins ab
        $this->assertFalse($this->apiOk($this->reader, 'GET', 'view/' . $mapID, null, 'maps')['map']['canEdit']);
        $this->assertTrue($this->apiOk($this->admin, 'GET', 'view/' . $mapID, null, 'maps')['map']['canEdit']);
        $this->apiOk($this->admin, 'POST', 'lock/' . $page['ID']);
        $this->assertFalse($this->apiOk($this->admin, 'GET', 'view/' . $mapID, null, 'maps')['map']['canEdit']);
        $this->apiOk($this->admin, 'POST', 'unlock/' . $page['ID']);

        // Alter Link /map/ID findet die Seite
        $this->assertSame($page['Hash'], $this->apiOk($this->reader, 'GET', 'pageForMap/' . $mapID)['Hash']);

        // Papierkorb → endgültig löschen nimmt den Plan mit
        $this->apiOk($this->admin, 'DELETE', 'remove/' . $page['ID']);
        $this->assertSame(403, $this->api($this->reader, 'GET', 'view/' . $mapID, null, 'maps')['_status']);
        $this->apiOk($this->admin, 'DELETE', 'purge/' . $page['ID']);
        $this->assertNull(Map::get()->byID($mapID));
    }

    public function testPlansFromMapsApiGetPages(): void
    {
        // Plan der Organisation → unter "Pläne"
        $boardID = $this->apiOk($this->admin, 'POST', 'createboard', [
            'title' => 'Ideen', 'organizationId' => $this->org->ID,
        ], 'maps')['data']['boardId'];
        $page = TextPlanPages::pageFor(Map::get()->byID($boardID));
        $this->assertSame('board', $page->Type);
        $this->assertSame(TextPlanPages::CONTAINER_TITLE, $page->Parent()->Title);

        // Plan eines Events → ins Notizbuch des Events (wird angelegt)
        $event = OrgEvent::create(['Title' => 'Sommerfest', 'OrganizationID' => $this->org->ID]);
        $event->write();
        $seatingID = $this->apiOk($this->admin, 'POST', 'createseating', [
            'title' => 'Bestuhlung', 'eventId' => $event->ID,
        ], 'maps')['data']['seatingId'];
        $page = TextPlanPages::pageFor(Map::get()->byID($seatingID));
        $this->assertSame('seating', $page->Type);
        $this->assertSame('notebook', $page->Parent()->Type);
        $this->assertSame([(int) $event->ID], array_map('intval', $page->Parent()->Events()->column('ID')));

        // Neue Plan-Seite in diesem Notizbuch gehört zum Event
        $sitePlan = $this->createPage('Gelände', (int) $page->ParentID, 'board', $this->admin);
        $this->assertSame((int) $event->ID, (int) Map::get()->byID($sitePlan['TypeData']['MapID'])->EventID);

        // Löschen über die Karten-API = Papierkorb
        $this->apiOk($this->admin, 'POST', 'deletemap/' . $boardID, [], 'maps');
        $this->assertNotNull(Map::get()->byID($boardID));
        $this->assertTrue(TextPlanPages::pageFor(Map::get()->byID($boardID))->isTrashed());
    }

    public function testPlaceholderForInvisibleTypeWithVisibleChildren(): void
    {
        $container = $this->createPage('Pläne', 0, 'document', $this->admin);
        $this->createPage('Halle', $container['ID'], 'board', $this->admin);
        $planViewer = $this->memberWith('Pia', [OrgPermissions::NOTES_BOARDS_VIEW]);

        $tree = array_column($this->apiOk($planViewer, 'GET', '')['pages'], null, 'Title');
        $this->assertTrue($tree['Pläne']['Hidden']);
        $this->assertArrayNotHasKey('Hidden', $tree['Halle']);
        $this->assertSame($container['ID'], $tree['Halle']['ParentID']);
        $this->assertSame(404, $this->api($planViewer, 'GET', 'page/' . $container['ID'])['_status']);
    }

    public function testCloseAndReopenNotebook(): void
    {
        $notebook = $this->createPage('Saison 2025', 0, 'notebook');
        $child = $this->createPage('Probenplan', $notebook['ID']);

        $this->assertSame(403, $this->api($this->reader, 'POST', 'close/' . $notebook['ID'])['_status']);
        $this->assertSame(400, $this->api($this->editor, 'POST', 'close/' . $child['ID'])['_status']);
        $closed = $this->apiOk($this->editor, 'POST', 'close/' . $notebook['ID'])['data']['page'];
        $this->assertNotNull($closed['Closed']);

        // Nicht mehr im Baum, aber im Archiv und per Link erreichbar
        $tree = array_column($this->apiOk($this->reader, 'GET', '')['pages'], 'Title');
        $this->assertNotContains('Saison 2025', $tree);
        $this->assertNotContains('Probenplan', $tree);
        $archive = $this->apiOk($this->reader, 'GET', 'archive/' . $this->org->ID)['pages'];
        $this->assertSame(['Saison 2025'], array_column($archive, 'Title'));
        $this->assertFalse($archive[0]['CanReopen']);
        $this->assertTrue($this->apiOk($this->reader, 'GET', 'page/' . $child['ID'])['page']['InArchive']);

        $this->apiOk($this->editor, 'POST', 'reopen/' . $notebook['ID']);
        $tree = array_column($this->apiOk($this->reader, 'GET', '')['pages'], 'Title');
        $this->assertContains('Saison 2025', $tree);
        $this->assertSame([], $this->apiOk($this->reader, 'GET', 'archive/' . $this->org->ID)['pages']);

        $actions = array_column($this->apiOk($this->editor, 'GET', 'versions/' . $notebook['ID'])['activities'], 'Action');
        $this->assertContains('close', $actions);
        $this->assertContains('reopen', $actions);
    }

    public function testPermissionMigration(): void
    {
        $codes = TextPermissionMigration::migrateCodes([OrgPermissions::NOTES_EDIT], true);
        $this->assertNotContains(OrgPermissions::NOTES_EDIT, $codes);
        $this->assertSame([], array_diff(
            [...TextPermissionMigration::LEGACY_NOTES_EDIT_CODES, ...OrgPermissions::notesViewCodes()],
            $codes
        ));
        $codes = TextPermissionMigration::migrateCodes([OrgPermissions::MAPS_MANAGE_LAYERS, OrgPermissions::CALENDAR_MANAGE], false);
        $this->assertEqualsCanonicalizing([
            OrgPermissions::CALENDAR_MANAGE,
            OrgPermissions::NOTES_BOARDS_EDIT,
            OrgPermissions::NOTES_SEATING_EDIT,
        ], $codes);
        $this->assertNull(TextPermissionMigration::migrateCodes([OrgPermissions::CALENDAR_MANAGE], false));
    }
}
