<?php

namespace App\Text\Types;

use App\Skript\ScriptRole;
use App\Text\TextAccess;
use App\Text\TextAudio;
use App\Text\TextPage;
use App\Text\TextTimeline;

/**
 * Skript (Theaterstück, Moderation …): jeder Block kann Sprecher-Rollen
 * (`roleIds`) tragen oder eine Regieanweisung sein (`isDirection`).
 * Zeilennummern, Inhaltsverzeichnis, Fokus-/Lernmodus und Druck rechnet das
 * Frontend aus dem Inhalt. Rollen ({@see ScriptRole}, `Page` = diese Seite)
 * werden pro Event und Tag besetzt (ScriptRoleAssignment).
 */
class ScriptType extends TextPageType
{
    public function key(): string
    {
        return 'script';
    }

    public function permissionGroup(): string
    {
        return 'scripts';
    }

    public function label(): string
    {
        return 'Skript';
    }

    public function defaultIcon(): string
    {
        return 'drama';
    }

    public function sanitizeContext(TextPage $page): array
    {
        return ['roleIds' => $page->ID ? array_map('intval', $page->ScriptRoles()->column('ID')) : []];
    }

    public function apiData(TextPage $page, TextAccess $access): array
    {
        $roles = [];
        foreach ($page->ScriptRoles() as $role) {
            $roles[] = $role->toApi();
        }
        $events = [];
        foreach ($page->Events()->sort('Title') as $event) {
            $events[] = [
                'ID'         => (int) $event->ID,
                'Title'      => $event->Title,
                'URLSegment' => $event->URLSegment,
            ];
        }
        // Zeitabläufe, denen dieses Skript zugeordnet ist (TextPage.TimelineScript) —
        // die Skript-Seite verlinkt sie oben, wie der Zeitablauf sein Skript
        $timelines = [];
        if ($page->ID) {
            $linked = TextPage::get()
                ->filter(['TimelineScriptID' => $page->ID, 'Type' => 'timeline', 'DeletedAt' => null])
                ->sort('Title');
            foreach ($linked as $timeline) {
                if ($access->canView($timeline)) {
                    $timelines[] = [
                        'ID'    => (int) $timeline->ID,
                        'Hash'  => $timeline->Hash,
                        'Title' => (string) $timeline->Title,
                        ...self::timingData($timeline),
                    ];
                }
            }
        }
        return [
            'Roles'          => $roles,
            'Events'         => $events,
            'Timelines'      => $timelines,
            'CanManageRoles' => $access->canManageRoles && $access->canView($page),
        ];
    }

    /**
     * Was das Skript vom Zeitablauf braucht, um Zeitmarken zu setzen
     * (Mitklopf-Modus): Dauer, wie viele Durchläufe eine Rolle höchstens hat
     * (Verläufe je Charakter) und die Musik mit ihren Zeiten.
     */
    private static function timingData(TextPage $timeline): array
    {
        $content = TextTimeline::decode($timeline->Content);
        $runs = 0;
        foreach ($content['characters'] as $character) {
            $runs = max($runs, count($character['tracks']));
        }
        $files = TextAudio::urlsForPage($timeline);
        $music = [];
        foreach ($content['clips'] as $clip) {
            $file = $clip['kind'] === 'audio' ? ($files[(string) $clip['fileId']] ?? null) : null;
            if ($file && $file['url']) {
                $music[] = [
                    'id'     => $clip['id'],
                    'start'  => $clip['start'],
                    'length' => $clip['length'],
                    'title'  => $clip['title'] !== '' ? $clip['title'] : $file['title'],
                    'url'    => $file['url'],
                ];
            }
        }
        return ['Duration' => (int) $content['duration'], 'Runs' => $runs, 'Music' => $music];
    }
}
