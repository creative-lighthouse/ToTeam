<?php

namespace App\Tickets;

use App\Maps\SeatingPlanContent;
use SilverStripe\Control\Director;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\Security\Member;

/**
 * Eine Buchung für eine Vorstellung: eine oder mehrere Plätze auf einen Namen.
 *
 * - `public`: über die öffentliche Buchungsseite, ohne Konto. Bestätigung und
 *   Ticket kommen per E-Mail; über den Link mit `Token` sieht man das Ticket
 *   und kann selbst stornieren.
 * - `manual`: von Hand in der Buchungsverwaltung als besetzt markiert (z.B.
 *   Ehrengäste, Buchungen per Telefon). Name und E-Mail sind dann optional.
 *
 * Bezahlt wird (noch) nichts. Für spätere kostenpflichtige Tickets ist die
 * Buchung der Ort für Betrag und Zahlungsstatus.
 *
 * @property ?string $Code
 * @property ?string $Token
 * @property ?string $Name
 * @property ?string $Email
 * @property ?string $Note
 * @property ?string $Source
 * @property ?string $Status
 * @property ?string $SeatLabels
 * @property int $SeatCount
 * @property ?string $IPHash
 * @property ?string $EmailSentAt
 * @property ?string $CancelledAt
 * @property ?string $PriceGroups
 * @property float $TotalPrice
 * @property int $ShowID
 * @property int $CreatedByID
 * @method \App\Tickets\TicketShow Show()
 * @method \SilverStripe\Security\Member CreatedBy()
 * @method \SilverStripe\ORM\DataList|\App\Tickets\TicketBookingSeat[] Seats()
 */
class TicketBooking extends DataObject
{
    public const SOURCE_PUBLIC = 'public';
    public const SOURCE_MANUAL = 'manual';

    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_CANCELLED = 'cancelled';

    // Ohne leicht verwechselbare Zeichen (0/O, 1/I/L) — der Code wird am Einlass vorgelesen
    private const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    private static $table_name = 'TicketBooking';

    private static $singular_name = 'Ticketbuchung';

    private static $plural_name = 'Ticketbuchungen';

    private static $db = [
        // Buchungsnummer zum Vorzeigen, z.B. "K7MQ-4XPZ"
        'Code' => 'Varchar(12)',
        // Geheimer Teil des Ticket-Links (/app/tickets/{Token})
        'Token' => 'Varchar(64)',
        'Name' => 'Varchar(255)',
        'Email' => 'Varchar(255)',
        // Bei Hand-Buchungen: interne Notiz (z.B. "Bürgermeister + Begleitung")
        'Note' => 'Text',
        'Source' => "Enum('public,manual','public')",
        'Status' => "Enum('confirmed,cancelled','confirmed')",
        // Beschriftung der Plätze bei der Buchung, eine je Zeile — bleibt nach dem Stornieren erhalten
        'SeatLabels' => 'Text',
        'SeatCount' => 'Int',
        // Gehashte IP der öffentlichen Buchung, nur für die Begrenzung pro Stunde
        'IPHash' => 'Varchar(64)',
        'EmailSentAt' => 'Datetime',
        'CancelledAt' => 'Datetime',
        // Preisklassen beim Buchen (JSON, {@see self::priceGroupsFor()}) — bleibt wie gebucht,
        // auch wenn Klassen später geändert oder gelöscht werden. Leer, wenn das Event keine hat.
        'PriceGroups' => 'Text',
        'TotalPrice' => 'Decimal(10,2)',
    ];

    private static $has_one = [
        'Show' => TicketShow::class,
        // Bei Hand-Buchungen: wer sie angelegt hat
        'CreatedBy' => Member::class,
    ];

    private static $has_many = [
        'Seats' => TicketBookingSeat::class . '.Booking',
    ];

    private static $cascade_deletes = [
        'Seats',
    ];

    private static $indexes = [
        'Code' => ['type' => 'unique', 'columns' => ['Code']],
        'Token' => ['type' => 'unique', 'columns' => ['Token']],
        'IPHash' => true,
    ];

    private static $default_sort = '"Created" DESC';

    private static $field_labels = [
        'Code' => 'Buchungsnummer',
        'Name' => 'Name',
        'Email' => 'E-Mail',
        'Note' => 'Notiz',
        'Source' => 'Quelle',
        'Status' => 'Status',
        'SeatLabels' => 'Plätze',
        'SeatCount' => 'Anzahl Plätze',
        'Show' => 'Vorstellung',
    ];

    private static $summary_fields = [
        'Code' => 'Buchungsnummer',
        'Name' => 'Name',
        'SeatCount' => 'Plätze',
        'Status' => 'Status',
    ];

    /**
     * Plätze einer Vorstellung verbindlich belegen. Läuft in einer Transaktion:
     * Ist auch nur einer der Plätze inzwischen vergeben, wird nichts gebucht.
     *
     * @param array<int, string> $seatIDs
     * @param array{Name?: string, Email?: string, Note?: string, IPHash?: string} $fields
     * @throws SeatsTakenException mit den inzwischen vergebenen Plätzen
     * @throws \InvalidArgumentException bei unbekannten Plätzen
     */
    public static function place(TicketShow $show, array $seatIDs, array $fields, string $source, ?Member $createdBy = null): self
    {
        $seatIDs = array_values(array_unique(array_map('strval', $seatIDs)));
        if (!$seatIDs) {
            throw new \InvalidArgumentException('Bitte wähle mindestens einen Platz.');
        }
        $seats = $show->hasSeatingPlan() ? SeatingPlanContent::seats($show->SeatingPlan()) : [];
        foreach ($seatIDs as $seatID) {
            if (!isset($seats[$seatID])) {
                throw new \InvalidArgumentException('Mindestens einer der Plätze existiert nicht (mehr). Bitte lade die Seite neu.');
            }
        }

        // Schneller Vorabcheck mit verständlicher Antwort; die Garantie gibt der eindeutige Index
        $taken = array_values(array_intersect($seatIDs, $show->takenSeatIDs()));
        if ($taken) {
            throw new SeatsTakenException($taken);
        }

        $labels = array_map(fn (string $id) => $seats[$id]['display'], $seatIDs);
        $priceGroups = self::priceGroupsFor($show, $seatIDs, $seats);
        $connection = DB::get_conn();
        $connection->transactionStart();
        try {
            $booking = self::create(array_merge($fields, [
                'ShowID' => $show->ID,
                'Source' => $source,
                'Status' => self::STATUS_CONFIRMED,
                'Code' => self::generateCode(),
                'Token' => bin2hex(random_bytes(24)),
                'SeatLabels' => implode("\n", $labels),
                'SeatCount' => count($seatIDs),
                'CreatedByID' => $createdBy?->ID ?? 0,
                'PriceGroups' => $priceGroups ? json_encode($priceGroups, JSON_UNESCAPED_UNICODE) : null,
                'TotalPrice' => $priceGroups ? self::totalOf($priceGroups) ?? 0 : 0,
            ]));
            $booking->write();
            foreach ($seatIDs as $seatID) {
                TicketBookingSeat::create([
                    'BookingID' => $booking->ID,
                    'ShowID' => $show->ID,
                    'SeatID' => $seatID,
                    'SeatLabel' => $seats[$seatID]['display'],
                ])->write();
            }
            $connection->transactionEnd();
            return $booking;
        } catch (\Throwable $e) {
            $connection->transactionRollback();
            // Wahrscheinlich hat jemand anders gerade dieselben Plätze gebucht
            $taken = array_values(array_intersect($seatIDs, $show->takenSeatIDs()));
            if ($taken) {
                throw new SeatsTakenException($taken);
            }
            throw $e;
        }
    }

    /**
     * Plätze nach Preisklasse gruppiert (Reihenfolge der Klassen, Plätze ohne Klasse
     * zuletzt), je Gruppe {Title, Color, Price, Seats: [Beschriftung]}. Null, wenn das
     * Event keine Preisklassen hat.
     *
     * @param array<int, string> $seatIDs
     * @param array<string, array> $seats SeatingPlanContent::seats()
     */
    public static function priceGroupsFor(TicketShow $show, array $seatIDs, array $seats): ?array
    {
        $event = $show->Event();
        if (!$event || !$event->exists() || !$event->TicketPriceClasses()->exists()) {
            return null;
        }
        $seatClasses = TicketPriceClass::seatMap((int) $show->SeatingPlanID);
        $groups = [];
        foreach ($event->TicketPriceClasses() as $class) {
            $groups[(int) $class->ID] = [
                'Title' => $class->Title,
                'Color' => $class->toApi()['Color'],
                'Price' => $class->priceOrNull(),
                'Seats' => [],
            ];
        }
        $groups[0] = ['Title' => null, 'Color' => null, 'Price' => null, 'Seats' => []];
        foreach ($seatIDs as $seatID) {
            $classID = $seatClasses[$seatID] ?? 0;
            $groups[isset($groups[$classID]) ? $classID : 0]['Seats'][] = $seats[$seatID]['display'] ?? $seatID;
        }
        $zero = $groups[0];
        unset($groups[0]);
        $groups[] = $zero;
        return array_values(array_filter($groups, fn (array $group) => $group['Seats']));
    }

    /** Summe aller Gruppen mit Preis; null, wenn keine einen Preis hat */
    public static function totalOf(array $groups): ?float
    {
        $total = null;
        foreach ($groups as $group) {
            if (($group['Price'] ?? null) !== null) {
                $total = ($total ?? 0) + $group['Price'] * count($group['Seats']);
            }
        }
        return $total === null ? null : round($total, 2);
    }

    /** Gespeicherte Preisgruppen, mit zusammengefassten Plätzen ("Platz 5–6") für die Anzeige */
    public function priceGroupsForApi(): ?array
    {
        $groups = $this->PriceGroups ? json_decode($this->PriceGroups, true) : null;
        if (!is_array($groups) || !$groups) {
            return null;
        }
        return array_map(fn (array $group) => $group + [
            'SeatGroups' => self::groupSeatLabels($group['Seats'] ?? []),
            'Count' => count($group['Seats'] ?? []),
        ], $groups);
    }

    /** Gesamtpreis oder null, wenn keine Preisklasse der Buchung einen Preis hat */
    public function totalPriceOrNull(): ?float
    {
        $groups = $this->PriceGroups ? json_decode($this->PriceGroups, true) : null;
        return is_array($groups) ? self::totalOf($groups) : null;
    }

    /** Buchung stornieren: die Plätze werden sofort wieder frei */
    public function cancel(): void
    {
        if ($this->Status === self::STATUS_CANCELLED) {
            return;
        }
        foreach ($this->Seats() as $seat) {
            $seat->delete();
        }
        $this->Status = self::STATUS_CANCELLED;
        $this->CancelledAt = date('Y-m-d H:i:s');
        $this->write();
    }

    public function isCancelled(): bool
    {
        return $this->Status === self::STATUS_CANCELLED;
    }

    /** @return array<int, string> */
    public function seatLabelList(): array
    {
        return array_values(array_filter(explode("\n", (string) $this->SeatLabels)));
    }

    /**
     * Plätze zum Anzeigen zusammengefasst: aufeinanderfolgende Nummern derselben Reihe
     * werden zu einem Bereich ("Reihe 2, Platz 5–6"). Nur reine Zahlen am Ende werden
     * zusammengezogen; Lücken trennen ("Platz 5–6" und "Platz 8" bleiben zwei Einträge).
     *
     * @param array<int, string>|null $labels Standard: die Plätze dieser Buchung
     * @return array<int, string>
     */
    public function groupedSeatLabels(?array $labels = null): array
    {
        return self::groupSeatLabels($labels ?? $this->seatLabelList());
    }

    /** @see self::groupedSeatLabels() — gleiche Logik in utils/seatLabels.js */
    public static function groupSeatLabels(array $labels): array
    {
        $groups = [];
        foreach ($labels as $label) {
            $label = (string) $label;
            if (preg_match('/^(.*\D)(\d+)$/u', $label, $m) || preg_match('/^()(\d+)$/', $label, $m)) {
                $key = 'n:' . $m[1];
                $groups[$key] ??= ['prefix' => $m[1], 'numbers' => []];
                $groups[$key]['numbers'][] = (int) $m[2];
            } else {
                $groups['t:' . $label] = ['text' => $label];
            }
        }
        $result = [];
        foreach ($groups as $group) {
            if (isset($group['text'])) {
                $result[] = $group['text'];
                continue;
            }
            $numbers = array_values(array_unique($group['numbers']));
            sort($numbers);
            $start = $previous = null;
            foreach ([...$numbers, null] as $number) {
                if ($number !== null && $previous !== null && $number === $previous + 1) {
                    $previous = $number;
                    continue;
                }
                if ($start !== null) {
                    $result[] = $group['prefix'] . ($start === $previous ? $start : $start . '–' . $previous);
                }
                $start = $previous = $number;
            }
        }
        return $result;
    }

    /** Öffentlicher Link zum Ticket (für E-Mail und Verwaltung) */
    public function ticketURL(): string
    {
        return Director::absoluteURL('/app/tickets/' . $this->Token);
    }

    /** Für die Ticket-Seite (öffentlich über den Token) — ohne interne Notiz */
    public function toPublicApi(): array
    {
        $show = $this->Show();
        $event = $show->Event();
        $org = $event->exists() ? $event->Organization() : null;
        return [
            'Code' => $this->Code,
            'Name' => $this->Name,
            'Status' => $this->Status,
            'Seats' => $this->seatLabelList(),
            'SeatGroups' => $this->groupedSeatLabels(),
            'SeatIDs' => array_values(array_map('strval', $this->Seats()->column('SeatID'))),
            'SeatCount' => (int) $this->SeatCount,
            'PriceGroups' => $this->priceGroupsForApi(),
            'TotalPrice' => $this->totalPriceOrNull(),
            'CanCancel' => !$this->isCancelled() && !$show->isPast(),
            'Show' => $show->exists() ? $show->toApi() : null,
            'Event' => $event->exists() ? [
                'Title' => $event->Title,
                'URLSegment' => $event->URLSegment,
                'Location' => $event->Location ?: null,
                'Street' => $event->Street ?: null,
                'PostalCode' => $event->PostalCode ?: null,
                'City' => $event->City ?: null,
                'ImageURL' => $event->RenderImage(800),
                'OrganizationTitle' => $org && $org->exists() ? $org->Title : null,
                'OrganizationLogoURL' => $org && $org->exists() ? $org->RenderLogo(80) : null,
            ] : null,
        ];
    }

    /** Für die Buchungsverwaltung */
    public function toAdminApi(): array
    {
        $creator = $this->CreatedBy();
        return [
            'ID' => (int) $this->ID,
            'Code' => $this->Code,
            'Name' => $this->Name ?: null,
            'Email' => $this->Email ?: null,
            'Note' => $this->Note ?: null,
            'Source' => $this->Source,
            'Status' => $this->Status,
            'Seats' => $this->seatLabelList(),
            'SeatGroups' => $this->groupedSeatLabels(),
            'SeatIDs' => array_values(array_map('strval', $this->Seats()->column('SeatID'))),
            'SeatCount' => (int) $this->SeatCount,
            'PriceGroups' => $this->priceGroupsForApi(),
            'TotalPrice' => $this->totalPriceOrNull(),
            'Created' => $this->Created ? date('c', strtotime($this->Created)) : null,
            'CancelledAt' => $this->CancelledAt ? date('c', strtotime($this->CancelledAt)) : null,
            'EmailSentAt' => $this->EmailSentAt ? date('c', strtotime($this->EmailSentAt)) : null,
            'CreatedByName' => $creator && $creator->exists() ? $creator->getDisplayName() : null,
            'TicketURL' => $this->ticketURL(),
        ];
    }

    /** Eindeutige Buchungsnummer "XXXX-XXXX" */
    private static function generateCode(): string
    {
        $alphabet = self::CODE_ALPHABET;
        do {
            $code = '';
            for ($i = 0; $i < 8; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
                if ($i === 3) {
                    $code .= '-';
                }
            }
        } while (self::get()->filter('Code', $code)->exists());
        return $code;
    }
}
