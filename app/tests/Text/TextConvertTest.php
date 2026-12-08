<?php

namespace App\Tests\Text;

use App\Calendar\Appointment;
use App\Photos\Photo;
use App\Skript\ScriptRole;
use App\Skript\ScriptRoleAssignment;
use App\Teams\OrgEvent;
use App\Text\TextPage;
use App\Text\TextProtocolAttendee;

/**
 * Seitentyp wechseln: Dokument ⇄ Skript.
 */
class TextConvertTest extends TextApiTestCase
{
    public function testScriptToDocumentDropsScriptData(): void
    {
        $page = $this->createPage('Stück', 0, 'script');
        $role = $this->apiOk($this->editor, 'POST', 'roleStore', ['PageID' => $page['ID'], 'Title' => 'Hamlet'], 'skript')['data']['role'];
        $this->apiOk($this->editor, 'PUT', 'update/' . $page['ID'], ['Content' => ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'attrs' => ['roleIds' => [$role['ID']]], 'content' => [['type' => 'text', 'text' => 'Sein oder nicht sein']]],
            ['type' => 'paragraph', 'attrs' => ['isDirection' => true], 'content' => [['type' => 'text', 'text' => 'Ab.']]],
        ]]]);
        $event = OrgEvent::create(['Title' => 'Theaterwoche', 'OrganizationID' => $this->org->ID]);
        $event->write();
        TextPage::get()->byID($page['ID'])->Events()->add($event);
        ScriptRoleAssignment::create(['EventID' => $event->ID, 'RoleID' => $role['ID'], 'MemberID' => $this->reader->ID, 'Date' => '2026-12-20'])->write();
        $photo = Photo::create(['OrganizationID' => $this->org->ID]);
        $photo->write();
        $photo->Characters()->add($role['ID']);

        $this->assertSame(403, $this->api($this->reader, 'POST', 'convert/' . $page['ID'], ['Type' => 'document'])['_status']);
        $converted = $this->apiOk($this->editor, 'POST', 'convert/' . $page['ID'], ['Type' => 'document'])['data']['page'];

        $this->assertSame('document', $converted['Type']);
        $this->assertSame('file-text', $converted['Icon']);
        $this->assertSame('Sein oder nicht sein', $converted['Content']['content'][0]['content'][0]['text']);
        $this->assertArrayNotHasKey('attrs', $converted['Content']['content'][0]);
        $this->assertArrayNotHasKey('attrs', $converted['Content']['content'][1]);
        $this->assertNull(ScriptRole::get()->byID($role['ID']));
        $this->assertSame(0, ScriptRoleAssignment::get()->filter('RoleID', $role['ID'])->count());
        $this->assertSame([], $photo->Characters()->column('ID'));
        $this->assertSame(0, TextPage::get()->byID($page['ID'])->Events()->count());
    }

    public function testDocumentToScriptDropsProtocol(): void
    {
        $appointment = Appointment::create(['Title' => 'Sitzung', 'DateStart' => '2026-12-10']);
        $appointment->write();
        $appointment->Organisations()->add($this->org);

        $page = $this->createPage('Notizen', 0, 'document', null, self::doc('Text bleibt'));
        $this->apiOk($this->editor, 'PUT', 'protocol/' . $page['ID'], ['AppointmentID' => $appointment->ID]);
        $this->apiOk($this->editor, 'PUT', 'protocolAttendee/' . $page['ID'], ['MemberID' => $this->reader->ID, 'Present' => true]);
        // Eigenes Icon bleibt
        $this->apiOk($this->editor, 'PUT', 'update/' . $page['ID'], ['Icon' => 'lamp']);

        $converted = $this->apiOk($this->editor, 'POST', 'convert/' . $page['ID'], ['Type' => 'script'])['data']['page'];
        $this->assertSame('script', $converted['Type']);
        $this->assertSame('lamp', $converted['Icon']);
        $this->assertSame('Text bleibt', $converted['Content']['content'][0]['content'][0]['text']);
        $this->assertSame([], $converted['TypeData']['Roles']);
        $record = TextPage::get()->byID($page['ID']);
        $this->assertSame(0, (int) $record->AppointmentID);
        $this->assertSame(0, TextProtocolAttendee::get()->filter('PageID', $page['ID'])->count());

        $this->assertSame(400, $this->api($this->editor, 'POST', 'convert/' . $page['ID'], ['Type' => 'protocol'])['_status']);
    }
}
