<?php

namespace App\Tests\Text;

/**
 * Volltextsuche. Ohne Transaktion, weil InnoDB-FULLTEXT nur festgeschriebene
 * Zeilen findet.
 */
class TextSearchTest extends TextApiTestCase
{
    protected $usesTransactions = false;

    public function testSearchFindsVisiblePagesOnly(): void
    {
        $light = $this->createPage('Lichttechnik', 0, 'document', null, self::doc('Die Scheinwerfer hängen an der Traverse.'));
        $secret = $this->createPage('Vorstandssache', 0, 'document', null, self::doc('Traverse kaufen?'));
        $this->apiOk($this->admin, 'PUT', 'visibility/' . $secret['ID'], ['RoleIDs' => [$this->adminRole->ID]]);

        $ids = fn ($member, $q) => array_column($this->apiOk($member, 'GET', 'search?q=' . urlencode($q))['results'], 'ID');

        $this->assertSame([$light['ID']], $ids($this->reader, 'traverse'));
        $this->assertEqualsCanonicalizing([$light['ID'], $secret['ID']], $ids($this->admin, 'Traverse'));
        // Präfix und Titel
        $this->assertSame([$light['ID']], $ids($this->reader, 'Scheinwerf'));
        $this->assertSame([$light['ID']], $ids($this->reader, 'licht'));
        // Kurze Wörter per LIKE, mehrere Wörter müssen alle passen
        $this->assertSame([$light['ID']], $ids($this->reader, 'an Traverse'));
        $this->assertSame([], $ids($this->reader, 'Traverse Nebelmaschine'));
        $this->assertSame([], $ids($this->outsider, 'Traverse'));

        // Gelöschte Seiten nicht
        $this->apiOk($this->editor, 'DELETE', 'remove/' . $light['ID']);
        $this->assertSame([], $ids($this->reader, 'Traverse'));
    }

    public function testMatchesSnippetsAndOccurrences(): void
    {
        $text = 'Die Traverse hängt links. ' . str_repeat('Füllwort ', 30) . 'Rechts hängt noch eine traverse aus Alu.';
        $result = \App\Controllers\Api\TextApiController::matches($text, ['traverse']);

        $this->assertSame(2, $result['count']);
        $this->assertCount(2, $result['snippets'], 'Weit auseinander: zwei Ausschnitte');
        $this->assertSame(['term' => 'traverse', 'occurrence' => 1], array_intersect_key($result['snippets'][1], ['term' => 1, 'occurrence' => 1]));
        $hits = array_values(array_filter($result['snippets'][0]['parts'], fn ($p) => $p['hit']));
        $this->assertSame('Traverse', $hits[0]['text'], 'Originalschreibweise bleibt');
        $this->assertStringStartsWith('…', $result['snippets'][1]['parts'][0]['text']);

        // Nah beieinander: ein Ausschnitt mit beiden Wörtern markiert
        $near = \App\Controllers\Api\TextApiController::matches('Licht und Ton am Pult', ['licht', 'pult']);
        $this->assertCount(1, $near['snippets']);
        $this->assertSame(['Licht', 'Pult'], array_column(array_filter($near['snippets'][0]['parts'], fn ($p) => $p['hit']), 'text'));
    }

    public function testSearchReturnsMatches(): void
    {
        $page = $this->createPage('Aufbau', 0, 'document', null, self::doc('Erst die Traverse, dann die Traverse prüfen.'));
        $result = $this->apiOk($this->reader, 'GET', 'search?q=traverse')['results'][0];
        $this->assertSame($page['ID'], $result['ID']);
        $this->assertSame(2, $result['Matches']['count']);
        $this->assertSame(0, $result['Matches']['snippets'][0]['occurrence']);
    }
}
