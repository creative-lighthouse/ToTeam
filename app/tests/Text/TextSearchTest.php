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
}
