<?php

namespace App\Tests\Maps;

use App\Auth\JwtHelper;
use App\Maps\Map;
use App\Teams\OrgEvent;
use App\Teams\Organization;
use App\Teams\OrganizationMembership;
use App\Teams\OrgRole;
use SilverStripe\Control\Director;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Security\Member;

class BoardsTest extends SapphireTest
{
    protected $usesDatabase = true;

    private Organization $org;
    private Member $admin;
    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::create(['Title' => 'Board-Testverein']);
        $this->org->write();
        $roles = OrgRole::get()->filter('OrganizationID', $this->org->ID);

        $this->admin = $this->createOrgMember('Admin', $roles->filter('Title', 'Administrator')->first());
        $this->member = $this->createOrgMember('Mitglied', $roles->filter('Title', 'Mitglied')->first());
    }

    public function testOrganizationBoardPersistsTextAreas(): void
    {
        $created = $this->api($this->admin, 'POST', 'createboard', [
            'title' => 'Ideen',
            'organizationId' => $this->org->ID,
        ]);
        $this->assertSame(200, $created['_status']);
        $boardID = (int) $created['data']['boardId'];
        $board = Map::get()->byID($boardID);
        $this->assertSame('board', $board->Type);
        $this->assertSame((int) $this->org->ID, (int) $board->ParentID);

        $saved = $this->api($this->admin, 'POST', 'saveboard/' . $boardID, [
            'title' => 'Ideen 2027',
            'items' => [[
                'id' => 'note-1',
                'text' => 'Sommerfest planen',
                'x' => 420,
                'y' => 215,
                'width' => 320,
                'height' => 190,
            ]],
        ]);
        $this->assertSame(200, $saved['_status']);

        $view = $this->api($this->member, 'GET', 'view/' . $boardID);
        $this->assertSame('Ideen 2027', $view['map']['title']);
        $this->assertSame('Sommerfest planen', $view['map']['boardItems'][0]['text']);
        $this->assertSame(320, $view['map']['boardItems'][0]['width']);
    }

    public function testEventBoardIsAttachedToItsEvent(): void
    {
        $event = OrgEvent::create([
            'Title' => 'Sommerfest',
            'OrganizationID' => $this->org->ID,
        ]);
        $event->write();

        $created = $this->api($this->admin, 'POST', 'createboard', [
            'title' => 'Ablauf',
            'eventId' => $event->ID,
        ]);
        $this->assertSame(200, $created['_status']);

        $board = Map::get()->byID((int) $created['data']['boardId']);
        $this->assertSame((int) $event->ID, (int) $board->EventID);
        $this->assertSame((int) $this->org->ID, (int) $board->ParentID);
    }

    public function testRegularMemberCannotEditBoard(): void
    {
        $created = $this->api($this->admin, 'POST', 'createboard', [
            'title' => 'Nur Admins',
            'organizationId' => $this->org->ID,
        ]);
        $boardID = (int) $created['data']['boardId'];

        $response = $this->api($this->member, 'POST', 'saveboard/' . $boardID, [
            'title' => 'Unerlaubte Änderung',
            'items' => [],
        ]);
        $this->assertSame(403, $response['_status']);
    }

    private function createOrgMember(string $name, OrgRole $role): Member
    {
        $member = Member::create([
            'FirstName' => $name,
            'Surname' => 'Test',
            'Email' => strtolower($name) . '@example.com',
        ]);
        $member->write();

        $membership = OrganizationMembership::create([
            'MemberID' => $member->ID,
            'OrganizationID' => $this->org->ID,
            'Role' => 'member',
        ]);
        $membership->write();
        $membership->Roles()->add($role);

        return $member;
    }

    private function api(Member $as, string $method, string $path, array $json = []): array
    {
        $response = Director::test(
            'api/v1/maps/' . $path,
            [],
            null,
            $method,
            json_encode($json),
            ['Authorization' => 'Bearer ' . JwtHelper::issueAccessToken((int) $as->ID)]
        );
        $data = json_decode((string) $response->getBody(), true) ?? [];
        $data['_status'] = $response->getStatusCode();
        return $data;
    }
}
