<?php

namespace App\Tests\Teams;

use App\Auth\JwtHelper;
use App\Teams\Organization;
use App\Teams\OrganizationMembership;
use App\Teams\OrgRole;
use SilverStripe\Assets\Dev\TestAssetStore;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Upload_Validator;
use SilverStripe\Control\Director;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Security\Member;
use SilverStripe\Versioned\Versioned;

/**
 * Coverbild der Organisation: hochladen, ersetzen, entfernen (Recht
 * ORG_MANAGE_SETTINGS) — ohne versionierte Datei-Reste zu hinterlassen.
 */
class OrgCoverImageTest extends SapphireTest
{
    protected $usesDatabase = true;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        TestAssetStore::activate('OrgCoverImageTest');
        // Testdateien kommen nicht über einen echten Upload
        Upload_Validator::config()->set('use_is_uploaded_file', false);
        $this->org = Organization::create(['Title' => 'Spukverein']);
        $this->org->write();
    }

    protected function tearDown(): void
    {
        TestAssetStore::reset();
        $_FILES = [];
        parent::tearDown();
    }

    public function testUploadReplaceAndRemoveCover(): void
    {
        $admin = $this->member('Administrator');
        $plain = $this->member('Mitglied');

        $this->assertSame(403, $this->upload($plain)['_status']);

        $first = $this->upload($admin);
        $this->assertSame(200, $first['_status'], json_encode($first));
        $this->assertNotEmpty($first['data']['CoverURL']);
        $firstID = (int) Organization::get()->byID($this->org->ID)->CoverImageID;
        $this->assertGreaterThan(0, $firstID);

        // Ersetzen löscht das alte Bild in allen Stufen
        $this->assertSame(200, $this->upload($admin)['_status']);
        $secondID = (int) Organization::get()->byID($this->org->ID)->CoverImageID;
        $this->assertNotSame($firstID, $secondID);
        $this->assertFileGone($firstID);

        $settings = $this->api($admin, 'GET', 'settings/' . $this->org->ID);
        $this->assertNotEmpty($settings['CoverURL']);

        $removed = $this->api($admin, 'DELETE', 'uploadCover/' . $this->org->ID);
        $this->assertSame(200, $removed['_status'], json_encode($removed));
        $this->assertSame(0, (int) Organization::get()->byID($this->org->ID)->CoverImageID);
        $this->assertFileGone($secondID);
        $this->assertNull($this->api($admin, 'GET', 'settings/' . $this->org->ID)['CoverURL']);
    }

    public function testOnlyJpegIsAccepted(): void
    {
        $res = $this->upload($this->member('Administrator'), 'png');
        $this->assertSame(400, $res['_status']);
        $this->assertSame(0, (int) Organization::get()->byID($this->org->ID)->CoverImageID);
    }

    private function assertFileGone(int $id): void
    {
        foreach ([Versioned::DRAFT, Versioned::LIVE] as $stage) {
            $this->assertNull(
                Versioned::get_by_stage(File::class, $stage)->byID($id),
                "Datei #$id liegt noch in $stage"
            );
        }
    }

    private function member(string $roleTitle): Member
    {
        $member = Member::create(['FirstName' => $roleTitle, 'Email' => uniqid() . '@example.org']);
        $member->write();
        $membership = OrganizationMembership::create([
            'MemberID'       => $member->ID,
            'OrganizationID' => $this->org->ID,
            'Role'           => 'member',
        ]);
        $membership->write();
        $membership->Roles()->add(
            OrgRole::get()->filter(['OrganizationID' => $this->org->ID, 'Title' => $roleTitle])->first()
        );
        return $member;
    }

    /** Lädt ein kleines Testbild als "image" hoch (wie der Cropper im Frontend) */
    private function upload(Member $as, string $format = 'jpeg'): array
    {
        $path = tempnam(sys_get_temp_dir(), 'cover');
        $img = imagecreatetruecolor(400, 100);
        imagefill($img, 0, 0, imagecolorallocate($img, 200, 80, 20));
        $format === 'png' ? imagepng($img, $path) : imagejpeg($img, $path);
        $_FILES = ['image' => [
            'name'     => 'image.jpg',
            'type'     => 'image/jpeg',
            'tmp_name' => $path,
            'error'    => UPLOAD_ERR_OK,
            'size'     => filesize($path),
        ]];
        return $this->api($as, 'POST', 'uploadCover/' . $this->org->ID);
    }

    private function api(Member $as, string $method, string $path): array
    {
        $response = Director::test(
            'api/v1/organizations/' . $path,
            [],
            null,
            $method,
            null,
            ['Authorization' => 'Bearer ' . JwtHelper::issueAccessToken((int) $as->ID)]
        );
        $data = json_decode((string) $response->getBody(), true) ?? [];
        $data['_status'] = $response->getStatusCode();
        return $data;
    }
}
