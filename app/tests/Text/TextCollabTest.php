<?php

namespace App\Tests\Text;

use App\Auth\JwtHelper;
use App\Text\TextAccess;
use App\Text\TextPage;
use SilverStripe\Control\Director;
use SilverStripe\Core\Environment;

/**
 * Interne API für den Hocuspocus-Dienst (Echtzeit-Bearbeitung).
 */
class TextCollabTest extends TextApiTestCase
{
    private const SECRET = 'test-secret-0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        Environment::setEnv('TEXT_COLLAB_SECRET', self::SECRET);
        Environment::setEnv('TEXT_COLLAB_URL', 'wss://collab.example.test');
        Environment::setEnv('TEXT_COLLAB_INTERNAL_URL', '');
    }

    protected function tearDown(): void
    {
        Environment::setEnv('TEXT_COLLAB_SECRET', '');
        Environment::setEnv('TEXT_COLLAB_URL', '');
        parent::tearDown();
    }

    private function collab(string $action, array $body, ?string $secret = self::SECRET): array
    {
        TextAccess::reset();
        $headers = $secret === null ? [] : ['X-Collab-Secret' => $secret];
        $response = Director::test('api/v1/textcollab/' . $action, [], null, 'POST', json_encode($body), $headers);
        $data = json_decode((string) $response->getBody(), true) ?? [];
        $data['_status'] = $response->getStatusCode();
        return $data;
    }

    public function testSecretRequired(): void
    {
        $page = $this->createPage('Live');
        $this->assertSame(403, $this->collab('load', ['pageId' => $page['ID']], null)['_status']);
        $this->assertSame(403, $this->collab('load', ['pageId' => $page['ID']], 'falsch-falsch-falsch-falsch')['_status']);
        Environment::setEnv('TEXT_COLLAB_SECRET', 'kurz');
        $this->assertSame(403, $this->collab('load', ['pageId' => $page['ID']], 'kurz')['_status'], 'Zu kurzes Geheimnis = aus');
    }

    public function testAuthChecksTokenAndRights(): void
    {
        $page = $this->createPage('Live');
        $token = fn ($member) => JwtHelper::issueAccessToken((int) $member->ID);

        $editor = $this->collab('auth', ['token' => $token($this->editor), 'pageId' => $page['ID']]);
        $this->assertTrue($editor['ok']);
        $this->assertTrue($editor['canEdit']);
        $this->assertSame((int) $this->editor->ID, $editor['user']['id']);
        $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $editor['user']['color']);

        $reader = $this->collab('auth', ['token' => $token($this->reader), 'pageId' => $page['ID']]);
        $this->assertTrue($reader['ok']);
        $this->assertFalse($reader['canEdit']);

        $this->assertSame(403, $this->collab('auth', ['token' => $token($this->outsider), 'pageId' => $page['ID']])['_status']);
        $this->assertSame(403, $this->collab('auth', ['token' => 'kaputt', 'pageId' => $page['ID']])['_status']);

        // Rechteänderung während der Sitzung
        $this->apiOk($this->admin, 'PUT', 'visibility/' . $page['ID'], ['RoleIDs' => [$this->editorRole->ID]]);
        $access = $this->collab('access', ['pageId' => $page['ID'], 'memberIds' => [$this->editor->ID, $this->reader->ID]])['access'];
        $this->assertSame(['canView' => true, 'canEdit' => true], $access[(string) $this->editor->ID]);
        $this->assertSame(['canView' => false, 'canEdit' => false], $access[(string) $this->reader->ID]);
    }

    public function testLoadAndStore(): void
    {
        $page = $this->createPage('Live', 0, 'document', null, self::doc('Alter Stand'));

        // Ohne Yjs-Stand: JSON zum einmaligen Umwandeln
        $load = $this->collab('load', ['pageId' => $page['ID']]);
        $this->assertNull($load['state']);
        $this->assertSame('Alter Stand', $load['content']['content'][0]['content'][0]['text']);

        $store = $this->collab('store', [
            'pageId'   => $page['ID'],
            'state'    => base64_encode('yjs-binary'),
            'content'  => ['type' => 'doc', 'content' => [
                ['type' => 'paragraph', 'attrs' => ['onclick' => 'x'], 'content' => [['type' => 'text', 'text' => 'Neuer Stand']]],
            ]],
            'memberId' => $this->reader->ID,
        ]);
        $this->assertTrue($store['changed']);

        $record = TextPage::get()->byID($page['ID']);
        $this->assertSame(base64_encode('yjs-binary'), $record->YjsState);
        $this->assertSame([['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Neuer Stand']]]], $record->contentDoc()['content']);
        $this->assertSame('Neuer Stand', $record->PlainText);
        $this->assertSame((int) $this->reader->ID, (int) $record->LastEditedByID);
        $this->assertSame($page['Version'] + 1, (int) $record->Version);

        // Mit Yjs-Stand: nur noch der Stand
        $load = $this->collab('load', ['pageId' => $page['ID']]);
        $this->assertSame(base64_encode('yjs-binary'), $load['state']);
        $this->assertNull($load['content']);

        // Gleicher Inhalt: keine neue Version
        $again = $this->collab('store', ['pageId' => $page['ID'], 'state' => base64_encode('yjs-2'), 'content' => $record->contentDoc()]);
        $this->assertFalse($again['changed']);
    }

    public function testServerSideChangesResetYjsState(): void
    {
        $page = $this->createPage('Live', 0, 'document', null, self::doc('Eins'));
        $this->collab('store', ['pageId' => $page['ID'], 'state' => base64_encode('yjs'), 'content' => self::doc('Zwei')]);

        // Version wiederherstellen → Yjs-Stand weg, Hocuspocus lädt neu aus dem JSON
        $versions = $this->apiOk($this->editor, 'GET', 'versions/' . $page['ID'])['versions'];
        $this->apiOk($this->editor, 'POST', 'restoreVersion/' . end($versions)['ID']);
        $this->assertNull(TextPage::get()->byID($page['ID'])->YjsState);
    }

    public function testSheetsAreNotLive(): void
    {
        $page = $this->createPage('Tabelle', 0, 'sheet');
        $this->assertFalse($page['Collab']['live']);
        $this->assertSame('page-' . $page['ID'], $page['Collab']['document']);
        $load = $this->collab('load', ['pageId' => $page['ID']]);
        $this->assertFalse($load['live']);
        $this->assertTrue($this->collab('store', ['pageId' => $page['ID'], 'state' => base64_encode('x'), 'content' => null])['skipped']);
        $this->assertSame('sheet', TextPage::get()->byID($page['ID'])->contentDoc()['type']);
    }

    public function testCollabInfoOnlyWhenConfigured(): void
    {
        $page = $this->createPage('Live');
        $this->assertSame('wss://collab.example.test', $page['Collab']['url']);
        $this->assertTrue($page['Collab']['live']);
        Environment::setEnv('TEXT_COLLAB_URL', '');
        $this->assertNull($this->apiOk($this->editor, 'GET', 'page/' . $page['ID'])['page']['Collab']);
    }
}
