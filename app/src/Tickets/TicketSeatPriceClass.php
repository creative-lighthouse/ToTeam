<?php

namespace App\Tickets;

use App\Maps\Map;
use SilverStripe\ORM\DataObject;

/**
 * Ein Sitz eines Sitzplans gehört zu einer Preisklasse. Je Plan und Sitz höchstens
 * eine Klasse (eindeutiger Index). Wird ein Sitz aus dem Plan gelöscht, bleibt die
 * Zeile ungenutzt liegen, bis die Klasse gelöscht oder der Sitz neu zugeordnet wird.
 *
 * @property ?string $SeatID
 * @property int $PriceClassID
 * @property int $PlanID
 * @method \App\Tickets\TicketPriceClass PriceClass()
 * @method \App\Maps\Map Plan()
 */
class TicketSeatPriceClass extends DataObject
{
    private static $table_name = 'TicketSeatPriceClass';

    private static $singular_name = 'Platz einer Preisklasse';

    private static $plural_name = 'Plätze von Preisklassen';

    private static $db = [
        'SeatID' => 'Varchar(80)',
    ];

    private static $has_one = [
        'PriceClass' => TicketPriceClass::class,
        'Plan' => Map::class,
    ];

    private static $indexes = [
        'PlanSeat' => ['type' => 'unique', 'columns' => ['PlanID', 'SeatID']],
    ];
}
