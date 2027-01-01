<?php

namespace App\Text;

use SilverStripe\ORM\DB;

/**
 * Das Text-Totem heißt jetzt "Notizen": stellt die gespeicherten Schlüssel um
 * (läuft bei jedem dev/build vor allen anderen Migrationen des Totems, idempotent).
 *
 *  - Rechte-Codes in OrgRole.Permissions: TEXT_* → NOTES_* (auch die veralteten
 *    TEXT_EDIT / TEXT_SITEPLANS_*, die spätere Migrationen unter dem neuen Namen umwandeln)
 *  - Totem-Schlüssel "text" → "notes" in OrgRole.HiddenTotems und Member.AppBarConfig
 *
 * Alle drei Felder sind JSON-Listen von Strings, deshalb genügt ein REPLACE auf
 * den Wert samt Anführungszeichen.
 */
class NotesRenameMigration
{
    /** @return array{roles: int, members: int} Zahl der geänderten Datensätze */
    public static function run(): array
    {
        DB::query(
            'UPDATE "OrgRole" SET "Permissions" = REPLACE("Permissions", \'"TEXT_\', \'"NOTES_\')'
            . ' WHERE "Permissions" LIKE \'%"TEXT\\_%\''
        );
        $roles = DB::affected_rows();

        DB::query(
            'UPDATE "OrgRole" SET "HiddenTotems" = REPLACE("HiddenTotems", \'"text"\', \'"notes"\')'
            . ' WHERE "HiddenTotems" LIKE \'%"text"%\''
        );
        $roles += DB::affected_rows();

        DB::query(
            'UPDATE "Member" SET "AppBarConfig" = REPLACE("AppBarConfig", \'"text"\', \'"notes"\')'
            . ' WHERE "AppBarConfig" LIKE \'%"text"%\''
        );
        return ['roles' => $roles, 'members' => DB::affected_rows()];
    }
}
