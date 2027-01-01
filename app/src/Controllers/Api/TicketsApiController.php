<?php

namespace App\Controllers\Api;

use App\Controllers\ApiController;
use App\Maps\BoardImage;
use App\Maps\Map;
use App\Maps\SeatingPlanContent;
use App\Teams\OrgEvent;
use App\Teams\OrgPermissions;
use App\Text\TextPlanPages;
use App\Tickets\SeatsTakenException;
use App\Tickets\TicketBooking;
use App\Tickets\TicketCheckIn;
use App\Tickets\TicketPriceClass;
use App\Tickets\TicketSeatPriceClass;
use App\Tickets\TicketMailer;
use App\Tickets\TicketShow;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Environment;
use SilverStripe\Security\Member;

/**
 * Ticketbuchung auf dem Sitzplan eines Events (api/v1/tickets).
 *
 * Öffentlich, ohne Anmeldung (Vorstellungen nur für Mitglieder brauchen eine Anmeldung):
 *   GET  event/{id|segment|linkToken}  buchbare Vorstellungen — über das Segment bei
 *                            öffentlichen Events (bzw. für Mitglieder), über den Token des
 *                            Buchungslinks auch bei nicht öffentlichen
 *   GET  show/{id}?link=…    Sitzplan einer buchbaren Vorstellung samt belegter Plätze
 *   POST book/{showId}       Plätze buchen {seatIds, name, email, website (Honigtopf), link}
 *   `link` ist der Token des Buchungslinks, wenn man darüber gekommen ist.
 *   GET  ticket/{token}      eigenes Ticket (Link aus der Bestätigungsmail)
 *   POST cancel/{token}      eigene Buchung stornieren
 *
 * Für Mitglieder der Organisation:
 *   GET  overview/{eventId}  Sitzpläne und Vorstellungen (Karte auf der Event-Seite)
 *
 * Mit TICKETS_MANAGE (Buchungsverwaltung):
 *   POST showStore/{eventId}, showUpdate/{showId}, showDelete/{showId}
 *   POST linkReset/{eventId}  neuen Buchungslink erzeugen (der alte wird ungültig)
 *   POST priceClassStore/{eventId}, priceClassUpdate/{id}, priceClassDelete/{id}
 *        {title, price (null = ohne Preis), color}
 *   POST priceClassAssign/{planId} {seatIds, priceClassId (0 = keine)} Plätze zuordnen
 *   GET  bookings/{showId}   Plan, Belegung und alle Buchungen einer Vorstellung
 *   POST manualBooking/{showId}  Plätze von Hand als besetzt markieren
 *   POST bookingUpdate/{id}, bookingCancel/{id}, bookingResend/{id}
 *
 * Einlasskontrolle (TICKETS_CHECKIN oder TICKETS_MANAGE), mehrere Geräte gleichzeitig:
 *   GET  checkin/{showId}?plan=1&fp=…  Stand (abgehakte Plätze, Buchungen ohne E-Mail);
 *                                      mit unverändertem Fingerabdruck nur {unchanged: true}
 *   POST checkinSet/{showId}   {seatIds, checked} Plätze abhaken oder zurücknehmen
 *   POST checkinScan/{showId}  {code} Ticket (QR-Code/Buchungsnummer) einlassen
 *
 * Öffentlich über den Ticket-Token:
 *   GET  ticketPlan/{token}    Sitzplan mit den eigenen und den belegten Plätzen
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
        'linkReset',
        'priceClassStore',
        'priceClassUpdate',
        'priceClassDelete',
        'priceClassAssign',
        'bookings',
        'manualBooking',
        'bookingUpdate',
        'bookingCancel',
        'bookingResend',
        'checkin',
        'checkinSet',
        'checkinScan',
        'ticketPlan',
    ];

    /** Öffentliche Buchungen je IP und Stunde — gegen das Wegbuchen aller Plätze per Skript */
    private const MAX_PUBLIC_BOOKINGS_PER_HOUR = 10;

    // ── Öffentlich ─────────────────────────────────────────────────────────

    /** GET event/{id|segment|linkToken} */
    public function event(HTTPRequest $request): HTTPResponse
    {
        $key = (string) $request->param('ID');
        $member = $this->requireAuth();
        $event = $this->findEventByLink($key);
        $viaLink = (bool) $event;
        $event ??= $this->findEvent($key);
        if (!$event || (!$viaLink && !$event->IsPublic && !$event->isInternalFor($member))) {
            return $this->errorResponse('Event nicht gefunden', 404);
        }
        $shows = [];
        $membersOnlyHidden = false;
        foreach ($event->TicketShows() as $show) {
            if ($show->isBookableFor($member, $viaLink)) {
                $shows[] = $show->toApi();
            } elseif ($show->isOpenForBooking() && $show->isMembersOnly()) {
                $membersOnlyHidden = true;
            }
        }
        return $this->jsonResponse([
            'event' => $this->eventSummary($event),
            'shows' => $shows,
            // Es gibt offene Vorstellungen nur für Mitglieder — Hinweis aufs Anmelden
            'membersOnlyHidden' => $membersOnlyHidden,
        ]);
    }

    /**
     * GET show/{id}?fp=… — nur buchbare Vorstellungen (Verwaltung sieht alle über bookings/).
     * Mit `fp` (Fingerabdruck der letzten Antwort) fragt die Buchungsseite alle paar Sekunden
     * nach der Belegung: ohne Plan, und bei unverändertem Stand nur {unchanged: true}.
     */
    public function show(HTTPRequest $request): HTTPResponse
    {
        $show = TicketShow::get()->byID((int) $request->param('ID'));
        if (!$show || !$this->canBookShow($show, (string) $request->getVar('link'))) {
            return $this->errorResponse('Für diese Vorstellung kann gerade nicht gebucht werden.', 404);
        }
        $live = ['show' => $show->toApi(), 'taken' => $show->takenSeatIDs()];
        $fingerprint = md5(json_encode($live));
        if ($request->getVar('fp') !== null) {
            return $this->jsonResponse($request->getVar('fp') === $fingerprint
                ? ['unchanged' => true, 'fingerprint' => $fingerprint]
                : $live + ['fingerprint' => $fingerprint]);
        }
        return $this->jsonResponse([
            'event' => $this->eventSummary($show->Event()),
            'plan' => $this->planData($show->SeatingPlan(), false),
            'fingerprint' => $fingerprint,
        ] + $live);
    }

    /** POST book/{showId} {seatIds, name, email, website} */
    public function book(HTTPRequest $request): HTTPResponse
    {
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }
        $show = TicketShow::get()->byID((int) $request->param('ID'));
        $data = $this->getJsonBody();
        if (!$show || !$this->canBookShow($show, (string) ($data['link'] ?? ''))) {
            return $this->errorResponse('Für diese Vorstellung kann gerade nicht gebucht werden.', 404);
        }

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

    /**
     * GET ticketPlan/{token} — Sitzplan zum eigenen Ticket: die eigenen Plätze und welche
     * anderen belegt sind (wer, bleibt offen — das sieht auch jeder auf der Buchungsseite).
     */
    public function ticketPlan(HTTPRequest $request): HTTPResponse
    {
        $booking = $this->findByToken((string) $request->param('ID'));
        if (!$booking) {
            return $this->errorResponse('Ticket nicht gefunden', 404);
        }
        $show = $booking->Show();
        if (!$show->exists() || !$show->hasSeatingPlan()) {
            return $this->errorResponse('Zu dieser Vorstellung gibt es keinen Sitzplan.', 404);
        }
        $own = array_values(array_map('strval', $booking->Seats()->column('SeatID')));
        $live = ['own' => $own, 'taken' => array_values(array_diff($show->takenSeatIDs(), $own))];
        $fingerprint = md5(json_encode($live));
        // Mit `fp` nur die Belegung (Live-Aktualisierung), wie bei show/
        if ($request->getVar('fp') !== null) {
            return $this->jsonResponse($request->getVar('fp') === $fingerprint
                ? ['unchanged' => true, 'fingerprint' => $fingerprint]
                : $live + ['fingerprint' => $fingerprint]);
        }
        return $this->jsonResponse([
            'plan' => $this->planData($show->SeatingPlan(), false),
            'fingerprint' => $fingerprint,
        ] + $live);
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
            if (TextPlanPages::isTrashed($plan)) {
                continue;
            }
            $plans[] = [
                'ID' => (int) $plan->ID,
                'Title' => $plan->Title,
                // Seite im Notizen-Totem, in der der Plan bearbeitet wird
                'PageHash' => $plan->textPage()?->Hash,
                'SeatCount' => SeatingPlanContent::seatCount($plan),
                'Preview' => SeatingPlanContent::preview($plan),
            ];
        }
        $shows = [];
        foreach ($event->TicketShows() as $show) {
            $shows[] = $show->toApi(true);
        }

        $canManagePlans = $event->canBeManagedBy($member)
            || $member->hasOrgPermission($event->Organization(), OrgPermissions::NOTES_SEATING_EDIT);

        return $this->jsonResponse([
            'plans' => $plans,
            'shows' => $shows,
            // Geheimer Buchungslink (nur für die Buchungsverwaltung)
            'BookingLink' => $canManageBookings && $event->TicketShows()->exists()
                ? '/app/book/' . $event->ticketLinkToken()
                : null,
            // Vorlagen zum Kopieren: Sitzpläne der eigenen Organisationen — vorbereitete
            // Säle ("Allgemein") und die Pläne anderer Events (z.B. vom letzten Jahr)
            'copySources' => $canManagePlans ? $this->seatingCopySources($member, $event) : [],
            'IsPublic' => (bool) $event->IsPublic,
            'CanManageBookings' => $canManageBookings,
            'CanCheckIn' => $this->canCheckIn($event, $member),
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

    /** POST linkReset/{eventId} — neuer Buchungslink, der alte funktioniert nicht mehr */
    public function linkReset(HTTPRequest $request): HTTPResponse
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
        return $this->successResponse(['BookingLink' => '/app/book/' . $event->ticketLinkToken(true)], 'Neuer Buchungslink erzeugt');
    }

    // ── Preisklassen ──────────────────────────────────────────────────────

    /** POST priceClassStore/{eventId} */
    public function priceClassStore(HTTPRequest $request): HTTPResponse
    {
        [$event, $error] = $this->managedEvent($request, (string) $request->param('ID'));
        if ($error) {
            return $error;
        }
        $class = TicketPriceClass::create([
            'EventID' => $event->ID,
            'SortOrder' => (int) $event->TicketPriceClasses()->max('SortOrder') + 1,
        ]);
        $error = $this->applyPriceClassData($class, $this->getJsonBody());
        if ($error) {
            return $this->errorResponse($error, 400);
        }
        $class->write();
        return $this->successResponse(['priceClass' => $class->toApi()] + $this->priceClassList($event), 'Preisklasse angelegt');
    }

    /** POST priceClassUpdate/{id} */
    public function priceClassUpdate(HTTPRequest $request): HTTPResponse
    {
        $class = TicketPriceClass::get()->byID((int) $request->param('ID'));
        [$event, $error] = $this->managedEvent($request, $class ? (string) $class->EventID : '');
        if ($error) {
            return $error;
        }
        $error = $this->applyPriceClassData($class, $this->getJsonBody());
        if ($error) {
            return $this->errorResponse($error, 400);
        }
        $class->write();
        return $this->successResponse(['priceClass' => $class->toApi()] + $this->priceClassList($event), 'Preisklasse gespeichert');
    }

    /** POST priceClassDelete/{id} — die Plätze verlieren ihre Klasse, gebuchte Tickets bleiben wie gebucht */
    public function priceClassDelete(HTTPRequest $request): HTTPResponse
    {
        $class = TicketPriceClass::get()->byID((int) $request->param('ID'));
        [$event, $error] = $this->managedEvent($request, $class ? (string) $class->EventID : '');
        if ($error) {
            return $error;
        }
        $class->delete();
        return $this->successResponse($this->priceClassList($event), 'Preisklasse gelöscht');
    }

    /** POST priceClassAssign/{planId} {seatIds, priceClassId} — 0 nimmt die Klasse weg */
    public function priceClassAssign(HTTPRequest $request): HTTPResponse
    {
        $plan = Map::get()->byID((int) $request->param('ID'));
        if (!$plan || !$plan->isSeating() || !$plan->EventID) {
            return $this->errorResponse('Sitzplan nicht gefunden', 404);
        }
        [$event, $error] = $this->managedEvent($request, (string) $plan->EventID);
        if ($error) {
            return $error;
        }
        $data = $this->getJsonBody();
        $classID = (int) ($data['priceClassId'] ?? 0);
        if ($classID && !$event->TicketPriceClasses()->byID($classID)) {
            return $this->errorResponse('Die Preisklasse gehört nicht zu diesem Event.', 400);
        }
        $known = SeatingPlanContent::seats($plan);
        $seatIDs = array_values(array_filter(
            array_unique(array_map('strval', (array) ($data['seatIds'] ?? []))),
            fn (string $id) => isset($known[$id])
        ));
        if (!$seatIDs) {
            return $this->errorResponse('Keine Plätze ausgewählt.', 400);
        }
        $existing = TicketSeatPriceClass::get()->filter(['PlanID' => $plan->ID, 'SeatID' => $seatIDs]);
        foreach ($existing as $row) {
            if ($classID) {
                $row->PriceClassID = $classID;
                $row->write();
            } else {
                $row->delete();
            }
        }
        if ($classID) {
            $have = array_flip(array_map('strval', $existing->column('SeatID')));
            foreach ($seatIDs as $seatID) {
                if (!isset($have[$seatID])) {
                    TicketSeatPriceClass::create(['PlanID' => $plan->ID, 'SeatID' => $seatID, 'PriceClassID' => $classID])->write();
                }
            }
        }
        return $this->successResponse([
            'seatClasses' => (object) TicketPriceClass::seatMap((int) $plan->ID),
        ] + $this->priceClassList($event), $classID ? 'Plätze zugeordnet' : 'Preisklasse entfernt');
    }

    // ── Buchungen verwalten ───────────────────────────────────────────────

    /**
     * GET bookings/{showId}?fp=… — mit `fp` für die Live-Aktualisierung: ohne Plan, bei
     * unverändertem Stand nur {unchanged: true}.
     */
    public function bookings(HTTPRequest $request): HTTPResponse
    {
        [$show, $member, $error] = $this->managedShow($request, 'GET');
        if ($error) {
            return $error;
        }
        $state = $this->bookingState($show);
        if ($request->getVar('fp') !== null) {
            unset($state['plan']);
            $fingerprint = md5(json_encode($state));
            return $this->jsonResponse($request->getVar('fp') === $fingerprint
                ? ['unchanged' => true, 'fingerprint' => $fingerprint]
                : $state + ['fingerprint' => $fingerprint]);
        }
        $live = $state;
        unset($live['plan']);
        return $this->jsonResponse($state + ['fingerprint' => md5(json_encode($live))]);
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

    // ── Einlasskontrolle ──────────────────────────────────────────────────

    /**
     * GET checkin/{showId}?plan=1&fp=… — Stand für die Einlasskontrolle. Die Geräte fragen
     * alle paar Sekunden; stimmt `fp` mit dem aktuellen Fingerabdruck überein, kommt nur
     * `unchanged` zurück. Den Plan gibt es nur mit `plan=1` (einmal beim Öffnen).
     */
    public function checkin(HTTPRequest $request): HTTPResponse
    {
        [$show, $member, $error] = $this->checkInShow($request, 'GET');
        if ($error) {
            return $error;
        }
        $state = $this->checkInState($show);
        if ((string) $request->getVar('fp') === $state['fingerprint'] && !$request->getVar('plan')) {
            return $this->jsonResponse(['unchanged' => true, 'fingerprint' => $state['fingerprint']]);
        }
        if ($request->getVar('plan')) {
            $state['plan'] = $show->hasSeatingPlan() ? $this->planData($show->SeatingPlan(), true) : null;
        }
        return $this->jsonResponse($state);
    }

    /**
     * POST checkinSet/{showId} {seatIds, checked} — setzt statt umzuschalten, damit zwei
     * Geräte, die gleichzeitig denselben Platz antippen, nicht gegeneinander arbeiten.
     */
    public function checkinSet(HTTPRequest $request): HTTPResponse
    {
        [$show, $member, $error] = $this->checkInShow($request);
        if ($error) {
            return $error;
        }
        if (!$show->hasSeatingPlan()) {
            return $this->errorResponse('Die Vorstellung hat keinen Sitzplan.', 400);
        }
        $data = $this->getJsonBody();
        $seatIDs = array_values(array_unique(array_map('strval', (array) ($data['seatIds'] ?? []))));
        if (!$seatIDs) {
            return $this->errorResponse('Kein Platz angegeben.', 400);
        }
        if (!empty($data['checked'])) {
            $known = SeatingPlanContent::seats($show->SeatingPlan());
            foreach ($seatIDs as $seatID) {
                if (!isset($known[$seatID])) {
                    return $this->errorResponse('Diesen Platz gibt es im Sitzplan nicht (mehr).', 400);
                }
            }
            $this->checkInSeats($show, $seatIDs, $member);
        } else {
            foreach ($show->CheckIns()->filter('SeatID', $seatIDs) as $checkIn) {
                $checkIn->delete();
            }
        }
        return $this->jsonResponse(['success' => true] + $this->checkInState($show));
    }

    /**
     * POST checkinScan/{showId} {code} — Ticket einlassen: alle Plätze der Buchung abhaken.
     * `code` ist der Inhalt des QR-Codes oder die abgetippte Buchungsnummer; ein Ticket-Link
     * (mit Token) geht auch.
     */
    public function checkinScan(HTTPRequest $request): HTTPResponse
    {
        [$show, $member, $error] = $this->checkInShow($request);
        if ($error) {
            return $error;
        }
        $booking = $this->findByScan((string) ($this->getJsonBody()['code'] ?? ''));
        if (!$booking) {
            return $this->jsonResponse(['success' => false, 'result' => 'unknown', 'error' => 'Unbekanntes Ticket'] + $this->checkInState($show), 404);
        }
        $info = [
            'Code' => $booking->Code,
            'Name' => $booking->Name ?: null,
            'Seats' => $booking->groupedSeatLabels(),
        ];
        if ((int) $booking->ShowID !== (int) $show->ID) {
            $other = $booking->Show();
            $label = $other->exists() ? $other->displayTitle() : 'eine andere Vorstellung';
            return $this->jsonResponse([
                'success' => false,
                'result' => 'wrongShow',
                'error' => "Das Ticket gilt für {$label}.",
                'booking' => $info,
            ] + $this->checkInState($show), 409);
        }
        if ($booking->isCancelled()) {
            return $this->jsonResponse([
                'success' => false,
                'result' => 'cancelled',
                'error' => 'Diese Buchung ist storniert.',
                'booking' => $info,
            ] + $this->checkInState($show), 409);
        }

        $seatIDs = array_values(array_map('strval', $booking->Seats()->column('SeatID')));
        $already = array_values(array_map('strval', $show->CheckIns()->filter('SeatID', $seatIDs ?: ['-'])->column('SeatID')));
        $this->checkInSeats($show, $seatIDs, $member, (int) $booking->ID);

        return $this->jsonResponse([
            'success' => true,
            'result' => $seatIDs && count($already) === count($seatIDs) ? 'already' : 'ok',
            'booking' => $info + ['SeatIDs' => $seatIDs],
            'alreadyCheckedIn' => $already,
        ] + $this->checkInState($show));
    }

    // ── Hilfen ─────────────────────────────────────────────────────────────

    /** Einlasskontrolle: eigenes Recht, wer Buchungen verwaltet, darf es auch */
    private function canCheckIn(OrgEvent $event, Member $member): bool
    {
        $org = $event->Organization();
        return $org && $org->exists() && (
            $member->hasOrgPermission($org, OrgPermissions::TICKETS_CHECKIN)
            || $member->hasOrgPermission($org, OrgPermissions::TICKETS_MANAGE)
        );
    }

    /** @return array{0: ?TicketShow, 1: ?Member, 2: ?HTTPResponse} */
    private function checkInShow(HTTPRequest $request, string $method = 'POST'): array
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
        if (!$this->canCheckIn($event, $member)) {
            return [null, null, $this->errorResponse('Keine Berechtigung', 403)];
        }
        return [$show, $member, null];
    }

    /** Plätze abhaken; schon abgehakte bleiben, wie sie sind (auch wenn ein anderes Gerät schneller war) */
    private function checkInSeats(TicketShow $show, array $seatIDs, Member $member, int $bookingID = 0): void
    {
        if (!$seatIDs) {
            return;
        }
        $existing = array_flip(array_map('strval', $show->CheckIns()->filter('SeatID', $seatIDs)->column('SeatID')));
        $owners = $show->BookedSeats()->filter('SeatID', $seatIDs)->map('SeatID', 'BookingID')->toArray();
        foreach ($seatIDs as $seatID) {
            if (isset($existing[$seatID])) {
                continue;
            }
            try {
                TicketCheckIn::create([
                    'ShowID' => $show->ID,
                    'SeatID' => $seatID,
                    'CheckedInByID' => $member->ID,
                    'BookingID' => $bookingID ?: (int) ($owners[$seatID] ?? 0),
                ])->write();
            } catch (\Throwable $e) {
                // Eindeutiger Index: ein anderes Gerät hat den Platz im selben Moment abgehakt
            }
        }
    }

    /** Stand der Einlasskontrolle — Buchungen nur mit Name und Plätzen, ohne E-Mail */
    private function checkInState(TicketShow $show): array
    {
        $checkedIn = [];
        $names = [];
        foreach ($show->CheckIns()->sort('ID') as $checkIn) {
            $byID = (int) $checkIn->CheckedInByID;
            if ($byID && !array_key_exists($byID, $names)) {
                $by = $checkIn->CheckedInBy();
                $names[$byID] = $by->exists() ? $by->getDisplayName() : null;
            }
            $checkedIn[$checkIn->SeatID] = [
                'At' => $checkIn->Created ? date('c', strtotime($checkIn->Created)) : null,
                'By' => $names[$byID] ?? null,
            ];
        }
        $seatOwners = [];
        foreach ($show->BookedSeats() as $seat) {
            $seatOwners[$seat->SeatID] = (int) $seat->BookingID;
        }
        $bookings = [];
        foreach ($show->Bookings()->filter('Status', TicketBooking::STATUS_CONFIRMED)->sort('Name', 'ASC') as $booking) {
            $bookings[] = [
                'ID' => (int) $booking->ID,
                'Code' => $booking->Code,
                'Name' => $booking->Name ?: null,
                'Source' => $booking->Source,
                'Seats' => $booking->groupedSeatLabels(),
                'SeatIDs' => array_values(array_map('strval', $booking->Seats()->column('SeatID'))),
            ];
        }
        $state = [
            'show' => $show->toApi(true),
            'checkedIn' => (object) $checkedIn,
            'seatOwners' => (object) $seatOwners,
            'bookings' => $bookings,
        ];
        $state['fingerprint'] = md5(json_encode($state));
        return $state;
    }

    /** Buchung zum Inhalt eines QR-Codes: Buchungsnummer (mit oder ohne Strich) oder Ticket-Link */
    private function findByScan(string $text): ?TicketBooking
    {
        $text = trim($text);
        if (preg_match('/[a-f0-9]{48}/', $text, $match)) {
            return $this->findByToken($match[0]);
        }
        $normalized = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $text));
        if (strlen($normalized) !== 8) {
            return null;
        }
        return TicketBooking::get()->filter('Code', substr($normalized, 0, 4) . '-' . substr($normalized, 4))->first();
    }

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

    /**
     * Event aus `$key` laden und prüfen, ob der Aufrufer seine Buchungen verwalten darf (POST).
     *
     * @return array{0: ?OrgEvent, 1: ?HTTPResponse}
     */
    private function managedEvent(HTTPRequest $request, string $key): array
    {
        $member = $this->requireAuth();
        if (!$member) {
            return [null, $this->errorResponse('Unauthorized', 401)];
        }
        if ($request->httpMethod() !== 'POST') {
            return [null, $this->errorResponse('Method not allowed', 405)];
        }
        $event = $key !== '' ? $this->findEvent($key) : null;
        if (!$event || !$event->isInternalFor($member)) {
            return [null, $this->errorResponse('Nicht gefunden', 404)];
        }
        if (!$this->canManageBookings($event, $member)) {
            return [null, $this->errorResponse('Keine Berechtigung', 403)];
        }
        return [$event, null];
    }

    /** Formular einer Preisklasse übernehmen; liefert eine Fehlermeldung oder null */
    private function applyPriceClassData(TicketPriceClass $class, array $data): ?string
    {
        if (array_key_exists('title', $data) || !$class->ID) {
            $title = mb_substr(trim((string) ($data['title'] ?? '')), 0, 100);
            if ($title === '') {
                return 'Bitte gib eine Bezeichnung an, z.B. „Parkett“.';
            }
            $class->Title = $title;
        }
        if (array_key_exists('price', $data)) {
            $price = $data['price'];
            $raw = is_string($price) ? str_replace(',', '.', trim($price)) : $price;
            if ($raw === null || $raw === '') {
                $class->HasPrice = false;
                $class->Price = 0;
            } elseif (!is_numeric($raw) || (float) $raw < 0 || (float) $raw > 100000) {
                return 'Ungültiger Preis';
            } else {
                $class->HasPrice = true;
                $class->Price = round((float) $raw, 2);
            }
        }
        if (array_key_exists('color', $data) || !$class->Color) {
            $color = (string) ($data['color'] ?? '');
            $class->Color = in_array($color, TicketPriceClass::COLORS, true) ? $color : 'blue';
        }
        return null;
    }

    /** @return array{priceClasses: array} */
    private function priceClassList(OrgEvent $event): array
    {
        return ['priceClasses' => array_map(fn ($class) => $class->toApi(), $event->TicketPriceClasses()->toArray())];
    }

    /** Event zum Token des Buchungslinks */
    private function findEventByLink(string $token): ?OrgEvent
    {
        if (!preg_match('/^[a-f0-9]{24}$/', $token)) {
            return null;
        }
        return OrgEvent::get()->filter('TicketLinkToken', $token)->first();
    }

    /** Darf der Aufrufer diese Vorstellung buchen — mit dem Token des Buchungslinks, falls mitgeschickt? */
    private function canBookShow(TicketShow $show, string $linkToken): bool
    {
        $event = $show->Event();
        $viaLink = $linkToken !== '' && $event->exists() && $event->TicketLinkToken
            && hash_equals((string) $event->TicketLinkToken, $linkToken);
        return $show->isBookableFor($this->requireAuth(), $viaLink);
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
        if (array_key_exists('bookingAccess', $data)) {
            $show->BookingAccess = $data['bookingAccess'] === TicketShow::ACCESS_MEMBERS
                ? TicketShow::ACCESS_MEMBERS
                : TicketShow::ACCESS_ALL;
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
            // Am Einlass besetzt, ohne Buchung — für die Verwaltung nicht mehr wählbar
            'checkedInUnbooked' => $show->checkedInUnbookedSeatIDs(),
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
        $event = $plan->EventID ? $plan->Event() : null;
        return [
            'id' => (int) $plan->ID,
            'title' => $internal ? $plan->Title : null,
            'items' => $content['items'],
            'walls' => $content['walls'],
            'images' => BoardImage::urlsForBoard($plan),
            // Preisklassen des Events und welche Plätze dieses Plans dazugehören
            'priceClasses' => $event && $event->exists()
                ? array_map(fn ($class) => $class->toApi(), $event->TicketPriceClasses()->toArray())
                : [],
            'seatClasses' => (object) TicketPriceClass::seatMap((int) $plan->ID),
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
