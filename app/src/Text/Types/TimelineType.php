<?php

namespace App\Text\Types;

use App\Rooms\Room;
use App\Skript\ScriptRole;
use App\Text\TextAccess;
use App\Text\TextAudio;
use App\Text\TextContent;
use App\Text\TextImage;
use App\Text\TextPage;
use App\Text\TextPageActivity;
use App\Text\TextTimeline;
use SilverStripe\ORM\DB;

/**
 * Zeitablauf: eine festgelegte Zeitspanne mit Ebenen (z.B. Räumen) und Punkten
 * in der Zeit (Effekte), gespeichert als JSON ({@see TextTimeline}) statt als
 * TipTap-Dokument.
 *
 * Einer Seite lässt sich ein Skript zuordnen (`TextPage.TimelineScript`); dann
 * sind die Charaktere des Ablaufs die Rollen dieses Skripts: neue Rollen
 * erscheinen, umbenannte heißen mit, gelöschte werden wieder zu eigenen
 * Charakteren. Abgeglichen wird bei jedem Speichern der Seite
 * ({@see self::sanitizeContent()}) und bei jeder Änderung an den Rollen
 * ({@see self::syncForScript()}, aufgerufen in {@see ScriptRole}).
 */
class TimelineType extends TextPageType
{
    public function key(): string
    {
        return 'timeline';
    }

    public function permissionGroup(): string
    {
        return 'timelines';
    }

    public function label(): string
    {
        return 'Zeitablauf';
    }

    public function defaultIcon(): string
    {
        return 'timeline';
    }

    public function emptyContent(): array
    {
        return TextTimeline::empty();
    }

    public function decodeContent(?string $json): array
    {
        return TextTimeline::decode($json);
    }

    public function sanitizeContent(TextPage $page, array|string|null $raw): array
    {
        // Clips dürfen nur auf Dateien dieser Seite zeigen
        $ids = fn (string $class) => $page->ID ? array_map('intval', $class::get()->filter('PageID', $page->ID)->column('ID')) : [];
        return self::synced($page, TextTimeline::sanitize($raw, [
            'image' => $ids(TextImage::class),
            'audio' => $ids(TextAudio::class),
        ]));
    }

    public function plainText(TextPage $page, array $content): string
    {
        return TextTimeline::plainText($content);
    }

    /**
     * Die Räume der Organisation, damit sich Ebenen damit verknüpfen lassen —
     * wie beim Board, unabhängig vom Inventar-Totem (es sind nur die Namen).
     * Dazu das zugeordnete Skript und die, die sich zuordnen ließen.
     */
    public function apiData(TextPage $page, TextAccess $access): array
    {
        $rooms = [];
        foreach (Room::get()->filter('OrganizationID', (int) $page->OrganizationID)->sort('Title') as $room) {
            $rooms[] = ['ID' => (int) $room->ID, 'Title' => (string) $room->Title];
        }

        $script = self::linkedScript($page);
        $scripts = [];
        if ($access->canEditPage($page)) {
            foreach (self::selectableScripts($page) as $candidate) {
                if ($access->canView($candidate)) {
                    $scripts[] = self::formatScript($candidate);
                }
            }
        }

        // Die Rollen des zugeordneten Skripts — damit der Modus "Rollen" hier
        // genauso aussieht und arbeitet wie auf der Skript-Seite (ScriptRolesView)
        $canViewScript = $script && $access->canView($script);
        $roles = [];
        if ($canViewScript) {
            foreach ($script->ScriptRoles() as $role) {
                $roles[] = $role->toApi();
            }
        }

        return [
            // Zeitmarken und Text des Skripts für den Rollen-Player (leer ohne Marken)
            'ScriptCues' => $canViewScript ? TextContent::timecodeTokens(TextContent::decode($script->Content)) : [],
            'Rooms'   => $rooms,
            // Sichtbares Skript verlinkt die Seite, ein unsichtbares nennt nur den Namen
            'Script'  => $script ? self::formatScript($script, (bool) $canViewScript) : null,
            'Scripts' => $scripts,
            'Roles'   => $roles,
            // Wie auf der Skript-Seite das Recht der Organisation — der Modus
            // "Rollen" steht deshalb immer im Umschalter und ist nur ausgegraut,
            // solange kein (sichtbares) Skript zugeordnet ist
            'CanManageRoles' => $access->canManageRoles && (!$script || $canViewScript),
        ];
    }

    private static function formatScript(TextPage $script, bool $canView = true): array
    {
        return [
            'ID'    => (int) $script->ID,
            'Hash'  => $canView ? $script->Hash : null,
            'Title' => (string) $script->Title,
        ];
    }

    /** PUT text/update: `ScriptPageID` (0 = Zuordnung lösen) */
    public function applyBody(TextPage $page, array $body, TextAccess $access): ?string
    {
        if (!array_key_exists('ScriptPageID', $body)) {
            return null;
        }
        $id = max(0, (int) $body['ScriptPageID']);
        $script = null;
        if ($id) {
            $script = TextPage::get()->byID($id);
            $allowed = in_array($id, array_map(fn ($candidate) => (int) $candidate->ID, self::selectableScripts($page)), true);
            if (!$script || !$allowed || !$access->canView($script)) {
                return 'Skript nicht gefunden';
            }
        }
        if ((int) $page->TimelineScriptID === $id) {
            return null;
        }
        $page->TimelineScriptID = $id;
        if ($page->ID) {
            // Charaktere sofort abgleichen, damit die Antwort schon den neuen Stand hat
            $page->setContentDoc($page->contentDoc());
            TextPageActivity::log(
                $page,
                $access->member,
                $script ? 'timeline_script_link' : 'timeline_script_unlink',
                $script ? (string) $script->Title : ''
            );
        }
        return null;
    }

    // ── Rollen des Skripts ──────────────────────────────────────────────

    /**
     * Skripte, die sich diesem Zeitablauf zuordnen lassen: die seines
     * Notizbuchs — dort liegt zusammen, was zusammengehört. Eine ältere Seite
     * ohne Notizbuch (oberste Ebene) nimmt die ihrer Organisation.
     *
     * @return TextPage[]
     */
    public static function selectableScripts(TextPage $page): array
    {
        $notebook = $page->ancestors()[0] ?? null;
        $list = TextPage::live()
            ->filter(['OrganizationID' => (int) $page->OrganizationID, 'Type' => 'script'])
            ->sort('Title');
        if (!$notebook) {
            return $list->toArray();
        }
        $inNotebook = array_map(fn (TextPage $entry) => (int) $entry->ID, $notebook->subtree(false));
        return $list->filter('ID', $inNotebook ?: [0])->toArray();
    }

    /** Das zugeordnete Skript, sofern es (noch) eines ist */
    public static function linkedScript(TextPage $page): ?TextPage
    {
        if ($page->Type !== 'timeline' || !$page->TimelineScriptID) {
            return null;
        }
        $script = TextPage::get()->byID((int) $page->TimelineScriptID);
        return $script && $script->Type === 'script' && (int) $script->OrganizationID === (int) $page->OrganizationID
            ? $script
            : null;
    }

    /** Charaktere = Rollen des zugeordneten Skripts; ohne Skript gehört keiner zu einer Rolle */
    public static function synced(TextPage $page, array $timeline): array
    {
        $script = self::linkedScript($page);
        return $script
            ? TextTimeline::withRoles($timeline, self::rolesOf($script))
            : TextTimeline::withoutRoles($timeline);
    }

    /** @return array<int,string> RollenID => Titel, in der Reihenfolge des Skripts */
    public static function rolesOf(TextPage $script): array
    {
        $roles = [];
        foreach ($script->ScriptRoles() as $role) {
            $roles[(int) $role->ID] = (string) $role->Title;
        }
        return $roles;
    }

    /**
     * Die Zeitabläufe, die an diesem Skript hängen, an dessen Rollen anpassen.
     * Direkt in die Tabelle, damit eine umbenannte Rolle keine neue Version der
     * Seite erzeugt (wie {@see ScriptRole::onBeforeDelete()}).
     */
    public static function syncForScript(int $scriptPageID): void
    {
        $script = $scriptPageID ? TextPage::get()->byID($scriptPageID) : null;
        if (!$script || $script->Type !== 'script') {
            return;
        }
        $roles = self::rolesOf($script);
        foreach (TextPage::get()->filter(['Type' => 'timeline', 'TimelineScriptID' => $scriptPageID]) as $page) {
            $timeline = TextTimeline::withRoles(TextTimeline::decode($page->Content), $roles);
            $content = TextContent::encode($timeline);
            if ($content === (string) $page->Content) {
                continue;
            }
            DB::prepared_query(
                'UPDATE "TextPage" SET "Content" = ?, "PlainText" = ? WHERE "ID" = ?',
                [$content, TextTimeline::plainText($timeline), $page->ID]
            );
        }
    }
}
