<?php

namespace App\Tickets;

use App\Maps\Map;
use App\Maps\SeatingPlanContent;
use App\Teams\OrgEvent;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;

/**
 * Eine buchbare Vorstellung eines Events (z.B. "Samstag, 19:00"). Ein Event mit
 * mehreren Spieltagen hat mehrere Vorstellungen; Plätze werden je Vorstellung
 * gebucht — derselbe Sitz ist an jedem Abend neu frei.
 *
 * Gebucht wird auf dem Sitzplan des Events (`SeatingPlan`, Map mit Type seating).
 * Offen ist eine Vorstellung, wenn die Buchung geöffnet ist, sie noch nicht vorbei
 * ist und einen Sitzplan hat ({@see self::isOpenForBooking()}). Wer dann buchen darf,
 * regelt `BookingAccess` ({@see self::isBookableFor()}):
 * - `all`: alle — bei öffentlichen Events über die Event-Seite, sonst nur über den
 *   geheimen Buchungslink des Events (OrgEvent::ticketLinkToken())
 * - `members`: nur angemeldete Mitglieder der Organisation
 *
 * Vorerst sind alle Tickets kostenlos. Preise, Kategorien und Zahlungen kommen
 * später an diese Klasse bzw. an TicketBooking.
 *
 * @property ?string $Title
 * @property ?string $Date
 * @property ?string $TimeStart
 * @property ?string $TimeEnd
 * @property ?string $Info
 * @property bool $BookingOpen
 * @property int $MaxSeatsPerBooking
 * @property ?string $BookingAccess
 * @property int $EventID
 * @property int $SeatingPlanID
 * @method \App\Teams\OrgEvent Event()
 * @method \App\Maps\Map SeatingPlan()
 * @method \SilverStripe\ORM\DataList|\App\Tickets\TicketBooking[] Bookings()
 * @method \SilverStripe\ORM\DataList|\App\Tickets\TicketBookingSeat[] BookedSeats()
 * @method \SilverStripe\ORM\DataList|\App\Tickets\TicketCheckIn[] CheckIns()
 */
class TicketShow extends DataObject
{
    public const ACCESS_ALL = 'all';
    public const ACCESS_MEMBERS = 'members';

    public const DEFAULT_MAX_SEATS = 10;
    public const LIMIT_MAX_SEATS = 50;

    private static $table_name = 'TicketShow';

    private static $singular_name = 'Vorstellung';

    private static $plural_name = 'Vorstellungen';

    private static $db = [
        // Optional, z.B. "Premiere" oder "Kindervorstellung"
        'Title' => 'Varchar(255)',
        'Date' => 'Date',
        'TimeStart' => 'Time',
        'TimeEnd' => 'Time',
        // Hinweis für Buchende, z.B. "Einlass ab 18:30" — steht auch in der Bestätigung
        'Info' => 'Text',
        'BookingOpen' => 'Boolean',
        'MaxSeatsPerBooking' => 'Int',
        // Wer buchen darf: all (öffentlich bzw. per Link) oder members (nur angemeldete Mitglieder)
        'BookingAccess' => "Enum('all,members','all')",
    ];

    private static $has_one = [
        'Event' => OrgEvent::class,
        'SeatingPlan' => Map::class,
    ];

    private static $has_many = [
        'Bookings' => TicketBooking::class . '.Show',
        'BookedSeats' => TicketBookingSeat::class . '.Show',
        // Am Einlass abgehakte Plätze (Einlasskontrolle)
        'CheckIns' => TicketCheckIn::class . '.Show',
    ];

    private static $cascade_deletes = [
        'Bookings',
        'CheckIns',
    ];

    private static $defaults = [
        'MaxSeatsPerBooking' => self::DEFAULT_MAX_SEATS,
    ];

    private static $default_sort = '"Date" ASC, "TimeStart" ASC';

    private static $field_labels = [
        'Title' => 'Titel',
        'Date' => 'Datum',
        'TimeStart' => 'Beginn',
        'TimeEnd' => 'Ende',
        'Info' => 'Hinweis',
        'BookingOpen' => 'Buchung geöffnet',
        'MaxSeatsPerBooking' => 'Höchstens Plätze je Buchung',
        'BookingAccess' => 'Wer darf buchen',
        'Event' => 'Event',
        'SeatingPlan' => 'Sitzplan',
    ];

    private static $summary_fields = [
        'Date' => 'Datum',
        'TimeStart' => 'Beginn',
        'Title' => 'Titel',
        'Event.Title' => 'Event',
    ];

    /** Vorbei, sobald der Tag vorüber ist — am Tag selbst kann noch gebucht werden */
    public function isPast(): bool
    {
        return !$this->Date || $this->Date < date('Y-m-d');
    }

    public function hasSeatingPlan(): bool
    {
        $plan = $this->SeatingPlan();
        return $plan && $plan->exists() && $plan->isSeating();
    }

    /** Geöffnet, nicht vorbei und mit Sitzplan — wer buchen darf, regelt isBookableFor() */
    public function isOpenForBooking(): bool
    {
        return $this->BookingOpen && !$this->isPast() && $this->hasSeatingPlan();
    }

    public function isMembersOnly(): bool
    {
        return $this->BookingAccess === self::ACCESS_MEMBERS;
    }

    /**
     * Öffentlich buchbar (Event-Seite, "Tickets buchen"): offen, für alle und das Event
     * ist öffentlich.
     */
    public function isBookable(): bool
    {
        $event = $this->Event();
        return $this->isOpenForBooking() && !$this->isMembersOnly()
            && $event && $event->exists() && $event->IsPublic;
    }

    /**
     * Darf diese Person (null = nicht angemeldet) jetzt buchen? `$viaLink` = über den
     * geheimen Buchungslink des Events gekommen.
     */
    public function isBookableFor(?Member $member, bool $viaLink = false): bool
    {
        $event = $this->Event();
        if (!$this->isOpenForBooking() || !$event || !$event->exists()) {
            return false;
        }
        if ($this->isMembersOnly()) {
            return $event->isInternalFor($member);
        }
        return $event->IsPublic || $viaLink;
    }

    /**
     * IDs der belegten Sitze: gebucht, von Hand blockiert oder am Einlass als besetzt
     * abgehakt (TicketCheckIn, z.B. bei freier Platzwahl) — alle sind nicht mehr buchbar.
     *
     * @return array<int, string>
     */
    public function takenSeatIDs(): array
    {
        $booked = array_map('strval', $this->BookedSeats()->column('SeatID'));
        $checkedIn = array_map('strval', $this->CheckIns()->column('SeatID'));
        return array_values(array_unique([...$booked, ...$checkedIn]));
    }

    /**
     * Am Einlass besetzte Sitze ohne Buchung.
     *
     * @return array<int, string>
     */
    public function checkedInUnbookedSeatIDs(): array
    {
        $booked = array_map('strval', $this->BookedSeats()->column('SeatID'));
        return array_values(array_diff(array_map('strval', $this->CheckIns()->column('SeatID')), $booked));
    }

    /** "Samstag, 14. November 2026, 19:00 Uhr" */
    public function dateLabel(): string
    {
        if (!$this->Date) {
            return 'Ohne Datum';
        }
        $formatter = new \IntlDateFormatter('de_DE', \IntlDateFormatter::FULL, \IntlDateFormatter::NONE, 'Europe/Berlin');
        $label = $formatter->format(new \DateTimeImmutable($this->Date));
        if ($this->TimeStart) {
            $label .= ', ' . substr($this->TimeStart, 0, 5) . ' Uhr';
        }
        return $label;
    }

    /** Titel für Listen und E-Mails: eigener Titel oder das Datum */
    public function displayTitle(): string
    {
        return $this->Title ? $this->Title . ' · ' . $this->dateLabel() : $this->dateLabel();
    }

    /**
     * Für die Buchungsseite. Mit `$withStats` zusätzlich Zahlen für die Verwaltung.
     */
    public function toApi(bool $withStats = false): array
    {
        $seatCount = $this->hasSeatingPlan() ? SeatingPlanContent::seatCount($this->SeatingPlan()) : 0;
        $takenCount = count($this->takenSeatIDs());
        $data = [
            'ID' => (int) $this->ID,
            'Title' => $this->Title ?: null,
            'Date' => $this->Date ?: null,
            'TimeStart' => $this->TimeStart ? substr($this->TimeStart, 0, 5) : null,
            'TimeEnd' => $this->TimeEnd ? substr($this->TimeEnd, 0, 5) : null,
            'DateLabel' => $this->dateLabel(),
            'Info' => $this->Info ?: null,
            'MaxSeatsPerBooking' => (int) $this->MaxSeatsPerBooking ?: self::DEFAULT_MAX_SEATS,
            'SeatCount' => $seatCount,
            'FreeCount' => max(0, $seatCount - $takenCount),
            'IsPast' => $this->isPast(),
            'MembersOnly' => $this->isMembersOnly(),
        ];
        if ($withStats) {
            $plan = $this->hasSeatingPlan() ? $this->SeatingPlan() : null;
            $data += [
                'BookingOpen' => (bool) $this->BookingOpen,
                'IsBookable' => $this->isBookable(),
                'BookingAccess' => $this->BookingAccess ?: self::ACCESS_ALL,
                // Über den Buchungslink buchbar (auch bei nicht öffentlichem Event)
                'IsLinkBookable' => $this->isOpenForBooking() && !$this->isMembersOnly(),
                'SeatingPlanID' => (int) $this->SeatingPlanID ?: null,
                'SeatingPlanTitle' => $plan && $plan->exists() ? $plan->Title : null,
                'TakenCount' => $takenCount,
                'BookingCount' => (int) $this->Bookings()->filter('Status', TicketBooking::STATUS_CONFIRMED)->count(),
            ];
        }
        return $data;
    }
}
