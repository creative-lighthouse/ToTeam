<?php

namespace App\Text\Export;

/**
 * Wandelt ein TipTap-Dokument (bereits bereinigt, siehe TextContent) in
 * Markdown oder HTML um — für Export (Markdown, PDF) und Skripte.
 *
 * Bilder und Seitenlinks löst der Aufrufer auf:
 *  - $imageSrc(imageId): string|null — Pfad/URL für das Bild (oder null = weglassen)
 *  - $pageLink(pageId): array{title: string, href: ?string}|null
 *  - $roleNames: [roleId => Titel] für Skripte (Sprecher vor dem Absatz)
 */
class ContentRenderer
{
    /** @var callable|null */
    private $imageSrc;
    /** @var callable|null */
    private $pageLink;

    public function __construct(?callable $imageSrc = null, ?callable $pageLink = null, private array $roleNames = [])
    {
        $this->imageSrc = $imageSrc;
        $this->pageLink = $pageLink;
    }

    // ── Markdown ────────────────────────────────────────────────────────

    public function markdown(array $doc): string
    {
        $blocks = [];
        foreach ($doc['content'] ?? [] as $node) {
            $md = $this->mdBlock($node, '');
            if ($md !== null) {
                $blocks[] = $md;
            }
        }
        return rtrim(implode("\n\n", $blocks)) . "\n";
    }

    private function mdBlock(array $node, string $indent): ?string
    {
        $type = $node['type'] ?? '';
        $prefix = $this->mdScriptPrefix($node);
        switch ($type) {
            case 'paragraph':
                $text = $this->mdInline($node['content'] ?? []);
                if (!empty($node['attrs']['isDirection'])) {
                    return $indent . '*' . trim($text) . '*';
                }
                return $indent . $prefix . $text;
            case 'heading':
                return $indent . str_repeat('#', (int) ($node['attrs']['level'] ?? 2)) . ' ' . $this->mdInline($node['content'] ?? []);
            case 'bulletList':
            case 'orderedList':
            case 'taskList':
                $lines = [];
                $n = (int) ($node['attrs']['start'] ?? 1);
                foreach ($node['content'] ?? [] as $item) {
                    $marker = match ($type) {
                        'orderedList' => ($n++) . '.',
                        'taskList'    => !empty($item['attrs']['checked']) ? '- [x]' : '- [ ]',
                        default       => '-',
                    };
                    $children = $item['content'] ?? [];
                    $first = array_shift($children);
                    $line = $indent . $marker . ' ' . ($first ? trim((string) $this->mdBlock($first, '')) : '');
                    foreach ($children as $child) {
                        $line .= "\n" . $this->mdBlock($child, $indent . '   ');
                    }
                    $lines[] = $line;
                }
                return ($prefix ? $indent . trim($prefix) . "\n" : '') . implode("\n", $lines);
            case 'blockquote':
            case 'callout':
            case 'decision':
                $inner = [];
                foreach ($node['content'] ?? [] as $child) {
                    $inner[] = $this->mdBlock($child, '');
                }
                $label = $type === 'decision' ? "**Beschluss:**\n" : ($type === 'callout' ? '**' . self::calloutLabel($node) . ":**\n" : '');
                $text = $label . implode("\n\n", array_filter($inner, fn ($b) => $b !== null));
                return implode("\n", array_map(fn ($l) => $indent . '> ' . $l, explode("\n", $text)));
            case 'codeBlock':
                $code = '';
                foreach ($node['content'] ?? [] as $t) {
                    $code .= $t['text'] ?? '';
                }
                return $indent . '```' . ($node['attrs']['language'] ?? '') . "\n" . $code . "\n" . $indent . '```';
            case 'horizontalRule':
                return $indent . '---';
            case 'image':
                $src = $this->imageSrc ? ($this->imageSrc)((int) ($node['attrs']['imageId'] ?? 0)) : null;
                return $src ? $indent . '![' . self::mdEscape((string) ($node['attrs']['alt'] ?? '')) . '](' . $src . ')' : null;
            case 'table':
                return $this->mdTable($node, $indent);
        }
        return null;
    }

    private function mdScriptPrefix(array $node): string
    {
        $names = array_values(array_filter(array_map(fn ($id) => $this->roleNames[(int) $id] ?? null, $node['attrs']['roleIds'] ?? [])));
        return $names ? '**' . self::mdEscape(implode(', ', $names)) . ':** ' : '';
    }

    private function mdTable(array $node, string $indent): string
    {
        $rows = [];
        foreach ($node['content'] ?? [] as $row) {
            $cells = [];
            foreach ($row['content'] ?? [] as $cell) {
                $parts = [];
                foreach ($cell['content'] ?? [] as $child) {
                    $parts[] = trim((string) $this->mdBlock($child, ''));
                }
                $cells[] = str_replace(['|', "\n"], ['\|', '<br>'], implode('<br>', array_filter($parts)));
            }
            $rows[] = $cells;
        }
        return self::markdownTable($rows, $indent);
    }

    /** Zeilen → Markdown-Tabelle (erste Zeile als Kopf) */
    public static function markdownTable(array $rows, string $indent = ''): string
    {
        if (!$rows) {
            return '';
        }
        $width = max(array_map('count', $rows));
        $lines = [];
        foreach ($rows as $i => $row) {
            $row = array_pad(array_map(fn ($v) => str_replace(['|', "\n"], ['\|', '<br>'], (string) $v), $row), $width, '');
            $lines[] = $indent . '| ' . implode(' | ', $row) . ' |';
            if ($i === 0) {
                $lines[] = $indent . '|' . str_repeat(' --- |', $width);
            }
        }
        return implode("\n", $lines);
    }

    private function mdInline(array $nodes): string
    {
        $out = '';
        foreach ($nodes as $node) {
            $type = $node['type'] ?? '';
            if ($type === 'hardBreak') {
                $out .= "  \n";
                continue;
            }
            if ($type === 'pageLink') {
                $link = $this->pageLink ? ($this->pageLink)((int) ($node['attrs']['pageId'] ?? 0)) : null;
                if ($link) {
                    $out .= $link['href'] ? '[' . self::mdEscape($link['title']) . '](' . $link['href'] . ')' : self::mdEscape($link['title']);
                }
                continue;
            }
            if ($type !== 'text') {
                continue;
            }
            $text = self::mdEscape((string) ($node['text'] ?? ''));
            $marks = array_column($node['marks'] ?? [], null, 'type');
            if (isset($marks['code'])) {
                $text = '`' . str_replace('`', '', (string) $node['text']) . '`';
            }
            if (isset($marks['bold'])) {
                $text = "**$text**";
            }
            if (isset($marks['italic'])) {
                $text = "*$text*";
            }
            if (isset($marks['strike'])) {
                $text = "~~$text~~";
            }
            if (isset($marks['highlight'])) {
                $text = "==$text==";
            }
            if (isset($marks['link'])) {
                $text = '[' . $text . '](' . ($marks['link']['attrs']['href'] ?? '') . ')';
            }
            $out .= $text;
        }
        return $out;
    }

    private static function mdEscape(string $text): string
    {
        return preg_replace('/([\\\\`*_\[\]#<>|])/', '\\\\$1', $text) ?? $text;
    }

    private static function calloutLabel(array $node): string
    {
        return match ($node['attrs']['kind'] ?? 'info') {
            'warning' => 'Achtung',
            'success' => 'Erledigt',
            'danger'  => 'Wichtig',
            default   => 'Hinweis',
        };
    }

    // ── HTML (für PDF) ──────────────────────────────────────────────────

    /** @param bool $script Zeilennummern und Rollen wie im Skript */
    public function html(array $doc, bool $script = false): string
    {
        $out = '';
        $line = 1;
        foreach ($doc['content'] ?? [] as $node) {
            $html = $this->htmlBlock($node);
            if ($script && in_array($node['type'] ?? '', ['paragraph', 'bulletList', 'orderedList'], true)) {
                $isDirection = !empty($node['attrs']['isDirection']);
                $names = array_filter(array_map(fn ($id) => $this->roleNames[(int) $id] ?? null, $node['attrs']['roleIds'] ?? []));
                $out .= '<table class="script-row"><tr>'
                    . '<td class="script-role">' . ($isDirection ? '' : self::e(implode(', ', $names))) . '</td>'
                    . '<td class="script-line">' . ($isDirection ? '' : $line++) . '</td>'
                    . '<td class="script-text' . ($isDirection ? ' script-direction' : '') . '">' . $html . '</td>'
                    . '</tr></table>';
                continue;
            }
            $out .= $html;
        }
        return $out;
    }

    private function htmlBlock(array $node): string
    {
        $type = $node['type'] ?? '';
        $align = isset($node['attrs']['textAlign']) ? ' style="text-align:' . self::e($node['attrs']['textAlign']) . '"' : '';
        $children = fn () => implode('', array_map(fn ($c) => $this->htmlBlock($c), $node['content'] ?? []));
        switch ($type) {
            case 'paragraph':
                return '<p' . $align . '>' . $this->htmlInline($node['content'] ?? []) . '</p>';
            case 'heading':
                $level = max(1, min(4, (int) ($node['attrs']['level'] ?? 2)));
                return "<h$level$align>" . $this->htmlInline($node['content'] ?? []) . "</h$level>";
            case 'bulletList':
                return '<ul>' . $children() . '</ul>';
            case 'orderedList':
                return '<ol start="' . (int) ($node['attrs']['start'] ?? 1) . '">' . $children() . '</ol>';
            case 'listItem':
                return '<li>' . $children() . '</li>';
            case 'taskList':
                return '<ul class="tasks">' . $children() . '</ul>';
            case 'taskItem':
                return '<li>' . (!empty($node['attrs']['checked']) ? '☑ ' : '☐ ') . $children() . '</li>';
            case 'blockquote':
                return '<blockquote>' . $children() . '</blockquote>';
            case 'callout':
                return '<div class="callout callout-' . self::e($node['attrs']['kind'] ?? 'info') . '"><strong>' . self::calloutLabel($node) . ':</strong>' . $children() . '</div>';
            case 'decision':
                return '<div class="decision"><strong>Beschluss</strong>' . $children() . '</div>';
            case 'codeBlock':
                return '<pre>' . self::e(implode('', array_map(fn ($t) => $t['text'] ?? '', $node['content'] ?? []))) . '</pre>';
            case 'horizontalRule':
                return '<hr>';
            case 'image':
                $src = $this->imageSrc ? ($this->imageSrc)((int) ($node['attrs']['imageId'] ?? 0)) : null;
                $width = (int) ($node['attrs']['width'] ?? 100);
                return $src ? '<p class="image"><img src="' . self::e($src) . '" style="width:' . $width . '%" alt="' . self::e((string) ($node['attrs']['alt'] ?? '')) . '"></p>' : '';
            case 'table':
                return '<table class="content-table">' . $children() . '</table>';
            case 'tableRow':
                return '<tr>' . $children() . '</tr>';
            case 'tableHeader':
            case 'tableCell':
                $tag = $type === 'tableHeader' ? 'th' : 'td';
                $span = '';
                foreach (['colspan', 'rowspan'] as $attr) {
                    if (!empty($node['attrs'][$attr])) {
                        $span .= ' ' . $attr . '="' . (int) $node['attrs'][$attr] . '"';
                    }
                }
                return "<$tag$span>" . $children() . "</$tag>";
        }
        return '';
    }

    private function htmlInline(array $nodes): string
    {
        $out = '';
        foreach ($nodes as $node) {
            $type = $node['type'] ?? '';
            if ($type === 'hardBreak') {
                $out .= '<br>';
                continue;
            }
            if ($type === 'pageLink') {
                $link = $this->pageLink ? ($this->pageLink)((int) ($node['attrs']['pageId'] ?? 0)) : null;
                $out .= $link ? '<span class="page-link">' . self::e($link['title']) . '</span>' : '';
                continue;
            }
            if ($type !== 'text') {
                continue;
            }
            $html = nl2br(self::e((string) ($node['text'] ?? '')));
            foreach ($node['marks'] ?? [] as $mark) {
                $html = match ($mark['type'] ?? '') {
                    'bold'      => "<strong>$html</strong>",
                    'italic'    => "<em>$html</em>",
                    'underline' => "<u>$html</u>",
                    'strike'    => "<s>$html</s>",
                    'code'      => "<code>$html</code>",
                    'highlight' => "<mark>$html</mark>",
                    'link'      => '<a href="' . self::e((string) ($mark['attrs']['href'] ?? '')) . '">' . $html . '</a>',
                    default     => $html,
                };
            }
            $out .= $html;
        }
        return $out;
    }

    public static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /**
     * Tabellen eines Dokuments als Zeilen (für CSV): je Tabelle ein Array von Zeilen.
     * @return array<int, array<int, array<int, string>>>
     */
    public static function tables(array $doc): array
    {
        $tables = [];
        $walk = function (array $node) use (&$walk, &$tables) {
            if (($node['type'] ?? '') === 'table') {
                $rows = [];
                foreach ($node['content'] ?? [] as $row) {
                    $cells = [];
                    foreach ($row['content'] ?? [] as $cell) {
                        $cells[] = trim(\App\Text\TextContent::plainText(['type' => 'doc', 'content' => $cell['content'] ?? []]));
                    }
                    $rows[] = $cells;
                }
                $tables[] = $rows;
                return;
            }
            foreach ($node['content'] ?? [] as $child) {
                $walk($child);
            }
        };
        $walk($doc);
        return $tables;
    }
}
