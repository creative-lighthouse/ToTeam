<?php

namespace App\Tests\Tickets;

use App\Auth\JwtHelper;
use App\Maps\BoardImage;
use App\Maps\Map;
use App\Maps\SeatingPlanContent;
use App\Teams\OrgEvent;
use App\Teams\Organization;
use App\Teams\OrganizationMembership;
use App\Teams\OrgRole;
use App\Tickets\TicketBooking;
use App\Tickets\TicketBookingSeat;
use App\Tickets\TicketCheckIn;
use App\Tickets\TicketPriceClass;
use App\Tickets\TicketShow;
use SilverStripe\Control\Director;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Security\Member;

/**
 * Sitzpläne (maps/createseating, saveseating) und Ticketbuchung (api/v1/tickets):
 * öffentlich ohne Konto buchen, keine Doppelbuchung, Stornieren, Hand-Buchungen
 * und Rechte der Verwaltung.
 */
class TicketBookingTest extends SapphireTest
{
    protected $usesDatabase = true;

    private Organization $org;
    private Member $admin;
    private Member $member;
    private OrgEvent $event;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::create(['Title' => 'Theaterverein']);
        $this->org->write();
        $roles = OrgRole::get()->filter('OrganizationID', $this->org->ID);
        $this->admin = $this->createOrgMember('Admin', $roles->filter('Title', 'Administrator')->first());
        $this->member = $this->createOrgMember('Mitglied', $roles->filter('Title', 'Mitglied')->first());

        $this->event = OrgEvent::create([
            'Title' => 'Sommernachtstraum',
            'OrganizationID' => $this->org->ID,
            'IsPublic' => true,
        ]);
        $this->event->write();
    }

    public function testSeatingPlanIsCleanedAndStored(): void
    {
        $planID = $this->createPlan();

        $saved = $this->maps($this->admin, 'POST', 'saveseating/' . $planID, [
            'title' => 'Saal',
            'version' => 0,
            'items' => [
                ['id' => 's1', 'type' => 'seat', 'shape' => 'round', 'row' => 'A', 'label' => '1', 'x' => 0, 'y' => 0, 'width' => 40, 'height' => 40],
                ['id' => 't1', 'type' => 'table', 'shape' => 'hexagon', 'x' => 100, 'y' => 0, 'width' => 5, 'height' => 120, 'radius' => 999],
                ['id' => 'x1', 'type' => 'spaceship', 'x' => 0, 'y' => 0],
                ['id' => 'img', 'type' => 'image', 'imageId' => 9999, 'x' => 0, 'y' => 0],
            ],
            'walls' => [
                ['id' => 'w1', 'points' => [[0, 0], [200, 0], [200, 100]], 'thickness' => 500],
                ['id' => 'w2', 'points' => [[0, 0]]],
            ],
            'settings' => ['lockImages' => true],
        ]);
        $this->assertSame(200, $saved['_status'], $saved['error'] ?? '');

        $map = $this->maps($this->member, 'GET', 'view/' . $planID)['map'];
        $this->assertSame('seating', $map['type']);
        $this->assertSame('Saal', $map['title']);
        $items = array_column($map['seatingItems'], null, 'id');
        $this->assertSame(['s1', 't1', 'x1'], array_keys($items), 'Bild ohne Bild dieses Plans fällt weg');
        $this->assertSame('round', $items['s1']['shape']);
        $this->assertSame('A', $items['s1']['row']);
        $this->assertSame('rect', $items['t1']['shape'], 'Unbekannte Tischform fällt auf eckig zurück');
        $this->assertEquals(10, $items['t1']['width'], 'Mindestgröße');
        $this->assertEquals(400, $items['t1']['radius'], 'Eckenrundung ist gedeckelt');
        $this->assertSame('seat', $items['x1']['type'], 'Unbekannter Typ wird zum Sitz');
        $this->assertCount(1, $map['seatingWalls'], 'Wand mit einem Punkt fällt weg');
        $this->assertEquals(60, $map['seatingWalls'][0]['thickness']);
        $this->assertTrue($map['seatingSettings']['lockImages']);

        // Veralteter Stand → Konflikt mit aktuellem Inhalt
        $conflict = $this->maps($this->admin, 'POST', 'saveseating/' . $planID, ['version' => 0, 'items' => []]);
        $this->assertSame(409, $conflict['_status']);
        $this->assertCount(3, $conflict['items']);

        // In der Übersicht als Sitzplan im Event-Tab, mit Sitzanzahl
        $overview = $this->maps($this->member, 'GET', '');
        $entry = array_values(array_filter($overview['eventPlans'], fn ($e) => $e['mapId'] === $planID))[0];
        $this->assertSame('seating', $entry['type']);
        $this->assertSame(2, $entry['seatCount']);
    }

    public function testSeatingPlanNeedsEventAndRights(): void
    {
        $denied = $this->maps($this->member, 'POST', 'createseating', ['title' => 'Saal', 'eventId' => $this->event->ID]);
        $this->assertSame(403, $denied['_status']);
        $noTarget = $this->maps($this->admin, 'POST', 'createseating', ['title' => 'Saal']);
        $this->assertSame(400, $noTarget['_status']);
        $templateDenied = $this->maps($this->member, 'POST', 'createseating', ['title' => 'Saal', 'organizationId' => $this->org->ID]);
        $this->assertSame(403, $templateDenied['_status'], 'Vorlagen der Organisation brauchen TEXT_SEATING_EDIT');
    }

    public function testTemplateCanBeCopiedIntoEvent(): void
    {
        // Vorlage der Organisation (Tab "Allgemein"), mit einem Grundriss-Bild
        $created = $this->maps($this->admin, 'POST', 'createseating', ['title' => 'Saal Gemeindehaus', 'organizationId' => $this->org->ID]);
        $this->assertSame(200, $created['_status'], $created['error'] ?? '');
        $templateID = (int) $created['data']['seatingId'];
        $template = Map::get()->byID($templateID);
        $this->assertSame(0, (int) $template->EventID);
        $image = BoardImage::create(['MapID' => $templateID, 'StoragePath' => 'boards/x/y.jpg', 'Width' => 800, 'Height' => 600]);
        $image->write();
        $saved = $this->maps($this->admin, 'POST', 'saveseating/' . $templateID, [
            'version' => 0,
            'items' => [
                ['id' => 'img', 'type' => 'image', 'imageId' => $image->ID, 'x' => 0, 'y' => 0, 'width' => 800, 'height' => 600],
                ['id' => 's1', 'type' => 'seat', 'row' => 'A', 'label' => '1', 'x' => 0, 'y' => 0, 'width' => 40, 'height' => 40],
                ['id' => 's2', 'type' => 'seat', 'row' => 'A', 'label' => '2', 'x' => 50, 'y' => 0, 'width' => 40, 'height' => 40],
            ],
            'walls' => [['id' => 'w1', 'points' => [[0, 0], [100, 0]], 'thickness' => 10]],
        ]);
        $this->assertSame(200, $saved['_status'], $saved['error'] ?? '');

        $overview = $this->maps($this->member, 'GET', '');
        $this->assertContains($templateID, array_column($overview['maps'], 'id'), 'Vorlage steht unter "Allgemein"');

        // Eine Vorlage ist nicht buchbar: Vorstellungen nehmen nur Pläne des Events
        $show = $this->tickets($this->admin, 'POST', 'showStore/' . $this->event->ID, [
            'date' => date('Y-m-d', strtotime('+1 day')),
            'seatingPlanId' => $templateID,
        ]);
        $this->assertSame(400, $show['_status']);

        $sources = $this->tickets($this->admin, 'GET', 'overview/' . $this->event->ID)['copySources'];
        $this->assertSame([$templateID], array_column($sources, 'ID'));
        $this->assertNull($sources[0]['EventTitle']);
        $this->assertSame(2, $sources[0]['SeatCount']);

        // Kopie ins Event — ohne Bunny-Speicher fällt das Bild weg, der Rest kommt mit
        $copy = $this->maps($this->admin, 'POST', 'createseating', [
            'title' => 'Saal (Sommernachtstraum)',
            'eventId' => $this->event->ID,
            'sourceId' => $templateID,
        ]);
        $this->assertSame(200, $copy['_status'], $copy['error'] ?? '');
        $this->assertSame(1, $copy['data']['droppedImages']);
        $copyID = (int) $copy['data']['seatingId'];
        $this->assertNotSame($templateID, $copyID);

        $map = $this->maps($this->member, 'GET', 'view/' . $copyID)['map'];
        $this->assertSame((int) $this->event->ID, $map['eventId']);
        $this->assertSame(['s1', 's2'], array_column($map['seatingItems'], 'id'), 'Sitze behalten ihre ids');
        $this->assertCount(1, $map['seatingWalls']);

        // Unabhängig: Änderungen an der Kopie lassen die Vorlage in Ruhe
        $this->maps($this->admin, 'POST', 'saveseating/' . $copyID, ['version' => 0, 'items' => []]);
        $this->assertSame(2, SeatingPlanContent::seatCount(Map::get()->byID($templateID)));

        // Die Kopie gehört dem Event und ist buchbar
        $show = $this->tickets($this->admin, 'POST', 'showStore/' . $this->event->ID, [
            'date' => date('Y-m-d', strtotime('+1 day')),
            'seatingPlanId' => $copyID,
        ]);
        $this->assertSame(200, $show['_status'], $show['error'] ?? '');

        // Fremde Pläne taugen nicht als Vorlage
        $foreignOrg = Organization::create(['Title' => 'Andere']);
        $foreignOrg->write();
        $foreign = Map::create(['Title' => 'Fremd', 'Type' => Map::TYPE_SEATING, 'ParentID' => $foreignOrg->ID]);
        $foreign->write();
        $denied = $this->maps($this->admin, 'POST', 'createseating', [
            'title' => 'Klau', 'eventId' => $this->event->ID, 'sourceId' => $foreign->ID,
        ]);
        $this->assertSame(404, $denied['_status']);
    }

    public function testPublicBookingFlow(): void
    {
        $showID = $this->createBookableShow(['A1', 'A2', 'A3', 'A4']);

        // Ohne Anmeldung sichtbar
        $listing = $this->tickets(null, 'GET', 'event/' . $this->event->URLSegment);
        $this->assertSame(200, $listing['_status']);
        $this->assertCount(1, $listing['shows']);
        $this->assertSame(4, $listing['shows'][0]['FreeCount']);

        $show = $this->tickets(null, 'GET', 'show/' . $showID);
        $this->assertCount(4, $show['plan']['items']);
        $this->assertSame([], $show['taken']);
        $this->assertNull($show['plan']['title'], 'Interner Plantitel bleibt verborgen');

        $booked = $this->tickets(null, 'POST', 'book/' . $showID, [
            'seatIds' => ['A1', 'A2'],
            'name' => 'Erika Muster',
            'email' => 'erika@example.com',
        ]);
        $this->assertSame(200, $booked['_status'], $booked['error'] ?? '');
        $this->assertMatchesRegularExpression('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/', $booked['data']['code']);
        $this->assertEmailSent('erika@example.com');

        $show = $this->tickets(null, 'GET', 'show/' . $showID);
        $this->assertEqualsCanonicalizing(['A1', 'A2'], $show['taken']);

        // Derselbe Platz ein zweites Mal: abgelehnt, nichts gebucht
        $again = $this->tickets(null, 'POST', 'book/' . $showID, [
            'seatIds' => ['A2', 'A3'],
            'name' => 'Max',
            'email' => 'max@example.com',
        ]);
        $this->assertSame(409, $again['_status']);
        $this->assertSame(['A2'], $again['takenSeatIds']);
        $this->assertSame(1, TicketBooking::get()->count());
        $this->assertSame(2, TicketBookingSeat::get()->count());

        // Ticket über den Link, dann selbst stornieren → Plätze wieder frei
        $token = $booked['data']['token'];
        $ticket = $this->tickets(null, 'GET', 'ticket/' . $token);
        $this->assertSame(['Reihe A, Platz 1', 'Reihe A, Platz 2'], $ticket['booking']['Seats']);
        $this->assertTrue($ticket['booking']['CanCancel']);

        $cancelled = $this->tickets(null, 'POST', 'cancel/' . $token);
        $this->assertSame('cancelled', $cancelled['data']['booking']['Status']);
        $this->assertSame([], $this->tickets(null, 'GET', 'show/' . $showID)['taken']);
        // Beschriftung bleibt für die Historie
        $this->assertSame(['Reihe A, Platz 1', 'Reihe A, Platz 2'], $cancelled['data']['booking']['Seats']);
    }

    public function testBookingValidation(): void
    {
        $showID = $this->createBookableShow(['A1', 'A2', 'A3'], ['maxSeatsPerBooking' => 2]);
        $base = ['name' => 'Erika', 'email' => 'erika@example.com'];

        $this->assertSame(400, $this->tickets(null, 'POST', 'book/' . $showID, $base + ['seatIds' => ['A1', 'A2', 'A3']])['_status'], 'Höchstzahl');
        $this->assertSame(400, $this->tickets(null, 'POST', 'book/' . $showID, $base + ['seatIds' => ['Z9']])['_status'], 'Unbekannter Platz');
        $this->assertSame(400, $this->tickets(null, 'POST', 'book/' . $showID, $base + ['seatIds' => []])['_status'], 'Kein Platz');
        $this->assertSame(400, $this->tickets(null, 'POST', 'book/' . $showID, ['name' => 'E', 'email' => 'kaputt', 'seatIds' => ['A1']])['_status'], 'E-Mail');
        $this->assertSame(400, $this->tickets(null, 'POST', 'book/' . $showID, $base + ['seatIds' => ['A1'], 'website' => 'spam'])['_status'], 'Honigtopf');
        $this->assertSame(0, TicketBooking::get()->count());
    }

    public function testShowIsOnlyBookableWhenOpenPublicAndUpcoming(): void
    {
        $showID = $this->createBookableShow(['A1']);
        $show = TicketShow::get()->byID($showID);

        $show->BookingOpen = false;
        $show->write();
        $this->assertSame(404, $this->tickets(null, 'GET', 'show/' . $showID)['_status']);

        $show->BookingOpen = true;
        $show->Date = date('Y-m-d', strtotime('-1 day'));
        $show->write();
        $this->assertSame(404, $this->tickets(null, 'GET', 'show/' . $showID)['_status']);

        $show->Date = date('Y-m-d', strtotime('+1 day'));
        $show->write();
        $this->event->IsPublic = false;
        $this->event->write();
        $this->assertSame(404, $this->tickets(null, 'GET', 'show/' . $showID)['_status']);
        $this->assertFalse(OrgEvent::get()->byID($this->event->ID)->hasBookableShows());
    }

    public function testManualBookingAndAdminRights(): void
    {
        $showID = $this->createBookableShow(['A1', 'A2', 'A3']);

        // Ohne TICKETS_MANAGE keine Namen und E-Mails
        $this->assertSame(403, $this->tickets($this->member, 'GET', 'bookings/' . $showID)['_status']);
        $this->assertSame(403, $this->tickets($this->member, 'POST', 'manualBooking/' . $showID, ['seatIds' => ['A1']])['_status']);
        // Die Übersicht auf der Event-Seite sehen Mitglieder trotzdem
        $overview = $this->tickets($this->member, 'GET', 'overview/' . $this->event->ID);
        $this->assertFalse($overview['CanManageBookings']);
        $this->assertCount(1, $overview['shows']);

        $manual = $this->tickets($this->admin, 'POST', 'manualBooking/' . $showID, [
            'seatIds' => ['A3'],
            'name' => 'Bürgermeisterin',
            'note' => 'Ehrengast',
        ]);
        $this->assertSame(200, $manual['_status'], $manual['error'] ?? '');
        $this->assertSame('manual', $manual['data']['bookings'][0]['Source']);
        $this->assertSame((int) $manual['data']['bookingId'], $manual['data']['seatOwners']['A3']);
        $this->assertNull($manual['data']['bookings'][0]['EmailSentAt'], 'Ohne E-Mail-Adresse wird nichts verschickt');

        // Öffentlich ist der Platz jetzt belegt
        $public = $this->tickets(null, 'POST', 'book/' . $showID, ['seatIds' => ['A3'], 'name' => 'X', 'email' => 'x@example.com']);
        $this->assertSame(409, $public['_status']);

        // Stornieren durch die Verwaltung gibt ihn frei
        $cancel = $this->tickets($this->admin, 'POST', 'bookingCancel/' . $manual['data']['bookingId']);
        $this->assertSame(200, $cancel['_status']);
        $this->assertSame([], (array) $cancel['data']['seatOwners']);
    }

    public function testDeletingSeatWithBookingIsReportedAndPlanCannotBeSwapped(): void
    {
        $showID = $this->createBookableShow(['A1', 'A2']);
        $planID = (int) TicketShow::get()->byID($showID)->SeatingPlanID;
        $this->tickets(null, 'POST', 'book/' . $showID, ['seatIds' => ['A2'], 'name' => 'E', 'email' => 'e@example.com']);

        $saved = $this->maps($this->admin, 'POST', 'saveseating/' . $planID, [
            'items' => [['id' => 'A1', 'type' => 'seat', 'row' => 'A', 'label' => '1']],
        ]);
        $this->assertSame(['Reihe A, Platz 2'], $saved['data']['orphanedSeats']);

        $state = $this->tickets($this->admin, 'GET', 'bookings/' . $showID);
        $this->assertSame('A2', $state['orphanedSeats'][0]['SeatID']);

        $otherPlan = $this->createPlan();
        $swap = $this->tickets($this->admin, 'POST', 'showUpdate/' . $showID, ['seatingPlanId' => $otherPlan]);
        $this->assertSame(400, $swap['_status']);
    }

    public function testDeletingPlanClosesBooking(): void
    {
        $showID = $this->createBookableShow(['A1']);
        $planID = (int) TicketShow::get()->byID($showID)->SeatingPlanID;
        Map::get()->byID($planID)->delete();

        $show = TicketShow::get()->byID($showID);
        $this->assertSame(0, (int) $show->SeatingPlanID);
        $this->assertFalse((bool) $show->BookingOpen);
    }

    // ── Hilfen ─────────────────────────────────────────────────────────────

    public function testCheckInSyncAndScan(): void
    {
        $showID = $this->createBookableShow(['A1', 'A2', 'A3', 'A4']);
        $booked = $this->tickets(null, 'POST', 'book/' . $showID, ['seatIds' => ['A1', 'A2'], 'name' => 'Erika', 'email' => 'erika@example.com']);
        $code = $booked['data']['code'];

        // Ohne Recht kein Zugriff, Mitglied ohne Einlass-Recht auch nicht
        $this->assertSame(401, $this->tickets(null, 'GET', 'checkin/' . $showID)['_status']);
        $this->assertSame(403, $this->tickets($this->member, 'GET', 'checkin/' . $showID)['_status']);

        $state = $this->tickets($this->admin, 'GET', 'checkin/' . $showID . '?plan=1');
        $this->assertSame(200, $state['_status'], $state['error'] ?? '');
        $this->assertNotEmpty($state['plan']['items']);
        $this->assertSame([], (array) $state['checkedIn']);
        $this->assertArrayNotHasKey('Email', $state['bookings'][0], 'Einlass sieht keine E-Mails');
        $this->assertSame(['Reihe A, Platz 1–2'], $state['bookings'][0]['Seats']);

        // Unverändert → nur der Fingerabdruck
        $same = $this->tickets($this->admin, 'GET', 'checkin/' . $showID . '?fp=' . $state['fingerprint']);
        $this->assertTrue($same['unchanged']);

        // Ungebuchten Platz abhaken (freie Platzwahl), zweimal setzen schadet nicht
        $set = $this->tickets($this->admin, 'POST', 'checkinSet/' . $showID, ['seatIds' => ['A4'], 'checked' => true]);
        $this->assertSame(200, $set['_status'], $set['error'] ?? '');
        $this->tickets($this->admin, 'POST', 'checkinSet/' . $showID, ['seatIds' => ['A4'], 'checked' => true]);
        $this->assertSame(['A4'], array_keys($set['checkedIn']));
        $this->assertNotSame($state['fingerprint'], $set['fingerprint']);
        $this->assertSame(400, $this->tickets($this->admin, 'POST', 'checkinSet/' . $showID, ['seatIds' => ['Z9'], 'checked' => true])['_status']);

        // Am Einlass besetzt = für die Buchung belegt (live), auch in der Verwaltung
        $public = $this->tickets(null, 'GET', 'show/' . $showID);
        $this->assertContains('A4', $public['taken']);
        $this->assertSame(1, $public['show']['FreeCount']);
        $this->assertSame(409, $this->tickets(null, 'POST', 'book/' . $showID, ['seatIds' => ['A4'], 'name' => 'Spät', 'email' => 'spaet@example.com'])['_status']);
        $this->assertSame(['A4'], $this->tickets($this->admin, 'GET', 'bookings/' . $showID)['checkedInUnbooked']);

        // Scan: Code ohne Strich und klein geschrieben hakt alle Plätze der Buchung ab
        $scan = $this->tickets($this->admin, 'POST', 'checkinScan/' . $showID, ['code' => strtolower(str_replace('-', '', $code))]);
        $this->assertSame(200, $scan['_status'], $scan['error'] ?? '');
        $this->assertSame('ok', $scan['result']);
        $this->assertEqualsCanonicalizing(['A1', 'A2', 'A4'], array_keys($scan['checkedIn']));
        $again = $this->tickets($this->admin, 'POST', 'checkinScan/' . $showID, ['code' => $code]);
        $this->assertSame('already', $again['result']);
        $this->assertSame(404, $this->tickets($this->admin, 'POST', 'checkinScan/' . $showID, ['code' => 'ZZZZ-ZZZZ'])['_status']);

        // Zurücknehmen
        $undo = $this->tickets($this->admin, 'POST', 'checkinSet/' . $showID, ['seatIds' => ['A1'], 'checked' => false]);
        $this->assertEqualsCanonicalizing(['A2', 'A4'], array_keys($undo['checkedIn']));

        // Ticket einer anderen Vorstellung
        $otherShow = $this->createBookableShow(['B1']);
        $wrong = $this->tickets($this->admin, 'POST', 'checkinScan/' . $otherShow, ['code' => $code]);
        $this->assertSame(409, $wrong['_status']);
        $this->assertSame('wrongShow', $wrong['result']);

        // Löschen der Vorstellung räumt die Haken mit ab
        TicketShow::get()->byID($showID)->delete();
        $this->assertSame(0, TicketCheckIn::get()->filter('ShowID', $showID)->count());
    }

    public function testTicketPlanAndLiveShow(): void
    {
        $showID = $this->createBookableShow(['A1', 'A2', 'A3', 'A5']);
        $mine = $this->tickets(null, 'POST', 'book/' . $showID, ['seatIds' => ['A1', 'A2', 'A5'], 'name' => 'Ich', 'email' => 'ich@example.com']);
        $this->tickets(null, 'POST', 'book/' . $showID, ['seatIds' => ['A3'], 'name' => 'Du', 'email' => 'du@example.com']);
        $token = $mine['data']['token'];

        $ticket = $this->tickets(null, 'GET', 'ticket/' . $token)['booking'];
        $this->assertSame(['Reihe A, Platz 1–2', 'Reihe A, Platz 5'], $ticket['SeatGroups'], 'Nur lückenlose Nummern werden zusammengefasst');

        $plan = $this->tickets(null, 'GET', 'ticketPlan/' . $token);
        $this->assertSame(200, $plan['_status'], $plan['error'] ?? '');
        $this->assertEqualsCanonicalizing(['A1', 'A2', 'A5'], $plan['own']);
        $this->assertSame(['A3'], $plan['taken']);
        $this->assertCount(4, $plan['plan']['items']);
        $this->assertTrue($this->tickets(null, 'GET', 'ticketPlan/' . $token . '?fp=' . $plan['fingerprint'])['unchanged']);

        // Live-Belegung der Buchungsseite
        $show = $this->tickets(null, 'GET', 'show/' . $showID);
        $this->assertTrue($this->tickets(null, 'GET', 'show/' . $showID . '?fp=' . $show['fingerprint'])['unchanged']);
        $this->tickets($this->admin, 'POST', 'manualBooking/' . $showID, ['seatIds' => []]);
        TicketBooking::get()->filter('Name', 'Du')->first()->cancel();
        $live = $this->tickets(null, 'GET', 'show/' . $showID . '?fp=' . $show['fingerprint']);
        $this->assertArrayNotHasKey('plan', $live);
        $this->assertNotContains('A3', $live['taken']);

        // Verwaltung live
        $bookings = $this->tickets($this->admin, 'GET', 'bookings/' . $showID);
        $this->assertTrue($this->tickets($this->admin, 'GET', 'bookings/' . $showID . '?fp=' . $bookings['fingerprint'])['unchanged']);
    }

    public function testNonPublicEventIsBookableViaLink(): void
    {
        $showID = $this->createBookableShow(['A1', 'A2']);
        $this->event->IsPublic = false;
        $this->event->write();

        // Ohne Link: weder Event noch Vorstellung
        $this->assertSame(404, $this->tickets(null, 'GET', 'event/' . $this->event->URLSegment)['_status']);
        $this->assertSame(404, $this->tickets(null, 'GET', 'show/' . $showID)['_status']);
        $guest = ['seatIds' => ['A1'], 'name' => 'Gast', 'email' => 'gast@example.com'];
        $this->assertSame(404, $this->tickets(null, 'POST', 'book/' . $showID, $guest)['_status']);

        // Buchungslink aus der Verwaltung (nur mit TICKETS_MANAGE)
        $this->assertNull($this->tickets($this->member, 'GET', 'overview/' . $this->event->ID)['BookingLink']);
        $link = $this->tickets($this->admin, 'GET', 'overview/' . $this->event->ID)['BookingLink'];
        $this->assertMatchesRegularExpression('#^/app/book/[a-f0-9]{24}$#', $link);
        $token = basename($link);

        $listing = $this->tickets(null, 'GET', 'event/' . $token);
        $this->assertSame(200, $listing['_status'], $listing['error'] ?? '');
        $this->assertCount(1, $listing['shows']);
        $this->assertSame(200, $this->tickets(null, 'GET', 'show/' . $showID . '?link=' . $token)['_status']);
        $this->assertSame(404, $this->tickets(null, 'GET', 'show/' . $showID . '?link=' . str_repeat('0', 24))['_status']);
        $booked = $this->tickets(null, 'POST', 'book/' . $showID, $guest + ['link' => $token]);
        $this->assertSame(200, $booked['_status'], $booked['error'] ?? '');

        // Neuer Link: der alte ist ungültig
        $this->assertSame(403, $this->tickets($this->member, 'POST', 'linkReset/' . $this->event->ID)['_status']);
        $newLink = $this->tickets($this->admin, 'POST', 'linkReset/' . $this->event->ID)['data']['BookingLink'];
        $this->assertNotSame($link, $newLink);
        $this->assertSame(404, $this->tickets(null, 'GET', 'event/' . $token)['_status']);
    }

    public function testMembersOnlyShow(): void
    {
        $showID = $this->createBookableShow(['A1', 'A2'], ['bookingAccess' => 'members']);
        $guest = ['seatIds' => ['A1'], 'name' => 'Gast', 'email' => 'gast@example.com'];

        // Für Gäste unsichtbar — auch über den Buchungslink —, mit Hinweis aufs Anmelden
        $listing = $this->tickets(null, 'GET', 'event/' . $this->event->URLSegment);
        $this->assertSame([], $listing['shows']);
        $this->assertTrue($listing['membersOnlyHidden']);
        $token = basename($this->tickets($this->admin, 'GET', 'overview/' . $this->event->ID)['BookingLink']);
        $this->assertSame(404, $this->tickets(null, 'POST', 'book/' . $showID, $guest + ['link' => $token])['_status']);
        $this->assertFalse(TicketShow::get()->byID($showID)->isBookable(), 'Kein "Tickets buchen" auf der Event-Seite');

        // Angemeldete Mitglieder buchen, auch bei nicht öffentlichem Event
        $this->event->IsPublic = false;
        $this->event->write();
        $this->assertCount(1, $this->tickets($this->member, 'GET', 'event/' . $this->event->URLSegment)['shows']);
        $booked = $this->tickets($this->member, 'POST', 'book/' . $showID, $guest);
        $this->assertSame(200, $booked['_status'], $booked['error'] ?? '');
    }

    public function testPriceClasses(): void
    {
        $showID = $this->createBookableShow(['A1', 'A2', 'A3', 'A4']);
        $planID = (int) TicketShow::get()->byID($showID)->SeatingPlanID;

        // Nur mit TICKETS_MANAGE
        $this->assertSame(403, $this->tickets($this->member, 'POST', 'priceClassStore/' . $this->event->ID, ['title' => 'X'])['_status']);
        $this->assertSame(400, $this->tickets($this->admin, 'POST', 'priceClassStore/' . $this->event->ID, ['title' => ''])['_status']);
        $this->assertSame(400, $this->tickets($this->admin, 'POST', 'priceClassStore/' . $this->event->ID, ['title' => 'X', 'price' => 'abc'])['_status']);

        $parkett = $this->tickets($this->admin, 'POST', 'priceClassStore/' . $this->event->ID, ['title' => 'Parkett', 'price' => '25,50', 'color' => 'red']);
        $this->assertSame(200, $parkett['_status'], $parkett['error'] ?? '');
        $parkettID = $parkett['data']['priceClass']['ID'];
        $this->assertEquals(25.5, $parkett['data']['priceClass']['Price']);
        $loge = $this->tickets($this->admin, 'POST', 'priceClassStore/' . $this->event->ID, ['title' => 'Loge', 'price' => null, 'color' => 'nope']);
        $logeID = $loge['data']['priceClass']['ID'];
        $this->assertNull($loge['data']['priceClass']['Price'], 'Preis ist optional');
        $this->assertSame('blue', $loge['data']['priceClass']['Color'], 'Unbekannte Farbe fällt zurück');

        $assigned = $this->tickets($this->admin, 'POST', 'priceClassAssign/' . $planID, ['seatIds' => ['A1', 'A2', 'Z9'], 'priceClassId' => $parkettID]);
        $this->assertSame(200, $assigned['_status'], $assigned['error'] ?? '');
        $this->assertSame(['A1' => $parkettID, 'A2' => $parkettID], $assigned['data']['seatClasses'], 'Unbekannte Plätze fallen weg');
        $this->tickets($this->admin, 'POST', 'priceClassAssign/' . $planID, ['seatIds' => ['A3'], 'priceClassId' => $logeID]);

        // Öffentlich sichtbar im Plan
        $show = $this->tickets(null, 'GET', 'show/' . $showID);
        $this->assertCount(2, $show['plan']['priceClasses']);
        $this->assertSame($logeID, $show['plan']['seatClasses']['A3']);

        // Buchung gruppiert nach Klasse, Plätze ohne Klasse zuletzt, Summe nur über Preise
        $booked = $this->tickets(null, 'POST', 'book/' . $showID, ['seatIds' => ['A4', 'A2', 'A3', 'A1'], 'name' => 'Erika', 'email' => 'erika@example.com']);
        $this->assertSame(200, $booked['_status'], $booked['error'] ?? '');
        $ticket = $this->tickets(null, 'GET', 'ticket/' . $booked['data']['token'])['booking'];
        $this->assertSame(['Parkett', 'Loge', null], array_column($ticket['PriceGroups'], 'Title'));
        $this->assertSame(['Reihe A, Platz 1–2'], $ticket['PriceGroups'][0]['SeatGroups']);
        $this->assertEquals(51, $ticket['TotalPrice']);

        // Klasse ändern/löschen ändert das gebuchte Ticket nicht
        $this->tickets($this->admin, 'POST', 'priceClassUpdate/' . $parkettID, ['price' => 99]);
        $deleted = $this->tickets($this->admin, 'POST', 'priceClassDelete/' . $logeID);
        $this->assertCount(1, $deleted['data']['priceClasses']);
        $this->assertSame([], array_keys(array_filter(TicketPriceClass::seatMap($planID), fn ($id) => $id === $logeID)));
        $again = $this->tickets(null, 'GET', 'ticket/' . $booked['data']['token'])['booking'];
        $this->assertEquals(51, $again['TotalPrice']);
        $this->assertSame('Loge', $again['PriceGroups'][1]['Title']);
    }

    public function testSeatLabelsAreGrouped(): void
    {
        $this->assertSame(
            ['Reihe 2, Platz 5–7', 'Reihe 2, Platz 9', 'Reihe 3, Platz 1', 'Loge', 'Tisch 4, Platz 2'],
            TicketBooking::groupSeatLabels(['Reihe 2, Platz 6', 'Reihe 2, Platz 5', 'Reihe 2, Platz 9', 'Reihe 2, Platz 7', 'Reihe 3, Platz 1', 'Loge', 'Tisch 4, Platz 2'])
        );
    }

    private function createPlan(): int
    {
        $created = $this->maps($this->admin, 'POST', 'createseating', ['title' => 'Saal', 'eventId' => $this->event->ID]);
        $this->assertSame(200, $created['_status'], $created['error'] ?? '');
        return (int) $created['data']['seatingId'];
    }

    /** Plan mit Sitzen der Reihe A (IDs wie übergeben, Nummer = Ziffern der ID) und offene Vorstellung morgen */
    private function createBookableShow(array $seatIDs, array $showData = []): int
    {
        $planID = $this->createPlan();
        $items = array_map(fn (string $id, int $i) => [
            'id' => $id, 'type' => 'seat', 'row' => 'A', 'label' => preg_replace('/\D/', '', $id),
            'x' => $i * 50, 'y' => 0, 'width' => 40, 'height' => 40,
        ], $seatIDs, array_keys($seatIDs));
        $saved = $this->maps($this->admin, 'POST', 'saveseating/' . $planID, ['items' => $items]);
        $this->assertSame(200, $saved['_status'], $saved['error'] ?? '');

        $created = $this->tickets($this->admin, 'POST', 'showStore/' . $this->event->ID, $showData + [
            'date' => date('Y-m-d', strtotime('+1 day')),
            'timeStart' => '19:00',
            'seatingPlanId' => $planID,
            'bookingOpen' => true,
        ]);
        $this->assertSame(200, $created['_status'], $created['error'] ?? '');
        return (int) $created['data']['show']['ID'];
    }

    private function createOrgMember(string $name, OrgRole $role): Member
    {
        $member = Member::create(['FirstName' => $name, 'Surname' => 'Test', 'Email' => strtolower($name) . '@example.com']);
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

    private function maps(?Member $as, string $method, string $path, array $json = []): array
    {
        return $this->call('api/v1/maps/' . $path, $as, $method, $json);
    }

    private function tickets(?Member $as, string $method, string $path, array $json = []): array
    {
        return $this->call('api/v1/tickets/' . $path, $as, $method, $json);
    }

    private function call(string $url, ?Member $as, string $method, array $json): array
    {
        $headers = $as ? ['Authorization' => 'Bearer ' . JwtHelper::issueAccessToken((int) $as->ID)] : [];
        $response = Director::test($url, [], null, $method, $method === 'GET' ? null : json_encode($json), $headers);
        $data = json_decode((string) $response->getBody(), true) ?? [];
        $data['_status'] = $response->getStatusCode();
        return $data;
    }
}
