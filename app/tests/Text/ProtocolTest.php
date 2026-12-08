<?php

namespace App\Tests\Text;

use App\Calendar\Appointment;
use App\Calendar\AppointmentParticipation;
use App\Teams\Organization;
use App\Text\TextPage;

/**
 * Protokolle (Dokumente mit verknüpftem Termin): Termin verknüpfen, Zusagen
 * einmalig übernehmen, Anwesenheit von Hand ändern, vom Termin aus anlegen.
 */
class ProtocolTest extends TextApiTestCase
{
    private Appointment $appointment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->appointment = Appointment::create([
            'Title'     => 'Vorstandssitzung',
            'DateStart' => '2026-12-10',
            'TimeStart' => '19:00:00',
        ]);
        $this->appointment->write();
        $this->appointment->Organisations()->add($this->org);

        AppointmentParticipation::create(['ParentID' => $this->appointment->ID, 'MemberID' => $this->editor->ID, 'Type' => 'Accept'])->write();
        AppointmentParticipation::create(['ParentID' => $this->appointment->ID, 'MemberID' => $this->reader->ID, 'Type' => 'Decline'])->write();
    }

    private function attendee(array $page, int $memberID): ?array
    {
        foreach ($page['TypeData']['Protocol']['Attendees'] as $row) {
            if ($row['MemberID'] === $memberID) {
                return $row;
            }
        }
        return null;
    }

    public function testAssignAppointmentAndSyncOnce(): void
    {
        $page = $this->createPage('Sitzung');

        $appointments = $this->apiOk($this->editor, 'GET', 'protocolAppointments/' . $page['ID'])['appointments'];
        $this->assertContains((int) $this->appointment->ID, array_column($appointments, 'ID'));

        $this->assertNull($page['TypeData']['Protocol'], 'Ohne Termin keine Protokoll-Leiste');
        $page = $this->apiOk($this->editor, 'PUT', 'protocol/' . $page['ID'], ['AppointmentID' => $this->appointment->ID])['data']['page'];
        $this->assertSame('Vorstandssitzung', $page['TypeData']['Protocol']['Appointment']['Title']);
        $this->assertSame('2026-12-10', $page['TypeData']['Protocol']['ProtocolDate']);
        $this->assertSame([], $page['TypeData']['Protocol']['Attendees'], 'Kein automatisches Übernehmen');

        $page = $this->apiOk($this->editor, 'POST', 'protocolSync/' . $page['ID'])['data']['page'];
        $this->assertTrue($this->attendee($page, $this->editor->ID)['Present']);
        $this->assertFalse($this->attendee($page, $this->reader->ID)['Present']);
        $this->assertSame('Decline', $this->attendee($page, $this->reader->ID)['RsvpType']);
        $this->assertFalse($this->attendee($page, $this->admin->ID)['Present'], 'Ohne Antwort: nicht anwesend, aber in der Liste');

        // Von Hand: Absager war doch da, Zusager nicht
        $this->apiOk($this->editor, 'PUT', 'protocolAttendee/' . $page['ID'], ['MemberID' => $this->reader->ID, 'Present' => true]);
        $page = $this->apiOk($this->editor, 'PUT', 'protocolAttendee/' . $page['ID'], ['MemberID' => $this->editor->ID, 'Present' => false])['data']['page'];
        $this->assertTrue($this->attendee($page, $this->reader->ID)['Present']);
        $this->assertFalse($this->attendee($page, $this->editor->ID)['Present']);

        // Kalender ändert sich später — das Protokoll bleibt, wie es ist
        $participation = AppointmentParticipation::get()->filter(['ParentID' => $this->appointment->ID, 'MemberID' => $this->reader->ID])->first();
        $participation->Type = 'Decline';
        $participation->write();
        AppointmentParticipation::create(['ParentID' => $this->appointment->ID, 'MemberID' => $this->admin->ID, 'Type' => 'Accept'])->write();
        $page = $this->apiOk($this->reader, 'GET', 'page/' . $page['ID'])['page'];
        $this->assertTrue($this->attendee($page, $this->reader->ID)['Present']);
        $this->assertFalse($this->attendee($page, $this->admin->ID)['Present']);

        // Erneutes Übernehmen nur ausdrücklich — überschreibt die Änderungen
        $page = $this->apiOk($this->editor, 'POST', 'protocolSync/' . $page['ID'])['data']['page'];
        $this->assertFalse($this->attendee($page, $this->reader->ID)['Present']);
        $this->assertTrue($this->attendee($page, $this->admin->ID)['Present']);
        $this->assertTrue($this->attendee($page, $this->editor->ID)['Present']);
    }

    public function testRightsAndValidation(): void
    {
        $page = $this->createPage('Sitzung');
        $this->assertSame(403, $this->api($this->reader, 'PUT', 'protocol/' . $page['ID'], ['AppointmentID' => $this->appointment->ID])['_status']);
        $this->assertSame(400, $this->api($this->editor, 'POST', 'protocolSync/' . $page['ID'])['_status'], 'Ohne Termin');

        $foreign = Appointment::create(['Title' => 'Fremd', 'DateStart' => '2026-12-11']);
        $foreign->write();
        $foreign->Organisations()->add(Organization::get()->exclude('ID', $this->org->ID)->first());
        $this->assertSame(404, $this->api($this->editor, 'PUT', 'protocol/' . $page['ID'], ['AppointmentID' => $foreign->ID])['_status']);

        $this->assertSame(400, $this->api($this->editor, 'PUT', 'protocolAttendee/' . $page['ID'], ['MemberID' => $this->outsider->ID, 'Present' => true])['_status']);

        $script = $this->createPage('Skript', 0, 'script');
        $this->assertSame(400, $this->api($this->editor, 'PUT', 'protocol/' . $script['ID'], ['AppointmentID' => $this->appointment->ID])['_status']);
    }

    public function testCreateFromAppointment(): void
    {
        $info = $this->apiOk($this->reader, 'GET', 'appointmentProtocols/' . $this->appointment->ID);
        $this->assertSame([], $info['protocols']);
        $this->assertSame([], $info['organizations'], 'Leser dürfen keine Protokolle anlegen');

        $this->assertSame(403, $this->api($this->reader, 'POST', 'appointmentProtocol/' . $this->appointment->ID, [])['_status']);
        $page = $this->apiOk($this->editor, 'POST', 'appointmentProtocol/' . $this->appointment->ID, [])['data']['page'];
        $this->assertSame('document', $page['Type']);
        $this->assertSame('notebook-pen', $page['Icon']);
        $this->assertSame('Protokoll Vorstandssitzung – 10.12.2026', $page['Title']);
        $this->assertSame((int) $this->appointment->ID, $page['TypeData']['Protocol']['Appointment']['ID']);
        $this->assertSame('Protokolle', $page['Breadcrumbs'][0]['Title']);

        // Zweites Protokoll landet in derselben Sammelseite
        $second = $this->apiOk($this->editor, 'POST', 'appointmentProtocol/' . $this->appointment->ID, [])['data']['page'];
        $this->assertSame($page['ParentID'], $second['ParentID']);
        $this->assertSame(1, TextPage::get()->filter(['Title' => 'Protokolle', 'OrganizationID' => $this->org->ID])->count());

        $info = $this->apiOk($this->reader, 'GET', 'appointmentProtocols/' . $this->appointment->ID);
        $this->assertCount(2, $info['protocols']);

        // Eingeschränktes Protokoll sieht der Leser am Termin nicht
        $this->apiOk($this->admin, 'PUT', 'visibility/' . $second['ID'], ['RoleIDs' => [$this->adminRole->ID]]);
        $this->assertCount(1, $this->apiOk($this->reader, 'GET', 'appointmentProtocols/' . $this->appointment->ID)['protocols']);
        $this->assertSame([], $this->apiOk($this->outsider, 'GET', 'appointmentProtocols/' . $this->appointment->ID)['protocols']);
    }

    public function testPurgeRemovesAttendees(): void
    {
        $page = $this->createPage('Sitzung');
        $this->apiOk($this->editor, 'PUT', 'protocol/' . $page['ID'], ['AppointmentID' => $this->appointment->ID]);
        $this->apiOk($this->editor, 'POST', 'protocolSync/' . $page['ID']);
        $this->apiOk($this->editor, 'DELETE', 'remove/' . $page['ID']);
        $this->apiOk($this->editor, 'DELETE', 'purge/' . $page['ID']);
        $this->assertSame(0, \App\Text\TextProtocolAttendee::get()->filter('PageID', $page['ID'])->count());
    }

    public function testProtocolsCanBeHiddenPerAppointment(): void
    {
        $this->apiOk($this->editor, 'POST', 'appointmentProtocol/' . $this->appointment->ID, []);

        $this->appointment->EnableProtocol = false;
        $this->appointment->write();

        $info = $this->apiOk($this->editor, 'GET', 'appointmentProtocols/' . $this->appointment->ID);
        $this->assertFalse($info['enabled']);
        $this->assertSame([], $info['organizations'], 'Ausgeblendet: kein Anlegen');
        $this->assertSame(400, $this->api($this->editor, 'POST', 'appointmentProtocol/' . $this->appointment->ID, [])['_status']);
    }

    public function testUnlinkRemovesProtocolData(): void
    {
        $page = $this->createPage('Sitzung');
        $this->apiOk($this->editor, 'PUT', 'protocol/' . $page['ID'], ['AppointmentID' => $this->appointment->ID]);
        $this->apiOk($this->editor, 'POST', 'protocolSync/' . $page['ID']);

        $page = $this->apiOk($this->editor, 'PUT', 'protocol/' . $page['ID'], ['AppointmentID' => 0])['data']['page'];
        $this->assertNull($page['TypeData']['Protocol']);
        $record = TextPage::get()->byID($page['ID']);
        $this->assertNull($record->ProtocolDate);
        $this->assertSame(0, $record->ProtocolAttendees()->count());
    }

    public function testOldProtocolPagesBecomeDocuments(): void
    {
        $page = $this->createPage('Altes Protokoll');
        \SilverStripe\ORM\DB::prepared_query('UPDATE "TextPage" SET "Type" = ? WHERE "ID" = ?', ['protocol', $page['ID']]);
        singleton(TextPage::class)->requireDefaultRecords();
        $this->assertSame('document', TextPage::get()->byID($page['ID'])->Type);
    }
}
