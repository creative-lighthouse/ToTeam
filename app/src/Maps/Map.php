<?php

namespace App\Maps;

use App\Teams\OrgEvent;
use App\Teams\OrgEventItemPlacement;
use App\Teams\Organization;
use SilverStripe\Assets\Image;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;
use SilverStripe\Security\Permission;
use SilverStripe\Security\PermissionProvider;
use App\Tickets\TicketShow;
use App\Text\TextPage;
use App\Text\TextPlanPages;
use SilverStripe\Security\Security;

/**
 * Class \App\Maps\Map
 *
 * @property ?string $Title
 * @property ?string $Type
 * @property ?string $BoardContent
 * @property int $BoardVersion
 * @property ?string $ShortText
 * @property ?string $CoordinatesUpperLeft
 * @property ?string $CoordinatesUpperRight
 * @property ?string $CoordinatesLowerLeft
 * @property ?string $CoordinatesLowerRight
 * @property bool $Active
 * @property int $ParentID
 * @property int $AuthorID
 * @property int $BackgroundImageID
 * @property int $EventID
 * @method \App\Teams\Organization Parent()
 * @method \SilverStripe\Security\Member Author()
 * @method \SilverStripe\Assets\Image BackgroundImage()
 * @method \App\Teams\OrgEvent Event()
 * @method \SilverStripe\ORM\DataList|\App\Maps\MapLayer[] MapLayers()
 * @method \SilverStripe\ORM\DataList|\App\Maps\BoardImage[] BoardImages()
 * @method \SilverStripe\ORM\DataList|\App\Tickets\TicketShow[] TicketShows()
 * @mixin \SilverStripe\Assets\AssetControlExtension
 * @mixin \SilverStripe\Assets\Shortcodes\FileLinkTracking
 * @mixin \SilverStripe\CMS\Model\SiteTreeLinkTracking
 * @mixin \SilverStripe\Versioned\RecursivePublishable
 * @mixin \SilverStripe\Versioned\VersionedStateExtension
 */
class Map extends DataObject implements PermissionProvider
{
    private static $db = [
        "Title" => "Varchar(255)",
        "Type" => "Varchar(20)",
        "BoardContent" => "Text",
        // Zählt bei jedem Speichern hoch: daran erkennen die Clients beim
        // Abgleich, ob sich seit ihrem Stand etwas geändert hat
        "BoardVersion" => "Int",
        "ShortText" => "Text",
        "CoordinatesUpperLeft" => "Varchar(100)",
        "CoordinatesUpperRight" => "Varchar(100)",
        "CoordinatesLowerLeft" => "Varchar(100)",
        "CoordinatesLowerRight" => "Varchar(100)",
        "Active" => "Boolean",
    ];

    private static $has_one = [
        "Parent" => Organization::class,
        "Author" => Member::class,
        // Nur noch Altdaten für SitePlanBoardMigration (wie die Coordinates*-Felder und MapLayers)
        "BackgroundImage" => Image::class,
        // Gesetzt bei Lageplänen eines Events (OrgEvent.SitePlans): sie erscheinen nicht
        // in der allgemeinen Übersicht, und wer das Event verwalten darf, darf sie bearbeiten
        "Event" => OrgEvent::class,
    ];

    private static $has_many = [
        "MapLayers" => MapLayer::class,
        // Bilder eines Whiteboards oder Sitzplans (Dateien im Bunny-Speicher der Organisation)
        "BoardImages" => BoardImage::class,
        // Vorstellungen, die auf diesem Sitzplan gebucht werden
        "TicketShows" => TicketShow::class . '.SeatingPlan',
        // Index der Raum-Flächen eines Boards (für Foto-Markierungen), MapPOI::syncBoardAreas()
        "BoardAreas" => MapPOI::class . '.Board',
    ];

    // Ebenen (und über sie die Marker und Räume) gehören zum Plan — früher blieben sie
    // beim Löschen verwaist zurück. Board-Bilder löschen dabei auch ihre Datei bei Bunny.
    // Events, die diesen Plan mitbenutzen (OrgEvent.Plans) — siehe Event-Kontext im Board
    private static $belongs_many_many = [
        "LinkedEvents" => OrgEvent::class . '.Plans',
    ];

    private static $cascade_deletes = [
        "MapLayers",
        "BoardImages",
        "BoardAreas",
    ];

    private static $defaults = [
        "Active" => true,
        // Neue Pläne sind Boards (Lagepläne sind darin aufgegangen)
        "Type" => "board",
        "BoardContent" => "[]",
    ];

    private static $field_labels = [
        "Title" => "Titel",
        "Type" => "Typ",
        "BoardContent" => "Board-Inhalt",
        "ShortText" => "Kurztext",
        "CoordinatesUpperLeft" => "Koordinaten obere linke Ecke",
        "CoordinatesLowerRight" => "Koordinaten untere rechte Ecke",
        "CoordinatesUpperRight" => "Koordinaten obere rechte Ecke",
        "CoordinatesLowerLeft" => "Koordinaten untere linke Ecke",
        "ReleaseDate" => "Veröffentlichungsdatum",
        "ExpiryDate" => "Ablaufdatum",
        "Author" => "Autor",
        "Active" => "Aktiv",
        "BackgroundImage" => "Hintergrundbild",
        "Parent" => "Organisation",
        "Event" => "Event",
    ];

    private static $summary_fields = [
        "Title" => "Titel",
        "Active.Nice" => "Aktiv",
    ];

    /**
     * Typen: Board (auch Lagepläne) und Sitzplan. Alte Lagepläne hatten 'map' (oder
     * keinen Typ) — sie wandelt SitePlanBoardMigration in Boards um.
     */
    public const TYPE_BOARD = 'board';
    public const TYPE_SEATING = 'seating';

    private static $table_name = 'Map';
    private static $singular_name = "Plan";
    private static $plural_name = "Pläne";

    public function getCMSFields()
    {
        $fields = parent::getCMSFields();
        return $fields;
    }

    public function isBoard(): bool
    {
        return $this->Type === self::TYPE_BOARD;
    }

    /** Sitzplan eines Events (Sitze, Tische, Wände) — Grundlage der Ticketbuchung */
    public function isSeating(): bool
    {
        return $this->Type === self::TYPE_SEATING;
    }

    public function getLink()
    {
        $page = $this->textPage();
        return $page ? '/app/notes/' . $page->Hash : null;
    }

    /**
     * Send push notification for new notices
     */
    public function onAfterWrite()
    {
        parent::onAfterWrite();

        // Only send notification for newly created notices
        $changedFields = $this->getChangedFields(false, 1);
        $isNew = isset($changedFields['ID']) && empty($changedFields['ID']['before']);

        // Jeder Plan ist eine Seite im Notizen-Totem (TextPlanPages)
        if (!TextPlanPages::$suspended) {
            if ($isNew) {
                TextPlanPages::ensure($this, Security::getCurrentUser());
            } elseif (isset($changedFields['Title'])) {
                TextPlanPages::syncTitleFromMap($this);
            }
        }
    }

    /** Die Seite im Notizen-Totem, über die der Plan erreichbar ist */
    public function textPage(): ?TextPage
    {
        return TextPlanPages::pageFor($this);
    }

    protected function onBeforeDelete()
    {
        parent::onBeforeDelete();
        // Direkt gelöscht (nicht über den Papierkorb des Notizen-Totems): Seite mitnehmen
        if (!TextPlanPages::$suspended && ($page = $this->textPage())) {
            TextPlanPages::$suspended = true;
            try {
                foreach (TextPage::get()->filter('ParentID', $page->ID) as $child) {
                    $child->ParentID = $page->ParentID;
                    $child->write();
                }
                $page->delete();
            } finally {
                TextPlanPages::$suspended = false;
            }
        }
        // Vorstellungen auf einem gelöschten Sitzplan bleiben samt Buchungen erhalten,
        // sind aber nicht mehr buchbar, bis ihnen ein anderer Sitzplan zugewiesen wird
        foreach ($this->TicketShows() as $show) {
            $show->SeatingPlanID = 0;
            $show->BookingOpen = false;
            $show->write();
        }
        foreach (OrgEventItemPlacement::get()->filter('MapID', $this->ID) as $placement) {
            $placement->MapID = 0;
            $placement->Coordinates = null;
            if (trim((string) $placement->Note) === '' && trim((string) $placement->MarkerText) === '') {
                $placement->delete();
            } else {
                $placement->write();
            }
        }
    }

    public function providePermissions()
    {
        return [
            'CREATE_MAPS' => [
                'name' => 'Lagepläne erstellen',
                'category' => 'Lagepläne',
                'help' => 'Erlaubt das Erstellen, von Lageplänen'
            ],
            'EDIT_MAPS' => [
                'name' => 'Lagepläne bearbeiten',
                'category' => 'Lagepläne',
                'help' => 'Erlaubt das Bearbeiten von Lageplänen'
            ],
            'VIEW_MAPS' => [
                'name' => 'Lagepläne ansehen',
                'category' => 'Lagepläne',
                'help' => 'Erlaubt das Ansehen von Lageplänen'
            ],
            'DELETE_MAPS' => [
                'name' => 'Lagepläne löschen',
                'category' => 'Lagepläne',
                'help' => 'Erlaubt das Löschen von Lageplänen'
            ],
        ];
    }

    public function canCreate($member = null, $context = [])
    {
        return Permission::checkMember($member, 'CREATE_MAPS');
    }

    public function canEdit($member = null, $context = [])
    {
        return Permission::checkMember($member, 'EDIT_MAPS');
    }

    public function canView($member = null, $context = [])
    {
        return Permission::checkMember($member, 'VIEW_MAPS');
    }

    public function canDelete($member = null, $context = [])
    {
        return Permission::checkMember($member, 'DELETE_MAPS');
    }
}
