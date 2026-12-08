<?php

namespace App\Controllers\Api;

use App\Controllers\ApiController;
use App\Maps\BoardImage;
use App\Maps\Map;
use App\Maps\SeatingPlanContent;
use App\Teams\OrgEvent;
use App\Teams\OrgPermissions;
use App\Tickets\SeatsTakenException;
use App\Tickets\TicketBooking;
use App\Tickets\TicketMailer;
use App\Tickets\TicketShow;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Environment;
use SilverStripe\Security\Member;

/**
 * Ticketbuchung auf dem Sitzplan eines Events (api/v1/tickets).
 *
 * Öffentlich, ohne Anmeldung:
 *   GET  event/{id|segment}  buchbare Vorstellungen eines öffentlichen Events
 *   GET  show/{id}           Sitzplan einer buchbaren Vorstellung samt belegter Plätze
 *   POST book/{showId}       Plätze buchen {seatIds, name, email, website (Honigtopf)}
 *   GET  ticket/{token}      eigenes Ticket (Link aus der Bestätigungsmail)
 *   POST cancel/{token}      eigene Buchung stornieren
 *
 * Für Mitglieder der Organisation:
 *   GET  overview/{eventId}  Sitzpläne und Vorstellungen (Karte auf der Event-Seite)
 *
 * Mit TICKETS_MANAGE (Buchungsverwaltung):
 *   POST showStore/{eventId}, showUpdate/{showId}, showDelete/{showId}
 *   GET  bookings/{showId}   Plan, Belegung und alle Buchungen einer Vorstellung
 *   POST manualBooking/{showId}  Plätze von Hand als besetzt markieren
 *   POST bookingUpdate/{id}, bookingCancel/{id}, bookingResend/{id}
 */
class TicketsApiController extends ApiController
{
    private static $url_segment = 'api/v1/tickets';

    private static $allowed_actions = [
        'event',
        'show',
        'book',
        'ticket',
        'cancel',
        'overview',
        'showStore',
        'showUpdate',
        'showDelete',
        'bookings',
        'manualBooking',
        'bookingUpdate',
        'bookingCancel',
        'bookingResend',
    ];

    /** Öffentliche Buchungen je IP und Stunde — gegen das Wegbuchen aller Plätze per Skript */
    private const MAX_PUBLIC_BOOKINGS_PER_HOUR = 10;

    // ── Öffentlich ─────────────────────────────────────────────────────────

    /** GET event/{id|segment} */
    public function event(HTTPRequest $request): HTTPResponse
    {
        $event = $this->findEvent((string) $request->param('ID'));
        if (!$event || !$event->IsPublic) {
            return $this->errorResponse('Event nicht gefunden', 404);
        }
        $shows = [];
        foreach ($event->TicketShows() as $show) {
            if ($show->isBookable()) {
                $shows[] = $show->toApi();
            }
        }
        return $this->jsonResponse([
            'event' => $this->eventSummary($event),
            'shows' => $shows,
        ]);
    }

    /** GET show/{id} — nur buchbare Vorstellungen (Verwaltung sieht alle über bookings/) */
    public function show(HTTPRequest $request): HTTPResponse
    {
        $show = TicketShow::get()->byID((int) $request->param('ID'));
        if (!$show || !$show->isBookable()) {
            return $this->errorResponse('Für diese Vorstellung kann gerade nicht gebucht werden.', 404);
        }
        return $this->jsonResponse([
            'event' => $this->eventSummary($show->Event()),
            'show' => $show->toApi(),
            'plan' => $this->planData($show->SeatingPlan(), false),
            'taken' => $show->takenSeatIDs(),
        ]);
    }

    /** POST book/{showId} {seatIds, name, email, website} */
    public function book(HTTPRequest $request): HTTPResponse
    {
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }
        $show = TicketShow::get()->byID((int) $request->param('ID'));
        if (!$show || !$show->isBookable()) {
            return $this->errorResponse('Für diese Vorstellung kann gerade nicht gebucht werden.', 404);
        }

        $data = $this->getJsonBody();
        // Honigtopf: Menschen sehen das Feld nicht, einfache Bots füllen es aus
        if (trim((string) ($data['website'] ?? '')) !== '') {
            return $this->errorResponse('Die Buchung konnte nicht angenommen werden.', 400);
        }

        $name = mb_substr(trim((string) ($data['name'] ?? '')), 0, 255);
        $email = mb_substr(trim((string) ($data['email'] ?? '')), 0, 255);
        if ($name === '') {
            return $this->errorResponse('Bitte gib deinen Namen an.', 400);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->errorResponse('Bitte gib eine gültige E-Mail-Adresse an — dorthin schicken wir die Tickets.', 400);
        }
        $seatIDs = array_values(array_unique(array_map('strval', (array) ($data['seatIds'] ?? []))));
        $max = (int) $show->MaxSeatsPerBooking ?: TicketShow::DEFAULT_MAX_SEATS;
        if (count($seatIDs) > $max) {
            return $this->errorResponse("Pro Buchung sind höchstens {$max} Plätze möglich.", 400);
        }

        $ipHash = $this->ipHash($request);
        $recent = TicketBooking::get()->filter([
            'IPHash' => $ipHash,
            'Created:GreaterThan' => date('Y-m-d H:i:s', time() - 3600),
        ])->count();
        if ($recent >= self::MAX_PUBLIC_BOOKINGS_PER_HOUR) {
            return $this->errorResponse('Zu viele Buchungen in kurzer Zeit. Bitte versuche es später noch einmal.', 429);
        }

        try {
            $booking = TicketBooking::place($show, $seatIDs, [
                'Name' => $name,
                'Email' => $email,
                'IPHash' => $ipHash,
            ], TicketBooking::SOURCE_PUBLIC);
        } catch (SeatsTakenException $e) {
            return $this->jsonResponse([
                'success' => false,
                'error' => $e->getMessage(),
                'takenSeatIds' => $e->seatIDs,
                'taken' => $show->takenSeatIDs(),
            ], 409);
        } catch (\InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 400);
        }

        $sent = TicketMailer::sendConfirmation($booking);

        return $this->successResponse([
            'token' => $booking->Token,
            'code' => $booking->Code,
            'emailSent' => $sent,
        ], 'Plätze gebucht');
    }

    /** GET ticket/{token} */
    public function ticket(HTTPRequest $request): HTTPResponse
    {
        $booking = $this->findByToken((string) $request->param('ID'));
        if (!$booking) {
            return $this->errorResponse('Ticket nicht gefunden', 404);
        }
        return $this->jsonResponse(['booking' => $booking->toPublicApi()]);
    }

    /** POST cancel/{token} — Buchende stornieren selbst, solange die Vorstellung nicht vorbei ist */
    public function cancel(HTTPRequest $request): HTTPResponse
    {
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }
        $booking = $this->findByToken((string) $request->param('ID'));
        if (!$booking) {
            return $this->errorResponse('Ticket nicht gefunden', 404);
        }
        if ($booking->isCancelled()) {
            return $this->successResponse(['booking' => $booking->toPublicApi()], 'Die Buchung war schon storniert.');
        }
        $show = $booking->Show();
        if ($show->exists() && $show->isPast()) {
            return $this->errorResponse('Die Vorstellung ist vorbei — die Buchung lässt sich nicht mehr stornieren.', 400);
        }
        $booking->cancel();
        TicketMailer::sendCancellation($booking);
        return $this->successResponse(['booking' => $booking->toPublicApi()], 'Buchung storniert');
    }

    // ── Event-Seite ────────────────────────────────────────────────────────

    /** GET overview/{eventId|segment} — Karte "Sitzpläne & Tickets" für Mitglieder der Organisation */
    public function overview(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        $event = $this->findEvent((string) $request->param('ID'));
        if (!$event || !$event->isInternalFor($member)) {
            return $this->errorResponse('Event nicht gefunden', 404);
        }
        $canManageBookings = $this->canManageBookings($event, $member);

        $plans = [];
        foreach ($event->SitePlans()->filter('Type', Map::TYPE_SEATING)->sort('Title', 'ASC') as $plan) {
            $plans[] = [
                'ID' => (int) $plan->ID,
                'Title' => $plan->Title,
                'SeatCount' => SeatingPlanContent::seatCount($plan),
                'Preview' => SeatingPlanContent::preview($plan),
            ];
        }
        $shows = [];
        foreach ($event->TicketShows() as $show) {
            $shows[] = $show->toApi(true);
        }

        $canManagePlans = $event->canBeManagedBy($member)
            || $member->hasOrgPermission($event->Organization(), OrgPermissions::MAPS_MANAGE_LAYERS);

        return $this->jsonResponse([
            'plans' => $plans,
            'shows' => $shows,
            // Vorlagen zum Kopieren: Sitzpläne der eigenen Organisationen — vorbereitete
            // Säle ("Allgemein") und die Pläne anderer Events (z.B. vom letzten Jahr)
            'copySources' => $canManagePlans ? $this->seatingCopySources($member, $event) : [],
            'IsPublic' => (bool) $event->IsPublic,
            'CanManageBookings' => $canManageBookings,
            'CanManagePlans' => $canManagePlans,
        ]);
    }

    // ── Vorstellungen verwalten ───────────────────────────────────────────

    /** POST showStore/{eventId} */
    public function showStore(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }
        $event = $this->findEvent((string) $request->param('ID'));
        if (!$event || !$event->isInternalFor($member)) {
            return $this->errorResponse('Event nicht gefunden', 404);
        }
        if (!$this->canManageBookings($event, $member)) {
            return $this->errorResponse('Keine Berechtigung', 403);
        }

        $show = TicketShow::create(['EventID' => $event->ID]);
        $error = $this->applyShowData($show, $this->getJsonBody(), $event);
        if ($error) {
            return $this->errorResponse($error, 400);
        }
        $show->write();
        return $this->successResponse(['show' => $show->toApi(true)], 'Vorstellung angelegt');
    }

    /** POST showUpdate/{showId} */
    public function showUpdate(HTTPRequest $request): HTTPResponse
    {
        [$show, $member, $error] = $this->managedShow($request);
        if ($error) {
            return $error;
        }
        $error = $this->applyShowData($show, $this->getJsonBody(), $show->Event());
        if ($error) {
            return $this->errorResponse($error, 400);
        }
        $show->write();
        return $this->successResponse(['show' => $show->toApi(true)], 'Vorstellung gespeichert');
    }

    /** POST showDelete/{showId} — löscht auch alle Buchungen der Vorstellung */
    public function showDelete(HTTPRequest $request): HTTPResponse
    {
        [$show, $member, $error] = $this->managedShow($request);
        if ($error) {
            return $error;
        }
        $show->delete();
        return $this->successResponse([], 'Vorstellung gelöscht');
    }

    // ── Buchungen verwalten ───────────────────────────────────────────────

    /** GET bookings/{showId} */
    public function bookings(HTTPRequest $request): HTTPResponse
    {
        [$show, $member, $error] = $this->managedShow($request, 'GET');
        if ($error) {
            return $error;
        }
        return $this->jsonResponse($this->bookingState($show));
    }

    /** POST manualBooking/{showId} {seatIds, name?, email?, note?, sendEmail?} */
    public function manualBooking(HTTPRequest $request): HTTPResponse
    {
        [$show, $member, $error] = $this->managedShow($request);
        if ($error) {
            return $error;
        }
        if (!$show->hasSeatingPlan()) {
            return $this->errorResponse('Die Vorstellung hat keinen Sitzplan.', 400);
        }
        $data = $this->getJsonBody();
        $email = mb_substr(trim((string) ($data['email'] ?? '')), 0, 255);
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->errorResponse('Die E-Mail-Adresse ist ungültig.', 400);
        }
        try {
            $booking = TicketBooking::place($show, (array) ($data['seatIds'] ?? []), [
                'Name' => mb_substr(trim((string) ($data['name'] ?? '')), 0, 255),
                'Email' => $email,
                'Note' => mb_substr(trim((string) ($data['note'] ?? '')), 0, 2000),
            ], TicketBooking::SOURCE_MANUAL, $member);
        } catch (SeatsTakenException $e) {
            return $this->jsonResponse([
                'success' => false,
                'error' => $e->getMessage(),
                'takenSeatIds' => $e->seatIDs,
            ] + $this->bookingState($show), 409);
        } catch (\InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 400);
        }
        if ($email !== '' && !empty($data['sendEmail'])) {
            TicketMailer::sendConfirmation($booking);
        }
        return $this->successResponse(['bookingId' => (int) $booking->ID] + $this->bookingState($show), 'Plätze als besetzt markiert');
    }

    /** POST bookingUpdate/{id} {name, email, note} */
    public function bookingUpdate(HTTPRequest $request): HTTPResponse
    {
        [$booking, $error] = $this->managedBooking($request);
        if ($error) {
            return $error;
        }
        $data = $this->getJsonBody();
        if (array_key_exists('email', $data)) {
            $email = mb_substr(trim((string) $data['email']), 0, 255);
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return $this->errorResponse('Die E-Mail-Adresse ist ungültig.', 400);
            }
            $booking->Email = $email;
        }
        if (array_key_exists('name', $data)) {
            $booking->Name = mb_substr(trim((string) $data['name']), 0, 255);
        }
        if (array_key_exists('note', $data)) {
            $booking->Note = mb_substr(trim((string) $data['note']), 0, 2000);
        }
        $booking->write();
        return $this->successResponse($this->bookingState($booking->Show()), 'Buchung gespeichert');
    }

    /** POST bookingCancel/{id} {notify?} */
    public function bookingCancel(HTTPRequest $request): HTTPResponse
    {
        [$booking, $error] = $this->managedBooking($request);
        if ($error) {
            return $error;
        }
        $wasActive = !$booking->isCancelled();
        $booking->cancel();
        if ($wasActive && !empty($this->getJsonBody()['notify'])) {
            TicketMailer::sendCancellation($booking);
        }
        return $this->successResponse($this->bookingState($booking->Show()), 'Buchung storniert');
    }

    /** POST bookingResend/{id} — Bestätigung erneut schicken */
    public function bookingResend(HTTPRequest $request): HTTPResponse
    {
        [$booking, $error] = $this->managedBooking($request);
        if ($error) {
            return $error;
        }
        if ($booking->isCancelled()) {
            return $this->errorResponse('Die Buchung ist storniert.', 400);
        }
        if (!$booking->Email) {
            return $this->errorResponse('Für diese Buchung ist keine E-Mail-Adresse hinterlegt.', 400);
        }
        if (!TicketMailer::sendConfirmation($booking)) {
            return $this->errorResponse('Die E-Mail konnte nicht verschickt werden.', 502);
        }
        return $this->successResponse($this->bookingState($booking->Show()), 'E-Mail verschickt');
    }

    // ── Hilfen ─────────────────────────────────────────────────────────────

    /** Sitzpläne der eigenen Organisationen außer denen dieses Events */
    private function seatingCopySources(Member $member, OrgEvent $event): array
    {
        $sources = [];
        $plans = Map::get()->filter([
            'Type' => Map::TYPE_SEATING,
            'Active' => true,
            'ParentID' => $member->getOrganizationIDs() ?: [0],
        ])->exclude('EventID', $event->ID)->sort('Title', 'ASC');
        foreach ($plans as $plan) {
            $planEvent = $plan->EventID ? $plan->Event() : null;
            if ($planEvent && (!$planEvent->exists() || !$planEvent->isInternalFor($member))) {
                continue;
            }
            $org = $plan->Parent();
            $sources[] = [
                'ID' => (int) $plan->ID,
                'Title' => $plan->Title,
                'SeatCount' => SeatingPlanContent::seatCount($plan),
                'EventTitle' => $planEvent?->Title,
                'OrganizationTitle' => $org->exists() ? $org->Title : null,
            ];
        }
        return $sources;
    }

    private function findEvent(string $key): ?OrgEvent
    {
        if ($key === '') {
            return null;
        }
        return ctype_digit($key)
            ? OrgEvent::get()->byID((int) $key)
            : OrgEvent::get()->filter('URLSegment', $key)->first();
    }

    private function findByToken(string $token): ?TicketBooking
    {
        if (!preg_match('/^[a-f0-9]{48}$/', $token)) {
            return null;
        }
        return TicketBooking::get()->filter('Token', $token)->first();
    }

    /** Buchungen sehen und verwalten — dabei geht es um Namen und E-Mails, daher ein eigenes Recht */
    private function canManageBookings(OrgEvent $event, Member $member): bool
    {
        $org = $event->Organization();
        return $org && $org->exists() && $member->hasOrgPermission($org, OrgPermissions::TICKETS_MANAGE);
    }

    /**
     * Vorstellung aus der URL laden und prüfen, ob der Aufrufer ihre Buchungen verwalten darf.
     *
     * @return array{0: ?TicketShow, 1: ?Member, 2: ?HTTPResponse}
     */
    private function managedShow(HTTPRequest $request, string $method = 'POST'): array
    {
        $member = $this->requireAuth();
        if (!$member) {
            return [null, null, $this->errorResponse('Unauthorized', 401)];
        }
        if ($request->httpMethod() !== $method) {
            return [null, null, $this->errorResponse('Method not allowed', 405)];
        }
        $show = TicketShow::get()->byID((int) $request->param('ID'));
        $event = $show ? $show->Event() : null;
        if (!$show || !$event || !$event->exists() || !$event->isInternalFor($member)) {
            return [null, null, $this->errorResponse('Vorstellung nicht gefunden', 404)];
        }
        if (!$this->canManageBookings($event, $member)) {
            return [null, null, $this->errorResponse('Keine Berechtigung', 403)];
        }
        return [$show, $member, null];
    }

    /** @return array{0: ?TicketBooking, 1: ?HTTPResponse} */
    private function managedBooking(HTTPRequest $request): array
    {
        $member = $this->requireAuth();
        if (!$member) {
            return [null, $this->errorResponse('Unauthorized', 401)];
        }
        if ($request->httpMethod() !== 'POST') {
            return [null, $this->errorResponse('Method not allowed', 405)];
        }
        $booking = TicketBooking::get()->byID((int) $request->param('ID'));
        $show = $booking ? $booking->Show() : null;
        $event = $show && $show->exists() ? $show->Event() : null;
        if (!$booking || !$event || !$event->exists() || !$event->isInternalFor($member)) {
            return [null, $this->errorResponse('Buchung nicht gefunden', 404)];
        }
        if (!$this->canManageBookings($event, $member)) {
            return [null, $this->errorResponse('Keine Berechtigung', 403)];
        }
        return [$booking, null];
    }

    /** Formularfelder einer Vorstellung übernehmen; liefert eine Fehlermeldung oder null */
    private function applyShowData(TicketShow $show, array $data, OrgEvent $event): ?string
    {
        if (array_key_exists('title', $data)) {
            $show->Title = mb_substr(trim((string) $data['title']), 0, 255) ?: null;
        }
        if (array_key_exists('date', $data) || !$show->Date) {
            $date = trim((string) ($data['date'] ?? ''));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                return 'Bitte gib ein gültiges Datum an.';
            }
            $show->Date = $date;
        }
        foreach (['timeStart' => 'TimeStart', 'timeEnd' => 'TimeEnd'] as $key => $field) {
            if (array_key_exists($key, $data)) {
                $time = trim((string) $data[$key]);
                if ($time !== '' && !preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $time)) {
                    return 'Ungültige Uhrzeit';
                }
                $show->$field = $time ?: null;
            }
        }
        if (array_key_exists('info', $data)) {
            $show->Info = mb_substr(trim((string) $data['info']), 0, 2000) ?: null;
        }
        if (array_key_exists('maxSeatsPerBooking', $data)) {
            $show->MaxSeatsPerBooking = max(1, min(TicketShow::LIMIT_MAX_SEATS, (int) $data['maxSeatsPerBooking']));
        }
        if (array_key_exists('seatingPlanId', $data) || !$show->SeatingPlanID) {
            $planID = (int) ($data['seatingPlanId'] ?? 0);
            if ($planID) {
                $plan = $event->SitePlans()->byID($planID);
                if (!$plan || !$plan->isSeating()) {
                    return 'Der Sitzplan gehört nicht zu diesem Event.';
                }
            }
            // Mit bestehenden Buchungen nicht mehr auf einen anderen Plan wechseln — deren Plätze gäbe es dort nicht
            if ($show->ID && $planID !== (int) $show->SeatingPlanID && $show->BookedSeats()->exists()) {
                return 'Für diese Vorstellung gibt es schon Buchungen — der Sitzplan lässt sich nicht mehr wechseln.';
            }
            $show->SeatingPlanID = $planID;
        }
        if (array_key_exists('bookingOpen', $data)) {
            $show->BookingOpen = (bool) $data['bookingOpen'];
        }
        if ($show->BookingOpen && !$show->SeatingPlanID) {
            return 'Ohne Sitzplan lässt sich die Buchung nicht öffnen.';
        }
        return null;
    }

    /** Alles für die Buchungsverwaltung einer Vorstellung */
    private function bookingState(TicketShow $show): array
    {
        $event = $show->Event();
        $bookings = [];
        $seatOwners = [];
        foreach ($show->Bookings()->sort('Created', 'DESC') as $booking) {
            $bookings[] = $booking->toAdminApi();
        }
        foreach ($show->BookedSeats() as $seat) {
            $seatOwners[$seat->SeatID] = (int) $seat->BookingID;
        }
        $known = $show->hasSeatingPlan() ? SeatingPlanContent::seats($show->SeatingPlan()) : [];
        $orphaned = [];
        foreach ($show->BookedSeats() as $seat) {
            if (!isset($known[$seat->SeatID])) {
                $orphaned[] = ['SeatID' => $seat->SeatID, 'SeatLabel' => $seat->SeatLabel, 'BookingID' => (int) $seat->BookingID];
            }
        }

        return [
            'event' => $this->eventSummary($event) + ['ID' => (int) $event->ID],
            'show' => $show->toApi(true),
            'plan' => $show->hasSeatingPlan() ? $this->planData($show->SeatingPlan(), true) : null,
            'seatOwners' => (object) $seatOwners,
            'orphanedSeats' => $orphaned,
            'bookings' => $bookings,
        ];
    }

    /**
     * Sitzplan zum Anzeigen. Alles, was im Plan steht (Beschriftungen, Grundriss),
     * ist für Gäste gedacht — nur der Titel des Plans bleibt intern.
     */
    private function planData(Map $plan, bool $internal): array
    {
        $content = SeatingPlanContent::decode($plan);
        return [
            'id' => (int) $plan->ID,
            'title' => $internal ? $plan->Title : null,
            'items' => $content['items'],
            'walls' => $content['walls'],
            'images' => BoardImage::urlsForBoard($plan),
        ];
    }

    private function eventSummary(OrgEvent $event): array
    {
        $org = $event->Organization();
        return array_merge([
            'Title' => $event->Title,
            'URLSegment' => $event->URLSegment,
            'Location' => $event->Location ?: null,
            'Street' => $event->Street ?: null,
            'PostalCode' => $event->PostalCode ?: null,
            'City' => $event->City ?: null,
            'ImageURL' => $event->RenderImage(800),
            'IsPublic' => (bool) $event->IsPublic,
            'OrganizationTitle' => $org->exists() ? $org->Title : null,
            'OrganizationLogoURL' => $org->exists() ? $org->RenderLogo(80) : null,
        ], $event->dateRange());
    }

    /** IP nur gehasht speichern — sie dient allein der Begrenzung pro Stunde */
    private function ipHash(HTTPRequest $request): string
    {
        $secret = (string) (Environment::getEnv('JWT_SECRET') ?: 'toteam-tickets');
        return hash_hmac('sha256', (string) $request->getIP(), $secret);
    }
}
