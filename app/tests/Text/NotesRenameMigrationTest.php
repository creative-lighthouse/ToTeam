<?php

namespace App\Tests\Text;

use App\Teams\OrgPermissions;
use App\Teams\OrgRole;
use App\Text\NotesRenameMigration;
use SilverStripe\ORM\DB;
use SilverStripe\Security\Member;

/**
 * Umbenennung "Texte" → "Notizen": gespeicherte Rechte-Codes und Totem-Schlüssel.
 */
class NotesRenameMigrationTest extends TextApiTestCase
{
    public function testRenamesStoredCodesAndKeys(): void
    {
        $role = OrgRole::create(['Title' => 'Alt', 'OrganizationID' => $this->org->ID]);
        $role->write();
        DB::prepared_query('UPDATE "OrgRole" SET "Permissions" = ?, "HiddenTotems" = ? WHERE "ID" = ?', [
            json_encode(['CALENDAR_MANAGE', 'TEXT_DOCUMENTS_EDIT', 'TEXT_LOCK', 'TEXT_EDIT', 'TEXT_SITEPLANS_VIEW']),
            json_encode(['photos', 'text']),
            $role->ID,
        ]);
        DB::prepared_query('UPDATE "Member" SET "AppBarConfig" = ? WHERE "ID" = ?', [json_encode(['text', 'money']), $this->reader->ID]);

        $stats = NotesRenameMigration::run();
        $this->assertGreaterThanOrEqual(1, $stats['roles']);
        $this->assertSame(1, $stats['members']);

        $role = OrgRole::get()->byID($role->ID);
        $this->assertSame(
            ['CALENDAR_MANAGE', OrgPermissions::NOTES_DOCUMENTS_EDIT, OrgPermissions::NOTES_LOCK, OrgPermissions::NOTES_EDIT, 'NOTES_SITEPLANS_VIEW'],
            $role->getPermissionCodes()
        );
        $this->assertSame(['photos', 'notes'], $role->getHiddenTotemKeys());
        $this->assertSame(['notes', 'money'], Member::get()->byID($this->reader->ID)->getAppBarKeys());

        // Ein zweiter Lauf ändert nichts mehr
        $this->assertSame(['roles' => 0, 'members' => 0], NotesRenameMigration::run());
    }
}
