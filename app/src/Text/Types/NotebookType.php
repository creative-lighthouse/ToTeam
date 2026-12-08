<?php

namespace App\Text\Types;

use App\Teams\OrgEvent;
use App\Text\TextAccess;
use App\Text\TextPage;

/**
 * Notizbuch: eine Seite auf oberster Ebene, die mehrere Seiten enthält und
 * selbst wie ein Dokument funktioniert. Steht in der Seitenleiste in einem
 * eigenen Abschnitt, auf der Startseite und kann Events zugeordnet werden
 * (TextPage.Events, wie Skripte).
 */
class NotebookType extends TextPageType
{
    public function key(): string
    {
        return 'notebook';
    }

    public function label(): string
    {
        return 'Notizbuch';
    }

    public function defaultIcon(): string
    {
        return 'book-open';
    }

    public function apiData(TextPage $page, TextAccess $access): array
    {
        $events = [];
        foreach ($page->Events()->sort('DateStart', 'DESC') as $event) {
            $events[] = self::formatEvent($event);
        }
        return [
            'Events'    => $events,
            'PageCount' => count($page->subtree(false)) - 1,
        ];
    }

    public static function formatEvent(OrgEvent $event): array
    {
        return [
            'ID'         => (int) $event->ID,
            'Title'      => $event->Title,
            'URLSegment' => $event->URLSegment,
            'DateStart'  => $event->DateStart,
        ];
    }
}
