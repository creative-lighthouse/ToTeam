<?php

namespace App\Tests\Text;

use App\Calendar\Appointment;
use App\Calendar\AppointmentParticipation;
use App\Photos\Photo;
use App\Skript\Script;
use App\Skript\ScriptParagraph;
use App\Skript\ScriptRole;
use App\Skript\ScriptRoleAssignment;
use App\Teams\OrgEvent;
use App\Teams\OrgRole;
use App\Text\ScriptMigration;
use App\Text\TextPage;
use SilverStripe\ORM\DB;

/**
 * Überführung der alten Skripte in Text-Seiten und die Skript-Funktionen
 * (Rollen, Event-Besetzung) auf Basis der Seiten.
 */
class ScriptMigrationTest extends TextApiTestCase
{
    private Script $script;
    private ScriptRole $hamlet;
    private ScriptRole $ophelia;
    private OrgEvent $event;
    private Photo $photo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->script = Script::create(['Title' => 'Hamlet', 'OrganizationID' => $this->org->ID]);
        $this->script->write();
        $this->hamlet = ScriptRole::create(['Title' => 'Hamlet', 'ScriptID' => $this->script->ID]);
        $this->hamlet->write();
        $this->ophelia = ScriptRole::create(['Title' => 'Ophelia', 'ScriptID' => $this->script->ID]);
        $this->ophelia->write();

        $paragraphs = [
            ['<h2>Erster Akt</h2>', [], false],
            ['<p>Sein oder <b>nicht</b> sein</p>', [$this->hamlet->ID], false],
            ['<p>Hamlet tritt ab.</p>', [], true],
            ['<p>Beide <i>gemeinsam</i></p>', [$this->hamlet->ID, $this->ophelia->ID], false],
            // Altes, unsicher gefiltertes HTML: unquoted Handler und Script-Reste
            ['<p onmouseover=alert(1)>Gefahr<img src=x onerror=alert(2)></p>', [$this->ophelia->ID], false],
        ];
        foreach ($paragraphs as $i => [$html, $roles, $direction]) {
            $paragraph = ScriptParagraph::create(['ScriptID' => $this->script->ID, 'SortOrder' => $i, 'IsDirection' => $direction]);
            $paragraph->write();
            // Ohne onBeforeWrite-Sanitizing direkt in die Tabelle, wie es in Altbeständen stehen kann
            DB::prepared_query('UPDATE "ScriptParagraph" SET "Content" = ? WHERE "ID" = ?', [$html, $paragraph->ID]);
            foreach ($roles as $roleID) {
                $paragraph->Roles()->add($roleID);
            }
        }

        $this->event = OrgEvent::create(['Title' => 'Theaterwoche', 'OrganizationID' => $this->org->ID]);
        $this->event->write();
        DB::prepared_query('INSERT INTO "OrgEvent_Scripts" ("OrgEventID", "ScriptID") VALUES (?, ?)', [$this->event->ID, $this->script->ID]);

        ScriptRoleAssignment::create([
            'EventID'  => $this->event->ID,
            'RoleID'   => $this->hamlet->ID,
            'MemberID' => $this->reader->ID,
            'Date'     => date('Y-m-d', strtotime('+3 days')),
        ])->write();

        $this->photo = Photo::create(['OrganizationID' => $this->org->ID]);
        $this->photo->write();
        $this->photo->Characters()->add($this->ophelia);

        // Rolle mit altem Rechte-Code
        $legacy = OrgRole::create(['Title' => 'Skript-Team', 'OrganizationID' => $this->org->ID]);
        $legacy->Permissions = json_encode(['SCRIPT_EDIT', 'SCRIPT_MANAGE_ROLES']);
        $legacy->write();
    }

    private function migratedPage(): TextPage
    {
        ScriptMigration::run();
        $script = Script::get()->byID($this->script->ID);
        $this->assertGreaterThan(0, (int) $script->MigratedPageID);
        return TextPage::get()->byID($script->MigratedPageID);
    }

    public function testScriptBecomesScriptPage(): void
    {
        $page = $this->migratedPage();

        $this->assertSame('script', $page->Type);
        $this->assertSame('Hamlet', $page->Title);
        $this->assertSame($this->script->Hash, $page->Hash, 'Hash bleibt für die Weiterleitung alter Links');
        $this->assertSame((int) $this->org->ID, (int) $page->OrganizationID);

        $blocks = $page->contentDoc()['content'];
        $this->assertCount(5, $blocks);
        $this->assertSame('heading', $blocks[0]['type']);
        $this->assertSame('Erster Akt', $blocks[0]['content'][0]['text']);
        $this->assertSame([(int) $this->hamlet->ID], $blocks[1]['attrs']['roleIds']);
        $this->assertSame([['type' => 'bold']], $blocks[1]['content'][1]['marks']);
        $this->assertTrue($blocks[2]['attrs']['isDirection']);
        $this->assertEqualsCanonicalizing([(int) $this->hamlet->ID, (int) $this->ophelia->ID], $blocks[3]['attrs']['roleIds']);

        // Gefährliches HTML ist weg, der Text bleibt
        $json = json_encode($blocks[4]);
        $this->assertStringNotContainsString('alert', $json);
        $this->assertStringNotContainsString('onerror', $json);
        $this->assertSame('Gefahr', $blocks[4]['content'][0]['text']);

        $this->assertStringContainsString('Sein oder nicht sein', $page->PlainText);
        $this->assertSame(1, $page->Versions()->count());
    }

    public function testRolesEventsCastingAndPhotosSurvive(): void
    {
        $page = $this->migratedPage();

        // Rollen behalten ihre IDs und hängen an der Seite
        $this->assertEqualsCanonicalizing(
            [(int) $this->hamlet->ID, (int) $this->ophelia->ID],
            array_map('intval', $page->ScriptRoles()->column('ID'))
        );
        $this->assertSame([(int) $this->event->ID], array_map('intval', $page->Events()->column('ID')));
        $this->assertSame(1, ScriptRoleAssignment::get()->filter('RoleID', $this->hamlet->ID)->count());
        $this->assertSame([(int) $this->ophelia->ID], array_map('intval', $this->photo->Characters()->column('ID')));

        // Rechte-Code umbenannt
        $legacy = OrgRole::get()->filter(['OrganizationID' => $this->org->ID, 'Title' => 'Skript-Team'])->first();
        $this->assertEqualsCanonicalizing(
            ['NOTES_DOCUMENTS_EDIT', 'NOTES_SCRIPTS_EDIT', 'NOTES_SHEETS_EDIT', 'SCRIPT_MANAGE_ROLES'],
            $legacy->getPermissionCodes()
        );

        // Seite über die API mit Rollen und Besetzung
        $api = $this->apiOk($this->reader, 'GET', 'page?hash=' . $page->Hash)['page'];
        $roles = array_column($api['TypeData']['Roles'], null, 'Title');
        $this->assertSame([(int) $this->reader->ID], $roles['Hamlet']['MemberIDs']);
        $this->assertSame('Theaterwoche', $api['TypeData']['Events'][0]['Title']);
        $this->assertFalse($api['TypeData']['CanManageRoles']);

        // Event-Seite
        $event = $this->apiOk($this->reader, 'GET', 'eventScripts/' . $this->event->ID, null, 'skript');
        $this->assertSame([(int) $page->ID], array_column($event['scripts'], 'ID'));
        $this->assertCount(1, $event['assignments']);
    }

    public function testIdempotent(): void
    {
        $first = $this->migratedPage();
        ScriptMigration::run();
        ScriptMigration::run();
        $this->assertSame(1, TextPage::get()->filter('Type', 'script')->count());
        $this->assertSame((int) $first->ID, (int) Script::get()->byID($this->script->ID)->MigratedPageID);
    }

    public function testDeletingRoleCleansUpEverywhere(): void
    {
        $page = $this->migratedPage();

        $this->apiOk($this->editor, 'DELETE', 'roleRemove/' . $this->ophelia->ID, null, 'skript');

        $this->assertSame([], $this->photo->Characters()->column('ID'));
        $this->assertSame(0, (int) DB::prepared_query('SELECT COUNT(*) FROM "ScriptParagraph_Roles" WHERE "ScriptRoleID" = ?', [$this->ophelia->ID])->value());
        $blocks = TextPage::get()->byID($page->ID)->contentDoc()['content'];
        $this->assertSame([(int) $this->hamlet->ID], $blocks[3]['attrs']['roleIds']);
        $this->assertArrayNotHasKey('attrs', $blocks[4]);
    }

    public function testRoleManagementAndCastingRights(): void
    {
        $page = $this->migratedPage();

        $this->assertSame(403, $this->api($this->reader, 'POST', 'roleStore', ['PageID' => $page->ID, 'Title' => 'Geist'], 'skript')['_status']);
        $this->assertSame(404, $this->api($this->outsider, 'POST', 'roleStore', ['PageID' => $page->ID, 'Title' => 'Geist'], 'skript')['_status']);
        $role = $this->apiOk($this->editor, 'POST', 'roleStore', ['PageID' => $page->ID, 'Title' => 'Geist'], 'skript')['data']['role'];
        $this->assertSame('Geist', $role['Title']);

        // Rollen dürfen jetzt auch im Inhalt stehen
        $doc = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'attrs' => ['roleIds' => [$role['ID']]], 'content' => [['type' => 'text', 'text' => 'Buh']]]]];
        $saved = $this->apiOk($this->editor, 'PUT', 'update/' . $page->ID, ['Content' => $doc])['data']['page'];
        $this->assertSame([$role['ID']], $saved['Content']['content'][0]['attrs']['roleIds']);

        // Fremde Rolle im Inhalt fällt weg
        $doc['content'][0]['attrs']['roleIds'] = [999999];
        $saved = $this->apiOk($this->editor, 'PUT', 'update/' . $page->ID, ['Content' => $doc])['data']['page'];
        $this->assertArrayNotHasKey('attrs', $saved['Content']['content'][0]);

        // Totem aus: keine Skript-Funktionen mehr
        $this->org->EnableSkript = false;
        $this->org->write();
        $this->assertSame(404, $this->api($this->editor, 'POST', 'roleStore', ['PageID' => $page->ID, 'Title' => 'X'], 'skript')['_status']);
        $this->assertSame(404, $this->api($this->editor, 'GET', 'eventScripts/' . $this->event->ID, null, 'skript')['_status']);
    }

    public function testCastingOnlyForAcceptedMembersAndVisibleScripts(): void
    {
        $page = $this->migratedPage();
        $date = date('Y-m-d', strtotime('+5 days'));
        $appointment = Appointment::create([
            'Title'             => 'Vorstellung',
            'DateStart'         => $date,
            'EventID'           => $this->event->ID,
            'EnableRoleCasting' => true,
        ]);
        $appointment->write();
        AppointmentParticipation::create(['ParentID' => $appointment->ID, 'MemberID' => $this->reader->ID, 'Type' => 'Accept'])->write();

        $ok = $this->apiOk($this->editor, 'POST', 'eventAssignmentStore/' . $this->event->ID, [
            'RoleID' => $this->ophelia->ID, 'MemberID' => $this->reader->ID, 'Date' => $date,
        ], 'skript');
        $this->assertCount(2, $ok['data']['assignments']);

        // Wer nicht zugesagt hat, kann nicht besetzt werden
        $denied = $this->api($this->editor, 'POST', 'eventAssignmentStore/' . $this->event->ID, [
            'RoleID' => $this->hamlet->ID, 'MemberID' => $this->editor->ID, 'Date' => $date,
        ], 'skript');
        $this->assertSame(400, $denied['_status']);

        // Unsichtbares Skript: Rollen nicht besetzbar, Skript nicht auf der Event-Seite
        $this->apiOk($this->admin, 'PUT', 'visibility/' . $page->ID, ['RoleIDs' => [$this->adminRole->ID]]);
        $event = $this->apiOk($this->editor, 'GET', 'eventScripts/' . $this->event->ID, null, 'skript');
        $this->assertSame([], $event['scripts']);
        $this->assertSame([], $event['assignments']);
    }

    public function testAttachAndDetachScripts(): void
    {
        $page = $this->migratedPage();
        $other = OrgEvent::create(['Title' => 'Sommerfest', 'OrganizationID' => $this->org->ID]);
        $other->write();

        $this->assertSame(403, $this->api($this->reader, 'POST', 'eventScriptAttach/' . $other->ID, ['PageID' => $page->ID], 'skript')['_status']);
        $result = $this->apiOk($this->editor, 'POST', 'eventScriptAttach/' . $other->ID, ['PageID' => $page->ID], 'skript')['data'];
        $this->assertSame(['Theaterwoche'], $result['scripts'][0]['OtherEvents']);

        $created = $this->apiOk($this->editor, 'POST', 'eventScriptAttach/' . $other->ID, ['Title' => 'Neues Stück'], 'skript')['data'];
        $this->assertCount(2, $created['scripts']);
        $this->assertSame('script', TextPage::get()->filter('Title', 'Neues Stück')->first()->Type);

        // Lösen entfernt die Besetzungen dieses Events
        $this->apiOk($this->editor, 'DELETE', 'eventScriptDetach/' . $this->event->ID . '?page=' . $page->ID, null, 'skript');
        $this->assertSame(0, ScriptRoleAssignment::get()->filter('EventID', $this->event->ID)->count());
        $this->assertNotNull(TextPage::get()->byID($page->ID));
    }
}
