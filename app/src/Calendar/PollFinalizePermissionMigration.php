<?php

namespace App\Calendar;

use App\Teams\Organization;
use App\Teams\OrgPermissions;
use App\Teams\OrgRole;
use SilverStripe\ORM\DB;

/**
 * Einmalig je Organisation: Bisher durfte jede Rolle mit "Termine verwalten" auch den Termin
 * einer Terminfindung festlegen. Dafür gibt es jetzt CALENDAR_FINALIZE_POLLS — damit niemand es
 * still verliert, bekommen diese Rollen das neue Recht einmal dazu (Merker
 * Organization.PollFinalizeMigrated; danach entscheiden die Admins selbst).
 */
class PollFinalizePermissionMigration
{
    /** @return int Zahl der Rollen, die das Recht bekommen haben */
    public static function run(): int
    {
        $orgIDs = Organization::get()->filter('PollFinalizeMigrated', false)->column('ID');
        if (!$orgIDs) {
            return 0;
        }
        $changed = 0;
        foreach (OrgRole::get()->filter('OrganizationID', $orgIDs) as $role) {
            $codes = $role->getPermissionCodes();
            if (in_array(OrgPermissions::CALENDAR_MANAGE, $codes, true)
                && !in_array(OrgPermissions::CALENDAR_FINALIZE_POLLS, $codes, true)) {
                $role->setPermissionCodes([...$codes, OrgPermissions::CALENDAR_FINALIZE_POLLS]);
                $role->write();
                $changed++;
            }
        }
        DB::prepared_query(
            'UPDATE "Organization" SET "PollFinalizeMigrated" = 1 WHERE "ID" IN (' . DB::placeholders($orgIDs) . ')',
            $orgIDs
        );
        return $changed;
    }
}
