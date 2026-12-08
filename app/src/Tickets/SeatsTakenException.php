<?php

namespace App\Tickets;

/** Einige der gewünschten Plätze sind inzwischen vergeben ({@see TicketBooking::place()}) */
class SeatsTakenException extends \RuntimeException
{
    /** @param array<int, string> $seatIDs */
    public function __construct(public readonly array $seatIDs)
    {
        parent::__construct(count($seatIDs) === 1
            ? 'Dieser Platz wurde gerade von jemand anderem gebucht.'
            : 'Einige der Plätze wurden gerade von jemand anderem gebucht.');
    }
}
