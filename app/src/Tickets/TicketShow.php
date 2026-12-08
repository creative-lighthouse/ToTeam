<?php

namespace App\Tickets;

use App\Maps\Map;
use App\Maps\SeatingPlanContent;
use App\Teams\OrgEvent;
use SilverStripe\ORM\DataObject;

/**
 * Eine buchbare Vorstellung eines Events (z.B. "Samstag, 19:00"). Ein Event mit
 * mehreren Spieltagen hat mehrere Vorstellungen; Plätze werden je Vorstellung
 * gebucht — derselbe Sitz ist an jedem Abend neu frei.
 *
 * Gebucht wird auf dem Sitzplan des Events (`SeatingPlan`, Map mit Type seating).
 * Öffentlich buchbar ist eine Vorstellung nur, wenn die Buchung geöffnet ist, sie
 * noch nicht vorbei ist und das Event öffentlich ist ({@see self::isBookable()}).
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
 * @property int $EventID
 * @property int $SeatingPlanID
 * @method \App\Teams\OrgEvent Event()
 * @method \App\Maps\Map SeatingPlan()
 * @method \SilverStripe\ORM\DataList|\App\Tickets\TicketBooking[] Bookings()
 * @method \SilverStripe\ORM\DataList|\App\Tickets\TicketBookingSeat[] BookedSeats()
 */
class TicketShow extends DataObject
{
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
    ];

    private static $has_one = [
        'Event' => OrgEvent::class,
        'SeatingPlan' => Map::class,
    ];

    private static $has_many = [
        'Bookings' => TicketBooking::class . '.Show',
        'BookedSeats' => TicketBookingSeat::class . '.Show',
    ];

    private static $cascade_deletes = [
        'Bookings',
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

    /** Öffentlich buchbar: geöffnet, nicht vorbei, mit Sitzplan, und das Event ist öffentlich */
    public function isBookable(): bool
    {
        $event = $this->Event();
        return $this->BookingOpen && !$this->isPast() && $this->hasSeatingPlan()
            && $event && $event->exists() && $event->IsPublic;
    }

    /**
     * IDs der belegten Sitze (gebucht oder von Hand blockiert).
     *
     * @return array<int, string>
     */
    public function takenSeatIDs(): array
    {
        return array_values(array_map('strval', $this->BookedSeats()->column('SeatID')));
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
        $takenCount = (int) $this->BookedSeats()->count();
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
        ];
        if ($withStats) {
            $plan = $this->hasSeatingPlan() ? $this->SeatingPlan() : null;
            $data += [
                'BookingOpen' => (bool) $this->BookingOpen,
                'IsBookable' => $this->isBookable(),
                'SeatingPlanID' => (int) $this->SeatingPlanID ?: null,
                'SeatingPlanTitle' => $plan && $plan->exists() ? $plan->Title : null,
                'TakenCount' => $takenCount,
                'BookingCount' => (int) $this->Bookings()->filter('Status', TicketBooking::STATUS_CONFIRMED)->count(),
            ];
        }
        return $data;
    }
}
