<?php

namespace App\Text;

use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;

/**
 * Anwesenheit einer Person in einem Protokoll (Text-Seite vom Typ `protocol`).
 *
 * Bewusst NICHT live mit dem Kalender verknüpft: "Aus Zusagen übernehmen"
 * schreibt den Stand der Zusagen des Termins einmalig hierher (`RsvpType` merkt,
 * was damals zugesagt war), danach ändert sich die Liste nur noch von Hand
 * (`Present`) — auch wenn sich im Kalender später etwas ändert.
 *
 * @property bool $Present
 * @property ?string $RsvpType
 * @property int $PageID
 * @property int $MemberID
 * @method TextPage Page()
 * @method Member Member()
 */
class TextProtocolAttendee extends DataObject
{
    private static $table_name = 'TextProtocolAttendee';
    private static $singular_name = 'Anwesenheit';
    private static $plural_name = 'Anwesenheiten';

    private static $db = [
        'Present'  => 'Boolean',
        // Accept / Maybe / Decline beim Übernehmen, leer = keine Antwort oder von Hand hinzugefügt
        'RsvpType' => 'Varchar(16)',
    ];

    private static $has_one = [
        'Page'   => TextPage::class,
        'Member' => Member::class,
    ];

    private static $indexes = [
        'PageMember' => ['type' => 'unique', 'columns' => ['PageID', 'MemberID']],
    ];

    public function toApi(): ?array
    {
        $member = $this->Member();
        if (!$member || !$member->exists()) {
            return null;
        }
        return [
            'MemberID' => (int) $member->ID,
            'Name'     => $member->getDisplayName(),
            'Avatar'   => $member->RenderProfileImage(),
            'IsGuest'  => (bool) $member->IsGuest,
            'Present'  => (bool) $this->Present,
            'RsvpType' => $this->RsvpType ?: null,
        ];
    }
}
