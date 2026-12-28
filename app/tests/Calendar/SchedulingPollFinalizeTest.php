<?php

namespace App\Tests\Calendar;

use App\Auth\JwtHelper;
use App\Calendar\Appointment;
use App\Calendar\PollFinalizePermissionMigration;
use App\Calendar\SchedulingPoll;
use App\Calendar\SchedulingPollOption;
use App\Teams\Organization;
use App\Teams\OrganizationMembership;
use App\Teams\OrgPermissions;
use App\Teams\OrgRole;
use SilverStripe\Control\Director;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DB;
use SilverStripe\Security\Member;

/**
 * "Termin festlegen" in einer Terminfindung ist ein eigenes Recht
 * (CALENDAR_FINALIZE_POLLS) und nicht mehr Teil von "Termine verwalten".
 */
class SchedulingPollFinalizeTest extends SapphireTest
{
    protected $usesDatabase = true;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = Organization::create(['Title' => 'Theaterverein']);
        $this->org->write();
    }

    public function testManageAloneCannotFinalize(): void
    {
        $member = $this->memberWith([OrgPermissions::CALENDAR_MANAGE]);
        [$poll, $option] = $this->createPoll();

        $res = $this->finalize($member, $poll, $option);

        $this->assertSame(403, $res['_status']);
        $this->assertNotNull(SchedulingPoll::get()->byID($poll->ID), 'Terminfindung muss bestehen bleiben');
    }

    public function testFinalizePermissionCreatesAppointment(): void
    {
        $member = $this->memberWith([OrgPermissions::CALENDAR_FINALIZE_POLLS]);
        [$poll, $option] = $this->createPoll();

        $res = $this->finalize($member, $poll, $option);

        $this->assertSame(200, $res['_status'], json_encode($res));
        $appt = Appointment::get()->byID($res['data']['ID']);
        $this->assertSame('Probe', $appt->Title);
        $this->assertNull(SchedulingPoll::get()->byID($poll->ID), 'Terminfindung wird nach dem Festlegen gelöscht');
    }

    public function testDefaultRoles(): void
    {
        $codes = fn (string $title) => OrgRole::get()
            ->filter(['OrganizationID' => $this->org->ID, 'Title' => $title])->first()->getPermissionCodes();

        $this->assertContains(OrgPermissions::CALENDAR_FINALIZE_POLLS, $codes('Moderator'));
        $this->assertNotContains(OrgPermissions::CALENDAR_FINALIZE_POLLS, $codes('Mitglied'));
        $this->assertTrue((bool) $this->org->PollFinalizeMigrated);
    }

    public function testMigrationGrantsToManagers(): void
    {
        $manager = OrgRole::create(['Title' => 'Planung', 'OrganizationID' => $this->org->ID]);
        $manager->setPermissionCodes([OrgPermissions::CALENDAR_MANAGE]);
        $manager->write();
        $other = OrgRole::create(['Title' => 'Küche', 'OrganizationID' => $this->org->ID]);
        $other->setPermissionCodes([OrgPermissions::FOOD_MANAGE_MEALS]);
        $other->write();
        DB::prepared_query('UPDATE "Organization" SET "PollFinalizeMigrated" = 0 WHERE "ID" = ?', [$this->org->ID]);

        $this->assertGreaterThanOrEqual(1, PollFinalizePermissionMigration::run());

        $this->assertContains(OrgPermissions::CALENDAR_FINALIZE_POLLS, OrgRole::get()->byID($manager->ID)->getPermissionCodes());
        $this->assertNotContains(OrgPermissions::CALENDAR_FINALIZE_POLLS, OrgRole::get()->byID($other->ID)->getPermissionCodes());
        $this->assertSame(0, PollFinalizePermissionMigration::run(), 'läuft nur einmal je Organisation');
    }

    private function memberWith(array $codes): Member
    {
        $role = OrgRole::create(['Title' => 'Testrolle', 'OrganizationID' => $this->org->ID]);
        $role->setPermissionCodes($codes);
        $role->write();

        $member = Member::create(['FirstName' => 'Test', 'Surname' => 'Person', 'Email' => uniqid('t') . '@example.com']);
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

    private function createPoll(): array
    {
        $poll = SchedulingPoll::create(['Title' => 'Probe']);
        $poll->write();
        $poll->Organisations()->add($this->org);
        $option = SchedulingPollOption::create([
            'ParentID' => $poll->ID,
            'DateStart' => '2027-02-01',
            'TimeStart' => '18:00:00',
            'TimeEnd' => '21:00:00',
        ]);
        $option->write();
        return [$poll, $option];
    }

    private function finalize(Member $as, SchedulingPoll $poll, SchedulingPollOption $option): array
    {
        $response = Director::test(
            'api/v1/scheduling-poll/finalize/' . $poll->ID,
            [],
            null,
            'POST',
            json_encode(['optionId' => $option->ID]),
            ['Authorization' => 'Bearer ' . JwtHelper::issueAccessToken((int) $as->ID)]
        );
        $data = json_decode((string) $response->getBody(), true) ?? [];
        $data['_status'] = $response->getStatusCode();
        return $data;
    }
}
