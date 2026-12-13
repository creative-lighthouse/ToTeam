<?php

namespace App\Text\Import;

use App\Controllers\Api\TextApiController;
use App\Photos\PhotoStorageConfig;
use App\Skript\ScriptRole;
use App\Text\HtmlToContent;
use App\Text\TextAccess;
use App\Text\TextPage;
use App\Text\TextSheet;
use League\CommonMark\GithubFlavoredMarkdownConverter;
use SilverStripe\Security\Member;
use ZipArchive;

/**
 * Importiert Dateien als Text-Seiten unter einer Elternseite (oder oben):
 *
 *  - CSV  → Tabellen-Seite (Trennzeichen ; , oder Tab, UTF-8 oder Windows-1252)
 *  - Markdown (.md) → Dokument
 *  - ZIP  → Seitenbaum aus Markdown-Dateien: "Titel.md" + Ordner "Titel/" mit
 *           Unterseiten (so exportieren Docmost, Notion und ToTeam selbst).
 *           Notion: die angehängten IDs ("Titel 1a2b…") werden entfernt,
 *           Datenbanken (CSV) werden Tabellen-Seiten, Teil-ZIPs werden gelesen.
 *           Bilder kommen in den Bunny-Speicher der Organisation, Links auf
 *           andere importierte Seiten werden Seitenlinks.
 *  - JSON → Export von ToTeam (inkl. Skript-Rollen und Tabellen)
 *
 * ZIP-Inhalte werden direkt aus dem Archiv gelesen, nie entpackt — Bilder
 * liegen nur kurz als temporäre Datei für den Upload auf der Platte.
 */
class TextImporter
{
    public const MAX_ENTRIES = 5000;
    public const MAX_TOTAL_BYTES = 500 * 1024 * 1024;
    private const NOTION_ID = '/\s+[0-9a-f]{32}$/i';

    private int $created = 0;
    private int $skippedImages = 0;
    private array $warnings = [];
    private ?bool $hasStorage = null;
    /** @var TextPage[] */
    private array $roots = [];

    public function __construct(private TextAccess $access, private Member $member, private int $parentID = 0)
    {
    }

    /**
     * @return array{created: int, pages: array<int, array{ID: int, Hash: string, Title: string}>, skippedImages: int, warnings: string[]}
     * @throws \InvalidArgumentException bei unbekanntem oder kaputtem Format
     */
    public function import(string $path, string $fileName): array
    {
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $title = self::titleFromName($fileName);

        match ($extension) {
            'csv'           => $this->roots[] = $this->createSheet($title, self::parseCsv((string) file_get_contents($path)), $this->parentID),
            'md', 'markdown', 'txt' => $this->importMarkdownFile($path, $title),
            'json'          => $this->importJson((string) file_get_contents($path)),
            'zip'           => $this->importZip($path),
            default         => throw new \InvalidArgumentException('Unterstützt werden CSV, Markdown (.md), JSON (ToTeam-Export) und ZIP (Docmost, Notion, Markdown).'),
        };

        return [
            'created'       => $this->created,
            'pages'         => array_map(fn (TextPage $p) => ['ID' => (int) $p->ID, 'Hash' => $p->Hash, 'Title' => $p->Title], $this->roots),
            'skippedImages' => $this->skippedImages,
            'warnings'      => array_values(array_unique($this->warnings)),
        ];
    }

    // ── Seiten anlegen ──────────────────────────────────────────────────

    private function createPage(string $title, string $type, int $parentID, ?string $icon = null): TextPage
    {
        if (!$this->access->canEditType($type)) {
            $label = TextPage::typeFor($type)?->label() ?? $type;
            throw new \InvalidArgumentException("Du darfst keine Seiten vom Typ „{$label}“ anlegen.");
        }
        $page = TextPage::create([
            'OrganizationID' => $this->access->org->ID,
            'ParentID'       => $parentID,
            'Title'          => mb_substr(trim($title) ?: 'Importierte Seite', 0, 255),
            'Type'           => $type,
            'Icon'           => $icon,
            'CreatedByID'    => $this->member->ID,
            'LastEditedByID' => $this->member->ID,
        ]);
        $page->write();
        $this->created++;
        return $page;
    }

    private function finish(TextPage $page, array|string|null $content): void
    {
        $page->setContentDoc($content);
        $page->write();
        $page->snapshot($this->member, true);
    }

    private function createSheet(string $title, array $rows, int $parentID): TextPage
    {
        $page = $this->createPage($title, 'sheet', $parentID);
        $this->finish($page, TextSheet::fromRows($rows));
        return $page;
    }

    // ── Dateinamen ──────────────────────────────────────────────────────

    /** "Bühnenplan 1a2b…32.md" → "Bühnenplan" */
    public static function titleFromName(string $name): string
    {
        $base = pathinfo(basename($name), PATHINFO_FILENAME);
        $base = preg_replace('/_all$/', '', $base) ?? $base;
        $base = preg_replace(self::NOTION_ID, '', $base) ?? $base;
        return trim(str_replace('_', ' ', $base)) ?: 'Importierte Seite';
    }

    // ── CSV ─────────────────────────────────────────────────────────────

    public static function parseCsv(string $data): array
    {
        $data = self::toUtf8(preg_replace('/^\xEF\xBB\xBF/', '', $data) ?? $data);
        $firstLine = strtok($data, "\n") ?: '';
        $delimiter = ';';
        $best = -1;
        foreach ([';', ',', "\t"] as $candidate) {
            $count = substr_count($firstLine, $candidate);
            if ($count > $best) {
                $best = $count;
                $delimiter = $candidate;
            }
        }
        $handle = fopen('php://temp', 'w+');
        fwrite($handle, $data);
        rewind($handle);
        $rows = [];
        while (($row = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
            if ($row === [null]) {
                $rows[] = [];
                continue;
            }
            $rows[] = $row;
            if (count($rows) >= TextSheet::MAX_ROWS) {
                break;
            }
        }
        fclose($handle);
        return $rows;
    }

    private static function toUtf8(string $text): string
    {
        return mb_check_encoding($text, 'UTF-8') ? $text : (mb_convert_encoding($text, 'UTF-8', 'Windows-1252') ?: $text);
    }

    // ── Markdown ────────────────────────────────────────────────────────

    private function importMarkdownFile(string $path, string $title): void
    {
        [$heading, $markdown] = self::splitTitle(self::toUtf8((string) file_get_contents($path)));
        $page = $this->createPage($heading ?? $title, 'document', $this->parentID);
        $this->finish($page, $this->markdownToDoc($markdown, $page));
        $this->roots[] = $page;
    }

    /** "# Titel" in der ersten Zeile wird zum Seitentitel */
    private static function splitTitle(string $markdown): array
    {
        $markdown = preg_replace('/^\xEF\xBB\xBF/', '', $markdown) ?? $markdown;
        // YAML-Frontmatter (manche Exporte) weglassen
        $markdown = preg_replace('/\A---\n.*?\n---\n/s', '', $markdown) ?? $markdown;
        if (preg_match('/\A\s*#\s+(.+?)\s*#*\s*(\n|$)/', $markdown, $m)) {
            return [trim($m[1]), substr($markdown, strlen($m[0]))];
        }
        return [null, $markdown];
    }

    private static function markdownToHtml(string $markdown): string
    {
        $converter = new GithubFlavoredMarkdownConverter([
            'html_input'         => 'allow', // Notion/Docmost nutzen HTML-Schnipsel; bereinigt wird danach per Allowlist
            'allow_unsafe_links' => false,
        ]);
        // ==Markierung== (Docmost/Obsidian) als <mark>
        $markdown = preg_replace('/==([^=\n]+)==/', '<mark>$1</mark>', $markdown) ?? $markdown;
        return (string) $converter->convert($markdown);
    }

    /**
     * @param callable|null $resolveImage (src, alt) → imageId|null
     * @param callable|null $resolveLink  href → pageId|null
     */
    private function markdownToDoc(string $markdown, TextPage $page, ?callable $resolveImage = null, ?callable $resolveLink = null): array
    {
        $resolveImage ??= function (string $src) {
            // Einzelne Datei: externe Bilder lassen sich nicht übernehmen
            $this->skippedImages++;
            return null;
        };
        return (new HtmlToContent($resolveImage, $resolveLink))->toDoc(self::markdownToHtml($markdown));
    }

    // ── JSON (ToTeam-Export) ────────────────────────────────────────────

    private function importJson(string $json): void
    {
        $data = json_decode($json, true);
        if (!is_array($data) || ($data['format'] ?? null) !== 'toteam-text' || !is_array($data['page'] ?? null)) {
            throw new \InvalidArgumentException('Das ist kein JSON-Export aus ToTeam.');
        }
        $this->roots[] = $this->importJsonPage($data['page'], $this->parentID);
    }

    private function importJsonPage(array $data, int $parentID): TextPage
    {
        $type = TextPage::typeFor((string) ($data['type'] ?? '')) ? (string) $data['type'] : 'document';
        $page = $this->createPage((string) ($data['title'] ?? ''), $type, $parentID, is_string($data['icon'] ?? null) ? $data['icon'] : null);

        $content = $data['content'] ?? null;
        if ($type === 'script' && is_array($content)) {
            // Rollen neu anlegen und die IDs im Inhalt umschreiben
            $map = [];
            foreach ((array) ($data['roles'] ?? []) as $i => $role) {
                $new = ScriptRole::create([
                    'PageID'      => $page->ID,
                    'Title'       => mb_substr((string) ($role['title'] ?? 'Rolle'), 0, 255),
                    'Description' => (string) ($role['description'] ?? ''),
                    'SortOrder'   => $i,
                ]);
                $new->write();
                $map[(int) ($role['id'] ?? 0)] = (int) $new->ID;
            }
            $content = self::remapRoles($content, $map);
        }
        if (is_array($content) && $type !== 'sheet' && str_contains(json_encode($content), '"imageId"')) {
            $this->warnings[] = 'Bilder sind im JSON-Export nicht enthalten und fehlen deshalb.';
        }
        $this->finish($page, $content);

        foreach ((array) ($data['children'] ?? []) as $child) {
            if (is_array($child)) {
                $this->importJsonPage($child, (int) $page->ID);
            }
        }
        return $page;
    }

    private static function remapRoles(array $node, array $map): array
    {
        if (isset($node['attrs']['roleIds']) && is_array($node['attrs']['roleIds'])) {
            $node['attrs']['roleIds'] = array_values(array_filter(array_map(fn ($id) => $map[(int) $id] ?? null, $node['attrs']['roleIds'])));
        }
        if (isset($node['content']) && is_array($node['content'])) {
            $node['content'] = array_map(fn ($child) => is_array($child) ? self::remapRoles($child, $map) : $child, $node['content']);
        }
        return $node;
    }

    // ── ZIP (Docmost, Notion, Markdown-Ordner) ──────────────────────────

    private function importZip(string $path): void
    {
        $files = $this->readZip($path);
        if (!$files) {
            throw new \InvalidArgumentException('Das ZIP enthält keine Markdown- oder CSV-Dateien.');
        }

        // Einen gemeinsamen Hülle-Ordner ohne eigene Seite (z.B. "Export-…/") weglassen
        $paths = array_keys($files);
        $first = explode('/', $paths[0])[0];
        $allInside = count(array_filter($paths, fn ($p) => str_starts_with($p, $first . '/'))) === count($paths);
        if ($allInside && !isset($files[$first . '.md'])) {
            $stripped = [];
            foreach ($files as $p => $content) {
                $stripped[substr($p, strlen($first) + 1)] = $content;
            }
            $files = $stripped;
        }

        // Seiten: .md und .csv (Notion: "Name_all.csv" geht vor "Name.csv")
        $docs = [];
        foreach (array_keys($files) as $p) {
            $ext = strtolower(pathinfo($p, PATHINFO_EXTENSION));
            if ($ext === 'md' || $ext === 'markdown') {
                $docs[self::stripExt($p)] = ['path' => $p, 'kind' => 'md'];
            } elseif ($ext === 'csv') {
                $key = preg_replace('/_all$/', '', self::stripExt($p));
                if (!isset($docs[$key]) || str_ends_with(self::stripExt($p), '_all')) {
                    $docs[$key] = ['path' => $p, 'kind' => 'csv'];
                }
            }
        }
        if (!$docs) {
            throw new \InvalidArgumentException('Das ZIP enthält keine Markdown- oder CSV-Dateien.');
        }

        // Pass 1: Seiten anlegen, Eltern zuerst (nach Tiefe sortiert)
        uksort($docs, fn ($a, $b) => (substr_count($a, '/') <=> substr_count($b, '/')) ?: strnatcasecmp($a, $b));
        $pages = [];       // Schlüssel (Pfad ohne Endung) → TextPage
        $folders = [];     // Ordner ohne eigene Seite → TextPage
        foreach ($docs as $key => $doc) {
            $parentID = $this->parentForKey($key, $pages, $folders);
            $title = self::titleFromName(basename($doc['path']));
            if ($doc['kind'] === 'md') {
                [$heading] = self::splitTitle(self::toUtf8($files[$doc['path']]));
                $title = $heading ?? $title;
            }
            $page = $this->createPage($title, $doc['kind'] === 'csv' ? 'sheet' : 'document', $parentID);
            $pages[$key] = $page;
            if ($parentID === $this->parentID) {
                $this->roots[] = $page;
            }
        }

        // Pass 2: Inhalte mit Bildern und Seitenlinks
        foreach ($docs as $key => $doc) {
            $page = $pages[$key];
            if ($doc['kind'] === 'csv') {
                $this->finish($page, TextSheet::fromRows(self::parseCsv($files[$doc['path']])));
                continue;
            }
            [, $markdown] = self::splitTitle(self::toUtf8($files[$doc['path']]));
            $dir = str_contains($doc['path'], '/') ? dirname($doc['path']) . '/' : '';
            $content = $this->markdownToDoc(
                $markdown,
                $page,
                fn (string $src, string $alt = '') => $this->zipImage($files, $dir, $src, $page),
                fn (string $href) => $this->zipLink($pages, $dir, $href)
            );
            $this->finish($page, $content);
        }
        foreach ($folders as $folder) {
            $this->finish($folder, null);
        }
    }

    /** Elternseite für "a/b/c": die Seite "a/b" (Datei "a/b.md"), sonst ein Ordner "b" darunter */
    private function parentForKey(string $key, array &$pages, array &$folders): int
    {
        if (!str_contains($key, '/')) {
            return $this->parentID;
        }
        $dir = dirname($key);
        if (isset($pages[$dir])) {
            return (int) $pages[$dir]->ID;
        }
        if (!isset($folders[$dir])) {
            $parentID = $this->parentForKey($dir, $pages, $folders);
            $folder = $this->createPage(self::titleFromName(basename($dir)), 'document', $parentID, 'folder');
            $folders[$dir] = $folder;
            if ($parentID === $this->parentID) {
                $this->roots[] = $folder;
            }
        }
        return (int) $folders[$dir]->ID;
    }

    /**
     * Dateien des ZIPs (Pfad → Inhalt), auch aus Teil-ZIPs (Notion "Part-1.zip").
     * Begrenzt nach Anzahl und Gesamtgröße.
     * @return array<string, string>
     */
    private function readZip(string $path, int $depth = 0): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \InvalidArgumentException('Das ZIP lässt sich nicht öffnen.');
        }
        if ($zip->numFiles > self::MAX_ENTRIES) {
            $zip->close();
            throw new \InvalidArgumentException('Das ZIP enthält zu viele Dateien.');
        }
        $files = [];
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $name = str_replace('\\', '/', (string) $stat['name']);
            // Ordner, versteckte Dateien und alles mit ".." überspringen
            if (str_ends_with($name, '/') || str_contains($name, '../') || str_starts_with(basename($name), '.') || str_starts_with($name, '__MACOSX/')) {
                continue;
            }
            $total += (int) $stat['size'];
            if ($total > self::MAX_TOTAL_BYTES) {
                $zip->close();
                throw new \InvalidArgumentException('Das ZIP ist entpackt zu groß (max. 500 MB).');
            }
            $content = $zip->getFromIndex($i);
            if ($content === false) {
                continue;
            }
            if ($depth === 0 && strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'zip') {
                $tmp = tempnam(sys_get_temp_dir(), 'toteam-import-');
                file_put_contents($tmp, $content);
                try {
                    $files += $this->readZip($tmp, 1);
                } finally {
                    @unlink($tmp);
                }
                continue;
            }
            $files[self::normalizePath($name)] = $content;
        }
        $zip->close();
        return $files;
    }

    private static function normalizePath(string $path): string
    {
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }
        return implode('/', $parts);
    }

    private static function stripExt(string $path): string
    {
        return preg_replace('/\.[^.\/]+$/', '', $path) ?? $path;
    }

    /** Relativer Verweis (aus Markdown) → Pfad im ZIP */
    private static function resolveRelative(string $dir, string $href): ?string
    {
        $href = trim($href);
        if ($href === '' || preg_match('#^([a-z]+:|//|\#)#i', $href)) {
            return null;
        }
        $href = rawurldecode(preg_replace('/[?#].*$/', '', $href) ?? $href);
        return self::normalizePath($dir . $href);
    }

    /** Bild aus dem ZIP in Bunny hochladen; ohne Speicher wird es übersprungen */
    private function zipImage(array $files, string $dir, string $src, TextPage $page): ?int
    {
        $path = self::resolveRelative($dir, $src);
        if (!$path || !isset($files[$path])) {
            $this->skippedImages++;
            return null;
        }
        if ($this->hasStorage === null) {
            $config = PhotoStorageConfig::forOrganization((int) $page->OrganizationID);
            $this->hasStorage = $config && $config->isComplete();
            if (!$this->hasStorage) {
                $this->warnings[] = 'Für die Organisation ist kein Bunny-Speicher eingerichtet — Bilder wurden nicht übernommen.';
            }
        }
        if (!$this->hasStorage) {
            $this->skippedImages++;
            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'toteam-img-');
        try {
            file_put_contents($tmp, $files[$path]);
            return (int) TextApiController::storeImage($page, $tmp, strlen($files[$path]), $this->member)->ID;
        } catch (\Throwable $e) {
            $this->skippedImages++;
            $this->warnings[] = 'Ein Bild konnte nicht übernommen werden: ' . $e->getMessage();
            return null;
        } finally {
            @unlink($tmp);
        }
    }

    /** Link auf eine andere Datei im ZIP → Seitenlink */
    private function zipLink(array $pages, string $dir, string $href): ?int
    {
        $path = self::resolveRelative($dir, $href);
        if (!$path) {
            return null;
        }
        $key = self::stripExt($path);
        $key = preg_replace('/_all$/', '', $key) ?? $key;
        return isset($pages[$key]) ? (int) $pages[$key]->ID : null;
    }
}
