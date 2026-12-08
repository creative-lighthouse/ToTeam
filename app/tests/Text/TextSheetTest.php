<?php

namespace App\Tests\Text;

use App\Text\TextPage;
use App\Text\TextSheet;

/**
 * Tabellen-Seiten: Format, Bereinigung, Suche.
 */
class TextSheetTest extends TextApiTestCase
{
    public function testRefs(): void
    {
        $this->assertSame('A', TextSheet::colName(0));
        $this->assertSame('Z', TextSheet::colName(25));
        $this->assertSame('AA', TextSheet::colName(26));
        $this->assertSame('AZ', TextSheet::colName(51));
        $this->assertSame([0, 0], TextSheet::parseRef('A1'));
        $this->assertSame([9, 27], TextSheet::parseRef('AB10'));
        $this->assertNull(TextSheet::parseRef('A0'));
        $this->assertNull(TextSheet::parseRef('1A'));
    }

    public function testCreateSaveAndSanitize(): void
    {
        $page = $this->createPage('Inventur', 0, 'sheet');
        $this->assertSame('sheet', $page['Content']['type']);
        $this->assertSame(TextSheet::DEFAULT_ROWS, $page['Content']['rows']);
        $this->assertSame('sheet', $page['Icon']);

        $saved = $this->apiOk($this->editor, 'PUT', 'update/' . $page['ID'], ['Content' => [
            'type' => 'sheet', 'rows' => 50, 'cols' => 5, 'freezeRows' => 1,
            'colWidths' => ['0' => 200, '9' => 100, 'x' => 5],
            'cells' => [
                'A1' => ['v' => 'Gerät', 's' => ['b' => 1, 'bg' => '#FFEE00', 'c' => 'red; background:url(x)', 'al' => 'middle']],
                'B1' => ['v' => 'Anzahl'],
                'A2' => ['v' => 'Scheinwerfer'],
                'B2' => ['v' => 12],
                'B3' => ['v' => '=SUMME(B2:B2)', 'c' => '12'],
                'A3' => ['v' => 'nicht formel', 'c' => 'ignoriert'],
                'Z99' => ['v' => 'außerhalb'],
                'B4' => ['v' => '<script>alert(1)</script>'],
                'foo' => ['v' => 'kaputt'],
            ],
        ]])['data']['page'];

        $cells = $saved['Content']['cells'];
        $this->assertSame(['b' => 1, 'bg' => '#ffee00'], $cells['A1']['s']);
        $this->assertSame('12', $cells['B2']['v']);
        $this->assertSame('12', $cells['B3']['c']);
        $this->assertArrayNotHasKey('c', $cells['A3']);
        $this->assertArrayNotHasKey('Z99', $cells);
        $this->assertArrayNotHasKey('foo', $cells);
        $this->assertSame(['0' => 200], $saved['Content']['colWidths']);
        // Text bleibt Text — das Frontend gibt Zellen nur als Text aus
        $this->assertSame('<script>alert(1)</script>', $cells['B4']['v']);

        $plain = TextPage::get()->byID($page['ID'])->PlainText;
        $this->assertStringContainsString("Scheinwerfer\t12", $plain);
        $this->assertStringContainsString("12", explode("\n", $plain)[2]);
    }

    public function testNotConvertible(): void
    {
        $page = $this->createPage('Liste', 0, 'sheet');
        $this->assertSame(400, $this->api($this->editor, 'POST', 'convert/' . $page['ID'], ['Type' => 'document'])['_status']);
    }

    public function testFromRows(): void
    {
        $sheet = TextSheet::fromRows([['Name', 'Rolle'], ['Anna', 'Hamlet'], ['', 'Geist']]);
        $this->assertSame(1, $sheet['freezeRows']);
        $cells = (array) $sheet['cells'];
        $this->assertSame(['v' => 'Name', 's' => ['b' => 1]], $cells['A1']);
        $this->assertSame('Geist', $cells['B3']['v']);
        $this->assertArrayNotHasKey('A3', $cells);
        $this->assertSame([['Name', 'Rolle'], ['Anna', 'Hamlet'], ['', 'Geist']], TextSheet::toRows($sheet));
    }
}
