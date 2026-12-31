<?php

namespace App\Text;

use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;

/**
 * Verlaufseintrag einer Text-Seite für alles, was keine Inhaltsversion ist:
 * Sperren, Termin verknüpfen, Sichtbarkeit, Umwandeln, Verschieben usw. Steht in
 * der Versionsleiste zwischen den Versionen.
 *
 * `Detail` wird beim Eintragen als Text festgehalten (z. B. der Termin-Titel), damit
 * der Eintrag auch dann noch stimmt, wenn der Termin später umbenannt oder gelöscht wird.
 * Gleiche Aktionen derselben Person kurz hintereinander (z. B. Anwesenheit für
 * mehrere Leute ankreuzen) werden zu einem Eintrag zusammengefasst ({@see MERGE_ACTIONS}).
 *
 * @property string $Action
 * @property string $Detail
 * @property int $PageID
 * @property int $MemberID
 * @method TextPage Page()
 * @method Member Member()
 */
class TextPageActivity extends DataObject
{
    /** Aktion → Beschreibung (die Person steht davor) */
    public const LABELS = [
        'lock'             => 'hat die Seite gesperrt',
        'lock_scheduled'   => 'hat eine Sperre geplant',
        'lock_changed'     => 'hat die Sperre geändert',
        'unlock'           => 'hat die Sperre aufgehoben',
        'appointment_link' => 'hat einen Termin verknüpft',
        'appointment_unlink' => 'hat die Terminverknüpfung gelöst',
        'protocol_date'    => 'hat das Protokolldatum geändert',
        'attendance_sync'  => 'hat die Anwesenheit aus den Zusagen übernommen',
        'attendance'       => 'hat die Anwesenheit geändert',
        'event_link'       => 'hat ein Event verknüpft',
        'event_unlink'     => 'hat eine Event-Verknüpfung gelöst',
        'events'           => 'hat die Events geändert',
        'timeline_script_link'   => 'hat ein Skript zugeordnet',
        'timeline_script_unlink' => 'hat die Skript-Zuordnung gelöst',
        'visibility'       => 'hat die Sichtbarkeit geändert',
        'convert'          => 'hat die Seite umgewandelt',
        'move'             => 'hat die Seite verschoben',
        'trash'            => 'hat die Seite in den Papierkorb verschoben',
        'untrash'          => 'hat die Seite aus dem Papierkorb geholt',
        'restore_version'  => 'hat eine Version wiederhergestellt',
        'close'            => 'hat das Notizbuch geschlossen',
        'reopen'           => 'hat das Notizbuch wieder geöffnet',
    ];

    /** Diese Aktionen werden innerhalb von MERGE_SECONDS zusammengefasst (Details angehängt) */
    private const MERGE_ACTIONS = ['attendance'];
    private const MERGE_SECONDS = 600;

    private static $table_name = 'TextPageActivity';

    private static $db = [
        'Action' => 'Varchar(40)',
        'Detail' => 'Varchar(255)',
    ];

    private static $has_one = [
        'Page'   => TextPage::class,
        'Member' => Member::class,
    ];

    private static $indexes = [
        'PageCreated' => ['type' => 'index', 'columns' => ['PageID', 'Created']],
    ];

    private static $default_sort = 'ID DESC';

    /** Eintrag anlegen (oder an den letzten gleichen anhängen) */
    public static function log(TextPage $page, ?Member $member, string $action, string $detail = ''): void
    {
        if (!isset(self::LABELS[$action]) || !$page->ID) {
            return;
        }
        $memberID = (int) ($member?->ID ?? 0);
        if (in_array($action, self::MERGE_ACTIONS, true)) {
            $last = self::get()->filter('PageID', $page->ID)->first();
            if ($last && $last->Action === $action && (int) $last->MemberID === $memberID
                && strtotime((string) $last->LastEdited) > time() - self::MERGE_SECONDS) {
                $parts = array_filter(array_map('trim', explode(';', (string) $last->Detail)));
                $name = strstr($detail, ':', true);
                // Dieselbe Person erneut geändert: alten Stand ersetzen
                $parts = array_filter($parts, fn ($p) => $name === false || strstr($p, ':', true) !== $name);
                $parts[] = $detail;
                $last->Detail = self::clip(implode('; ', $parts));
                $last->write();
                return;
            }
        }
        self::create([
            'PageID'   => $page->ID,
            'MemberID' => $memberID,
            'Action'   => $action,
            'Detail'   => self::clip($detail),
        ])->write();
    }

    private static function clip(string $text): string
    {
        return mb_strlen($text) > 255 ? mb_substr($text, 0, 254) . '…' : $text;
    }

    public function toApi(): array
    {
        $member = $this->Member();
        return [
            'ID'      => (int) $this->ID,
            'Action'  => $this->Action,
            'Label'   => self::LABELS[$this->Action] ?? $this->Action,
            'Detail'  => $this->Detail ?: null,
            // Zusammengefasste Einträge: Zeitpunkt der letzten Änderung
            'Time'    => $this->LastEdited,
            'Member'  => $member && $member->exists() ? [
                'ID'     => (int) $member->ID,
                'Name'   => $member->getDisplayName(),
                'Avatar' => $member->RenderProfileImage(),
            ] : null,
        ];
    }
}
