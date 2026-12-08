<?php

namespace App\Tests\Text;

use App\Text\Export\TextExporter;
use App\Text\Import\TextImporter;
use App\Text\TextAccess;
use App\Text\TextContent;
use App\Text\TextPage;

/**
 * Import von CSV, Markdown, JSON und ZIP (Docmost, Notion).
 */
class TextImportTest extends TextApiTestCase
{
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    private function file(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'import-test-');
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;
        return $path;
    }

    /** @param array<string, string> $entries */
    private function zip(array $entries): string
    {
        $path = tempnam(sys_get_temp_dir(), 'import-zip-');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $this->tempFiles[] = $path;
        return $path;
    }

    private function importer(int $parentID = 0): TextImporter
    {
        TextAccess::reset();
        return new TextImporter(TextAccess::for($this->editor, $this->org), $this->editor, $parentID);
    }

    private static function page(string $title): TextPage
    {
        return TextPage::get()->filter('Title', $title)->first();
    }

    public function testCsvBecomesSheet(): void
    {
        $csv = mb_convert_encoding("Gerät;Anzahl\nScheinwerfer;4\n\"Kabel; lang\";20\n", 'Windows-1252', 'UTF-8');
        $result = $this->importer()->import($this->file($csv), 'Inventur.csv');

        $this->assertSame(1, $result['created']);
        $page = self::page('Inventur');
        $this->assertSame('sheet', $page->Type);
        $cells = (array) $page->contentDoc()['cells'];
        $this->assertSame('Gerät', $cells['A1']['v']);
        $this->assertSame('Kabel; lang', $cells['A3']['v']);
        $this->assertSame(1, $page->contentDoc()['freezeRows']);
    }

    public function testMarkdownFile(): void
    {
        $md = "# Aufbau Licht\n\nDie **Traverse** zuerst.\n\n- [x] Kabel\n- [ ] Spots\n\n| Kanal | Gerät |\n| --- | --- |\n| 1 | Spot |\n\n<script>alert(1)</script>\n";
        $parent = $this->createPage('Technik');
        $result = $this->importer($parent['ID'])->import($this->file($md), 'aufbau.md');

        $page = self::page('Aufbau Licht');
        $this->assertSame((int) $parent['ID'], (int) $page->ParentID);
        $types = array_column($page->contentDoc()['content'], 'type');
        $this->assertSame(['paragraph', 'taskList', 'table'], array_slice($types, 0, 3));
        // Rohes <script> wird von CommonMark (GFM) entschärft und bleibt reiner Text
        $last = end($page->contentDoc()['content']);
        $this->assertSame(['type' => 'text', 'text' => '<script>alert(1)</script>'], $last['content'][0]);
        $this->assertSame($page->ID, $result['pages'][0]['ID']);
    }

    public function testDocmostZip(): void
    {
        $zip = $this->zip([
            'Handbuch.md'                 => "Start. Siehe [Licht](Handbuch/Licht.md).\n",
            'Handbuch/Licht.md'           => "# Licht\n\n![Plan](files/plan.png)\n\nZurück zum [Handbuch](../Handbuch.md).\n",
            'Handbuch/files/plan.png'     => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='),
            'Ohne Seite/Kostüme.md'       => "Liste\n",
        ]);
        $result = $this->importer()->import($zip, 'docmost-export.zip');

        $this->assertSame(4, $result['created'], 'Handbuch, Licht, Ordner "Ohne Seite", Kostüme');
        $handbuch = self::page('Handbuch');
        $licht = self::page('Licht');
        $this->assertSame((int) $handbuch->ID, (int) $licht->ParentID);
        $this->assertSame('folder', self::page('Ohne Seite')->Icon);
        $this->assertSame((int) self::page('Ohne Seite')->ID, (int) self::page('Kostüme')->ParentID);

        // Links zwischen den Seiten werden Seitenlinks
        $this->assertSame([(int) $licht->ID], TextContent::collectIds($handbuch->contentDoc(), 'pageId'));
        $this->assertSame([(int) $handbuch->ID], TextContent::collectIds($licht->contentDoc(), 'pageId'));
        // Ohne Bunny-Speicher kein Bild, aber ein Hinweis
        $this->assertSame(1, $result['skippedImages']);
        $this->assertNotEmpty($result['warnings']);
    }

    public function testNotionZip(): void
    {
        $id1 = str_repeat('a', 32);
        $id2 = str_repeat('b', 32);
        $id3 = str_repeat('c', 32);
        $inner = $this->zip([
            "Projekt $id1.md"                       => "# Projekt\n\nAufgaben: [Aufgaben](Projekt%20$id1/Aufgaben%20$id2.csv)\n",
            "Projekt $id1/Aufgaben $id2.csv"        => "Name,Status\nAufbau,offen\n",
            "Projekt $id1/Aufgaben $id2" . '_all.csv' => "Name,Status,Wer\nAufbau,offen,Anna\n",
            "Projekt $id1/Aufgaben $id2/Aufbau $id3.md" => "# Aufbau\n\nStatus: offen\n",
        ]);
        // Notion packt große Exporte in Teil-ZIPs
        $outer = $this->zip(['Export-123-Part-1.zip' => file_get_contents($inner)]);
        $this->importer()->import($outer, 'Export-123.zip');

        $projekt = self::page('Projekt');
        $aufgaben = self::page('Aufgaben');
        $aufbau = self::page('Aufbau');
        $this->assertSame('sheet', $aufgaben->Type);
        $this->assertSame((int) $projekt->ID, (int) $aufgaben->ParentID);
        $this->assertSame((int) $aufgaben->ID, (int) $aufbau->ParentID);
        $this->assertSame('Anna', ((array) $aufgaben->contentDoc()['cells'])['C2']['v'], '_all.csv mit allen Spalten');
        $this->assertSame([(int) $aufgaben->ID], TextContent::collectIds($projekt->contentDoc(), 'pageId'));
    }

    public function testJsonRoundTripWithScriptRoles(): void
    {
        $page = $this->createPage('Hamlet', 0, 'script');
        $role = $this->apiOk($this->editor, 'POST', 'roleStore', ['PageID' => $page['ID'], 'Title' => 'Ophelia'], 'skript')['data']['role'];
        $this->apiOk($this->editor, 'PUT', 'update/' . $page['ID'], ['Content' => ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'attrs' => ['roleIds' => [$role['ID']]], 'content' => [['type' => 'text', 'text' => 'Mein Prinz']]],
        ]]]);
        $this->createPage('Notizen', $page['ID'], 'document', null, self::doc('Unterseite'));

        TextAccess::reset();
        $export = (new TextExporter(TextAccess::for($this->editor, $this->org)))->export(TextPage::get()->byID($page['ID']), 'json', true);
        $result = $this->importer()->import($this->file($export['body']), 'Hamlet.json');

        $this->assertSame(2, $result['created']);
        $copy = TextPage::get()->byID($result['pages'][0]['ID']);
        $this->assertSame('script', $copy->Type);
        $newRole = $copy->ScriptRoles()->first();
        $this->assertSame('Ophelia', $newRole->Title);
        $this->assertNotSame((int) $role['ID'], (int) $newRole->ID);
        $this->assertSame([(int) $newRole->ID], $copy->contentDoc()['content'][0]['attrs']['roleIds']);
        $this->assertSame(1, TextPage::get()->filter('ParentID', $copy->ID)->count());
    }

    public function testRejectsUnknownFiles(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->importer()->import($this->file('x'), 'bild.exe');
    }
}
