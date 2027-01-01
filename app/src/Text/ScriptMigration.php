<?php

namespace App\Text;

use App\Skript\Script;
use App\Skript\ScriptParagraph;
use App\Teams\OrgPermissions;
use App\Teams\OrgRole;
use SilverStripe\ORM\DB;

/**
 * Überführt die alten Skripte (Script + ScriptParagraph) in Text-Seiten vom
 * Typ `script` — verlustfrei und beliebig oft ausführbar (schon migrierte
 * Skripte tragen `MigratedPageID`):
 *
 *  - Seite mit demselben Hash (alte Links /skript/<hash> lassen sich so weiterleiten)
 *  - Absätze → ein TipTap-Dokument; Sprecher-Rollen (ScriptParagraph_Roles) und
 *    Regieanweisungen werden zu `roleIds`/`isDirection` an den Blöcken. Das HTML
 *    wird dabei neu aufgebaut und bereinigt (alte, unsicher gefilterte Inhalte
 *    werden so unschädlich).
 *  - Rollen behalten ihre IDs (nur `Page` wird gesetzt) — damit bleiben
 *    Besetzungen (ScriptRoleAssignment) und Foto-Charaktere unverändert gültig.
 *  - Event-Verknüpfungen (OrgEvent_Scripts) → TextPage_Events
 *  - Rechte-Code SCRIPT_EDIT → Bearbeiten-Rechte für Dokumente, Skripte und Tabellen
 *
 * Läuft automatisch bei dev/build ({@see TextPage::requireDefaultRecords()}),
 * per Hand über MigrateScriptsToTextTask.
 */
class ScriptMigration
{
    /** @return array{scripts: int, roles: int, permissions: int} */
    public static function run(?callable $log = null): array
    {
        $log ??= fn (string $message) => null;
        $stats = ['scripts' => 0, 'roles' => 0, 'permissions' => 0];

        foreach (OrgRole::get()->filter('Permissions:PartialMatch', OrgPermissions::LEGACY_SCRIPT_EDIT) as $role) {
            $codes = $role->getPermissionCodes();
            if (!in_array(OrgPermissions::LEGACY_SCRIPT_EDIT, $codes, true)) {
                continue;
            }
            // Früher SCRIPT_EDIT → zwischenzeitlich NOTES_EDIT → heute die Bearbeiten-Rechte der Text-Seitentypen
            $codes = [...array_diff($codes, [OrgPermissions::LEGACY_SCRIPT_EDIT]), ...TextPermissionMigration::LEGACY_NOTES_EDIT_CODES];
            $role->setPermissionCodes($codes);
            $role->write();
            $stats['permissions']++;
        }

        if (!self::hasLegacyTables()) {
            return $stats;
        }

        foreach (Script::get()->filter('MigratedPageID', 0)->sort('ID') as $script) {
            $page = self::migrateScript($script);
            $stats['scripts']++;
            $stats['roles'] += $page->ScriptRoles()->count();
            $log(sprintf('Skript #%d „%s“ → Seite #%d', $script->ID, $script->Title, $page->ID));
        }

        return $stats;
    }

    private static function hasLegacyTables(): bool
    {
        $tables = DB::get_schema()->tableList();
        return isset($tables['script']) && isset($tables['scriptparagraph']);
    }

    public static function migrateScript(Script $script): TextPage
    {
        $hash = $script->Hash && !TextPage::get()->filter('Hash', $script->Hash)->exists() ? $script->Hash : null;

        $page = TextPage::create([
            'Title'          => trim((string) $script->Title) ?: 'Skript',
            'Type'           => 'script',
            'Hash'           => $hash,
            'OrganizationID' => (int) $script->OrganizationID,
        ]);
        $page->write();
        // Anlegedatum übernehmen, damit die Seite nicht "neu" aussieht
        DB::prepared_query('UPDATE "TextPage" SET "Created" = ? WHERE "ID" = ?', [$script->Created, $page->ID]);

        DB::prepared_query('UPDATE "ScriptRole" SET "PageID" = ? WHERE "ScriptID" = ?', [$page->ID, $script->ID]);
        $validRoles = array_map('intval', DB::prepared_query('SELECT "ID" FROM "ScriptRole" WHERE "PageID" = ?', [$page->ID])->column());

        $converter = new HtmlToContent();
        $blocks = [];
        foreach (ScriptParagraph::get()->filter('ScriptID', $script->ID)->sort(['SortOrder' => 'ASC', 'ID' => 'ASC']) as $paragraph) {
            $roleIDs = array_values(array_intersect(
                array_map('intval', DB::prepared_query(
                    'SELECT "ScriptRoleID" FROM "ScriptParagraph_Roles" WHERE "ScriptParagraphID" = ?',
                    [$paragraph->ID]
                )->column()),
                $validRoles
            ));
            $isDirection = (bool) $paragraph->IsDirection;
            $attrs = [];
            if ($isDirection) {
                $attrs['isDirection'] = true;
            } elseif ($roleIDs) {
                $attrs['roleIds'] = $roleIDs;
            }

            // Ein alter Absatz ist genau ein Block; mehr als einer entsteht nur aus
            // kaputtem HTML — dann tragen alle Teile die Rollen des Absatzes.
            $converted = $converter->toBlocks((string) $paragraph->getField('Content')) ?: [['type' => 'paragraph']];
            foreach ($converted as $block) {
                if ($attrs && in_array($block['type'], ['paragraph', 'heading', 'bulletList', 'orderedList'], true)) {
                    $block['attrs'] = ($block['attrs'] ?? []) + $attrs;
                }
                $blocks[] = $block;
            }
        }

        $page->setContentDoc(['type' => 'doc', 'content' => $blocks ?: [['type' => 'paragraph']]]);
        $page->write();
        $page->snapshot(null, true);

        // Alte Verknüpfungstabelle (nur in Datenbanken von vor dem Notizen-Totem)
        $eventIDs = isset(DB::get_schema()->tableList()['orgevent_scripts'])
            ? DB::prepared_query('SELECT "OrgEventID" FROM "OrgEvent_Scripts" WHERE "ScriptID" = ?', [$script->ID])->column()
            : [];
        foreach (array_unique(array_map('intval', $eventIDs)) as $eventID) {
            if ($eventID) {
                $page->Events()->add($eventID);
            }
        }

        $script->MigratedPageID = $page->ID;
        $script->write();

        return $page;
    }
}
