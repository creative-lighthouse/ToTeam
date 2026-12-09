<?php

namespace App\Tickets;

use App\Teams\OrgEvent;
use SilverStripe\ORM\DataObject;

/**
 * Preisklasse eines Events (z.B. "Parkett", "Loge"), in der Buchungsverwaltung
 * angelegt. Welche Plätze dazugehören, steht in TicketSeatPriceClass — je Sitzplan
 * des Events, damit gilt es für alle Vorstellungen auf diesem Plan.
 *
 * Der Preis ist optional (`HasPrice`): ohne Preis ist die Klasse nur eine
 * Bezeichnung. Die Farbe (Schlüssel aus self::COLORS) färbt im Sitzplan den Rand der
 * Plätze; die Füllung zeigt weiter den Zustand (frei, belegt, …).
 *
 * Buchungen merken sich Klasse und Preis beim Buchen (TicketBooking.PriceGroups) —
 * spätere Änderungen oder das Löschen der Klasse ändern bestehende Tickets nicht.
 *
 * @property ?string $Title
 * @property float $Price
 * @property bool $HasPrice
 * @property ?string $Color
 * @property int $SortOrder
 * @property int $EventID
 * @method \App\Teams\OrgEvent Event()
 * @method \SilverStripe\ORM\DataList|\App\Tickets\TicketSeatPriceClass[] Seats()
 */
class TicketPriceClass extends DataObject
{
    /** Farbschlüssel — die Töne stehen als --PriceClass<Name> in base/variables.scss */
    public const COLORS = ['red', 'orange', 'amber', 'green', 'teal', 'blue', 'purple', 'pink', 'gray', 'black'];

    private static $table_name = 'TicketPriceClass';

    private static $singular_name = 'Preisklasse';

    private static $plural_name = 'Preisklassen';

    private static $db = [
        'Title' => 'Varchar(100)',
        'Price' => 'Decimal(10,2)',
        'HasPrice' => 'Boolean',
        'Color' => 'Varchar(20)',
        'SortOrder' => 'Int',
    ];

    private static $has_one = [
        'Event' => OrgEvent::class,
    ];

    private static $has_many = [
        'Seats' => TicketSeatPriceClass::class . '.PriceClass',
    ];

    private static $cascade_deletes = [
        'Seats',
    ];

    private static $default_sort = '"SortOrder" ASC, "ID" ASC';

    private static $field_labels = [
        'Title' => 'Bezeichnung',
        'Price' => 'Preis',
        'HasPrice' => 'Mit Preis',
        'Color' => 'Farbe',
    ];

    /** Preis oder null, wenn die Klasse keinen hat */
    public function priceOrNull(): ?float
    {
        return $this->HasPrice ? round((float) $this->Price, 2) : null;
    }

    public function toApi(): array
    {
        return [
            'ID' => (int) $this->ID,
            'Title' => $this->Title,
            'Price' => $this->priceOrNull(),
            'Color' => in_array($this->Color, self::COLORS, true) ? $this->Color : 'blue',
        ];
    }

    /**
     * Zuordnung Sitz-id → Preisklassen-ID für einen Sitzplan.
     *
     * @return array<string, int>
     */
    public static function seatMap(int $planID): array
    {
        if (!$planID) {
            return [];
        }
        $map = [];
        foreach (TicketSeatPriceClass::get()->filter('PlanID', $planID) as $row) {
            $map[(string) $row->SeatID] = (int) $row->PriceClassID;
        }
        return $map;
    }
}
