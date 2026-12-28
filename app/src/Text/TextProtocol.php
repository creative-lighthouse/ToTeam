<?php

namespace App\Text;

use App\Calendar\Appointment;
use App\Teams\Organization;
use App\Teams\OrganizationMembership;
use SilverStripe\Security\Member;

/**
 * Protokoll-Funktionen einer Text-Seite (Dokument): ein verknüpfter Termin
 * (`TextPage.Appointment`), Datum der Sitzung und Anwesende
 * ({@see TextProtocolAttendee}); Beschlüsse stehen als Block `decision` im
 * Inhalt. Die Anwesenheit ist nicht live mit dem Kalender verknüpft —
 * {@see self::syncFromRsvps()} übernimmt die Zusagen nur auf Knopfdruck.
 *
 * Früher ein eigener Seitentyp `protocol`; solche Seiten sind jetzt Dokumente
 * (umgestellt in {@see TextPage::requireDefaultRecords()}).
 */
class TextProtocol
{

    /** Ob der Termin in einer Organisation liegt — nur solche Termine lassen sich zuordnen */
    public static function appointmentInOrg(?Appointment $appointment, int $orgID): bool
    {
        return $appointment && $appointment->exists()
            && in_array($orgID, array_map('intval', $appointment->Organisations()->column('ID')), true);
    }

    public static function formatAppointment(Appointment $appointment): array
    {
        $event = $appointment->EventID ? $appointment->Event() : null;
        return [
            'ID'         => (int) $appointment->ID,
            'Title'      => $appointment->Title,
            'DateStart'  => $appointment->DateStart,
            'DateEnd'    => $appointment->DateEnd ?: $appointment->DateStart,
            'TimeStart'  => $appointment->AllDay || !$appointment->TimeStart ? null : substr($appointment->TimeStart, 0, 5),
            'TimeEnd'    => $appointment->AllDay || !$appointment->TimeEnd ? null : substr($appointment->TimeEnd, 0, 5),
            'AllDay'     => (bool) $appointment->AllDay,
            'Location'   => $appointment->Location,
            'Status'     => $appointment->Status,
            'EventTitle' => $event && $event->exists() ? $event->Title : null,
        ];
    }

    /** Wer im Protokoll stehen kann: Mitglieder der Organisation (inkl. Gäste) und Teilnehmende des Termins */
    public static function eligibleMemberIDs(TextPage $page): array
    {
        $ids = array_map('intval', OrganizationMembership::get()->filter([
            'OrganizationID' => $page->OrganizationID,
            'Role'           => 'member',
        ])->column('MemberID'));
        $appointment = $page->AppointmentID ? $page->Appointment() : null;
        if ($appointment && $appointment->exists()) {
            $ids = [...$ids, ...array_map('intval', $appointment->Participations()->column('MemberID'))];
        }
        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * "Aus Zusagen übernehmen": Anwesenheitsliste einmalig aus den Antworten auf
     * den Termin neu aufbauen. Zugesagt = anwesend, alle anderen Mitglieder stehen
     * als nicht anwesend in der Liste (und lassen sich von Hand umschalten).
     * Überschreibt manuelle Änderungen.
     */
    public static function syncFromRsvps(TextPage $page): int
    {
        $appointment = $page->Appointment();
        $rsvps = [];
        foreach ($appointment->Participations() as $participation) {
            $rsvps[(int) $participation->MemberID] = (string) $participation->Type;
        }

        $existing = [];
        foreach ($page->ProtocolAttendees() as $row) {
            $existing[(int) $row->MemberID] = $row;
        }

        $present = 0;
        foreach (self::eligibleMemberIDs($page) as $memberID) {
            $row = $existing[$memberID] ?? TextProtocolAttendee::create(['PageID' => $page->ID, 'MemberID' => $memberID]);
            unset($existing[$memberID]);
            $type = $rsvps[$memberID] ?? null;
            $row->Present = $type === 'Accept';
            $row->RsvpType = $type;
            $row->write();
            $present += $type === 'Accept' ? 1 : 0;
        }
        // Wer nicht mehr dazugehört, fällt bei einem neuen Übernehmen raus
        foreach ($existing as $row) {
            $row->delete();
        }

        $page->ProtocolSyncedAt = date('Y-m-d H:i:s');
        if (!$page->ProtocolDate) {
            $page->ProtocolDate = $appointment->DateStart;
        }
        $page->write();

        return $present;
    }

    /** Daten für `TypeData.Protocol`; null, solange kein Termin verknüpft ist */
    public static function apiData(TextPage $page): ?array
    {
        if (!$page->AppointmentID) {
            return null;
        }
        $appointment = $page->AppointmentID ? $page->Appointment() : null;
        $attendees = [];
        foreach ($page->ProtocolAttendees() as $row) {
            if ($data = $row->toApi()) {
                $attendees[] = $data;
            }
        }
        usort($attendees, fn ($a, $b) => ($b['Present'] <=> $a['Present']) ?: strnatcasecmp($a['Name'], $b['Name']));

        return [
            'Appointment'  => $appointment && $appointment->exists() ? self::formatAppointment($appointment) : null,
            'ProtocolDate' => $page->ProtocolDate,
            'SyncedAt'     => $page->ProtocolSyncedAt,
            'Attendees'    => $attendees,
            'PresentCount' => count(array_filter($attendees, fn ($a) => $a['Present'])),
        ];
    }

    /** Verknüpfung lösen: Termin, Datum und Anwesenheit entfernen */
    public static function unlink(TextPage $page): void
    {
        foreach ($page->ProtocolAttendees() as $row) {
            $row->delete();
        }
        $page->AppointmentID = 0;
        $page->ProtocolDate = null;
        $page->ProtocolSyncedAt = null;
    }

    /** Organisationen eines Termins, in denen der Nutzer Protokolle anlegen darf */
    public static function creatableOrgs(Appointment $appointment, Member $member): array
    {
        $orgs = [];
        foreach ($appointment->Organisations() as $org) {
            /** @var Organization $org */
            $access = TextAccess::for($member, $org);
            // Protokolle sind Dokumente
            if ($access && $access->canEditType('document')) {
                $orgs[] = $access;
            }
        }
        return $orgs;
    }
}
