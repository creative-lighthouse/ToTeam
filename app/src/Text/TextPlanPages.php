<?php

namespace App\Text;

use App\Maps\Map;
use App\Teams\OrgEvent;
use SilverStripe\ORM\DB;
use SilverStripe\Security\Member;

/**
 * Lagepläne, Boards und Sitzpläne leben als Seiten im Notizen-Totem
 * (Typen board/seating, {@see \App\Text\Types\PlanType}): jede Map
 * hat genau eine Seite (`TextPage.Map`). Die Seite ist für Titel, Ort im Baum,
 * Sichtbarkeit, Sperre und Papierkorb zuständig, die Map für den Inhalt.
 *
 * Wo eine Seite angelegt wird, die es noch nicht gibt (Plan über die Karten-API
 * oder die Event-Seite angelegt, oder ein alter Plan bei dev/build):
 *  - Pläne einer Organisation im Notizbuch "Pläne" (ältere Organisationen: Seite "Pläne"),
 *  - Pläne eines Events in das Notizbuch des Events (gibt es keins, wird eins
 *    mit dem Titel des Events angelegt).
 */
class TextPlanPages
{
    /** Map-Typ → Seitentyp (alte Lagepläne ohne Typ werden Boards, SitePlanBoardMigration) */
    public const PAGE_TYPES = [
        Map::TYPE_BOARD   => 'board',
        Map::TYPE_SEATING => 'seating',
    ];

    /** Titel der Sammelseite für Pläne ohne Event */
    public const CONTAINER_TITLE = 'Pläne';

    /** Solange gesetzt, legt Map::onAfterWrite() keine Seite an (die Seite entsteht gerade selbst) */
    public static bool $suspended = false;

    public static function pageTypeFor(Map $map): string
    {
        return self::PAGE_TYPES[$map->Type] ?? 'board';
    }

    public static function mapTypeFor(string $pageType): ?string
    {
        $flip = array_flip(self::PAGE_TYPES);
        return $flip[$pageType] ?? null;
    }

    public static function pageFor(Map $map): ?TextPage
    {
        return $map->ID ? TextPage::get()->filter('MapID', $map->ID)->first() : null;
    }

    /** Seite der Map — legt sie an, falls es noch keine gibt */
    public static function ensure(Map $map, ?Member $by = null): ?TextPage
    {
        if (!$map->ID || !$map->ParentID) {
            return null;
        }
        if ($page = self::pageFor($map)) {
            return $page;
        }
        $authorID = (int) ($by?->ID ?: $map->AuthorID);
        $event = $map->EventID ? $map->Event() : null;
        $parent = $event && $event->exists()
            ? self::notebookForEvent($event, $authorID)
            : self::container((int) $map->ParentID, $authorID);

        $page = TextPage::create([
            'OrganizationID' => $map->ParentID,
            'ParentID'       => $parent?->ID ?? 0,
            'Title'          => mb_substr(trim((string) $map->Title), 0, 255) ?: 'Plan',
            'Type'           => self::pageTypeFor($map),
            'MapID'          => $map->ID,
            'CreatedByID'    => $authorID,
            'LastEditedByID' => $authorID,
        ]);
        $page->write();
        // Erstellt- und Änderungsdatum vom Plan, damit alte Pläne nicht als "neu" gelten
        DB::prepared_query(
            'UPDATE "TextPage" SET "Created" = ?, "LastEdited" = ? WHERE "ID" = ?',
            [$map->Created, $map->LastEdited, $page->ID]
        );
        return $page;
    }

    /** Sammelseite "Pläne" der Organisation (auf oberster Ebene, wird bei Bedarf angelegt) */
    public static function container(int $orgID, int $authorID = 0): TextPage
    {
        // Ältere Sammelseiten sind Dokumente, neue Notizbücher (auf oberster Ebene stehen nur noch Notizbücher)
        $page = TextPage::live()->filter([
            'OrganizationID' => $orgID,
            'ParentID'       => 0,
            'Title'          => self::CONTAINER_TITLE,
            'Type'           => ['notebook', 'document'],
            'ClosedAt'       => null,
        ])->sort('Type', 'DESC')->first();
        if ($page) {
            return $page;
        }
        $page = TextPage::create([
            'OrganizationID' => $orgID,
            'ParentID'       => 0,
            'Title'          => self::CONTAINER_TITLE,
            'Type'           => 'notebook',
            'Icon'           => 'map',
            'CreatedByID'    => $authorID,
            'LastEditedByID' => $authorID,
        ]);
        $page->write();
        return $page;
    }

    /** Notizbuch eines Events (das älteste, falls es mehrere gibt) — wird bei Bedarf angelegt */
    public static function notebookForEvent(OrgEvent $event, int $authorID = 0): TextPage
    {
        $notebook = TextPage::live()
            ->filter(['OrganizationID' => $event->OrganizationID, 'Type' => 'notebook', 'Events.ID' => $event->ID])
            ->sort('Created', 'ASC')
            ->first();
        if ($notebook) {
            return $notebook;
        }
        $notebook = TextPage::create([
            'OrganizationID' => $event->OrganizationID,
            'ParentID'       => 0,
            'Title'          => mb_substr((string) $event->Title, 0, 255) ?: 'Event',
            'Type'           => 'notebook',
            'Icon'           => 'book-open',
            'CreatedByID'    => $authorID,
            'LastEditedByID' => $authorID,
        ]);
        $notebook->write();
        $notebook->Events()->add($event);
        $notebook->refreshPlainText();
        return $notebook;
    }

    /**
     * Event, zu dem ein neuer Plan an dieser Stelle gehört: das Event des
     * nächsten Notizbuchs darüber, wenn es genau eins hat.
     */
    public static function eventForParent(int $parentID): ?OrgEvent
    {
        $seen = [];
        for ($id = $parentID; $id && !isset($seen[$id]);) {
            $seen[$id] = true;
            $page = TextPage::get()->byID($id);
            if (!$page) {
                return null;
            }
            if ($page->Type === 'notebook') {
                $events = $page->Events();
                return $events->count() === 1 ? $events->first() : null;
            }
            $id = (int) $page->ParentID;
        }
        return null;
    }

    /** Titel der Map in die Seite übernehmen (ohne Version/Verlauf — der Titel gehört beiden) */
    public static function syncTitleFromMap(Map $map): void
    {
        $title = mb_substr(trim((string) $map->Title), 0, 255);
        if ($title === '') {
            return;
        }
        DB::prepared_query(
            'UPDATE "TextPage" SET "Title" = ? WHERE "MapID" = ? AND "Title" <> ?',
            [$title, $map->ID, $title]
        );
    }

    /** Titel der Seite in die Map übernehmen */
    public static function syncTitleToMap(TextPage $page): void
    {
        if (!$page->MapID) {
            return;
        }
        DB::prepared_query(
            'UPDATE "Map" SET "Title" = ? WHERE "ID" = ? AND ("Title" IS NULL OR "Title" <> ?)',
            [$page->Title, $page->MapID, $page->Title]
        );
    }

    /** Ob der Plan im Notizen-Totem im Papierkorb liegt (dann taucht er nirgends mehr auf) */
    public static function isTrashed(Map $map): bool
    {
        $page = self::pageFor($map);
        return $page !== null && $page->isTrashed();
    }

    /** dev/build: alle Pläne ohne Seite übernehmen. Anzahl neu angelegter Seiten */
    public static function migrateAll(): int
    {
        $linked = array_map('intval', TextPage::get()->filter('MapID:GreaterThan', 0)->column('MapID'));
        $maps = Map::get()->filter('ParentID:GreaterThan', 0)->sort('Created', 'ASC');
        if ($linked) {
            $maps = $maps->exclude('ID', $linked);
        }
        $count = 0;
        foreach ($maps as $map) {
            if (self::ensure($map)) {
                $count++;
            }
        }
        return $count;
    }
}
