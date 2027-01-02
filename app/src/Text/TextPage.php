<?php

namespace App\Text;

use App\Calendar\Appointment;
use App\Skript\ScriptRole;
use App\Teams\OrgEvent;
use App\Teams\Organization;
use App\Teams\OrgRole;
use App\Text\Types\DocumentType;
use App\Text\Types\ScriptType;
use App\Text\Types\SheetType;
use App\Text\Types\TimelineType;
use App\Text\Types\NotebookType;
use App\Text\Types\BoardType;
use App\Text\Types\SeatingType;
use App\Maps\Map;
use App\Text\Types\TextPageType;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DataList;
use SilverStripe\ORM\DB;
use SilverStripe\Core\Validation\ValidationResult;
use SilverStripe\Security\Member;

/**
 * Eine Seite im Notizen-Totem (Wissensdatenbank pro Organisation). Seiten bilden
 * einen Baum über `Parent` (Reihenfolge je Ebene: `SortOrder`). Was eine Seite
 * ist, sagt `Type` ({@see self::$page_types}): ein freies Dokument, ein Skript
 * (mit Rollen, Besetzung pro Event) oder ein Protokoll.
 *
 * `Content` ist ein TipTap/ProseMirror-Dokument als JSON (bereinigt durch
 * {@see TextContent::sanitize()}), `PlainText` der daraus gewonnene reine Text
 * für die Volltextsuche. `Version` zählt bei jeder Änderung von Titel oder
 * Inhalt hoch — wer mit einer älteren Version speichert, bekommt eine
 * Konfliktwarnung. Gelöschte Seiten landen im Papierkorb (`DeletedAt`); eine
 * Seite und ihre mitgelöschten Unterseiten teilen sich `TrashRoot`.
 *
 * @property string $Title
 * @property ?string $Icon
 * @property string $Type
 * @property string $Hash
 * @property ?string $Content
 * @property ?string $PlainText
 * @property int $SortOrder
 * @property int $Version
 * @property ?string $DeletedAt
 * @property int $OrganizationID
 * @property int $ParentID
 * @property int $CreatedByID
 * @property int $LastEditedByID
 * @property int $DeletedByID
 * @property int $TrashRootID
 * @property ?string $ProtocolDate
 * @property ?string $ProtocolSyncedAt
 * @property ?string $YjsState
 * @property ?string $LockStart
 * @property ?string $LockEnd
 * @property int $LockedByID
 * @property int $AppointmentID
 * @property int $MapID
 * @property int $TimelineScriptID
 * @property ?string $ClosedAt
 * @property int $ClosedByID
 * @method Map Map()
 * @method TextPage TimelineScript()
 * @method Member ClosedBy()
 * @method Appointment Appointment()
 * @method DataList|TextProtocolAttendee[] ProtocolAttendees()
 * @method Organization Organization()
 * @method TextPage Parent()
 * @method Member CreatedBy()
 * @method Member LastEditedBy()
 * @method Member DeletedBy()
 * @method Member LockedBy()
 * @method DataList|TextComment[] Comments()
 * @method TextPage TrashRoot()
 * @method DataList|TextPage[] Children()
 * @method DataList|TextPageVersion[] Versions()
 * @method DataList|TextPageActivity[] Activities()
 * @method DataList|ScriptRole[] ScriptRoles()
 * @method \SilverStripe\ORM\ManyManyList|OrgRole[] VisibleForRoles()
 * @method \SilverStripe\ORM\ManyManyList|OrgEvent[] Events()
 */
class TextPage extends DataObject
{
    /** Tage im Papierkorb, bis eine Seite endgültig gelöscht wird */
    public const TRASH_DAYS = 30;

    /** Neue Version statt Überschreiben der letzten, wenn diese älter ist (Sekunden) */
    public const VERSION_INTERVAL = 600;

    /** Seitentypen: key => Klasse ({@see TextPageType}) */
    private static array $page_types = [
        'document' => DocumentType::class,
        'script'   => ScriptType::class,
        'sheet'    => SheetType::class,
        'timeline' => TimelineType::class,
        'notebook' => NotebookType::class,
        // Pläne: Inhalt in einer Map (TextPlanPages)
        'board'    => BoardType::class,
        'seating'  => SeatingType::class,
    ];

    private static $table_name = 'TextPage';
    private static $singular_name = 'Seite';
    private static $plural_name = 'Seiten';

    private static $db = [
        'Title'     => 'Varchar(255)',
        'Icon'      => 'Varchar(64)',
        'Type'      => 'Varchar(32)',
        'Hash'      => 'Varchar(64)',
        'Content'   => 'Text',
        'PlainText' => 'Text',
        'SortOrder' => 'Int',
        'Version'   => 'Int',
        'DeletedAt' => 'Datetime',
        // Protokoll: Datum der Sitzung und wann zuletzt "Aus Zusagen übernehmen" lief
        'ProtocolDate'     => 'Date',
        'ProtocolSyncedAt' => 'Datetime',
        // Echtzeit-Bearbeitung: Yjs-Stand (base64), gepflegt von Hocuspocus (TextCollab)
        'YjsState'         => 'Text',
        // Sperre: ab LockStart nicht mehr bearbeitbar, bis LockEnd (leer = bis jemand
        // entsperrt). Ohne LockStart keine Sperre. Siehe isLocked()/lockApi().
        'LockStart'        => 'Datetime',
        'LockEnd'          => 'Datetime',
        // Notizbuch geschlossen (Archiv): nicht mehr im Baum, nur im Archiv
        'ClosedAt'         => 'Datetime',
    ];

    private static $has_one = [
        'Organization' => Organization::class,
        'Parent'       => TextPage::class,
        'CreatedBy'    => Member::class,
        'LastEditedBy' => Member::class,
        'DeletedBy'    => Member::class,
        // Wer die Sperre zuletzt gesetzt hat
        'LockedBy'     => Member::class,
        'TrashRoot'    => TextPage::class,
        // Protokoll: der Termin, zu dem es gehört (ein Termin kann mehrere Protokolle haben)
        'Appointment'  => Appointment::class,
        // Plan-Seiten (Lageplan, Board, Sitzplan): der Plan selbst (TextPlanPages)
        'Map'          => Map::class,
        // Zeitablauf: das Skript, dessen Rollen seine Charaktere sind (TimelineType)
        'TimelineScript' => TextPage::class,
        'ClosedBy'     => Member::class,
    ];

    private static $has_many = [
        'Children'    => TextPage::class . '.Parent',
        'Versions'    => TextPageVersion::class,
        // Verlauf neben den Versionen (Sperren, Termin, Sichtbarkeit …)
        'Activities'  => TextPageActivity::class . '.Page',
        'ScriptRoles' => ScriptRole::class . '.Page',
        'ProtocolAttendees' => TextProtocolAttendee::class . '.Page',
        // Kommentare an Textstellen (samt Antworten, die hängen über Parent am Kommentar)
        'Comments'    => TextComment::class . '.Page',
    ];

    private static $many_many = [
        // Leer = alle Mitglieder der Organisation (siehe TextAccess)
        'VisibleForRoles' => OrgRole::class,
        // Skripte (und andere Seiten), die zu einem Event gehören — siehe OrgEvent.TextPages
        'Events'          => OrgEvent::class,
    ];

    private static $defaults = [
        'Type'    => 'document',
        'Version' => 1,
    ];

    private static $default_sort = '"SortOrder" ASC, "ID" ASC';

    private static $indexes = [
        'Hash'       => ['type' => 'unique', 'columns' => ['Hash']],
        'OrgParent'  => ['type' => 'index', 'columns' => ['OrganizationID', 'ParentID', 'SortOrder']],
        'SearchText' => ['type' => 'fulltext', 'columns' => ['Title', 'PlainText']],
    ];

    private static $field_labels = [
        'Title'        => 'Titel',
        'Type'         => 'Seitentyp',
        'Organization' => 'Organisation',
        'Parent'       => 'Übergeordnete Seite',
    ];

    private static $summary_fields = [
        'Title' => 'Titel',
        'Type'  => 'Seitentyp',
    ];

    /** Beim Verschieben gesetzt: SortOrder nicht automatisch ans Ende setzen */
    public bool $keepSortOrder = false;

    // ── Typen ───────────────────────────────────────────────────────────

    /** @return array<string, TextPageType> */
    public static function pageTypes(): array
    {
        $types = [];
        foreach (self::config()->get('page_types') as $key => $class) {
            $types[$key] = new $class();
        }
        return $types;
    }

    /** Rechte-Gruppe eines Seitentyps (unbekannte Typen zählen als Dokument) */
    public static function groupForType(?string $key): string
    {
        static $groups = [];
        $key = (string) $key;
        return $groups[$key] ??= (self::typeFor($key)?->permissionGroup() ?? 'documents');
    }

    public static function typeFor(string $key): ?TextPageType
    {
        return self::pageTypes()[$key] ?? null;
    }

    public function pageType(): TextPageType
    {
        return self::typeFor((string) $this->Type) ?? new DocumentType();
    }

    public function isScript(): bool
    {
        return $this->Type === 'script';
    }

    // ── Abfragen ────────────────────────────────────────────────────────

    /** Seiten außerhalb des Papierkorbs */
    public static function live(): DataList
    {
        return self::get()->filter('DeletedAt', null);
    }

    public function isTrashed(): bool
    {
        return (bool) $this->DeletedAt;
    }

    // ── Sperre ──────────────────────────────────────────────────────────

    /**
     * Gesperrt = nicht bearbeitbar (Inhalt, Titel, Icon, Umwandeln, Papierkorb),
     * z.B. ein fertiges Drehbuch. Zeitgesteuert: die Sperre greift ab LockStart
     * und endet von selbst mit LockEnd. Kommentieren bleibt möglich.
     */
    public static function lockActive(?string $start, ?string $end, ?int $now = null): bool
    {
        $now ??= time();
        return $start !== null && $start !== ''
            && strtotime($start) <= $now
            && ($end === null || $end === '' || strtotime($end) > $now);
    }

    public function isLocked(?int $now = null): bool
    {
        return self::lockActive($this->LockStart, $this->LockEnd, $now);
    }

    /** Ob eine Sperre gilt oder noch kommt (eine abgelaufene zählt nicht) */
    public function hasLock(?int $now = null): bool
    {
        $now ??= time();
        return (bool) $this->LockStart && (!$this->LockEnd || strtotime($this->LockEnd) > $now);
    }

    /**
     * Sperre setzen (Zeitstempel) oder mit null aufheben — direkt in der Datenbank,
     * damit "Zuletzt bearbeitet" (LastEdited) nicht auf den Zeitpunkt des Sperrens springt.
     */
    public function setLock(?int $start, ?int $end, int $byID): void
    {
        $this->LockStart = $start !== null ? date('Y-m-d H:i:s', $start) : null;
        $this->LockEnd = $start !== null && $end !== null ? date('Y-m-d H:i:s', $end) : null;
        $this->LockedByID = $start !== null ? $byID : (int) $this->LockedByID;
        DB::prepared_query(
            'UPDATE "TextPage" SET "LockStart" = ?, "LockEnd" = ?, "LockedByID" = ? WHERE "ID" = ?',
            [$this->LockStart, $this->LockEnd, (int) $this->LockedByID, (int) $this->ID]
        );
    }

    /** Für die Seiten-API: null ohne (gültige) Sperre */
    public function lockApi(TextAccess $access): ?array
    {
        if (!$this->hasLock()) {
            return null;
        }
        $by = $this->LockedBy();
        return [
            'Active'    => $this->isLocked(),
            'Start'     => date('c', strtotime($this->LockStart)),
            'End'       => $this->LockEnd ? date('c', strtotime($this->LockEnd)) : null,
            'By'        => $by->exists() ? $by->getDisplayName() : null,
            'CanManage' => $access->canManageLock($this),
        ];
    }

    /** Vorfahren von der Wurzel bis zur Elternseite */
    public function ancestors(): array
    {
        $chain = [];
        $seen = [$this->ID => true];
        $parent = $this->ParentID ? self::get()->byID($this->ParentID) : null;
        while ($parent && !isset($seen[$parent->ID])) {
            $seen[$parent->ID] = true;
            array_unshift($chain, $parent);
            $parent = $parent->ParentID ? self::get()->byID($parent->ParentID) : null;
        }
        return $chain;
    }

    // ── Inhalt ──────────────────────────────────────────────────────────

    public function contentDoc(): array
    {
        return $this->pageType()->decodeContent($this->Content);
    }

    /**
     * Inhalt bereinigen und setzen (inkl. Suchtext) — Format und Allowlist
     * bestimmt der Seitentyp (TipTap-Dokument, Tabelle …).
     */
    public function setContentDoc(array|string|null $doc): void
    {
        $clean = $this->pageType()->sanitizeContent($this, $doc);
        $this->Content = TextContent::encode($clean);
        $this->refreshPlainText($clean);
    }

    public function refreshPlainText(?array $doc = null): void
    {
        $this->PlainText = $this->pageType()->plainText($this, $doc ?? $this->contentDoc());
    }

    // ── Schreiben ───────────────────────────────────────────────────────

    public function validate(): ValidationResult
    {
        $result = parent::validate();
        if (trim((string) $this->Title) === '') {
            $result->addError('Bitte einen Titel angeben');
        }
        if (!self::typeFor((string) $this->Type)) {
            $result->addError('Unbekannter Seitentyp');
        }
        if ($this->Type === 'notebook' && $this->ParentID) {
            $result->addError('Notizbücher stehen immer auf der obersten Ebene');
        }
        if ($this->ParentID) {
            $parent = self::get()->byID($this->ParentID);
            if (!$parent || (int) $parent->OrganizationID !== (int) $this->OrganizationID) {
                $result->addError('Die übergeordnete Seite gehört zu einer anderen Organisation');
            } elseif ($this->ID) {
                // Keine Zyklen: die neue Elternseite darf nicht unterhalb dieser Seite liegen
                $seen = [];
                for ($cur = $parent; $cur && !isset($seen[$cur->ID]); $cur = $cur->ParentID ? self::get()->byID($cur->ParentID) : null) {
                    if ((int) $cur->ID === (int) $this->ID) {
                        $result->addError('Eine Seite kann nicht unter sich selbst verschoben werden');
                        break;
                    }
                    $seen[$cur->ID] = true;
                }
            }
        }
        return $result;
    }

    protected function onBeforeWrite()
    {
        parent::onBeforeWrite();
        if (!$this->Hash) {
            $this->Hash = bin2hex(random_bytes(16));
        }
        if (!$this->Content) {
            $this->Content = TextContent::encode($this->pageType()->emptyContent());
        }
        if ($this->Icon === null || $this->Icon === '') {
            $this->Icon = $this->pageType()->defaultIcon();
        }
        if (!$this->isInDB() && !$this->keepSortOrder) {
            // Neue Seiten ans Ende ihrer Ebene
            $max = DB::prepared_query(
                'SELECT MAX("SortOrder") FROM "TextPage" WHERE "OrganizationID" = ? AND "ParentID" = ?',
                [(int) $this->OrganizationID, (int) $this->ParentID]
            )->value();
            $this->SortOrder = $max === null ? 0 : (int) $max + 1;
        }
    }

    protected function onAfterWrite()
    {
        parent::onAfterWrite();
        // Plan-Seiten: der Titel gehört Seite und Plan gemeinsam
        if ($this->MapID && $this->isChanged('Title')) {
            TextPlanPages::syncTitleToMap($this);
        }
        // Zeitablauf: Dateien, die nicht mehr vorkommen, ziehen ins Archiv um
        if ($this->Type === 'timeline' && $this->isChanged('Content')) {
            TextFileArchive::schedule($this);
        }
    }

    /**
     * Stand nach dem Speichern als Version festhalten. Innerhalb von
     * VERSION_INTERVAL überschreibt derselbe Autor seine letzte Version, statt
     * bei jedem Autosave eine neue anzulegen — so ist die letzte Version immer
     * der aktuelle Stand.
     */
    public function snapshot(?Member $author, bool $forceNew = false): TextPageVersion
    {
        $latest = $this->Versions()->sort('ID', 'DESC')->first();
        $reuse = !$forceNew && $latest
            && (int) $latest->AuthorID === (int) ($author?->ID ?? 0)
            && strtotime((string) $latest->Created) > time() - self::VERSION_INTERVAL;
        $version = $reuse ? $latest : TextPageVersion::create(['PageID' => $this->ID, 'AuthorID' => $author?->ID ?? 0]);
        $version->Title = $this->Title;
        $version->Content = $this->Content;
        $version->PageVersion = (int) $this->Version;
        $version->write();
        return $version;
    }

    /** dev/build: alte Skripte überführen (idempotent, siehe ScriptMigration) */
    public function requireDefaultRecords()
    {
        parent::requireDefaultRecords();
        // Zuerst: das Totem hieß "Texte" — gespeicherte Rechte-Codes und Schlüssel umbenennen
        $renamed = NotesRenameMigration::run();
        if ($renamed['roles'] || $renamed['members']) {
            DB::alteration_message(sprintf(
                'Notizen-Totem: Schlüssel in %d Rollen und %d Appbar-Einstellungen umbenannt',
                $renamed['roles'],
                $renamed['members']
            ), 'changed');
        }
        // Den Seitentyp "protocol" gibt es nicht mehr: Protokolle sind Dokumente mit Termin
        DB::query('UPDATE "TextPage" SET "Type" = \'document\' WHERE "Type" = \'protocol\'');
        $stats = ScriptMigration::run();
        if ($stats['scripts'] || $stats['permissions']) {
            DB::alteration_message(sprintf(
                'Notizen-Totem: %d Skripte überführt, %d Rollen-Rechte angepasst',
                $stats['scripts'],
                $stats['permissions']
            ), 'created');
        }
        $perm = TextPermissionMigration::run();
        if ($perm['roles']) {
            DB::alteration_message(sprintf('Notizen-Totem: %d Rollen auf Rechte je Seitentyp umgestellt', $perm['roles']), 'created');
        }
        if ($plans = TextPlanPages::migrateAll()) {
            DB::alteration_message(sprintf('Notizen-Totem: %d Pläne als Seiten übernommen', $plans), 'created');
        }
        // Lagepläne → Boards (nach den Seiten, damit auch deren Typ umgestellt wird)
        $boards = \App\Maps\SitePlanBoardMigration::run();
        if ($boards['plans'] || $boards['roles'] || $boards['layers']) {
            DB::alteration_message(sprintf(
                'Notizen-Totem: %d Lagepläne in Boards umgewandelt, %d Rollen-Rechte zusammengeführt, %d alte Ebenen entfernt',
                $boards['plans'],
                $boards['roles'],
                $boards['layers']
            ), 'created');
        }
    }

    /** Ist das Notizbuch geschlossen (im Archiv)? */
    public function isClosed(): bool
    {
        return (bool) $this->ClosedAt;
    }

    // ── Papierkorb ──────────────────────────────────────────────────────

    /** Seite samt Unterseiten (die noch nicht im Papierkorb sind) in den Papierkorb */
    public function moveToTrash(?Member $by): void
    {
        $now = date('Y-m-d H:i:s');
        foreach ($this->subtree(false) as $page) {
            $page->DeletedAt = $now;
            $page->DeletedByID = $by?->ID ?? 0;
            $page->TrashRootID = $this->ID;
            $page->write();
        }
    }

    /**
     * Aus dem Papierkorb holen (mit allem, was zusammen gelöscht wurde). Liegt die
     * Elternseite nicht mehr im Baum, kommt die Seite auf die oberste Ebene.
     */
    public function restoreFromTrash(): void
    {
        $parent = $this->ParentID ? self::get()->byID($this->ParentID) : null;
        if (!$parent || $parent->isTrashed()) {
            $this->ParentID = 0;
        }
        foreach (self::get()->filter('TrashRootID', $this->ID) as $page) {
            $page->DeletedAt = null;
            $page->DeletedByID = 0;
            $page->TrashRootID = 0;
            if ((int) $page->ID === (int) $this->ID) {
                $page->ParentID = $this->ParentID;
            }
            $page->write();
        }
    }

    /**
     * Seite und alle Unterseiten.
     * @return TextPage[]
     */
    public function subtree(bool $includeTrashed = true): array
    {
        $result = [];
        $queue = [$this];
        $seen = [];
        while ($queue) {
            $page = array_shift($queue);
            if (isset($seen[$page->ID])) {
                continue;
            }
            $seen[$page->ID] = true;
            if (!$includeTrashed && $page->isTrashed() && $page->ID !== $this->ID) {
                continue;
            }
            $result[] = $page;
            foreach (self::get()->filter('ParentID', $page->ID) as $child) {
                $queue[] = $child;
            }
        }
        return $result;
    }

    /** Endgültig löschen (samt Unterseiten) */
    public function purge(): void
    {
        foreach (array_reverse($this->subtree()) as $page) {
            $page->delete();
        }
    }

    /** Seiten, die länger als TRASH_DAYS im Papierkorb liegen, endgültig löschen */
    public static function purgeExpired(?int $orgID = null): int
    {
        $limit = date('Y-m-d H:i:s', time() - self::TRASH_DAYS * 86400);
        $roots = self::get()->filter(['DeletedAt:LessThan' => $limit])->where('"TrashRootID" = "TextPage"."ID"');
        if ($orgID) {
            $roots = $roots->filter('OrganizationID', $orgID);
        }
        $count = 0;
        foreach ($roots as $root) {
            $root->purge();
            $count++;
        }
        return $count;
    }

    protected function onBeforeDelete()
    {
        parent::onBeforeDelete();
        $this->pageType()->onPurge($this);
        foreach ($this->Activities() as $activity) {
            $activity->delete();
        }
        foreach ($this->Versions() as $version) {
            $version->delete();
        }
        foreach (TextImage::get()->filter('PageID', $this->ID) as $image) {
            $image->delete();
        }
        foreach (TextAudio::get()->filter('PageID', $this->ID) as $audio) {
            $audio->delete();
        }
        foreach ($this->ScriptRoles() as $role) {
            $role->delete();
        }
        foreach ($this->ProtocolAttendees() as $attendee) {
            $attendee->delete();
        }
        foreach (TextPageFavorite::get()->filter('PageID', $this->ID) as $favorite) {
            $favorite->delete();
        }
        // Antworten hängen an ihrem Kommentar und gehen mit ihm
        foreach ($this->Comments()->filter('ParentID', 0) as $comment) {
            $comment->delete();
        }
        $this->VisibleForRoles()->removeAll();
        $this->Events()->removeAll();
        // Unterseiten, die nicht mitgelöscht werden (sollte nicht vorkommen), rücken hoch
        foreach (self::get()->filter('ParentID', $this->ID) as $child) {
            $child->ParentID = $this->ParentID;
            $child->keepSortOrder = true;
            $child->write();
        }
    }

    // ── API ─────────────────────────────────────────────────────────────

    /** Kurzform für Baum, Suche, Links */
    public function toTreeApi(TextAccess $access): array
    {
        return [
            'ID'         => (int) $this->ID,
            'Hash'       => $this->Hash,
            'Title'      => $this->Title,
            'Icon'       => $this->Icon,
            'Type'       => $this->Type,
            'ParentID'   => (int) $this->ParentID,
            'SortOrder'  => (int) $this->SortOrder,
            'Restricted' => $access->isRestricted((int) $this->ID),
            'Locked'     => $this->isLocked(),
        ];
    }
}
