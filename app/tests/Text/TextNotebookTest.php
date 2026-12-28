<?php

namespace App\Tests\Text;

use App\Teams\OrgEvent;
use App\Text\TextPage;
use App\Text\TextPageFavorite;

/**
 * Favoriten, Startseite und Notizbücher.
 */
class TextNotebookTest extends TextApiTestCase
{
    public function testFavoritesArePersonal(): void
    {
        $a = $this->createPage('Handbuch');
        $b = $this->createPage('Liste');

        $this->assertFalse($a['IsFavorite']);
        $this->assertSame([$a['ID']], $this->apiOk($this->reader, 'POST', 'favorite/' . $a['ID'], ['Favorite' => true])['data']['favorites']);
        $this->assertSame([$a['ID'], $b['ID']], $this->apiOk($this->reader, 'POST', 'favorite/' . $b['ID'], ['Favorite' => true])['data']['favorites']);
        $this->assertTrue($this->apiOk($this->reader, 'GET', 'page/' . $a['ID'])['page']['IsFavorite']);

        // Andere sehen ihre eigenen Favoriten
        $this->assertSame([], $this->apiOk($this->editor, 'GET', '?organization=' . $this->org->ID)['favorites']);
        $this->assertSame([$a['ID'], $b['ID']], $this->apiOk($this->reader, 'GET', '?organization=' . $this->org->ID)['favorites']);

        // Ausschalten, unsichtbare und gelöschte fallen raus
        $this->apiOk($this->reader, 'POST', 'favorite/' . $b['ID'], ['Favorite' => false]);
        $this->apiOk($this->admin, 'PUT', 'visibility/' . $a['ID'], ['RoleIDs' => [$this->adminRole->ID]]);
        $this->assertSame([], $this->apiOk($this->reader, 'GET', '?organization=' . $this->org->ID)['favorites']);

        $this->apiOk($this->admin, 'DELETE', 'remove/' . $a['ID']);
        $this->apiOk($this->admin, 'DELETE', 'purge/' . $a['ID']);
        $this->assertSame(0, TextPageFavorite::get()->filter('PageID', $a['ID'])->count());
    }

    public function testNotebookStaysTopLevelAndHoldsPages(): void
    {
        $notebook = $this->createPage('Regiebuch', 0, 'notebook');
        $this->assertSame('book-open', $notebook['Icon']);
        $child = $this->createPage('Probe 1', $notebook['ID']);
        $this->assertSame($notebook['ID'], $child['ParentID']);
        $this->assertSame(1, $this->apiOk($this->editor, 'GET', 'page/' . $notebook['ID'])['page']['TypeData']['PageCount']);

        // Notizbücher nicht verschachteln
        $other = $this->createPage('Anderes');
        $this->assertSame(400, $this->api($this->editor, 'POST', 'store', ['OrganizationID' => $this->org->ID, 'ParentID' => $other['ID'], 'Title' => 'X', 'Type' => 'notebook'])['_status']);
        $this->assertSame(400, $this->api($this->editor, 'POST', 'move/' . $notebook['ID'], ['ParentID' => $other['ID'], 'OrderedIDs' => [$notebook['ID']]])['_status']);
        $this->assertSame(400, $this->api($this->editor, 'POST', 'convert/' . $child['ID'], ['Type' => 'notebook'])['_status']);

        // Ältere Seite oben (Legacy) → Notizbuch; zurück geht nicht, oben stehen nur Notizbücher
        $legacy = $this->createLegacyRootPage('Alt oben');
        $this->assertSame('notebook', $this->apiOk($this->editor, 'POST', 'convert/' . $legacy->ID, ['Type' => 'notebook'])['data']['page']['Type']);
        $this->assertSame(400, $this->api($this->editor, 'POST', 'convert/' . $legacy->ID, ['Type' => 'document'])['_status']);
    }

    public function testPagesBelongToNotebooks(): void
    {
        $notebook = $this->createPage('Regiebuch', 0, 'notebook');
        $page = $this->createPage('Szene', $notebook['ID']);

        // Neue Seiten nur in Notizbüchern
        $root = $this->api($this->editor, 'POST', 'store', ['OrganizationID' => $this->org->ID, 'ParentID' => 0, 'Title' => 'Lose', 'Type' => 'document']);
        $this->assertSame(400, $root['_status']);
        $this->assertStringContainsString('Notizbuch', $root['error']);

        // Nicht auf die oberste Ebene verschieben
        $this->assertSame(400, $this->api($this->editor, 'POST', 'move/' . $page['ID'], ['ParentID' => 0, 'OrderedIDs' => [$page['ID']]])['_status']);

        // Ältere Seiten oben bleiben umsortierbar und lassen sich in ein Notizbuch holen
        $a = $this->createLegacyRootPage('Alt A');
        $b = $this->createLegacyRootPage('Alt B');
        $this->apiOk($this->editor, 'POST', 'move/' . $b->ID, ['ParentID' => 0, 'OrderedIDs' => [$notebook['ID'], $b->ID, $a->ID]]);
        $this->apiOk($this->editor, 'POST', 'move/' . $a->ID, ['ParentID' => $notebook['ID'], 'OrderedIDs' => [$page['ID'], $a->ID]]);
        $this->assertSame($notebook['ID'], (int) TextPage::get()->byID($a->ID)->ParentID);
    }

    public function testNotebookEvents(): void
    {
        $notebook = $this->createPage('Regiebuch', 0, 'notebook');
        $event = OrgEvent::create(['Title' => 'Theaterwoche', 'OrganizationID' => $this->org->ID]);
        $event->write();
        $foreign = OrgEvent::create(['Title' => 'Fremd', 'OrganizationID' => OrgEvent::get()->first() ? 999999 : 0]);
        $foreign->write();

        $options = $this->apiOk($this->editor, 'GET', 'pageEvents/' . $notebook['ID']);
        $this->assertContains((int) $event->ID, array_column($options['events'], 'ID'));
        $this->assertSame([], $options['selected']);

        $this->assertSame(403, $this->api($this->reader, 'PUT', 'pageEvents/' . $notebook['ID'], ['EventIDs' => [$event->ID]])['_status']);
        $this->assertSame(400, $this->api($this->editor, 'PUT', 'pageEvents/' . $notebook['ID'], ['EventIDs' => [$foreign->ID]])['_status']);
        $page = $this->apiOk($this->editor, 'PUT', 'pageEvents/' . $notebook['ID'], ['EventIDs' => [$event->ID]])['data']['page'];
        $this->assertSame('Theaterwoche', $page['TypeData']['Events'][0]['Title']);

        $onEvent = $this->apiOk($this->reader, 'GET', 'eventNotebooks/' . $event->ID)['notebooks'];
        $this->assertSame([$notebook['ID']], array_column($onEvent, 'ID'));
        $this->assertSame(404, $this->api($this->outsider, 'GET', 'eventNotebooks/' . $event->ID)['_status']);

        $doc = $this->createPage('Kein Notizbuch');
        $this->assertSame(400, $this->api($this->editor, 'PUT', 'pageEvents/' . $doc['ID'], ['EventIDs' => []])['_status']);
    }

    public function testHome(): void
    {
        $notebook = $this->createPage('Regiebuch', 0, 'notebook');
        $first = $this->createPage('Alt', $notebook['ID'], 'document', null, self::doc('Erster Text'));
        $second = $this->createPage('Neu', $notebook['ID'], 'document', null, self::doc('Zweiter Text'));
        // LastEdited eindeutig machen
        \SilverStripe\ORM\DB::prepared_query('UPDATE "TextPage" SET "LastEdited" = ? WHERE "ID" = ?', ['2020-01-01 10:00:00', $first['ID']]);
        $secret = $this->createPage('Geheim', 0, 'notebook', $this->admin);
        $this->apiOk($this->admin, 'PUT', 'visibility/' . $secret['ID'], ['RoleIDs' => [$this->adminRole->ID]]);

        $home = $this->apiOk($this->reader, 'GET', 'home?organization=' . $this->org->ID);
        $recentIDs = array_column($home['recent'], 'ID');
        $this->assertNotContains($secret['ID'], $recentIDs);
        $this->assertSame($first['ID'], end($recentIDs), 'Älteste zuletzt');
        $neu = array_values(array_filter($home['recent'], fn ($r) => $r['ID'] === $second['ID']))[0];
        $this->assertSame('Regiebuch', $neu['Path']);
        $this->assertSame('Zweiter Text', $neu['Excerpt']);
        $this->assertSame([$notebook['ID']], array_column($home['notebooks'], 'ID'));
        $this->assertSame(2, $home['notebooks'][0]['PageCount']);

        $this->assertSame(403, $this->api($this->outsider, 'GET', 'home?organization=' . $this->org->ID)['_status']);
    }
}
