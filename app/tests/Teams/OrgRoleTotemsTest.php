<?php

namespace App\Tests\Teams;

use App\Auth\JwtHelper;
use App\Links\TeamLink;
use App\Teams\Organization;
use App\Teams\OrganizationMembership;
use App\Teams\OrgPermissions;
use App\Teams\OrgRole;
use SilverStripe\Control\Director;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Security\Member;

/**
 * Totems je Rolle: standardmäßig alle an; ausgeblendet ist ein Totem nur, wenn
 * alle Rollen eines Mitglieds es ausblenden (Administratoren sehen immer alles).
 */
class OrgRoleTotemsTest extends SapphireTest
{
    protected $usesDatabase = true;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = Organization::create(['Title' => 'Theaterverein']);
        $this->org->write();
    }

    public function testAllTotemsOnByDefault(): void
    {
        $member = $this->memberWithRoles([$this->role('Leute')]);
        $totems = $member->getEnabledTotems();
        $this->assertTrue($totems['photos']);
        $this->assertTrue($totems['money']);
    }

    public function testHiddenTotemNeedsAllRolesToHideIt(): void
    {
        $hides = $this->role('Ohne Fotos', ['photos', 'money']);
        $member = $this->memberWithRoles([$hides]);
        $this->assertFalse($member->getEnabledTotems()['photos']);
        $this->assertFalse($member->getEnabledTotems()['money']);
        $this->assertTrue($member->getEnabledTotems()['calendar']);

        $both = $this->memberWithRoles([$hides, $this->role('Fotos', ['money'])]);
        $this->assertTrue($both->getEnabledTotems()['photos'], 'eine Rolle mit Fotos genügt');
        $this->assertFalse($both->getEnabledTotems()['money']);
    }

    public function testAdminSeesEverything(): void
    {
        $role = $this->role('Chef', ['photos'], [OrgPermissions::ORG_ADMIN]);
        $this->assertTrue($this->memberWithRoles([$role])->getEnabledTotems()['photos']);
    }

    public function testApiStoresHiddenTotemsAndListsOrgTotems(): void
    {
        $admin = $this->memberWithRoles([OrgRole::get()->filter(['OrganizationID' => $this->org->ID, 'Title' => 'Administrator'])->first()]);
        $role = $this->role('Kasse');

        $res = $this->api($admin, 'PUT', 'update/' . $role->ID, ['HiddenTotems' => ['photos', 'gibtsnicht']]);
        $this->assertSame(200, $res['_status'], json_encode($res));
        $this->assertSame(['photos'], $res['data']['role']['HiddenTotems']);
        $this->assertSame(['photos'], OrgRole::get()->byID($role->ID)->getHiddenTotemKeys());

        $index = $this->api($admin, 'GET', 'index/' . $this->org->ID);
        $keys = array_column($index['totems'], 'key');
        $this->assertContains('money', $keys);
        $this->assertContains('photos', $keys);
    }

    public function testSettingsStoreBioAndTotems(): void
    {
        $admin = $this->memberWithRoles([OrgRole::get()->filter(['OrganizationID' => $this->org->ID, 'Title' => 'Administrator'])->first()]);
        $plain = $this->memberWithRoles([$this->role('Ohne Rechte')]);
        $path = 'settings/' . $this->org->ID;

        $this->assertSame(403, $this->api($plain, 'GET', $path, null, 'organizations')['_status']);

        $res = $this->api($admin, 'PUT', $path, ['Description' => "  Wir spuken.  ", 'Totems' => ['photos' => false]], 'organizations');
        $this->assertSame(200, $res['_status'], json_encode($res));
        $this->assertSame('Wir spuken.', $res['Description']);
        $org = Organization::get()->byID($this->org->ID);
        $this->assertSame('Wir spuken.', $org->Description);
        $this->assertFalse((bool) $org->EnablePhotos);

        // Nur Totems geschickt: Bio bleibt
        $this->api($admin, 'PUT', $path, ['Totems' => ['photos' => true]], 'organizations');
        $this->assertSame('Wir spuken.', Organization::get()->byID($this->org->ID)->Description);

        // Benutzername: gesetzt, ungültig abgelehnt, leer = keiner; Detailseite auch über die ID
        $res = $this->api($admin, 'PUT', $path, ['Username' => '@Spukhaus'], 'organizations');
        $this->assertSame('spukhaus', $res['Username'], json_encode($res));
        $this->assertSame(400, $this->api($admin, 'PUT', $path, ['Username' => 'spuk haus!'], 'organizations')['_status']);
        $this->assertSame('spukhaus', Organization::get()->byID($this->org->ID)->Username);
        $this->assertSame($this->org->ID, $this->api($admin, 'GET', 'detail?username=spukhaus', null, 'organizations')['organization']['ID'] ?? null);
        $this->api($admin, 'PUT', $path, ['Username' => ''], 'organizations');
        $this->assertNull(Organization::get()->byID($this->org->ID)->Username);
        $detail = $this->api($admin, 'GET', 'detail?username=' . $this->org->ID, null, 'organizations');
        $this->assertSame($this->org->ID, $detail['organization']['ID'] ?? null, json_encode($detail));

        $tooLong = $this->api($admin, 'PUT', $path, ['Description' => str_repeat('x', 1001)], 'organizations');
        $this->assertSame(400, $tooLong['_status']);
        $this->assertSame('Wir spuken.', Organization::get()->byID($this->org->ID)->Description);
    }

    public function testApiOnlyServesOrgsWhereTheTotemIsAvailable(): void
    {
        $other = Organization::create(['Title' => 'Chor']);
        $other->write();
        foreach ([$this->org, $other] as $org) {
            TeamLink::create(['Title' => 'Link ' . $org->Title, 'ParentID' => $org->ID, 'ExternalUrl' => 'https://example.com'])->write();
        }

        // Im Theaterverein blendet die Rolle Links aus, im Chor nicht
        $member = $this->memberWithRoles([$this->role('Ohne Links', ['links'])]);
        $choir = OrganizationMembership::create(['MemberID' => $member->ID, 'OrganizationID' => $other->ID, 'Role' => 'member']);
        $choir->write();
        $choir->Roles()->add(OrgRole::get()->filter(['OrganizationID' => $other->ID, 'Title' => 'Mitglied'])->first());

        $titles = array_column($this->api($member, 'GET', '', null, 'links')['links'], 'Title');
        $this->assertSame(['Link Chor'], $titles);

        // Organisationsweit ausgeschaltet: auch dort nichts mehr
        $other->EnableLinks = false;
        $other->write();
        $this->assertSame([], $this->api($member, 'GET', '', null, 'links')['links']);

        // Außerhalb einer Anfrage bleibt die Mitgliedschaft unberührt
        $this->assertTrue($member->isActiveMemberOfOrg($this->org));
    }

    private function role(string $title, array $hidden = [], array $codes = []): OrgRole
    {
        $role = OrgRole::create(['Title' => $title, 'OrganizationID' => $this->org->ID]);
        $role->setPermissionCodes($codes);
        $role->setHiddenTotemKeys($hidden);
        $role->write();
        return $role;
    }

    private function memberWithRoles(array $roles): Member
    {
        $member = Member::create(['FirstName' => 'Test', 'Surname' => 'Person', 'Email' => uniqid('t') . '@example.com']);
        $member->write();
        $membership = OrganizationMembership::create(['MemberID' => $member->ID, 'OrganizationID' => $this->org->ID, 'Role' => 'member']);
        $membership->write();
        foreach ($roles as $role) {
            $membership->Roles()->add($role);
        }
        return $member;
    }

    private function api(Member $as, string $method, string $path, ?array $json = null, string $segment = 'orgroles'): array
    {
        $response = Director::test(
            'api/v1/' . $segment . '/' . $path,
            [],
            null,
            $method,
            $json === null ? null : json_encode($json),
            ['Authorization' => 'Bearer ' . JwtHelper::issueAccessToken((int) $as->ID)]
        );
        $data = json_decode((string) $response->getBody(), true) ?? [];
        $data['_status'] = $response->getStatusCode();
        return $data;
    }
}
