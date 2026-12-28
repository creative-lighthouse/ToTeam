<?php

namespace App\Tests\Teams;

use App\Teams\OrgPermissions;
use SilverStripe\Dev\SapphireTest;

/**
 * Jede Berechtigung braucht eine Kurzbeschreibung für das (?) in der Rollenverwaltung.
 */
class OrgPermissionsTest extends SapphireTest
{
    public function testEveryPermissionHasADescription(): void
    {
        $descriptions = OrgPermissions::descriptions();
        foreach (OrgPermissions::allCodes() as $code) {
            $this->assertNotEmpty($descriptions[$code]['text'] ?? '', "Beschreibung fehlt für $code");
            $this->assertNotEmpty($descriptions[$code]['where'] ?? '', "Ort fehlt für $code");
        }
        $this->assertSame([], array_values(array_diff(array_keys($descriptions), OrgPermissions::allCodes())), 'Beschreibungen für unbekannte Codes');
    }
}
