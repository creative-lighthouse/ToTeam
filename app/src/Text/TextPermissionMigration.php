<?php

namespace App\Text;

use App\Teams\Organization;
use App\Teams\OrgPermissions;
use App\Teams\OrgRole;
use SilverStripe\ORM\DB;

/**
 * Überführt die Rechte des Text-Totems in die Rechte je Seitentyp
 * ({@see OrgPermissions::TEXT_GROUPS}); läuft bei jedem dev/build und ist idempotent.
 *
 *  - TEXT_EDIT (alle Seiten bearbeiten) → Dokumente, Skripte, Tabellen bearbeiten
 *  - MAPS_MANAGE_MAPS/LAYERS (Lageplan-Totem) → Lagepläne, Boards, Sitzpläne bearbeiten
 *  - einmal je Organisation: jede Rolle darf alle Typen ansehen — bisher sahen alle
 *    Mitglieder alle Text-Seiten und alle Pläne (Merker Organization.TextPermissionsMigrated)
 *
 * Kommt später eine Gruppe dazu, erbt sie einmal je Organisation die Rechte einer
 * bestehenden Gruppe ({@see self::inheritGroup()}) — sonst sähe den neuen Seitentyp
 * zunächst niemand außer den Administratoren.
 */
class TextPermissionMigration
{
    public const LEGACY_TEXT_EDIT_CODES = [
        OrgPermissions::TEXT_DOCUMENTS_EDIT,
        OrgPermissions::TEXT_SCRIPTS_EDIT,
        OrgPermissions::TEXT_SHEETS_EDIT,
    ];

    public const LEGACY_MAPS_CODES = [
        OrgPermissions::TEXT_BOARDS_EDIT,
        OrgPermissions::TEXT_SEATING_EDIT,
    ];

    /** @return array{roles: int, organizations: int} */
    public static function run(): array
    {
        $stats = ['roles' => 0, 'organizations' => 0];

        $pending = Organization::get()->filter('TextPermissionsMigrated', false)->column('ID');
        $pendingOrgs = array_flip(array_map('intval', $pending));

        foreach (OrgRole::get() as $role) {
            $codes = $role->getPermissionCodes();
            $next = self::migrateCodes($codes, isset($pendingOrgs[(int) $role->OrganizationID]));
            if ($next !== null) {
                // Direkt speichern: setPermissionCodes() würde die alten Codes ohnehin verwerfen
                DB::prepared_query('UPDATE "OrgRole" SET "Permissions" = ? WHERE "ID" = ?', [json_encode($next), $role->ID]);
                $stats['roles']++;
            }
        }

        // Zeitabläufe (neu): erben die Rechte der Dokumente
        $stats['roles'] += self::inheritGroup('timelines', 'documents', 'TimelinePermissionsMigrated');

        if ($pendingOrgs) {
            $ids = array_keys($pendingOrgs);
            DB::prepared_query(
                'UPDATE "Organization" SET "TextPermissionsMigrated" = 1 WHERE "ID" IN (' . DB::placeholders($ids) . ')',
                $ids
            );
            $stats['organizations'] = count($ids);
        }
        return $stats;
    }

    /**
     * Einmal je Organisation: jede Rolle bekommt die Rechte der Gruppe $group,
     * sofern sie die entsprechenden Rechte von $from hat. Der Merker ist ein
     * Boolean-Feld an der Organisation, damit ein späteres Entziehen bleibt.
     *
     * @return int Zahl der angepassten Rollen
     */
    public static function inheritGroup(string $group, string $from, string $flagField): int
    {
        $pending = array_map('intval', Organization::get()->filter($flagField, false)->column('ID'));
        if (!$pending) {
            return 0;
        }
        [$view, $edit] = OrgPermissions::TEXT_GROUPS[$group];
        [$fromView, $fromEdit] = OrgPermissions::TEXT_GROUPS[$from];

        $changed = 0;
        foreach (OrgRole::get()->filter('OrganizationID', $pending) as $role) {
            $codes = $role->getPermissionCodes();
            $next = $codes;
            if (in_array($fromEdit, $codes, true) && !in_array($edit, $codes, true)) {
                $next[] = $edit;
            }
            if (in_array($fromView, $codes, true) && !in_array($view, $codes, true)) {
                $next[] = $view;
            }
            if ($next === $codes) {
                continue;
            }
            sort($next);
            DB::prepared_query('UPDATE "OrgRole" SET "Permissions" = ? WHERE "ID" = ?', [json_encode(array_values($next)), $role->ID]);
            $changed++;
        }

        DB::prepared_query(
            sprintf('UPDATE "Organization" SET "%s" = 1 WHERE "ID" IN (%s)', $flagField, DB::placeholders($pending)),
            $pending
        );
        return $changed;
    }

    /**
     * Neue Codes einer Rolle, oder null, wenn sich nichts ändert.
     * @param string[] $codes
     */
    public static function migrateCodes(array $codes, bool $grantView): ?array
    {
        $next = $codes;
        if (in_array(OrgPermissions::TEXT_EDIT, $next, true)) {
            $next = [...array_diff($next, [OrgPermissions::TEXT_EDIT]), ...self::LEGACY_TEXT_EDIT_CODES];
        }
        $maps = [OrgPermissions::MAPS_MANAGE_MAPS, OrgPermissions::MAPS_MANAGE_LAYERS];
        if (array_intersect($maps, $next)) {
            $next = [...array_diff($next, $maps), ...self::LEGACY_MAPS_CODES];
        }
        if ($grantView) {
            $next = [...$next, ...OrgPermissions::textViewCodes()];
        }
        $next = array_values(array_unique($next));
        sort($next);
        $sorted = array_values(array_unique($codes));
        sort($sorted);
        return $next === $sorted ? null : $next;
    }
}
