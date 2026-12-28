<?php

namespace App\Controllers\Api;

use App\Calendar\Appointment;
use App\Calendar\SchedulingPoll;
use App\Calendar\SchedulingPollOption;
use App\Calendar\SchedulingPollOptionParticipation;
use App\Text\TextPage;
use App\Teams\OrganizationMembership;
use App\Teams\OrgPermissions;
use App\Controllers\ApiController;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;

/**
 * Scheduling Poll (Terminfindung) API Controller
 *
 */
class SchedulingPollApiController extends ApiController
{
    private static $url_segment = 'api/v1/scheduling-poll';
    private static $totem = 'calendar';

    private static $allowed_actions = [
        'poll',
        'pollOptionParticipation',
        'finalize',
        'reopen',
    ];

    /** Fehlermeldung für Änderungen an einer schon festgelegten Terminfindung */
    private const DECIDED_ERROR = 'Diese Terminfindung ist schon festgelegt';

    /**
     * Create/update/delete a scheduling poll.
     * POST   /api/v1/scheduling-poll/poll
     * PUT    /api/v1/scheduling-poll/poll
     * DELETE /api/v1/scheduling-poll/poll?id=X
     * Body: { title, description, location, organizationIds[], invitedMemberIds[], options: [{id?, dateStart, dateEnd, timeStart, timeEnd, allDay}] }
     */
    public function poll(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }

        $body = json_decode($request->getBody(), true) ?? [];

        // DELETE
        if ($request->httpMethod() === 'DELETE') {
            $id = (int) ($request->getVar('id') ?? 0);
            $poll = SchedulingPoll::get()->byID($id);
            if (!$poll) {
                return $this->errorResponse('Nicht gefunden', 404);
            }
            $orgIDs = $poll->Organisations()->column('ID');
            $hasPermission = $this->hasPermissionInAnyOrg($member, $orgIDs, OrgPermissions::CALENDAR_DELETE);
            if (!$hasPermission) {
                return $this->errorResponse('Keine Berechtigung', 403);
            }
            $poll->deleteWithOptions();
            return $this->successResponse([], 'Terminfindung gelöscht');
        }

        // PUT (update)
        if ($request->httpMethod() === 'PUT') {
            $id = (int) ($body['id'] ?? 0);
            $poll = SchedulingPoll::get()->byID($id);
            if (!$poll) {
                return $this->errorResponse('Nicht gefunden', 404);
            }
            $pollOrgIDs = $poll->Organisations()->column('ID');
            $hasPermission = $this->hasPermissionInAnyOrg($member, $pollOrgIDs, OrgPermissions::CALENDAR_MANAGE);
            if (!$hasPermission) {
                return $this->errorResponse('Keine Berechtigung', 403);
            }
            if ($poll->Status !== 'Open') {
                return $this->errorResponse(self::DECIDED_ERROR, 409);
            }

            $options = $body['options'] ?? [];
            if (count($options) < 2) {
                return $this->errorResponse('Mindestens 2 Terminoptionen erforderlich', 400);
            }
            foreach ($options as $opt) {
                if (empty($opt['dateStart'])) {
                    return $this->errorResponse('Jede Terminoption benötigt ein Startdatum', 400);
                }
            }

            $poll->Title       = trim($body['title'] ?? '') ?: $poll->Title;
            $poll->Description = $body['description'] ?? '';
            $poll->Location    = $body['location'] ?? '';
            $poll->write();

            $newOrgIDs = array_map('intval', $body['organizationIds'] ?? []);
            if (!empty($newOrgIDs)) {
                $poll->Organisations()->setByIDList($newOrgIDs);
            }

            $effectiveOrgIDs = !empty($newOrgIDs) ? $newOrgIDs : $pollOrgIDs;
            $validMemberIDs = OrganizationMembership::get()->filter([
                'OrganizationID' => $effectiveOrgIDs,
                'Role'           => 'member',
            ])->column('MemberID');
            $invitedIDs = array_values(array_intersect(
                array_map('intval', $body['invitedMemberIds'] ?? []),
                $validMemberIDs
            ));
            $poll->InvitedMembers()->setByIDList($invitedIDs);

            // Optionen abgleichen: bestehende aktualisieren, neue anlegen, entfernte löschen
            $keepIDs = [];
            foreach ($options as $opt) {
                $allDay = !empty($opt['allDay']);
                $optID = (int) ($opt['id'] ?? 0);
                $option = $optID ? $poll->Options()->byID($optID) : null;
                if (!$option) {
                    $option = SchedulingPollOption::create();
                    $option->ParentID = $poll->ID;
                }
                $option->DateStart = $opt['dateStart'];
                $option->DateEnd   = $opt['dateEnd'] ?: $opt['dateStart'];
                $option->TimeStart = $allDay ? null : ($opt['timeStart'] ?: null);
                $option->TimeEnd   = $allDay ? null : ($opt['timeEnd'] ?: null);
                $option->AllDay    = $allDay;
                $option->write();
                $keepIDs[] = $option->ID;
            }
            foreach ($poll->Options() as $existingOption) {
                if (!in_array($existingOption->ID, $keepIDs, true)) {
                    $existingOption->OptionParticipations()->removeAll();
                    $existingOption->delete();
                }
            }

            return $this->successResponse(['ID' => $poll->ID], 'Terminfindung aktualisiert');
        }

        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }

        $orgIDs = array_map('intval', $body['organizationIds'] ?? []);
        if (empty($orgIDs)) {
            return $this->errorResponse('Mindestens eine Organisation muss gewählt werden', 400);
        }

        $hasPermission = $this->hasPermissionInAnyOrg($member, $orgIDs, OrgPermissions::CALENDAR_MANAGE);
        if (!$hasPermission) {
            return $this->errorResponse('Keine Berechtigung', 403);
        }

        $title = trim($body['title'] ?? '');
        if (!$title) {
            return $this->errorResponse('Titel ist erforderlich', 400);
        }

        $options = $body['options'] ?? [];
        if (count($options) < 2) {
            return $this->errorResponse('Mindestens 2 Terminoptionen erforderlich', 400);
        }
        foreach ($options as $opt) {
            if (empty($opt['dateStart'])) {
                return $this->errorResponse('Jede Terminoption benötigt ein Startdatum', 400);
            }
        }

        $validMemberIDs = OrganizationMembership::get()->filter([
            'OrganizationID' => $orgIDs,
            'Role'           => 'member',
        ])->column('MemberID');
        $invitedIDs = array_values(array_intersect(
            array_map('intval', $body['invitedMemberIds'] ?? []),
            $validMemberIDs
        ));

        $poll = SchedulingPoll::create();
        $poll->Title       = $title;
        $poll->Description = $body['description'] ?? '';
        $poll->Location    = $body['location'] ?? '';
        $poll->Status      = 'Open';
        $poll->write();

        $poll->Organisations()->addMany($orgIDs);
        $poll->InvitedMembers()->addMany($invitedIDs);

        foreach ($options as $opt) {
            $allDay = !empty($opt['allDay']);
            $option = SchedulingPollOption::create();
            $option->DateStart = $opt['dateStart'];
            $option->DateEnd   = $opt['dateEnd'] ?: $opt['dateStart'];
            $option->TimeStart = $allDay ? null : ($opt['timeStart'] ?: null);
            $option->TimeEnd   = $allDay ? null : ($opt['timeEnd'] ?: null);
            $option->AllDay    = $allDay;
            $option->ParentID  = $poll->ID;
            $option->write();
        }

        return $this->successResponse(['ID' => $poll->ID], 'Terminfindung erstellt');
    }

    /**
     * Vote on a single poll option.
     * POST /api/v1/scheduling-poll/pollOptionParticipation/:optionId
     * Body: { response: 'Accept'|'Maybe'|'Decline' }
     */
    public function pollOptionParticipation(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }

        $optionID = $request->param('ID');
        $option = SchedulingPollOption::get()->byID($optionID);
        if (!$option) {
            return $this->errorResponse('Terminoption nicht gefunden', 404);
        }

        $poll = $option->Parent();
        if (!$poll || !$poll->exists()) {
            return $this->errorResponse('Terminfindung nicht gefunden', 404);
        }
        if ($poll->Status !== 'Open') {
            return $this->errorResponse(self::DECIDED_ERROR, 409);
        }

        $organizationIDs = $member->getOrganizationIDs();
        $sharedOrgs = $poll->Organisations()->filter('ID', $organizationIDs);
        if (!$sharedOrgs->exists()) {
            return $this->errorResponse('Access denied', 403);
        }

        $body = json_decode($request->getBody(), true);
        $type = $body['response'] ?? null;

        $participation = $option->OptionParticipations()->filter(['MemberID' => $member->ID])->first();

        if (!$type) {
            // Zurück auf "Ohne Antwort": komplette Teilnahme entfernen
            if ($participation) {
                $participation->delete();
            }
            return $this->successResponse([
                'ID'   => null,
                'Type' => null,
            ], 'Teilnahme entfernt');
        }

        if (!in_array($type, ['Accept', 'Maybe', 'Decline'])) {
            return $this->errorResponse('Invalid participation type', 400);
        }

        if (!$participation) {
            $participation = SchedulingPollOptionParticipation::create();
            $participation->ParentID = $option->ID;
            $participation->MemberID = $member->ID;
        }
        $participation->Type = $type;
        $participation->write();

        return $this->successResponse([
            'ID'   => $participation->ID,
            'Type' => $participation->Type,
        ], 'Teilnahme aktualisiert');
    }

    /**
     * POST /api/v1/scheduling-poll/finalize/$PollID { optionId } — macht aus der
     * gewählten Option einen festen Termin (Recht CALENDAR_FINALIZE_POLLS). Die
     * Terminfindung bleibt samt Stimmen als "Decided" erhalten (im Kalender nicht
     * mehr sichtbar), damit sie sich mit reopen zurückverwandeln lässt.
     */
    public function finalize(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }

        $pollID = (int) $request->param('ID');
        $poll = SchedulingPoll::get()->byID($pollID);
        if (!$poll) {
            return $this->errorResponse('Terminfindung nicht gefunden', 404);
        }

        $orgIDs = $poll->Organisations()->column('ID');
        // Eigenes Recht: Termine verwalten allein reicht nicht, um die Abstimmung zu beenden
        $hasPermission = $this->hasPermissionInAnyOrg($member, $orgIDs, OrgPermissions::CALENDAR_FINALIZE_POLLS);
        if (!$hasPermission) {
            return $this->errorResponse('Keine Berechtigung, den Termin festzulegen', 403);
        }
        if ($poll->Status !== 'Open') {
            return $this->errorResponse(self::DECIDED_ERROR, 409);
        }

        $body = json_decode($request->getBody(), true) ?? [];
        $optionID = (int) ($body['optionId'] ?? 0);
        $option = $poll->Options()->byID($optionID);
        if (!$option) {
            return $this->errorResponse('Terminoption nicht gefunden', 404);
        }

        $appt = Appointment::create();
        $appt->Title       = $poll->Title;
        $appt->Description = $poll->Description;
        $appt->Location    = $poll->Location;
        $appt->DateStart   = $option->DateStart;
        $appt->DateEnd     = $option->DateEnd ?: $option->DateStart;
        $appt->TimeStart   = $option->AllDay ? null : $option->TimeStart;
        $appt->TimeEnd     = $option->AllDay ? null : $option->TimeEnd;
        $appt->AllDay      = $option->AllDay;
        $appt->Status      = 'Scheduled';
        $appt->write();

        $appt->Organisations()->addMany($orgIDs);
        $appt->InvitedMembers()->addMany($poll->InvitedMembers()->column('ID'));

        $poll->Status             = 'Decided';
        $poll->DecidedAt          = date('Y-m-d H:i:s');
        $poll->DecidedByID        = $member->ID;
        $poll->FinalAppointmentID = $appt->ID;
        $poll->FinalOptionID      = $option->ID;
        $poll->write();

        return $this->successResponse(['ID' => $appt->ID], 'Termin aus Terminfindung erstellt');
    }

    /**
     * POST /api/v1/scheduling-poll/reopen/$AppointmentID — verwandelt einen aus einer
     * Terminfindung festgelegten Termin zurück: der Termin wird gelöscht (samt Zu-
     * und Absagen), die Terminfindung mit allen Stimmen ist wieder offen. Recht
     * CALENDAR_FINALIZE_POLLS. Nicht möglich, sobald am Termin Inhalte hängen, die
     * sonst verloren gingen (Mahlzeiten, Tagesordnung, Protokoll) — 409.
     */
    public function reopen(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }

        $appt = Appointment::get()->byID((int) $request->param('ID'));
        $poll = $appt
            ? SchedulingPoll::get()->filter(['Status' => 'Decided', 'FinalAppointmentID' => $appt->ID])->first()
            : null;
        if (!$appt || !$poll) {
            return $this->errorResponse('Dieser Termin stammt nicht aus einer Terminfindung', 404);
        }

        $orgIDs = $poll->Organisations()->column('ID');
        if (!$this->hasPermissionInAnyOrg($member, $orgIDs, OrgPermissions::CALENDAR_FINALIZE_POLLS)) {
            return $this->errorResponse('Keine Berechtigung, den Termin zurückzuverwandeln', 403);
        }

        $blockers = $this->reopenBlockers($appt);
        if ($blockers) {
            return $this->errorResponse(
                'Der Termin hat schon ' . implode(', ', $blockers) . '. Entferne das zuerst, dann lässt er sich zurückverwandeln.',
                409
            );
        }

        // Erst die Verknüpfung lösen, sonst räumt Appointment::onAfterDelete die Terminfindung mit ab
        $poll->Status             = 'Open';
        $poll->DecidedAt          = null;
        $poll->DecidedByID        = 0;
        $poll->FinalAppointmentID = 0;
        $poll->FinalOptionID      = 0;
        $poll->write();

        foreach ($appt->Participations() as $participation) {
            $participation->delete();
        }
        $appt->Organisations()->removeAll();
        $appt->InvitedMembers()->removeAll();
        $appt->delete();

        return $this->successResponse(['PollID' => $poll->ID], 'Termin in Terminfindung zurückverwandelt');
    }

    /**
     * Inhalte am Termin, die beim Zurückverwandeln verloren gingen
     *
     * @return string[] z.B. ["2 Mahlzeiten", "ein Protokoll"]
     */
    private function reopenBlockers(Appointment $appt): array
    {
        $blockers = [];
        $meals = $appt->Meals()->count();
        if ($meals) {
            $blockers[] = $meals === 1 ? 'eine Mahlzeit' : "$meals Mahlzeiten";
        }
        $points = $appt->AgendaPoints()->count();
        if ($points) {
            $blockers[] = $points === 1 ? 'einen Tagesordnungspunkt' : "$points Tagesordnungspunkte";
        }
        if (TextPage::get()->filter(['AppointmentID' => $appt->ID, 'DeletedAt' => null])->exists()) {
            $blockers[] = 'ein Protokoll';
        }
        return $blockers;
    }
}
