<?php

namespace App\Tickets;

use SilverStripe\ORM\DataObject;

/**
 * Ein belegter Sitz einer Vorstellung. Der eindeutige Index auf (Show, SeatID)
 * ist der eigentliche Schutz gegen Doppelbuchungen: Buchen zwei Leute denselben
 * Platz gleichzeitig, scheitert das zweite Einfügen in der Datenbank.
 *
 * Storniert man eine Buchung, werden ihre Sitze gelöscht (der Platz ist wieder
 * frei); die Beschriftung bleibt in TicketBooking.SeatLabels erhalten.
 *
 * @property ?string $SeatID
 * @property ?string $SeatLabel
 * @property int $BookingID
 * @property int $ShowID
 * @method \App\Tickets\TicketBooking Booking()
 * @method \App\Tickets\TicketShow Show()
 */
class TicketBookingSeat extends DataObject
{
    private static $table_name = 'TicketBookingSeat';

    private static $singular_name = 'Gebuchter Platz';

    private static $plural_name = 'Gebuchte Plätze';

    private static $db = [
        // id des Sitzes im Sitzplan (SeatingPlanContent)
        'SeatID' => 'Varchar(80)',
        // "Reihe A, Platz 12" zum Zeitpunkt der Buchung
        'SeatLabel' => 'Varchar(100)',
    ];

    private static $has_one = [
        'Booking' => TicketBooking::class,
        'Show' => TicketShow::class,
    ];

    private static $indexes = [
        'ShowSeat' => ['type' => 'unique', 'columns' => ['ShowID', 'SeatID']],
    ];
}
