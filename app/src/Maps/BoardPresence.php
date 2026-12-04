<?php

namespace App\Maps;

use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\Member;

/**
 * Wer gerade an einem Whiteboard arbeitet, samt Zeigerposition.
 *
 * Ohne WebSocket fragt jeder Client im Sekundentakt `maps/boardsync` ab und
 * frischt dabei seine eigene Zeile auf. Wer sich länger als ACTIVE_SECONDS
 * nicht gemeldet hat, gilt als weg; nach PRUNE_SECONDS wird die Zeile beim
 * nächsten Abgleich gelöscht. Es gibt deshalb bewusst keine Historie — das
 * hier ist flüchtiger Zustand, kein Inhalt.
 *
 * @property float $CursorX
 * @property float $CursorY
 * @property bool $HasCursor
 * @property string $LastSeen
 * @property int $MapID
 * @property int $MemberID
 * @method \App\Maps\Map Map()
 * @method \SilverStripe\Security\Member Member()
 */
class BoardPresence extends DataObject
{
    /** Sekunden, nach denen jemand als "nicht mehr am Board" gilt */
    public const ACTIVE_SECONDS = 20;

    /** Sekunden, nach denen die Zeile ganz verschwindet */
    public const PRUNE_SECONDS = 120;

    private static $table_name = 'BoardPresence';

    private static $singular_name = 'Board-Anwesenheit';

    private static $plural_name = 'Board-Anwesenheiten';

    private static $db = [
        // Zeigerposition in Weltkoordinaten des Boards
        'CursorX' => 'Decimal(12,2)',
        'CursorY' => 'Decimal(12,2)',
        'HasCursor' => 'Boolean',
        'LastSeen' => 'Datetime',
    ];

    private static $has_one = [
        'Map' => Map::class,
        'Member' => Member::class,
    ];

    private static $indexes = [
        'MapMember' => ['type' => 'unique', 'columns' => ['MapID', 'MemberID']],
        'LastSeen' => true,
    ];

    /** Zeile einer Person an einem Board — bei Bedarf neu angelegt. */
    public static function forBoard(int $mapID, int $memberID): self
    {
        $presence = self::get()->filter(['MapID' => $mapID, 'MemberID' => $memberID])->first();

        return $presence ?: self::create(['MapID' => $mapID, 'MemberID' => $memberID]);
    }

    /** Zeitpunkt, vor dem ein Eintrag als veraltet gilt. */
    public static function thresholdFor(int $seconds): string
    {
        return date('Y-m-d H:i:s', DBDatetime::now()->getTimestamp() - $seconds);
    }
}
