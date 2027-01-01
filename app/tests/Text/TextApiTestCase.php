<?php

namespace App\Tests\Text;

use App\Text\TextPage;
use App\Auth\JwtHelper;
use App\Teams\Organization;
use App\Teams\OrganizationMembership;
use App\Teams\OrgPermissions;
use App\Teams\OrgRole;
use App\Text\TextAccess;
use SilverStripe\Control\Director;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DB;
use SilverStripe\Security\Member;

/**
 * Basis für die Tests des Notizen-Totems: spricht die echte API (api/v1/notes) als
 * verschiedene Mitglieder an.
 *
 * Ausgangslage: ein Verein mit
 *  - $admin:   Administrator (sieht alles)
 *  - $editor:  Rolle "Redaktion" (Dokumente, Skripte, Tabellen, Zeitabläufe bearbeiten)
 *  - $reader:  Rolle "Mitglied" (nur lesen)
 *  - $outsider: Mitglied eines anderen Vereins
 */
abstract class TextApiTestCase extends SapphireTest
{
    protected $usesDatabase = true;

    protected Organization $org;
    protected OrgRole $adminRole;
    protected OrgRole $editorRole;
    protected OrgRole $memberRole;
    protected Member $admin;
    protected Member $editor;
    protected Member $reader;
    protected Member $outsider;

    protected function setUp(): void
    {
        parent::setUp();
        TextAccess::reset();
        self::ensureLegacyTables();

        $this->org = Organization::create(['Title' => 'Theaterverein']);
        $this->org->write();

        $this->adminRole = OrgRole::get()->filter(['OrganizationID' => $this->org->ID, 'Title' => 'Administrator'])->first();
        $this->memberRole = OrgRole::get()->filter(['OrganizationID' => $this->org->ID, 'Title' => 'Mitglied'])->first();
        $this->editorRole = OrgRole::create(['Title' => 'Redaktion', 'OrganizationID' => $this->org->ID]);
        $this->editorRole->setPermissionCodes([
            OrgPermissions::NOTES_DOCUMENTS_EDIT,
            OrgPermissions::NOTES_SCRIPTS_EDIT,
            OrgPermissions::NOTES_SHEETS_EDIT,
            OrgPermissions::NOTES_TIMELINES_EDIT,
        ]);
        $this->editorRole->write();

        $this->admin = $this->createOrgMember('Ada', 'Admin', $this->org, $this->adminRole);
        $this->editor = $this->createOrgMember('Eddi', 'Redakteur', $this->org, $this->editorRole);
        $this->reader = $this->createOrgMember('Lea', 'Leserin', $this->org, $this->memberRole);

        $other = Organization::create(['Title' => 'Anderer Verein']);
        $other->write();
        $otherAdmin = OrgRole::get()->filter(['OrganizationID' => $other->ID, 'Title' => 'Administrator'])->first();
        $this->outsider = $this->createOrgMember('Otto', 'Außen', $other, $otherAdmin);
    }

    /**
     * Alte Skript-Verknüpfungstabelle, wie sie in Datenbanken von vor dem
     * Notizen-Totem liegt (für die Migrationstests). CREATE TABLE beendet in MySQL
     * die Test-Transaktion, daher kurz außerhalb davon anlegen — es ist noch nichts geschrieben.
     */
    private static function ensureLegacyTables(): void
    {
        if (isset(DB::get_schema()->tableList()['orgevent_scripts'])) {
            return;
        }
        $conn = DB::get_conn();
        $inTransaction = $conn->transactionDepth() > 0;
        if ($inTransaction) {
            $conn->transactionRollback();
        }
        DB::query('CREATE TABLE IF NOT EXISTS "OrgEvent_Scripts" ("ID" INT AUTO_INCREMENT PRIMARY KEY, "OrgEventID" INT NOT NULL DEFAULT 0, "ScriptID" INT NOT NULL DEFAULT 0)');
        DB::get_schema()->tableList(); // Cache auffrischen
        if ($inTransaction) {
            $conn->transactionStart();
        }
    }

    protected function createOrgMember(string $firstName, string $surname, Organization $org, OrgRole $role): Member
    {
        $member = Member::create([
            'FirstName' => $firstName,
            'Surname'   => $surname,
            'Email'     => strtolower($firstName . '.' . $surname) . '@example.com',
        ]);
        $member->write();

        $membership = OrganizationMembership::create([
            'MemberID'       => $member->ID,
            'OrganizationID' => $org->ID,
            'Role'           => 'member',
        ]);
        $membership->write();
        $membership->Roles()->add($role);

        return $member;
    }

    /** API als $as aufrufen; Antwort samt HTTP-Status unter '_status' */
    protected function api(Member $as, string $method, string $path, ?array $json = null, string $segment = 'notes'): array
    {
        TextAccess::reset();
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

    protected function apiOk(Member $as, string $method, string $path, ?array $json = null, string $segment = 'notes'): array
    {
        $data = $this->api($as, $method, $path, $json, $segment);
        $this->assertLessThan(300, $data['_status'], "$method $path fehlgeschlagen: " . ($data['error'] ?? json_encode($data)));
        return $data;
    }

    /** Notizbuch, in das Seiten ohne Ziel kommen (auf oberster Ebene stehen nur Notizbücher) */
    protected ?int $defaultNotebookID = null;

    protected function defaultNotebookID(): int
    {
        if (!$this->defaultNotebookID || !TextPage::get()->byID($this->defaultNotebookID)) {
            $this->defaultNotebookID = (int) $this->createPage('Testnotizbuch', 0, 'notebook')['ID'];
        }
        return $this->defaultNotebookID;
    }

    /**
     * Legt eine Seite an und liefert die API-Darstellung. Ohne $parentID landet
     * sie im Testnotizbuch, außer sie ist selbst ein Notizbuch.
     */
    protected function createPage(string $title, int $parentID = 0, string $type = 'document', ?Member $as = null, ?array $content = null): array
    {
        if (!$parentID && $type !== 'notebook') {
            $parentID = $this->defaultNotebookID();
        }
        $body = [
            'OrganizationID' => $this->org->ID,
            'ParentID'       => $parentID,
            'Title'          => $title,
            'Type'           => $type,
        ];
        if ($content !== null) {
            $body['Content'] = $content;
        }
        return $this->apiOk($as ?? $this->editor, 'POST', 'store', $body)['data']['page'];
    }

    /** Dokument aus Absätzen (je ein String) */
    protected static function doc(string ...$paragraphs): array
    {
        return [
            'type'    => 'doc',
            'content' => array_map(fn ($text) => [
                'type'    => 'paragraph',
                'content' => [['type' => 'text', 'text' => $text]],
            ], $paragraphs),
        ];
    }

    /** IDs der Seiten im Baum, den $as sieht */
    protected function treeIDs(Member $as): array
    {
        $ids = array_column($this->apiOk($as, 'GET', '?organization=' . $this->org->ID)['pages'], 'ID');
        // Das Testnotizbuch ist nur Behälter, die Tests prüfen die Seiten darin
        return array_values(array_diff($ids, [$this->defaultNotebookID]));
    }

    /** Ältere Seite auf oberster Ebene ohne Notizbuch (über die API nicht mehr anlegbar) */
    protected function createLegacyRootPage(string $title, string $type = 'document'): TextPage
    {
        $page = TextPage::create([
            'OrganizationID' => $this->org->ID,
            'ParentID'       => 0,
            'Title'          => $title,
            'Type'           => $type,
            'CreatedByID'    => $this->editor->ID,
        ]);
        $page->write();
        return $page;
    }
}
