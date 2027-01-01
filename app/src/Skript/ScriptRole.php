<?php

namespace App\Skript;

use App\Text\TextContent;
use App\Text\TextPage;
use App\Text\Types\TimelineType;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\Security\Member;

/**
 * Class \App\Skript\ScriptRole
 *
 * Eine "Rolle" (Figur) innerhalb eines Skripts — einer Text-Seite vom Typ
 * `script` (`Page`). Lebt ausschließlich im Kontext ihres Skripts (nicht
 * organisationsweit wiederverwendbar, im Unterschied zu App\Teams\OrgRole,
 * das ein Berechtigungs-Bundle ist). Welche Absätze sie spricht, steht im
 * Inhalt der Seite (`roleIds` an den Blöcken). `Script` ist das alte Skript
 * vor der Umstellung aufs Notizen-Totem (nur noch für die Migration).
 *
 * @property ?string $Title
 * @property int $SortOrder
 * @property int $ScriptID
 * @property int $PageID
 * @method \App\Skript\Script Script()
 * @method \App\Text\TextPage Page()
 * @method \SilverStripe\ORM\DataList|\App\Skript\ScriptRoleAssignment[] Assignments()
 * @mixin \SilverStripe\Assets\AssetControlExtension
 * @mixin \SilverStripe\Assets\Shortcodes\FileLinkTracking
 * @mixin \SilverStripe\CMS\Model\SiteTreeLinkTracking
 * @mixin \SilverStripe\Versioned\RecursivePublishable
 * @mixin \SilverStripe\Versioned\VersionedStateExtension
 */
class ScriptRole extends DataObject
{
    private static $db = [
        "Title"       => "Varchar(255)",
        "Description" => "Text",
        "SortOrder"   => "Int",
    ];

    private static $has_one = [
        "Page"   => TextPage::class,
        // Vor der Umstellung aufs Notizen-Totem (MigrateScriptsToTextTask)
        "Script" => Script::class,
    ];

    private static $has_many = [
        // Rollenzuteilungen pro Event und Tag (siehe ScriptRoleAssignment)
        "Assignments" => ScriptRoleAssignment::class . '.Role',
    ];

    // Früher gab es hier eine feste Liste "Members" (wer die Rolle spielt). Besetzt
    // wird jetzt nur noch über die Rollenverteilung der Events (Assignments); die
    // alte Tabelle ScriptRole_Members bleibt in der Datenbank, wird aber nicht mehr genutzt.

    private static $cascade_deletes = [
        "Assignments",
    ];

    private static $default_sort = "SortOrder ASC";

    private static $field_labels = [
        "Title"       => "Titel",
        "Description" => "Beschreibung",
        "Script"      => "Skript",
    ];

    private static $summary_fields = [
        "Title" => "Titel",
    ];

    private static $table_name = 'ScriptRole';
    private static $singular_name = "Skript-Rolle";
    private static $plural_name = "Skript-Rollen";

    /**
     * Beim Löschen: Verweise in den Absätzen des Skripts und Foto-Markierungen
     * mitnehmen, sonst bleiben verwaiste IDs bzw. Join-Zeilen zurück.
     */
    protected function onBeforeDelete()
    {
        parent::onBeforeDelete();
        DB::prepared_query('DELETE FROM "Photo_Characters" WHERE "ScriptRoleID" = ?', [$this->ID]);
        DB::prepared_query('DELETE FROM "ScriptParagraph_Roles" WHERE "ScriptRoleID" = ?', [$this->ID]);
        $page = $this->PageID ? TextPage::get()->byID($this->PageID) : null;
        if ($page && $page->Content) {
            $doc = TextContent::withoutRole($page->contentDoc(), (int) $this->ID);
            $content = TextContent::encode($doc);
            if ($content !== $page->Content) {
                // Direkt in die Tabelle: keine neue Version/Konfliktnummer nur dafür
                DB::prepared_query('UPDATE "TextPage" SET "Content" = ? WHERE "ID" = ?', [$content, $page->ID]);
            }
        }
    }

    /**
     * Zeitabläufe, die an diesem Skript hängen, kennen die Rolle als Charakter
     * ({@see TimelineType::syncForScript()}) — neue erscheinen dort, umbenannte
     * heißen mit.
     */
    protected function onAfterWrite()
    {
        parent::onAfterWrite();
        TimelineType::syncForScript((int) $this->PageID);
    }

    protected function onAfterDelete()
    {
        parent::onAfterDelete();
        TimelineType::syncForScript((int) $this->PageID);
    }

    private static function formatMember(Member $member): array
    {
        return [
            'ID'     => (int) $member->ID,
            'Name'   => $member->getDisplayName(),
            'Avatar' => $member->RenderProfileImage(),
        ];
    }

    /**
     * Rolle mit ihrer Besetzung. Besetzt wird nur über die Rollenverteilung der
     * Events (ScriptRoleAssignment, pro Tag): `EventCasting` gruppiert sie nach Event,
     * `MemberIDs`/`Members` sind alle, die heute oder später besetzt sind — danach
     * richten sich Fokus- und Lernmodus ("deine Rollen").
     */
    public function toApi(): array
    {
        $today = date('Y-m-d');
        $events = [];
        $current = [];
        foreach ($this->Assignments()->sort(['Date' => 'ASC', 'TimeStart' => 'ASC']) as $assignment) {
            $event = $assignment->Event();
            $member = $assignment->Member();
            if (!$event || !$event->exists() || !$member || !$member->exists()) {
                continue;
            }
            if (!isset($events[$event->ID])) {
                $events[$event->ID] = [
                    'EventID'    => $event->ID,
                    'Title'      => $event->Title,
                    'URLSegment' => $event->URLSegment,
                    'IsPast'     => true,
                    'Days'       => [],
                ];
            }
            $day = $assignment->toApi();
            unset($day['RoleID']);
            $events[$event->ID]['Days'][] = $day;
            if ($assignment->Date >= $today) {
                $events[$event->ID]['IsPast'] = false;
                $current[$member->ID] = self::formatMember($member);
            }
        }

        // Laufende/kommende Events zuerst (nach erstem Tag), vergangene danach (jüngstes zuerst)
        $events = array_values($events);
        usort($events, fn ($a, $b) => ($a['IsPast'] <=> $b['IsPast'])
            ?: ($a['IsPast']
                ? strcmp($b['Days'][0]['Date'], $a['Days'][0]['Date'])
                : strcmp($a['Days'][0]['Date'], $b['Days'][0]['Date'])));

        $current = array_values($current);
        usort($current, fn ($a, $b) => strnatcasecmp($a['Name'], $b['Name']));

        return [
            'ID'           => (int) $this->ID,
            'Title'        => $this->Title,
            'Description'  => $this->Description,
            'MemberIDs'    => array_column($current, 'ID'),
            'Members'      => $current,
            'EventCasting' => $events,
        ];
    }
}
