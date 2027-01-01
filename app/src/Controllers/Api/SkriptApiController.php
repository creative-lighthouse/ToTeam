<?php

namespace App\Controllers\Api;

use App\Controllers\ApiController;
use App\Skript\ScriptRole;
use App\Skript\ScriptRoleAssignment;
use App\Teams\OrgEvent;
use App\Teams\OrganizationMembership;
use App\Text\TextAccess;
use App\Text\TextPage;
use App\Text\TextPageActivity;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Security\Member;

/**
 * Skript-Funktionen des Notizen-Totems (`api/v1/skript`): Rollen eines Skripts
 * (Text-Seite vom Typ `script`) und die Rollenverteilung pro Event und Tag.
 * Seiten selbst (Inhalt, Titel, Baum) laufen über {@see TextApiController}.
 *
 * Rechte: Rollen anlegen/ändern/löschen und zuteilen mit NOTES_SCRIPTS_EDIT oder
 * SCRIPT_MANAGE_ROLES; Skripte mit Events verknüpfen, wer das Event verwalten
 * oder Seiten bearbeiten darf. Alles nur bei aktivem Notizen-Totem und für
 * Skripte, die man sehen darf ({@see TextAccess}).
 */
class SkriptApiController extends ApiController
{
    private static $url_segment = 'api/v1/skript';
    private static $totem = 'notes';

    private static $allowed_actions = [
        'roleStore',
        'roleUpdate',
        'roleRemove',
        'orgMembers',
        'eventScripts',
        'eventScriptAttach',
        'eventScriptDetach',
        'eventAssignmentStore',
        'eventAssignmentRemove',
    ];

    private function formatMember(?Member $member): ?array
    {
        if (!$member || !$member->exists()) {
            return null;
        }
        return [
            'ID'     => $member->ID,
            'Name'   => $member->getDisplayName(),
            'Avatar' => $member->RenderProfileImage(),
        ];
    }

    /**
     * Skript-Seite laden, für die der Nutzer Rollen verwalten darf.
     * @return array{0: ?TextPage, 1: ?HTTPResponse}
     */
    private function scriptForRoles(int $pageID, Member $member): array
    {
        $page = $pageID ? TextPage::get()->byID($pageID) : null;
        $access = $page ? TextAccess::for($member, (int) $page->OrganizationID) : null;
        if (!$page || !$page->isScript() || $page->isTrashed() || !$access || !$access->canView($page)) {
            return [null, $this->errorResponse('Skript nicht gefunden', 404)];
        }
        if (!$access->canManageRoles) {
            return [null, $this->errorResponse('Keine Berechtigung', 403)];
        }
        return [$page, null];
    }

    /** GET /api/v1/skript/orgMembers/$ID — aktive Mitglieder einer Organisation mit Notizen-Totem */
    public function orgMembers(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }

        $access = TextAccess::for($member, (int) $request->param('ID'));
        if (!$access || !$access->isMember) {
            return $this->errorResponse('Keine Berechtigung für diese Organisation', 403);
        }

        $members = [];
        $memberships = OrganizationMembership::get()->filter([
            'OrganizationID' => $access->org->ID,
            'Role'           => 'member',
        ]);
        foreach ($memberships as $ms) {
            $formatted = $this->formatMember($ms->Member());
            if ($formatted) {
                $members[] = $formatted;
            }
        }

        return $this->jsonResponse(['members' => $members]);
    }

    /** POST /api/v1/skript/roleStore {PageID, Title, Description?} */
    public function roleStore(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }

        $body  = $this->getJsonBody();
        $title = trim($body['Title'] ?? '');
        if (!$title) {
            return $this->errorResponse('Titel ist erforderlich', 400);
        }
        [$page, $error] = $this->scriptForRoles((int) ($body['PageID'] ?? 0), $member);
        if ($error) {
            return $error;
        }

        $role = ScriptRole::create();
        $role->Title       = $title;
        $role->Description = trim($body['Description'] ?? '');
        $role->PageID      = $page->ID;
        $role->SortOrder   = $page->ScriptRoles()->count();
        $role->write();

        return $this->successResponse(['role' => $role->toApi()], 'Rolle erstellt');
    }

    /** PUT /api/v1/skript/roleUpdate/$ID {Title?, Description?} */
    public function roleUpdate(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'PUT') {
            return $this->errorResponse('Method not allowed', 405);
        }

        $role = ScriptRole::get()->byID((int) $request->param('ID'));
        if (!$role) {
            return $this->errorResponse('Rolle nicht gefunden', 404);
        }
        [, $error] = $this->scriptForRoles((int) $role->PageID, $member);
        if ($error) {
            return $error;
        }

        $body = $this->getJsonBody();
        if (isset($body['Title'])) {
            $title = trim($body['Title']);
            if ($title === '') {
                return $this->errorResponse('Titel ist erforderlich', 400);
            }
            $role->Title = $title;
        }
        if (isset($body['Description'])) {
            $role->Description = trim($body['Description']);
        }
        $role->write();

        return $this->successResponse(['role' => $role->toApi()], 'Rolle aktualisiert');
    }

    /** DELETE /api/v1/skript/roleRemove/$ID — samt Besetzungen, Foto-Markierungen und Absatz-Zuordnungen */
    public function roleRemove(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'DELETE') {
            return $this->errorResponse('Method not allowed', 405);
        }

        $role = ScriptRole::get()->byID((int) $request->param('ID'));
        if (!$role) {
            return $this->errorResponse('Rolle nicht gefunden', 404);
        }
        [, $error] = $this->scriptForRoles((int) $role->PageID, $member);
        if ($error) {
            return $error;
        }

        $role->delete();

        return $this->successResponse([], 'Rolle gelöscht');
    }

    // ── Skripte & Rollenzuteilung eines Events ────────────────────────────────

    /** Event per ID, nur für Mitglieder seiner Organisation mit aktivem Notizen-Totem */
    private function findEventFor(int $eventID, Member $member): ?OrgEvent
    {
        $event = $eventID ? OrgEvent::get()->byID($eventID) : null;
        if (!$event || !$event->isInternalFor($member)) {
            return null;
        }
        $access = TextAccess::for($member, (int) $event->OrganizationID);
        return $access && $access->isMember ? $event : null;
    }

    /** Skripte verknüpfen/lösen darf, wer das Event verwalten oder Seiten bearbeiten darf */
    private function canManageEventScripts(OrgEvent $event, Member $member): bool
    {
        return $event->canBeManagedBy($member) || TextAccess::for($member, (int) $event->OrganizationID)->canEditType('script');
    }

    /** Aktive Mitglieder der Event-Organisation, die eine Rolle übernehmen können */
    private function eventMembers(OrgEvent $event): array
    {
        $members = [];
        $memberships = OrganizationMembership::get()->filter([
            'OrganizationID' => $event->OrganizationID,
            'Role'           => 'member',
        ]);
        foreach ($memberships as $ms) {
            $formatted = $this->formatMember($ms->Member());
            if ($formatted) {
                $members[] = $formatted;
            }
        }
        usort($members, fn ($a, $b) => strcasecmp($a['Name'], $b['Name']));
        return $members;
    }

    /** Skripte eines Events, die der Nutzer sehen darf (ohne Papierkorb) */
    private function eventScriptPages(OrgEvent $event, TextAccess $access): array
    {
        $pages = [];
        foreach ($event->TextPages()->filter(['Type' => 'script', 'DeletedAt' => null])->sort('Title', 'ASC') as $page) {
            if ($access->canView($page)) {
                $pages[] = $page;
            }
        }
        return $pages;
    }

    /**
     * Gesamter Stand für den Skript-Bereich der Event-Seite — wird auch nach jeder
     * Änderung zurückgegeben, damit das Frontend einfach neu rendern kann.
     */
    private function formatEventScripts(OrgEvent $event, Member $member): array
    {
        $access = TextAccess::for($member, (int) $event->OrganizationID);

        $scripts = [];
        $linkedIDs = [];
        foreach ($this->eventScriptPages($event, $access) as $page) {
            $linkedIDs[] = (int) $page->ID;
            $roles = [];
            foreach ($page->ScriptRoles() as $role) {
                $roles[] = [
                    'ID'          => $role->ID,
                    'Title'       => $role->Title,
                    'Description' => $role->Description,
                ];
            }
            $scripts[] = [
                'ID'          => (int) $page->ID,
                'Hash'        => $page->Hash,
                'Title'       => $page->Title,
                'CanEdit'     => $access->canEditPage($page),
                // Andere Events, in denen das Skript ebenfalls verwendet wird
                'OtherEvents' => $page->Events()->exclude('ID', $event->ID)->column('Title'),
                'Roles'       => $roles,
            ];
        }

        $available = [];
        $others = TextPage::live()->filter(['OrganizationID' => $event->OrganizationID, 'Type' => 'script'])->sort('Title', 'ASC');
        if ($linkedIDs) {
            $others = $others->exclude('ID', $linkedIDs);
        }
        foreach ($others as $page) {
            if (!$access->canView($page)) {
                continue;
            }
            $available[] = [
                'ID'        => (int) $page->ID,
                'Title'     => $page->Title,
                'RoleCount' => $page->ScriptRoles()->count(),
            ];
        }

        // Zuteilungen nur für Rollen sichtbarer Skripte
        $assignments = [];
        $visibleRoleIDs = $linkedIDs
            ? array_map('intval', ScriptRole::get()->filter('PageID', $linkedIDs)->column('ID'))
            : [];
        foreach ($event->RoleAssignments() as $assignment) {
            if (in_array((int) $assignment->RoleID, $visibleRoleIDs, true)) {
                $assignments[] = $assignment->toApi();
            }
        }

        return [
            'scripts'          => $scripts,
            'castingDays'      => $this->castingDays($event),
            'availableScripts' => $available,
            'assignments'      => $assignments,
            'members'          => $this->eventMembers($event),
            'CanManageScripts' => $this->canManageEventScripts($event, $member),
            'CanCreateScripts' => $access->canEditType('script'),
            'CanAssign'        => $access->canManageRoles,
        ];
    }

    /**
     * Tage, an denen Rollen zugeteilt werden: alle Tage der Termine des Events mit
     * eingeschaltetem Rollenplan. Pro Tag die Termine (für Beschriftung und als
     * Vorschlag für die Uhrzeit, wenn nicht ganztägig zugeteilt wird) und wer für
     * diesen Tag zugesagt hat — Available: [{MemberID, Windows}], Windows ist null
     * ohne eigenen Zeitraum, sonst die zugesagten Zeitfenster [{TimeStart, TimeEnd}].
     * @return array<int, array{Date: string, Appointments: array, Available: array}>
     */
    private function castingDays(OrgEvent $event): array
    {
        $days = [];
        $available = [];
        $appointments = $event->Appointments()
            ->filter('EnableRoleCasting', true)
            ->exclude('Status', 'Cancelled')
            ->sort(['DateStart' => 'ASC', 'TimeStart' => 'ASC']);
        foreach ($appointments as $appointment) {
            $start = $appointment->DateStart;
            $end = $appointment->DateEnd ?: $start;
            // Mehrtägige Termine: jeder Tag einzeln (höchstens 31)
            for ($day = $start, $i = 0; $day && $day <= $end && $i < 31; $day = date('Y-m-d', strtotime($day . ' +1 day')), $i++) {
                $days[$day]['Date'] = $day;
                $days[$day]['Appointments'][] = [
                    'ID'        => $appointment->ID,
                    'Title'     => $appointment->Title,
                    // Uhrzeiten nur am ersten bzw. letzten Tag eines mehrtägigen Termins
                    'TimeStart' => !$appointment->AllDay && $day === $start && $appointment->TimeStart ? substr($appointment->TimeStart, 0, 5) : null,
                    'TimeEnd'   => !$appointment->AllDay && $day === $end && $appointment->TimeEnd ? substr($appointment->TimeEnd, 0, 5) : null,
                ];
                // Nur echte Zusagen; ein eigener Zeitraum gilt für jeden Tag des Termins
                foreach ($appointment->Participations()->filter('Type', 'Accept') as $participation) {
                    $memberID = (int) $participation->MemberID;
                    $window = $participation->CustomTimeframe && $participation->TimeStart && $participation->TimeEnd
                        ? ['TimeStart' => substr($participation->TimeStart, 0, 5), 'TimeEnd' => substr($participation->TimeEnd, 0, 5)]
                        : null;
                    if (!array_key_exists($memberID, $available[$day] ?? [])) {
                        $available[$day][$memberID] = $window ? [$window] : null;
                    } elseif ($available[$day][$memberID] !== null) {
                        // Ohne eigenen Zeitraum bei einem Termin: den ganzen Tag verfügbar
                        $available[$day][$memberID] = $window ? [...$available[$day][$memberID], $window] : null;
                    }
                }
            }
        }
        foreach ($days as $day => $data) {
            $days[$day]['Available'] = [];
            foreach ($available[$day] ?? [] as $memberID => $windows) {
                $days[$day]['Available'][] = ['MemberID' => $memberID, 'Windows' => $windows];
            }
        }
        ksort($days);
        return array_values($days);
    }

    /** GET /api/v1/skript/eventScripts/$ID — Skripte, Rollen und Rollenzuteilung eines Events */
    public function eventScripts(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        $event = $this->findEventFor((int) $request->param('ID'), $member);
        if (!$event) {
            return $this->errorResponse('Event nicht gefunden', 404);
        }
        return $this->jsonResponse($this->formatEventScripts($event, $member));
    }

    /**
     * POST /api/v1/skript/eventScriptAttach/$ID
     * Body {PageID} verknüpft ein vorhandenes Skript der Organisation,
     * Body {Title, ParentID?} legt eine neue Skript-Seite an und verknüpft sie direkt.
     */
    public function eventScriptAttach(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }
        $event = $this->findEventFor((int) $request->param('ID'), $member);
        if (!$event) {
            return $this->errorResponse('Event nicht gefunden', 404);
        }
        if (!$this->canManageEventScripts($event, $member)) {
            return $this->errorResponse('Keine Berechtigung', 403);
        }
        $access = TextAccess::for($member, (int) $event->OrganizationID);

        $body = $this->getJsonBody();
        $pageID = (int) ($body['PageID'] ?? $body['ScriptID'] ?? 0);
        $title = trim($body['Title'] ?? '');

        if ($pageID) {
            $page = TextPage::live()->filter(['ID' => $pageID, 'OrganizationID' => $event->OrganizationID, 'Type' => 'script'])->first();
            if (!$page || !$access->canView($page)) {
                return $this->errorResponse('Skript nicht gefunden', 404);
            }
        } elseif ($title !== '') {
            if (!$access->canEditType('script')) {
                return $this->errorResponse('Keine Berechtigung, Skripte anzulegen', 403);
            }
            $parentID = (int) ($body['ParentID'] ?? 0);
            if ($parentID && !$access->canEditPage($parentID)) {
                $parentID = 0;
            }
            $page = TextPage::create([
                'Title'          => mb_substr($title, 0, 255),
                'Type'           => 'script',
                'OrganizationID' => $event->OrganizationID,
                'ParentID'       => $parentID,
                'CreatedByID'    => $member->ID,
                'LastEditedByID' => $member->ID,
            ]);
            $page->write();
            $page->snapshot($member, true);
        } else {
            return $this->errorResponse('Skript oder Titel ist erforderlich', 400);
        }

        if (!$page->Events()->byID($event->ID)) {
            $page->Events()->add($event);
            TextPageActivity::log($page, $member, 'event_link', $event->Title);
        }

        return $this->successResponse($this->formatEventScripts($event, $member), 'Skript hinzugefügt');
    }

    /**
     * DELETE /api/v1/skript/eventScriptDetach/$ID?page={PageID}
     * Löst das Skript vom Event (das Skript bleibt erhalten) und entfernt die
     * Rollenzuteilungen seiner Rollen in diesem Event.
     */
    public function eventScriptDetach(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'DELETE') {
            return $this->errorResponse('Method not allowed', 405);
        }
        $event = $this->findEventFor((int) $request->param('ID'), $member);
        if (!$event) {
            return $this->errorResponse('Event nicht gefunden', 404);
        }
        if (!$this->canManageEventScripts($event, $member)) {
            return $this->errorResponse('Keine Berechtigung', 403);
        }

        $pageID = (int) ($request->getVar('page') ?: $request->getVar('script'));
        $page = $event->TextPages()->byID($pageID);
        if (!$page || !TextAccess::for($member, (int) $event->OrganizationID)->canView($page)) {
            return $this->errorResponse('Skript ist diesem Event nicht zugeordnet', 404);
        }

        $roleIDs = $page->ScriptRoles()->column('ID');
        if ($roleIDs) {
            foreach ($event->RoleAssignments()->filter('RoleID', $roleIDs) as $assignment) {
                $assignment->delete();
            }
        }
        $page->Events()->remove($event);
        TextPageActivity::log($page, $member, 'event_unlink', $event->Title);

        return $this->successResponse($this->formatEventScripts($event, $member), 'Skript entfernt');
    }

    /**
     * POST /api/v1/skript/eventAssignmentStore/$ID
     * Body {RoleID, MemberID, Date: 'Y-m-d', TimeStart?: 'H:i', TimeEnd?: 'H:i'} —
     * ohne Uhrzeiten gilt die Zuteilung für den ganzen Tag.
     */
    public function eventAssignmentStore(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }
        $event = $this->findEventFor((int) $request->param('ID'), $member);
        if (!$event) {
            return $this->errorResponse('Event nicht gefunden', 404);
        }
        $access = TextAccess::for($member, (int) $event->OrganizationID);
        if (!$access->canManageRoles) {
            return $this->errorResponse('Keine Berechtigung', 403);
        }

        $body = $this->getJsonBody();

        // Nur Rollen der Skripte, die mit diesem Event verknüpft sind (und die man sieht)
        $role = ScriptRole::get()->byID((int) ($body['RoleID'] ?? 0));
        if (!$role || !$role->PageID || !$event->TextPages()->byID($role->PageID) || !$access->canView((int) $role->PageID)) {
            return $this->errorResponse('Rolle gehört zu keinem Skript dieses Events', 400);
        }

        $memberID = (int) ($body['MemberID'] ?? 0);
        $isMember = $memberID && OrganizationMembership::get()->filter([
            'OrganizationID' => $event->OrganizationID,
            'Role'           => 'member',
            'MemberID'       => $memberID,
        ])->exists();
        if (!$isMember) {
            return $this->errorResponse('Bitte ein Mitglied der Organisation auswählen', 400);
        }

        $date = (string) ($body['Date'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return $this->errorResponse('Bitte einen Tag angeben', 400);
        }

        $timeStart = trim((string) ($body['TimeStart'] ?? ''));
        $timeEnd = trim((string) ($body['TimeEnd'] ?? ''));
        foreach ([$timeStart, $timeEnd] as $time) {
            if ($time !== '' && !preg_match('/^\d{2}:\d{2}$/', $time)) {
                return $this->errorResponse('Ungültige Uhrzeit', 400);
            }
        }
        if (($timeStart === '') !== ($timeEnd === '')) {
            return $this->errorResponse('Bitte Beginn und Ende angeben — oder beides leer lassen für den ganzen Tag', 400);
        }
        if ($timeStart !== '' && $timeEnd <= $timeStart) {
            return $this->errorResponse('Das Ende muss nach dem Beginn liegen', 400);
        }

        // Zuteilen lässt sich nur, wer für einen Termin mit Rollenplan an diesem Tag zugesagt hat
        $day = current(array_filter($this->castingDays($event), fn ($d) => $d['Date'] === $date));
        if (!$day || !in_array($memberID, array_column($day['Available'], 'MemberID'), true)) {
            return $this->errorResponse('Diese Person hat für keinen Termin mit Rollenplan an diesem Tag zugesagt', 400);
        }

        // Niemand kann zwei Rollen gleichzeitig spielen — auch nicht in verschiedenen Events
        $conflict = $this->findOverlappingAssignment($memberID, $date, $timeStart ?: null, $timeEnd ?: null);
        if ($conflict) {
            $who = $conflict->Member()->getDisplayName();
            $when = $conflict->TimeStart
                ? substr($conflict->TimeStart, 0, 5) . ' – ' . substr($conflict->TimeEnd, 0, 5)
                : 'den ganzen Tag';
            $where = (int) $conflict->EventID === $event->ID ? '' : ' (Event „' . $conflict->Event()->Title . '“)';
            return $this->errorResponse("$who spielt an diesem Tag $when schon „{$conflict->Role()->Title}“$where.", 400);
        }

        $assignment = ScriptRoleAssignment::create();
        $assignment->EventID = $event->ID;
        $assignment->RoleID = $role->ID;
        $assignment->MemberID = $memberID;
        $assignment->Date = $date;
        $assignment->TimeStart = $timeStart ?: null;
        $assignment->TimeEnd = $timeEnd ?: null;
        $assignment->write();

        return $this->successResponse($this->formatEventScripts($event, $member), 'Rolle zugeteilt');
    }

    /**
     * Erste Zuteilung des Mitglieds am selben Tag, die sich zeitlich überschneidet —
     * ganztägig (ohne Uhrzeit) überschneidet sich mit allem. Zeiten als 'H:i'.
     */
    private function findOverlappingAssignment(int $memberID, string $date, ?string $timeStart, ?string $timeEnd): ?ScriptRoleAssignment
    {
        $sameDay = ScriptRoleAssignment::get()->filter(['MemberID' => $memberID, 'Date' => $date]);
        foreach ($sameDay as $other) {
            if (!$timeStart || !$other->TimeStart) {
                return $other;
            }
            $otherStart = substr($other->TimeStart, 0, 5);
            $otherEnd = substr($other->TimeEnd, 0, 5);
            if ($timeStart < $otherEnd && $otherStart < $timeEnd) {
                return $other;
            }
        }
        return null;
    }

    /** DELETE /api/v1/skript/eventAssignmentRemove/$ID — ID der Zuteilung */
    public function eventAssignmentRemove(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'DELETE') {
            return $this->errorResponse('Method not allowed', 405);
        }

        $assignment = ScriptRoleAssignment::get()->byID((int) $request->param('ID'));
        $event = $assignment ? $this->findEventFor((int) $assignment->EventID, $member) : null;
        if (!$event) {
            return $this->errorResponse('Zuteilung nicht gefunden', 404);
        }
        if (!TextAccess::for($member, (int) $event->OrganizationID)->canManageRoles) {
            return $this->errorResponse('Keine Berechtigung', 403);
        }

        $assignment->delete();

        return $this->successResponse($this->formatEventScripts($event, $member), 'Zuteilung entfernt');
    }
}
