<?php

namespace App\Text\Export;

use App\Photos\PhotoStorageConfig;
use App\Text\TextAccess;
use App\Text\TextContent;
use App\Text\TextImage;
use App\Text\TextPage;
use App\Text\TextProtocol;
use App\Text\TextSheet;
use App\Text\TextTimeline;
use Dompdf\Dompdf;
use Dompdf\Options;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options as XlsxOptions;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use ZipArchive;

/**
 * Export einer Text-Seite (optional mit Unterseiten) als PDF, Markdown, JSON,
 * CSV oder XLSX. Unterseiten, die der Nutzer nicht sehen darf, bleiben draußen.
 *
 * Markdown mit Bildern oder Unterseiten wird ein ZIP im Aufbau, den auch der
 * Import versteht (wie Docmost): "Titel.md", Unterseiten im Ordner "Titel/",
 * Bilder unter "files/". Die Dateien entstehen nur im Speicher bzw. als
 * temporäre Datei für die Dauer der Anfrage.
 */
class TextExporter
{
    public const FORMATS = [
        'pdf'  => ['label' => 'PDF', 'mime' => 'application/pdf'],
        'md'   => ['label' => 'Markdown', 'mime' => 'text/markdown; charset=utf-8'],
        'json' => ['label' => 'JSON', 'mime' => 'application/json; charset=utf-8'],
        'csv'  => ['label' => 'CSV', 'mime' => 'text/csv; charset=utf-8'],
        'xlsx' => ['label' => 'Excel (XLSX)', 'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
    ];

    /** @var array<int, string> Bild-ID → Dateiinhalt (Cache pro Export) */
    private array $imageData = [];

    public function __construct(private TextAccess $access)
    {
    }

    /** Welche Formate es für eine Seite gibt */
    public static function formatsFor(TextPage $page): array
    {
        // Pläne (Lageplan, Board, Sitzplan) haben keinen Text-Inhalt zum Exportieren
        if ($page->pageType() instanceof \App\Text\Types\PlanType) {
            return [];
        }
        // Zeitablauf: die Grafik lässt sich nicht als Text exportieren, die Punkte schon
        if ($page->Type === 'timeline') {
            return ['json', 'csv'];
        }
        $formats = ['pdf', 'json'];
        if ($page->Type === 'sheet') {
            $formats[] = 'csv';
            $formats[] = 'xlsx';
        } else {
            $formats[] = 'md';
            if ($page->Type === 'script' || ContentRenderer::tables($page->contentDoc())) {
                $formats[] = 'csv';
            }
        }
        return $formats;
    }

    /** Sichtbare, nicht gelöschte Unterseiten (direkte Kinder) */
    private function children(TextPage $page): array
    {
        $children = [];
        foreach (TextPage::live()->filter('ParentID', $page->ID) as $child) {
            if ($this->access->canView($child)) {
                $children[] = $child;
            }
        }
        return $children;
    }

    public static function fileName(string $title): string
    {
        $name = trim(preg_replace('/[^\p{L}\p{N} _.()-]+/u', '', $title) ?? '');
        $name = preg_replace('/\s+/', ' ', $name) ?? $name;
        return mb_substr($name, 0, 80) ?: 'Seite';
    }

    /**
     * @return array{filename: string, mime: string, body: string}
     * @throws \InvalidArgumentException wenn das Format für die Seite nicht passt
     */
    public function export(TextPage $page, string $format, bool $withChildren = false): array
    {
        if (!in_array($format, self::formatsFor($page), true)) {
            throw new \InvalidArgumentException('Dieses Format gibt es für diese Seite nicht');
        }
        $name = self::fileName((string) $page->Title);
        return match ($format) {
            'pdf'  => ['filename' => "$name.pdf", 'mime' => self::FORMATS['pdf']['mime'], 'body' => $this->pdf($page, $withChildren)],
            'json' => ['filename' => "$name.json", 'mime' => self::FORMATS['json']['mime'], 'body' => $this->json($page, $withChildren)],
            'csv'  => ['filename' => "$name.csv", 'mime' => self::FORMATS['csv']['mime'], 'body' => $this->csv($page)],
            'xlsx' => ['filename' => "$name.xlsx", 'mime' => self::FORMATS['xlsx']['mime'], 'body' => $this->xlsx($page)],
            'md'   => $this->markdownExport($page, $withChildren),
        };
    }

    // ── Gemeinsames ─────────────────────────────────────────────────────

    private function roleNames(TextPage $page): array
    {
        return $page->isScript() ? $page->ScriptRoles()->map('ID', 'Title')->toArray() : [];
    }

    /** Seitenlink: Titel (und Ziel, falls sichtbar) */
    private function pageLinkInfo(int $pageID, ?callable $href = null): ?array
    {
        $target = TextPage::get()->byID($pageID);
        if (!$target || $target->isTrashed() || !$this->access->canView($target)) {
            return null;
        }
        return ['title' => (string) $target->Title, 'href' => $href ? $href($target) : null];
    }

    /** Bilddatei aus Bunny (für PDF/ZIP); null, wenn nicht erreichbar */
    private function imageBytes(int $imageID): ?string
    {
        if (array_key_exists($imageID, $this->imageData)) {
            return $this->imageData[$imageID];
        }
        $image = TextImage::get()->byID($imageID);
        $page = $image ? $image->Page() : null;
        $config = $page && $page->exists() ? PhotoStorageConfig::forOrganization((int) $page->OrganizationID) : null;
        $bytes = null;
        if ($image && $config && $config->isComplete()) {
            try {
                $bytes = $config->client()->download($image->StoragePath);
            } catch (\RuntimeException) {
                $bytes = null;
            }
        }
        return $this->imageData[$imageID] = $bytes;
    }

    private static function imageExtension(int $imageID): string
    {
        $image = TextImage::get()->byID($imageID);
        return $image ? (pathinfo((string) $image->StoragePath, PATHINFO_EXTENSION) ?: 'jpg') : 'jpg';
    }

    // ── PDF ─────────────────────────────────────────────────────────────

    private function pdf(TextPage $page, bool $withChildren): string
    {
        $body = $this->pdfPage($page, 1);
        if ($withChildren) {
            $body .= $this->pdfChildren($page, 2);
        }
        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><style>' . self::PDF_CSS . '</style></head><body>' . $body . '</body></html>';

        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');
        $options->setChroot([sys_get_temp_dir()]);
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', $page->Type === 'sheet' ? 'landscape' : 'portrait');
        $dompdf->render();
        return (string) $dompdf->output();
    }

    private function pdfChildren(TextPage $page, int $depth): string
    {
        $html = '';
        foreach ($this->children($page) as $child) {
            $html .= '<div class="page-break"></div>' . $this->pdfPage($child, $depth) . $this->pdfChildren($child, $depth + 1);
        }
        return $html;
    }

    private function pdfPage(TextPage $page, int $depth): string
    {
        $e = [ContentRenderer::class, 'e'];
        $html = '<h1 class="page-title">' . $e((string) $page->Title) . '</h1>';

        $protocol = $page->Type === 'document' ? TextProtocol::apiData($page) : null;
        if ($protocol) {
            $present = array_map(fn ($a) => $a['Name'], array_filter($protocol['Attendees'], fn ($a) => $a['Present']));
            $absent = array_map(fn ($a) => $a['Name'], array_filter($protocol['Attendees'], fn ($a) => !$a['Present']));
            $html .= '<table class="meta">'
                . '<tr><th>Datum</th><td>' . $e($protocol['ProtocolDate'] ? date('d.m.Y', strtotime($protocol['ProtocolDate'])) : '—') . '</td></tr>'
                . '<tr><th>Termin</th><td>' . $e((string) ($protocol['Appointment']['Title'] ?? '—')) . '</td></tr>'
                . '<tr><th>Anwesend</th><td>' . $e($present ? implode(', ', $present) : '—') . '</td></tr>'
                . ($absent ? '<tr><th>Abwesend</th><td>' . $e(implode(', ', $absent)) . '</td></tr>' : '')
                . '</table>';
        }

        if ($page->Type === 'sheet') {
            return $html . $this->sheetHtml($page->contentDoc());
        }

        $renderer = new ContentRenderer(
            function (int $id) {
                $bytes = $this->imageBytes($id);
                return $bytes ? 'data:' . (finfo_buffer(finfo_open(FILEINFO_MIME_TYPE), $bytes) ?: 'image/jpeg') . ';base64,' . base64_encode($bytes) : null;
            },
            fn (int $id) => $this->pageLinkInfo($id),
            $this->roleNames($page)
        );
        return $html . '<div class="content">' . $renderer->html($page->contentDoc(), $page->isScript()) . '</div>';
    }

    private function sheetHtml(array $sheet): string
    {
        $rows = TextSheet::toRows($sheet);
        if (!$rows) {
            return '<p class="empty">Leere Tabelle</p>';
        }
        $cells = (array) $sheet['cells'];
        $html = '<table class="sheet"><tr><th></th>';
        foreach (array_keys($rows[0]) as $c) {
            $html .= '<th>' . TextSheet::colName($c) . '</th>';
        }
        $html .= '</tr>';
        foreach ($rows as $r => $row) {
            $html .= '<tr><th>' . ($r + 1) . '</th>';
            foreach ($row as $c => $value) {
                $s = (array) (($cells[TextSheet::ref($r, $c)] ?? [])['s'] ?? []);
                $css = [];
                if (!empty($s['b'])) {
                    $css[] = 'font-weight:bold';
                }
                if (!empty($s['i'])) {
                    $css[] = 'font-style:italic';
                }
                if (!empty($s['st'])) {
                    $css[] = 'text-decoration:line-through';
                }
                if (!empty($s['al'])) {
                    $css[] = 'text-align:' . $s['al'];
                } elseif (is_numeric(str_replace([',', '.', ' ', '€', '%'], '', $value)) && $value !== '') {
                    $css[] = 'text-align:right';
                }
                if (!empty($s['c'])) {
                    $css[] = 'color:' . $s['c'];
                }
                if (!empty($s['bg'])) {
                    $css[] = 'background:' . $s['bg'];
                }
                $html .= '<td' . ($css ? ' style="' . implode(';', $css) . '"' : '') . '>' . nl2br(ContentRenderer::e($value)) . '</td>';
            }
            $html .= '</tr>';
        }
        return $html . '</table>';
    }

    private const PDF_CSS = <<<'CSS'
        @page { margin: 18mm 16mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 10.5pt; line-height: 1.45; color: #111; }
        .page-title { font-size: 20pt; margin: 0 0 8pt; }
        .page-break { page-break-before: always; }
        h1 { font-size: 16pt; } h2 { font-size: 14pt; } h3 { font-size: 12pt; } h4 { font-size: 11pt; }
        p { margin: 0 0 6pt; }
        blockquote { margin: 6pt 0; padding-left: 8pt; border-left: 3px solid #ccc; color: #444; }
        pre { background: #f4f4f4; padding: 6pt; font-size: 9pt; white-space: pre-wrap; }
        code { background: #f4f4f4; font-size: 9pt; }
        mark { background: #fff2a8; }
        .callout { border-left: 4px solid #4a86e8; background: #eef3fd; padding: 6pt 8pt; margin: 6pt 0; }
        .callout-warning { border-color: #e69138; background: #fdf1e2; }
        .callout-success { border-color: #6aa84f; background: #ecf5e8; }
        .callout-danger { border-color: #cc0000; background: #fbe9e9; }
        .decision { border: 2px solid #6aa84f; background: #ecf5e8; padding: 6pt 8pt; margin: 6pt 0; }
        .decision strong:first-child { display: block; font-size: 8pt; text-transform: uppercase; color: #38761d; }
        table.content-table, table.sheet, table.meta { border-collapse: collapse; width: 100%; margin: 6pt 0; }
        table.content-table td, table.content-table th, table.sheet td, table.sheet th { border: 1px solid #bbb; padding: 3pt 5pt; vertical-align: top; }
        table.content-table th, table.sheet th { background: #f1f3f4; }
        table.sheet { font-size: 8.5pt; }
        table.sheet th { color: #5f6368; font-weight: normal; text-align: center; }
        table.meta th { text-align: left; width: 22%; color: #555; font-weight: normal; padding: 2pt 6pt 2pt 0; }
        table.meta { margin-bottom: 12pt; }
        .script-row { width: 100%; border-collapse: collapse; margin-bottom: 4pt; }
        .script-role { width: 18%; font-size: 8.5pt; color: #555; vertical-align: top; }
        .script-line { width: 5%; font-size: 8pt; color: #999; text-align: right; vertical-align: top; padding-right: 6pt; }
        .script-direction { font-style: italic; text-align: center; color: #444; }
        .page-link { color: #1a73e8; }
        .image img { max-width: 100%; }
        ul.tasks { list-style: none; padding-left: 4pt; }
        .empty { color: #888; }
        CSS;

    // ── JSON ────────────────────────────────────────────────────────────

    private function json(TextPage $page, bool $withChildren): string
    {
        return json_encode([
            'format'   => 'toteam-text',
            'version'  => 1,
            'exported' => date('c'),
            'page'     => $this->jsonPage($page, $withChildren),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function jsonPage(TextPage $page, bool $withChildren): array
    {
        $data = [
            'title'      => $page->Title,
            'icon'       => $page->Icon,
            'type'       => $page->Type,
            'created'    => $page->Created,
            'lastEdited' => $page->LastEdited,
            'content'    => $page->contentDoc(),
        ];
        if ($page->isScript()) {
            $data['roles'] = array_map(fn ($role) => [
                'id'          => (int) $role->ID,
                'title'       => $role->Title,
                'description' => $role->Description,
            ], $page->ScriptRoles()->toArray());
        }
        $protocol = $page->Type === 'document' ? TextProtocol::apiData($page) : null;
        if ($protocol) {
            $data['protocol'] = [
                'date'        => $protocol['ProtocolDate'],
                'appointment' => $protocol['Appointment']['Title'] ?? null,
                'attendees'   => array_map(fn ($a) => ['name' => $a['Name'], 'present' => $a['Present']], $protocol['Attendees']),
            ];
        }
        if ($withChildren) {
            $data['children'] = array_map(fn ($child) => $this->jsonPage($child, true), $this->children($page));
        }
        return $data;
    }

    // ── CSV / XLSX ──────────────────────────────────────────────────────

    /** Zeilen für CSV: Tabelle, Skript-Zeilen oder die Tabellen eines Dokuments */
    public function rows(TextPage $page): array
    {
        if ($page->Type === 'sheet') {
            return TextSheet::toRows($page->contentDoc());
        }
        if ($page->Type === 'timeline') {
            return TextTimeline::toRows($page->contentDoc());
        }
        if ($page->isScript()) {
            $names = $this->roleNames($page);
            $rows = [['Nr.', 'Rolle', 'Text', 'Regieanweisung']];
            $line = 1;
            foreach ($page->contentDoc()['content'] ?? [] as $node) {
                $text = trim(TextContent::plainText(['type' => 'doc', 'content' => [$node]]));
                if ($text === '') {
                    continue;
                }
                if (($node['type'] ?? '') === 'heading') {
                    $rows[] = ['', '', $text, ''];
                    continue;
                }
                $isDirection = !empty($node['attrs']['isDirection']);
                $roles = array_filter(array_map(fn ($id) => $names[(int) $id] ?? null, $node['attrs']['roleIds'] ?? []));
                $rows[] = [$isDirection ? '' : (string) $line++, implode(', ', $roles), $isDirection ? '' : $text, $isDirection ? $text : ''];
            }
            return $rows;
        }
        $rows = [];
        foreach (ContentRenderer::tables($page->contentDoc()) as $i => $table) {
            if ($i > 0) {
                $rows[] = [];
            }
            array_push($rows, ...$table);
        }
        return $rows;
    }

    /** CSV mit Semikolon und BOM — öffnet sich so direkt richtig in deutschem Excel */
    private function csv(TextPage $page): string
    {
        $handle = fopen('php://temp', 'w+');
        fwrite($handle, "\xEF\xBB\xBF");
        foreach ($this->rows($page) as $row) {
            fputcsv($handle, $row, ';', '"', '');
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);
        return $csv;
    }

    private function xlsx(TextPage $page): string
    {
        $sheet = $page->contentDoc();
        $cells = (array) $sheet['cells'];
        $file = tempnam(sys_get_temp_dir(), 'toteam-xlsx-');
        try {
            $options = new XlsxOptions();
            foreach ((array) $sheet['colWidths'] as $col => $width) {
                // Pixel → Excel-Zeichenbreite (ungefähr)
                $options->setColumnWidth(max(4, round(((int) $width) / 7, 1)), (int) $col + 1);
            }
            $writer = new XlsxWriter($options);
            $writer->openToFile($file);
            $writer->getCurrentSheet()->setName(mb_substr(self::fileName((string) $page->Title), 0, 31));

            foreach (TextSheet::toRows($sheet) as $r => $values) {
                $rowCells = [];
                foreach ($values as $c => $value) {
                    $cell = (array) ($cells[TextSheet::ref($r, $c)] ?? []);
                    $raw = (string) ($cell['v'] ?? '');
                    $number = self::numericValue($raw);
                    $styled = self::xlsxStyle((array) ($cell['s'] ?? []));
                    $rowCells[] = $number !== null
                        ? \OpenSpout\Common\Entity\Cell::fromValue($number, $styled)
                        : \OpenSpout\Common\Entity\Cell::fromValue($value, $styled);
                }
                $writer->addRow(new Row($rowCells));
            }
            $writer->close();
            return (string) file_get_contents($file);
        } finally {
            @unlink($file);
        }
    }

    /** Zahl aus einer Eingabe (deutsch oder englisch), sonst null — Formeln bleiben Text (ihr Ergebnis) */
    private static function numericValue(string $raw): int|float|null
    {
        $s = str_replace([' ', "\u{a0}", '€'], '', trim($raw));
        if ($s === '' || str_starts_with($raw, '=')) {
            return null;
        }
        if (preg_match('/^[+-]?\d{1,3}(\.\d{3})+(,\d+)?$/', $s) || preg_match('/^[+-]?\d+,\d+$/', $s)) {
            $s = str_replace(['.', ','], ['', '.'], $s);
        }
        return is_numeric($s) ? $s + 0 : null;
    }

    private static function xlsxStyle(array $s): ?Style
    {
        if (!$s) {
            return null;
        }
        $style = new Style();
        if (!empty($s['b'])) {
            $style = $style->withFontBold(true);
        }
        if (!empty($s['i'])) {
            $style = $style->withFontItalic(true);
        }
        if (!empty($s['u'])) {
            $style = $style->withFontUnderline(true);
        }
        if (!empty($s['st'])) {
            $style = $style->withFontStrikethrough(true);
        }
        if (!empty($s['c'])) {
            $style = $style->withFontColor(strtoupper(ltrim($s['c'], '#')));
        }
        if (!empty($s['bg'])) {
            $style = $style->withBackgroundColor(strtoupper(ltrim($s['bg'], '#')));
        }
        if (!empty($s['wr'])) {
            $style = $style->withShouldWrapText(true);
        }
        $format = match ($s['f'] ?? null) {
            'number'   => '#,##0.00',
            'currency' => '#,##0.00 "€"',
            'percent'  => '0.00%',
            'date'     => 'dd.mm.yyyy',
            default    => null,
        };
        if ($format) {
            $style = $style->withFormat($format);
        }
        return $style;
    }

    // ── Markdown ────────────────────────────────────────────────────────

    /** Einzelne .md-Datei oder ZIP (bei Bildern oder Unterseiten) */
    private function markdownExport(TextPage $page, bool $withChildren): array
    {
        $name = self::fileName((string) $page->Title);
        $files = [];
        $this->markdownFiles($page, '', $withChildren, $files);

        if (count($files) === 1) {
            return ['filename' => "$name.md", 'mime' => self::FORMATS['md']['mime'], 'body' => reset($files)];
        }

        $zipPath = tempnam(sys_get_temp_dir(), 'toteam-md-');
        try {
            $zip = new ZipArchive();
            $zip->open($zipPath, ZipArchive::OVERWRITE);
            foreach ($files as $path => $content) {
                $zip->addFromString($path, $content);
            }
            $zip->close();
            return ['filename' => "$name.zip", 'mime' => 'application/zip', 'body' => (string) file_get_contents($zipPath)];
        } finally {
            @unlink($zipPath);
        }
    }

    /**
     * Sammelt die Dateien: "<dir>Titel.md", Unterseiten in "<dir>Titel/",
     * Bilder in "<dir>files/". Gleichnamige Geschwister bekommen " (2)".
     * @param array<string, string> $files
     */
    private function markdownFiles(TextPage $page, string $dir, bool $withChildren, array &$files): void
    {
        $base = self::fileName((string) $page->Title);
        $name = $base;
        for ($i = 2; isset($files[$dir . $name . '.md']); $i++) {
            $name = "$base ($i)";
        }

        $renderer = new ContentRenderer(
            function (int $id) use ($dir, &$files) {
                $bytes = $this->imageBytes($id);
                if (!$bytes) {
                    return null;
                }
                $file = 'files/bild-' . $id . '.' . self::imageExtension($id);
                $files[$dir . $file] = $bytes;
                return $file;
            },
            fn (int $id) => $this->pageLinkInfo($id),
            $this->roleNames($page)
        );

        if ($page->Type === 'sheet') {
            $markdown = '# ' . $page->Title . "\n\n" . ContentRenderer::markdownTable(TextSheet::toRows($page->contentDoc())) . "\n";
        } else {
            $markdown = '# ' . $page->Title . "\n\n" . $renderer->markdown($page->contentDoc());
        }
        $files[$dir . $name . '.md'] = $markdown;

        if ($withChildren) {
            foreach ($this->children($page) as $child) {
                $this->markdownFiles($child, $dir . $name . '/', true, $files);
            }
        }
    }
}
