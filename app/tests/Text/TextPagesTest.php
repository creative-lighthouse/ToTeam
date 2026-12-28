<?php

namespace App\Tests\Text;

use App\Text\TextPage;
use App\Text\TextPageVersion;

/**
 * Seiten, Baum, Rechte, Sichtbarkeit, Konflikte, Versionen und Papierkorb.
 */
class TextPagesTest extends TextApiTestCase
{
    public function testEditorCreatesPagesReaderOnlyReads(): void
    {
        $page = $this->createPage('Handbuch', 0, 'document', null, self::doc('Hallo Welt'));
        $this->assertSame('Handbuch', $page['Title']);
        $this->assertTrue($page['CanEdit']);

        $asReader = $this->apiOk($this->reader, 'GET', 'page/' . $page['ID'])['page'];
        $this->assertFalse($asReader['CanEdit']);
        $this->assertSame('Hallo Welt', $asReader['Content']['content'][0]['content'][0]['text']);

        $denied = $this->api($this->reader, 'POST', 'store', ['OrganizationID' => $this->org->ID, 'Title' => 'X']);
        $this->assertSame(403, $denied['_status']);
        $denied = $this->api($this->reader, 'PUT', 'update/' . $page['ID'], ['Title' => 'Neu']);
        $this->assertSame(403, $denied['_status']);
    }

    public function testOutsiderAndDisabledTotem(): void
    {
        $page = $this->createPage('Intern');
        $this->assertSame(404, $this->api($this->outsider, 'GET', 'page/' . $page['ID'])['_status']);
        $this->assertSame(404, $this->api($this->outsider, 'GET', 'page?hash=' . $page['Hash'])['_status']);

        // Totem aus: auch Mitglieder sehen nichts mehr
        $this->org->EnableSkript = false;
        $this->org->write();
        $this->assertSame(404, $this->api($this->admin, 'GET', 'page/' . $page['ID'])['_status']);
        $this->assertSame([], $this->apiOk($this->admin, 'GET', '')['organizations']);
    }

    public function testContentIsSanitizedOnSave(): void
    {
        $page = $this->createPage('Seite');
        $result = $this->apiOk($this->editor, 'PUT', 'update/' . $page['ID'], [
            'BaseVersion' => $page['Version'],
            'Content' => ['type' => 'doc', 'content' => [
                ['type' => 'paragraph', 'attrs' => ['onclick' => 'alert(1)'], 'content' => [
                    ['type' => 'text', 'text' => 'x', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']]]],
                ]],
                ['type' => 'iframe', 'attrs' => ['src' => 'https://evil.com']],
            ]],
        ])['data']['page'];
        $this->assertSame([['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'x']]]], $result['Content']['content']);
        $this->assertSame('x', TextPage::get()->byID($page['ID'])->PlainText);
    }

    public function testTreeAndMove(): void
    {
        $a = $this->createPage('A');
        $b = $this->createPage('B');
        $a1 = $this->createPage('A1', $a['ID']);
        $this->assertEqualsCanonicalizing([$a['ID'], $b['ID'], $a1['ID']], $this->treeIDs($this->reader));

        // B unter A, vor A1
        $this->apiOk($this->editor, 'POST', 'move/' . $b['ID'], ['ParentID' => $a['ID'], 'OrderedIDs' => [$b['ID'], $a1['ID']]]);
        $this->assertSame($a['ID'], (int) TextPage::get()->byID($b['ID'])->ParentID);
        $this->assertSame(0, (int) TextPage::get()->byID($b['ID'])->SortOrder);
        $this->assertSame(1, (int) TextPage::get()->byID($a1['ID'])->SortOrder);

        // Zyklus: A unter A1
        $cycle = $this->api($this->editor, 'POST', 'move/' . $a['ID'], ['ParentID' => $a1['ID'], 'OrderedIDs' => [$a['ID']]]);
        $this->assertSame(400, $cycle['_status']);

        $this->assertSame(403, $this->api($this->reader, 'POST', 'move/' . $a1['ID'], ['ParentID' => $b['ID'], 'OrderedIDs' => [$a1['ID']]])['_status']);
    }

    public function testVisibilityIsInherited(): void
    {
        $board = $this->createPage('Vorstand');
        $sub = $this->createPage('Protokolle', $board['ID']);
        $open = $this->createPage('Offen');

        $this->apiOk($this->admin, 'PUT', 'visibility/' . $board['ID'], ['RoleIDs' => [$this->editorRole->ID]]);

        $this->assertEqualsCanonicalizing([$board['ID'], $sub['ID'], $open['ID']], $this->treeIDs($this->editor));
        $this->assertSame([$open['ID']], $this->treeIDs($this->reader));
        $this->assertSame(404, $this->api($this->reader, 'GET', 'page/' . $sub['ID'])['_status']);
        // Admins sehen immer alles
        $this->assertCount(3, $this->treeIDs($this->admin));

        $subPage = $this->apiOk($this->editor, 'GET', 'page/' . $sub['ID'])['page'];
        $this->assertTrue($subPage['RestrictedByAncestor']);

        // Wer nicht Admin ist, kann sich nicht selbst aussperren
        $lockout = $this->api($this->editor, 'PUT', 'visibility/' . $open['ID'], ['RoleIDs' => [$this->memberRole->ID]]);
        $this->assertSame(400, $lockout['_status']);
        // Rollen fremder Organisationen gibt es hier nicht
        $foreign = \App\Teams\OrgRole::get()->exclude('OrganizationID', $this->org->ID)->first();
        $this->assertSame(400, $this->api($this->admin, 'PUT', 'visibility/' . $open['ID'], ['RoleIDs' => [$foreign->ID]])['_status']);
    }

    public function testConflictWarning(): void
    {
        $page = $this->createPage('Gemeinsam');
        $v = $page['Version'];

        $this->apiOk($this->editor, 'PUT', 'update/' . $page['ID'], ['BaseVersion' => $v, 'Content' => self::doc('Eddi war hier')]);

        // Admin speichert auf altem Stand
        $conflict = $this->api($this->admin, 'PUT', 'update/' . $page['ID'], ['BaseVersion' => $v, 'Content' => self::doc('Ada war hier')]);
        $this->assertSame(409, $conflict['_status']);
        $this->assertTrue($conflict['conflict']);
        $this->assertSame('Eddi war hier', $conflict['page']['Content']['content'][0]['content'][0]['text']);

        // Bewusst überschreiben
        $forced = $this->apiOk($this->admin, 'PUT', 'update/' . $page['ID'], ['BaseVersion' => $v, 'Force' => true, 'Content' => self::doc('Ada war hier')]);
        $this->assertSame($v + 2, $forced['data']['page']['Version']);

        // Nur das Icon ändern löst keinen Konflikt aus
        $this->apiOk($this->editor, 'PUT', 'update/' . $page['ID'], ['BaseVersion' => $v, 'Icon' => '🚀']);
    }

    public function testVersionsAndRestore(): void
    {
        $page = $this->createPage('Versioniert', 0, 'document', null, self::doc('Eins'));
        $this->apiOk($this->editor, 'PUT', 'update/' . $page['ID'], ['Content' => self::doc('Zwei')]);
        // Derselbe Autor innerhalb kurzer Zeit: letzte Version wird fortgeschrieben
        $versions = $this->apiOk($this->reader, 'GET', 'versions/' . $page['ID'])['versions'];
        $this->assertCount(1, $versions);

        // Anderer Autor: neue Version
        $this->apiOk($this->admin, 'PUT', 'update/' . $page['ID'], ['Content' => self::doc('Drei')]);
        $versions = $this->apiOk($this->reader, 'GET', 'versions/' . $page['ID'])['versions'];
        $this->assertCount(2, $versions);
        $older = end($versions);
        $this->assertSame('Zwei', $this->apiOk($this->reader, 'GET', 'version/' . $older['ID'])['version']['Content']['content'][0]['content'][0]['text']);

        $this->assertSame(403, $this->api($this->reader, 'POST', 'restoreVersion/' . $older['ID'])['_status']);
        $restored = $this->apiOk($this->editor, 'POST', 'restoreVersion/' . $older['ID'])['data']['page'];
        $this->assertSame('Zwei', $restored['Content']['content'][0]['content'][0]['text']);
        $this->assertSame(3, TextPageVersion::get()->filter('PageID', $page['ID'])->count());
    }

    public function testTrashRestoreAndPurge(): void
    {
        $parent = $this->createPage('Eltern');
        $child = $this->createPage('Kind', $parent['ID']);
        $other = $this->createPage('Bleibt');

        $this->apiOk($this->editor, 'DELETE', 'remove/' . $parent['ID']);
        $this->assertSame([$other['ID']], $this->treeIDs($this->editor));
        $this->assertSame(410, $this->api($this->editor, 'PUT', 'update/' . $child['ID'], ['Title' => 'x'])['_status']);

        $trash = $this->apiOk($this->editor, 'GET', 'trash/' . $this->org->ID)['pages'];
        $this->assertSame([$parent['ID']], array_column($trash, 'ID'));
        $this->assertSame(1, $trash[0]['ChildCount']);
        $this->assertSame(403, $this->api($this->reader, 'GET', 'trash/' . $this->org->ID)['_status']);

        // Nur die Wurzel des Löschvorgangs lässt sich wiederherstellen
        $this->assertSame(400, $this->api($this->editor, 'POST', 'restore/' . $child['ID'])['_status']);
        $this->apiOk($this->editor, 'POST', 'restore/' . $parent['ID']);
        $this->assertEqualsCanonicalizing([$parent['ID'], $child['ID'], $other['ID']], $this->treeIDs($this->editor));

        // Endgültig löschen nur aus dem Papierkorb
        $this->assertSame(400, $this->api($this->editor, 'DELETE', 'purge/' . $parent['ID'])['_status']);
        $this->apiOk($this->editor, 'DELETE', 'remove/' . $parent['ID']);
        $this->apiOk($this->editor, 'DELETE', 'purge/' . $parent['ID']);
        $this->assertNull(TextPage::get()->byID($child['ID']));
        $this->assertSame(0, TextPageVersion::get()->filter('PageID', [$parent['ID'], $child['ID']])->count());
    }

    public function testTrashIsPurgedAfterRetention(): void
    {
        $page = $this->createPage('Alt');
        $this->apiOk($this->editor, 'DELETE', 'remove/' . $page['ID']);
        $record = TextPage::get()->byID($page['ID']);
        $record->DeletedAt = date('Y-m-d H:i:s', time() - (TextPage::TRASH_DAYS + 1) * 86400);
        $record->write();

        $this->assertSame([], $this->apiOk($this->editor, 'GET', 'trash/' . $this->org->ID)['pages']);
        $this->assertNull(TextPage::get()->byID($page['ID']));
    }

    public function testCannotTrashHiddenSubpages(): void
    {
        $parent = $this->createPage('Öffentlich');
        $hidden = $this->createPage('Geheim', $parent['ID'], 'document', $this->admin);
        $this->apiOk($this->admin, 'PUT', 'visibility/' . $hidden['ID'], ['RoleIDs' => [$this->adminRole->ID]]);

        $this->assertSame(403, $this->api($this->editor, 'DELETE', 'remove/' . $parent['ID'])['_status']);
    }

    public function testPageLinksResolveForViewer(): void
    {
        $target = $this->createPage('Ziel');
        $page = $this->createPage('Quelle', 0, 'document', null, ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'pageLink', 'attrs' => ['pageId' => $target['ID']]]]],
        ]]);
        $this->assertSame('Ziel', $page['Links'][(string) $target['ID']]['Title']);
        $this->assertStringContainsString('Ziel', TextPage::get()->byID($page['ID'])->PlainText);

        $this->apiOk($this->admin, 'PUT', 'visibility/' . $target['ID'], ['RoleIDs' => [$this->adminRole->ID]]);
        $asReader = $this->apiOk($this->reader, 'GET', 'page/' . $page['ID'])['page'];
        $this->assertNull($asReader['Links'][(string) $target['ID']]);
    }
}
