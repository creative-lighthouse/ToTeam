<?php

namespace App\Tests\Settings;

use App\Auth\JwtHelper;
use App\Extensions\MemberExtension;
use SilverStripe\Control\Director;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Security\Member;

/**
 * "Appbar anpassen": Belegung pro Person in Member.AppBarConfig, über
 * api/v1/settings (AppBarItems) gelesen und gespeichert.
 */
class AppBarSettingsTest extends SapphireTest
{
    protected $usesDatabase = true;

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = Member::create(['FirstName' => 'App', 'Surname' => 'Bar', 'Email' => uniqid('a') . '@example.com']);
        $this->member->write();
    }

    public function testDefaultWithoutSetting(): void
    {
        $res = $this->call('GET');
        $this->assertSame(['announcements', 'notes', 'calendar'], $res['AppBarItems']);
        $this->assertSame(MemberExtension::APP_BAR_DEFAULT, $res['AppBarItems']);
    }

    public function testSaveCleansAndLimits(): void
    {
        $res = $this->call('POST', ['AppBarItems' => ['money', 'bogus', 'money', 'tasks', 'food', 'notes', 'links', 'photos']]);

        $this->assertSame(['money', 'tasks', 'food', 'notes', 'links'], $res['data']['AppBarItems'], 'unbekannte/doppelte raus, höchstens 5');
        $this->assertSame(['money', 'tasks', 'food', 'notes', 'links'], $this->call('GET')['AppBarItems']);
    }

    public function testEmptyListStaysEmptyAndNullResets(): void
    {
        $this->call('POST', ['AppBarItems' => []]);
        $this->assertSame([], $this->call('GET')['AppBarItems'], 'bewusst leere Leiste bleibt leer');

        $this->call('POST', ['AppBarItems' => null]);
        $this->assertSame(MemberExtension::APP_BAR_DEFAULT, $this->call('GET')['AppBarItems']);
    }

    public function testOtherSettingsLeaveAppBarAlone(): void
    {
        $this->call('POST', ['AppBarItems' => ['money']]);
        $this->call('POST', ['NotifyMeals' => false]);
        $this->assertSame(['money'], $this->call('GET')['AppBarItems']);
    }

    private function call(string $method, ?array $body = null): array
    {
        $response = Director::test(
            'api/v1/settings',
            [],
            null,
            $method,
            $body === null ? null : json_encode($body),
            ['Authorization' => 'Bearer ' . JwtHelper::issueAccessToken((int) $this->member->ID)]
        );
        return json_decode((string) $response->getBody(), true) ?? [];
    }
}
