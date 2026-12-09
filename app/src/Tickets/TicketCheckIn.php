<?php

namespace App\Tickets;

use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;

/**
 * Ein am Einlass abgehakter Platz einer Vorstellung ("hier sitzt jemand").
 *
 * Unabhängig von Buchungen: abgehakt werden kann jeder Sitz des Plans — auch
 * ungebuchte, etwa bei freier Platzwahl. Der eindeutige Index auf (Show, SeatID)
 * sorgt dafür, dass zwei Geräte denselben Platz nicht doppelt abhaken; das
 * Zurücknehmen löscht die Zeile. Storniert man eine Buchung, bleibt der Haken
 * stehen (die Person sitzt ja schon).
 *
 * @property ?string $SeatID
 * @property int $ShowID
 * @property int $CheckedInByID
 * @property int $BookingID
 * @method \App\Tickets\TicketShow Show()
 * @method \SilverStripe\Security\Member CheckedInBy()
 * @method \App\Tickets\TicketBooking Booking()
 */
class TicketCheckIn extends DataObject
{
    private static $table_name = 'TicketCheckIn';

    private static $singular_name = 'Einlass';

    private static $plural_name = 'Einlässe';

    private static $db = [
        // id des Sitzes im Sitzplan (SeatingPlanContent)
        'SeatID' => 'Varchar(80)',
    ];

    private static $has_one = [
        'Show' => TicketShow::class,
        'CheckedInBy' => Member::class,
        // Buchung, zu der der Platz beim Abhaken gehörte (0 = ungebucht)
        'Booking' => TicketBooking::class,
    ];

    private static $indexes = [
        'ShowSeat' => ['type' => 'unique', 'columns' => ['ShowID', 'SeatID']],
    ];
}
