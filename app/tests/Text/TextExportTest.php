<?php

namespace App\Tests\Text;

use App\Auth\JwtHelper;
use App\Text\TextAccess;
use SilverStripe\Control\Director;
use SilverStripe\Security\Member;

/**
 * Export als PDF, Markdown, JSON, CSV und XLSX.
 */
class TextExportTest extends TextApiTestCase
{
    /** @return array{status: int, type: string, disposition: string, body: string} */
    private function download(Member $as, int $pageID, string $format, bool $children = false): array
    {
        TextAccess::reset();
        $response = Director::test(
            'api/v1/notes/export/' . $pageID . '?format=' . $format . ($children ? '&children=1' : ''),
            [],
            null,
            'GET',
            null,
            ['Authorization' => 'Bearer ' . JwtHelper::issueAccessToken((int) $as->ID)]
        );
        return [
            'status'      => $response->getStatusCode(),
            'type'        => (string) $response->getHeader('Content-Type'),
            'disposition' => (string) $response->getHeader('Content-Disposition'),
            'body'        => (string) $response->getBody(),
        ];
    }

    private function zipEntries(string $body): array
    {
        $file = tempnam(sys_get_temp_dir(), 'test-zip-');
        file_put_contents($file, $body);
        $zip = new \ZipArchive();
        $zip->open($file);
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($file);
        return $entries;
    }

    public function testDocumentFormats(): void
    {
        $doc = ['type' => 'doc', 'content' => [
            ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Aufbau']]],
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'fett', 'marks' => [['type' => 'bold']]]]],
            ['type' => 'taskList', 'content' => [['type' => 'taskItem', 'attrs' => ['checked' => true], 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Kabel']]]]]]],
            ['type' => 'table', 'content' => [
                ['type' => 'tableRow', 'content' => [
                    ['type' => 'tableHeader', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Kanal']]]]],
                    ['type' => 'tableHeader', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Gerät']]]]],
                ]],
                ['type' => 'tableRow', 'content' => [
                    ['type' => 'tableCell', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => '1']]]]],
                    ['type' => 'tableCell', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Spot; links']]]]],
                ]],
            ]],
        ]];
        $page = $this->createPage('Technik', 0, 'document', null, $doc);
        $this->assertSame(['pdf', 'json', 'md', 'csv'], $page['ExportFormats']);

        $pdf = $this->download($this->reader, $page['ID'], 'pdf');
        $this->assertSame(200, $pdf['status']);
        $this->assertStringStartsWith('%PDF', $pdf['body']);
        $this->assertStringContainsString('Technik.pdf', $pdf['disposition']);

        $md = $this->download($this->reader, $page['ID'], 'md')['body'];
        $this->assertStringContainsString("# Technik\n", $md);
        $this->assertStringContainsString('## Aufbau', $md);
        $this->assertStringContainsString('**fett**', $md);
        $this->assertStringContainsString('- [x] Kabel', $md);
        $this->assertStringContainsString('| Kanal | Gerät |', $md);

        $csv = $this->download($this->reader, $page['ID'], 'csv')['body'];
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString("Kanal;Gerät\n1;\"Spot; links\"", $csv);

        $json = json_decode($this->download($this->reader, $page['ID'], 'json')['body'], true);
        $this->assertSame('toteam-text', $json['format']);
        $this->assertSame('Technik', $json['page']['title']);
        $this->assertSame('heading', $json['page']['content']['content'][0]['type']);

        $this->assertSame(400, $this->download($this->reader, $page['ID'], 'xlsx')['status']);
        $this->assertSame(404, $this->download($this->outsider, $page['ID'], 'pdf')['status']);
    }

    public function testScriptCsvAndMarkdown(): void
    {
        $page = $this->createPage('Hamlet', 0, 'script');
        $role = $this->apiOk($this->editor, 'POST', 'roleStore', ['PageID' => $page['ID'], 'Title' => 'Hamlet'], 'skript')['data']['role'];
        $this->apiOk($this->editor, 'PUT', 'update/' . $page['ID'], ['Content' => ['type' => 'doc', 'content' => [
            ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Akt 1']]],
            ['type' => 'paragraph', 'attrs' => ['roleIds' => [$role['ID']]], 'content' => [['type' => 'text', 'text' => 'Sein oder nicht sein']]],
            ['type' => 'paragraph', 'attrs' => ['isDirection' => true], 'content' => [['type' => 'text', 'text' => 'Ab.']]],
        ]]]);

        $csv = $this->download($this->reader, $page['ID'], 'csv')['body'];
        $this->assertStringContainsString("Nr.;Rolle;Text;Regieanweisung\n;;\"Akt 1\";\n1;Hamlet;\"Sein oder nicht sein\";\n;;;Ab.", $csv);

        $md = $this->download($this->reader, $page['ID'], 'md')['body'];
        $this->assertStringContainsString('**Hamlet:** Sein oder nicht sein', $md);
        $this->assertStringContainsString('*Ab.*', $md);
    }

    public function testSheetFormats(): void
    {
        $page = $this->createPage('Liste', 0, 'sheet');
        $this->apiOk($this->editor, 'PUT', 'update/' . $page['ID'], ['Content' => [
            'type' => 'sheet', 'rows' => 10, 'cols' => 3,
            'cells' => [
                'A1' => ['v' => 'Gerät', 's' => ['b' => 1]], 'B1' => ['v' => 'Preis'],
                'A2' => ['v' => 'Spot'], 'B2' => ['v' => '129,90', 's' => ['f' => 'currency']],
                'B3' => ['v' => '=SUMME(B2:B2)', 'c' => '129,90 €'],
            ],
        ]]);
        $formats = $this->apiOk($this->reader, 'GET', 'page/' . $page['ID'])['page']['ExportFormats'];
        $this->assertSame(['pdf', 'json', 'csv', 'xlsx'], $formats);

        $csv = $this->download($this->reader, $page['ID'], 'csv')['body'];
        $this->assertStringContainsString("Gerät;Preis\nSpot;129,90\n;\"129,90 €\"", $csv);

        $xlsx = $this->download($this->reader, $page['ID'], 'xlsx');
        $this->assertSame(200, $xlsx['status']);
        $entries = $this->zipEntries($xlsx['body']);
        $this->assertArrayHasKey('xl/worksheets/sheet1.xml', $entries);
        $this->assertStringContainsString('129.9', $entries['xl/worksheets/sheet1.xml']);

        $this->assertStringStartsWith('%PDF', $this->download($this->reader, $page['ID'], 'pdf')['body']);
        $this->assertSame(400, $this->download($this->reader, $page['ID'], 'md')['status']);
    }

    public function testChildrenAsZipWithoutHiddenPages(): void
    {
        $parent = $this->createPage('Handbuch', 0, 'document', null, self::doc('Oben'));
        $this->createPage('Licht', $parent['ID'], 'document', null, self::doc('Unten'));
        $secret = $this->createPage('Geheim', $parent['ID'], 'document', $this->admin, self::doc('Psst'));
        $this->apiOk($this->admin, 'PUT', 'visibility/' . $secret['ID'], ['RoleIDs' => [$this->adminRole->ID]]);

        $zip = $this->download($this->reader, $parent['ID'], 'md', true);
        $this->assertStringContainsString('Handbuch.zip', $zip['disposition']);
        $entries = $this->zipEntries($zip['body']);
        $this->assertEqualsCanonicalizing(['Handbuch.md', 'Handbuch/Licht.md'], array_keys($entries));

        $json = json_decode($this->download($this->reader, $parent['ID'], 'json', true)['body'], true);
        $this->assertSame(['Licht'], array_column($json['page']['children'], 'title'));

        $adminZip = $this->zipEntries($this->download($this->admin, $parent['ID'], 'md', true)['body']);
        $this->assertArrayHasKey('Handbuch/Geheim.md', $adminZip);
    }
}
