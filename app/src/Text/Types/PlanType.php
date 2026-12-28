<?php

namespace App\Text\Types;

use App\Maps\Map;
use App\Text\TextAccess;
use App\Text\TextPage;
use App\Text\TextPlanPages;
use SilverStripe\Security\Member;

/**
 * Gemeinsame Basis der Plan-Seiten (Lageplan, Board, Sitzplan): der Inhalt
 * liegt nicht in der Seite, sondern in einer Map ({@see TextPlanPages}), die
 * ihre eigenen Editoren und Endpunkte (`api/v1/maps`) hat. Die Seite hat
 * deshalb keinen Text-Inhalt, keine Versionen und keine Kommentare.
 */
abstract class PlanType extends TextPageType
{
    /** Map::TYPE_* */
    abstract public function mapType(): string;

    public function emptyContent(): array
    {
        return [];
    }

    public function decodeContent(?string $json): array
    {
        return [];
    }

    public function sanitizeContent(TextPage $page, array|string|null $raw): array
    {
        return [];
    }

    public function plainText(TextPage $page, array $content): string
    {
        $map = $page->Map();
        return $map && $map->exists() ? (string) $map->ShortText : '';
    }

    public function apiData(TextPage $page, TextAccess $access): array
    {
        $map = $page->Map();
        $event = $map && $map->exists() && $map->EventID ? $map->Event() : null;
        return [
            'MapID' => $map && $map->exists() ? (int) $map->ID : null,
            'Event' => $event && $event->exists() ? NotebookType::formatEvent($event) : null,
        ];
    }

    /**
     * Neue Seite: die Map dazu anlegen. Unter einem Notizbuch mit genau einem
     * Event wird es ein Plan dieses Events (Objekte aus Ausleihen, Tickets).
     */
    public function afterCreate(TextPage $page, Member $member): void
    {
        if ($page->MapID) {
            return;
        }
        $event = TextPlanPages::eventForParent((int) $page->ParentID);
        TextPlanPages::$suspended = true;
        try {
            $map = Map::create([
                'Title'        => $page->Title,
                'Type'         => $this->mapType(),
                'BoardContent' => '[]',
                'ParentID'     => $page->OrganizationID,
                'EventID'      => $event?->ID ?? 0,
                'AuthorID'     => $member->ID,
                'Active'       => true,
            ]);
            $map->write();
        } finally {
            TextPlanPages::$suspended = false;
        }
        $page->MapID = $map->ID;
        $page->write();
    }

    public function onPurge(TextPage $page): void
    {
        $map = $page->Map();
        if ($map && $map->exists()) {
            TextPlanPages::$suspended = true;
            try {
                $map->delete();
            } finally {
                TextPlanPages::$suspended = false;
            }
        }
    }
}
