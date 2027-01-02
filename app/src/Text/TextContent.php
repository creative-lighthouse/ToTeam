<?php

namespace App\Text;

/**
 * Inhalt einer Text-Seite: ein TipTap/ProseMirror-Dokument als JSON
 * (`{"type":"doc","content":[…]}`), nie HTML. Der Client ist nicht
 * vertrauenswürdig, deshalb geht jedes Dokument vor dem Speichern durch
 * {@see self::sanitize()}: nur bekannte Node- und Mark-Typen mit bekannten
 * Attributen bleiben übrig, Links nur mit unbedenklichen URLs, Bilder nur als
 * Verweis auf ein {@see TextImage} der Seite (nie als freie URL).
 *
 * Neue Node-Typen im Editor brauchen einen Eintrag in NODES (und, falls sie
 * Attribute haben, deren Prüfung in cleanAttr()) — sonst verschwinden sie
 * beim Speichern.
 */
class TextContent
{
    /** Höchstens so viele Nodes pro Dokument / so tief verschachtelt */
    public const MAX_NODES = 60000;
    public const MAX_DEPTH = 40;
    /** Höchstgröße des JSON (Bytes), die die API überhaupt annimmt */
    public const MAX_BYTES = 4 * 1024 * 1024;

    /** Block-Attribute des Skript-Seitentyps (Sprecher-Rollen, Regieanweisung) */
    private const SCRIPT_ATTRS = ['roleIds', 'isDirection'];

    /**
     * Erlaubte Nodes => erlaubte Attribute. `text` ist der einzige Node mit Text,
     * Marks gibt es nur an Text-Nodes.
     */
    private const NODES = [
        'doc'            => [],
        'paragraph'      => ['textAlign', ...self::SCRIPT_ATTRS],
        'heading'        => ['level', 'textAlign', ...self::SCRIPT_ATTRS],
        'bulletList'     => [...self::SCRIPT_ATTRS],
        'orderedList'    => ['start', ...self::SCRIPT_ATTRS],
        'listItem'       => [],
        'taskList'       => [],
        'taskItem'       => ['checked'],
        'blockquote'     => [],
        'codeBlock'      => ['language'],
        'horizontalRule' => [],
        'hardBreak'      => [],
        'table'          => [],
        'tableRow'       => [],
        'tableHeader'    => ['colspan', 'rowspan', 'colwidth'],
        'tableCell'      => ['colspan', 'rowspan', 'colwidth'],
        'image'          => ['imageId', 'alt', 'width'],
        'callout'        => ['kind'],
        'decision'       => [],
        'pageLink'       => ['pageId'],
        // Zeitmarke im Skript (Sekunden ab Beginn, optional nur für einen Durchlauf)
        'timecode'       => ['time', 'run'],
        'text'           => [],
    ];

    private const MARKS = [
        'bold'      => [],
        'italic'    => [],
        'underline' => [],
        'strike'    => [],
        'code'      => [],
        'highlight' => [],
        'link'      => ['href'],
    ];

    public const CALLOUT_KINDS = ['info', 'warning', 'success', 'danger'];

    private int $nodeCount = 0;

    /**
     * @param array{roleIds?: int[]|null, imageIds?: int[]|null, pageIds?: int[]|null} $context
     *   roleIds: erlaubte ScriptRole-IDs; null = keine Skript-Seite, Skript-Attribute fallen weg.
     *   imageIds: TextImage-IDs der Seite; null = jede Bild-ID durchlassen (z.B. Migration).
     *   pageIds: verlinkbare Seiten-IDs; null = jede ID durchlassen.
     */
    private function __construct(private array $context)
    {
    }

    /** Leeres Dokument mit einem leeren Absatz */
    public static function emptyDoc(): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'paragraph']]];
    }

    /**
     * Bereinigt ein Dokument (als dekodiertes Array oder JSON-String). Ungültiges
     * wird nicht abgelehnt, sondern weggelassen; was gar kein Dokument ist, wird
     * zum leeren Dokument.
     */
    public static function sanitize(array|string|null $doc, array $context = []): array
    {
        if (is_string($doc)) {
            $doc = strlen($doc) <= self::MAX_BYTES ? json_decode($doc, true) : null;
        }
        if (!is_array($doc) || ($doc['type'] ?? null) !== 'doc') {
            return self::emptyDoc();
        }
        $cleaner = new self($context);
        $clean = $cleaner->cleanNode($doc, 0);
        if (!$clean || empty($clean['content'])) {
            return self::emptyDoc();
        }
        return $clean;
    }

    public static function encode(array $doc): string
    {
        return json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function decode(?string $json): array
    {
        $doc = $json ? json_decode($json, true) : null;
        return is_array($doc) && ($doc['type'] ?? null) === 'doc' ? $doc : self::emptyDoc();
    }

    private function cleanNode(mixed $node, int $depth): ?array
    {
        if (!is_array($node) || $depth > self::MAX_DEPTH || ++$this->nodeCount > self::MAX_NODES) {
            return null;
        }
        $type = $node['type'] ?? null;
        if (!is_string($type) || !array_key_exists($type, self::NODES)) {
            return null;
        }

        if ($type === 'text') {
            $text = is_string($node['text'] ?? null) ? $node['text'] : '';
            // Steuerzeichen außer Tab raus; leere Text-Nodes sind in ProseMirror ungültig
            $text = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/u', '', $text) ?? '';
            if ($text === '') {
                return null;
            }
            $clean = ['type' => 'text', 'text' => $text];
            $marks = $this->cleanMarks($node['marks'] ?? null);
            if ($marks) {
                $clean['marks'] = $marks;
            }
            return $clean;
        }

        $clean = ['type' => $type];

        $attrs = [];
        foreach (self::NODES[$type] as $name) {
            if (!array_key_exists($name, (array) ($node['attrs'] ?? []))) {
                continue;
            }
            $value = $this->cleanAttr($type, $name, $node['attrs'][$name]);
            if ($value !== null) {
                $attrs[$name] = $value;
            }
        }
        // Pflicht-Attribute: ohne gültigen Verweis ist der Node wertlos
        if ($type === 'image' && !isset($attrs['imageId'])) {
            return null;
        }
        if ($type === 'pageLink' && !isset($attrs['pageId'])) {
            return null;
        }
        if ($type === 'timecode' && !isset($attrs['time'])) {
            return null;
        }
        if ($type === 'heading' && !isset($attrs['level'])) {
            $attrs['level'] = 2;
        }
        if ($attrs) {
            $clean['attrs'] = $attrs;
        }

        if (is_array($node['content'] ?? null)) {
            $children = [];
            foreach ($node['content'] as $child) {
                $cleanChild = $this->cleanNode($child, $depth + 1);
                if ($cleanChild) {
                    $children[] = $cleanChild;
                }
            }
            if ($children) {
                $clean['content'] = $children;
            }
        }

        return $clean;
    }

    private function cleanMarks(mixed $marks): array
    {
        if (!is_array($marks)) {
            return [];
        }
        $clean = [];
        $seen = [];
        foreach ($marks as $mark) {
            $type = is_array($mark) ? ($mark['type'] ?? null) : null;
            if (!is_string($type) || !array_key_exists($type, self::MARKS) || isset($seen[$type])) {
                continue;
            }
            $entry = ['type' => $type];
            if ($type === 'link') {
                $href = self::cleanUrl($mark['attrs']['href'] ?? null);
                if ($href === null) {
                    continue;
                }
                $entry['attrs'] = ['href' => $href];
            }
            $seen[$type] = true;
            $clean[] = $entry;
        }
        return $clean;
    }

    private function cleanAttr(string $type, string $name, mixed $value): mixed
    {
        switch ($name) {
            case 'textAlign':
                return in_array($value, ['left', 'center', 'right', 'justify'], true) && $value !== 'left' ? $value : null;
            case 'level':
                return is_numeric($value) ? max(1, min(4, (int) $value)) : null;
            case 'start':
                return is_numeric($value) && (int) $value > 1 ? min((int) $value, 100000) : null;
            case 'checked':
                return (bool) $value;
            case 'language':
                return is_string($value) && preg_match('/^[a-z0-9+#-]{1,20}$/i', $value) ? strtolower($value) : null;
            case 'colspan':
            case 'rowspan':
                return is_numeric($value) && (int) $value > 1 ? min((int) $value, 50) : null;
            case 'colwidth':
                if (!is_array($value)) {
                    return null;
                }
                $widths = array_values(array_map(fn ($w) => max(20, min(2000, (int) $w)), array_filter($value, 'is_numeric')));
                return $widths ?: null;
            case 'imageId':
                $id = is_numeric($value) ? (int) $value : 0;
                $allowed = $this->context['imageIds'] ?? null;
                return $id > 0 && ($allowed === null || in_array($id, $allowed, true)) ? $id : null;
            case 'alt':
                return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, 500) : null;
            case 'width':
                // Anzeigebreite in Prozent der Spaltenbreite
                return is_numeric($value) ? max(10, min(100, (int) $value)) : null;
            case 'kind':
                return in_array($value, self::CALLOUT_KINDS, true) ? $value : null;
            case 'pageId':
                $id = is_numeric($value) ? (int) $value : 0;
                $allowed = $this->context['pageIds'] ?? null;
                return $id > 0 && ($allowed === null || in_array($id, $allowed, true)) ? $id : null;
            case 'time':
                return is_numeric($value) ? max(0, min(TextTimeline::MAX_DURATION, (int) round((float) $value))) : null;
            case 'run':
                return is_numeric($value) && (int) $value > 0 ? min((int) $value, TextTimeline::MAX_TRACKS) : null;
            case 'roleIds':
                $allowed = $this->context['roleIds'] ?? null;
                if ($allowed === null || !is_array($value)) {
                    return null;
                }
                $ids = array_values(array_unique(array_filter(
                    array_map('intval', array_filter($value, 'is_numeric')),
                    fn ($id) => in_array($id, $allowed, true)
                )));
                return $ids ?: null;
            case 'isDirection':
                return ($this->context['roleIds'] ?? null) !== null && $value ? true : null;
        }
        return null;
    }

    /**
     * Nur http(s), mailto und tel sowie app-interne Pfade ("/app/…", "#anker").
     * Alles andere (javascript:, data:, protokoll-relative "//…") fällt weg.
     */
    public static function cleanUrl(mixed $url): ?string
    {
        if (!is_string($url)) {
            return null;
        }
        $url = trim($url);
        if ($url === '' || strlen($url) > 2000 || preg_match('/[\x00-\x1F\x7F\s]/', $url)) {
            return null;
        }
        if (preg_match('#^/(?!/)#', $url) || str_starts_with($url, '#')) {
            return $url;
        }
        if (preg_match('#^(https?://[^/]|mailto:|tel:)#i', $url)) {
            return $url;
        }
        return null;
    }

    // ── Auswertung ──────────────────────────────────────────────────────

    /**
     * Reiner Text für die Volltextsuche: Blöcke durch Zeilenumbrüche getrennt.
     * Seitenlinks werden mit dem Titel aus $pageTitles aufgelöst (falls bekannt).
     *
     * @param array<int, string> $pageTitles
     */
    public static function plainText(array $doc, array $pageTitles = []): string
    {
        $out = '';
        self::collectText($doc, $out, $pageTitles);
        $text = preg_replace("/\n{3,}/", "\n\n", trim($out)) ?? '';
        return $text;
    }

    private static function collectText(array $node, string &$out, array $pageTitles): void
    {
        $type = $node['type'] ?? '';
        if ($type === 'text') {
            $out .= $node['text'] ?? '';
            return;
        }
        if ($type === 'hardBreak') {
            $out .= "\n";
            return;
        }
        if ($type === 'pageLink') {
            $out .= $pageTitles[(int) ($node['attrs']['pageId'] ?? 0)] ?? '';
            return;
        }
        if ($type === 'image') {
            $out .= ($node['attrs']['alt'] ?? '') . "\n";
            return;
        }
        foreach ($node['content'] ?? [] as $child) {
            self::collectText($child, $out, $pageTitles);
        }
        if (in_array($type, ['paragraph', 'heading', 'codeBlock', 'tableCell', 'tableHeader'], true)) {
            $out .= $type === 'tableCell' || $type === 'tableHeader' ? "\t" : "\n";
        } elseif ($type === 'tableRow') {
            $out .= "\n";
        }
    }

    /**
     * Ein Skript als Folge von Zeitmarken und Textstücken, in Lesereihenfolge —
     * für den Rollen-Player des Zeitablaufs (der daraus je Durchlauf die
     * Abschnitte zwischen den Marken bildet, siehe utils/scriptPassages.js):
     *
     *   ['t' => 'mark', 'time' => 90, 'run' => 0, 'block' => 3, 'roles' => [7]]
     *   ['t' => 'text', 'block' => 3, 'roles' => [7], 'direction' => false, 'heading' => false, 'text' => '…']
     *
     * Ein Textstück ist der Text eines Blocks der obersten Ebene bis zur
     * nächsten Marke bzw. zum Blockende. Ohne jede Marke kommt nichts zurück.
     */
    public static function timecodeTokens(array $doc): array
    {
        $tokens = [];
        $marks = 0;
        foreach (array_values($doc['content'] ?? []) as $index => $block) {
            if (!is_array($block)) {
                continue;
            }
            $buffer = '';
            $flush = function () use (&$buffer, &$tokens, $block, $index) {
                $text = trim(preg_replace('/[ \t]+/', ' ', $buffer) ?? '');
                $buffer = '';
                if ($text === '') {
                    return;
                }
                $tokens[] = [
                    't'         => 'text',
                    'block'     => $index,
                    'roles'     => array_values(array_map('intval', (array) ($block['attrs']['roleIds'] ?? []))),
                    'direction' => !empty($block['attrs']['isDirection']),
                    'heading'   => ($block['type'] ?? '') === 'heading',
                    'text'      => $text,
                ];
            };
            $roles = array_values(array_map('intval', (array) ($block['attrs']['roleIds'] ?? [])));
            $walk = function (array $node) use (&$walk, &$buffer, &$tokens, &$marks, $flush, $roles, $index) {
                $type = $node['type'] ?? '';
                if ($type === 'timecode') {
                    $flush();
                    $tokens[] = [
                        't'     => 'mark',
                        'time'  => (int) ($node['attrs']['time'] ?? 0),
                        'run'   => (int) ($node['attrs']['run'] ?? 0),
                        // Eine Marke gehört zu den Rollen ihres Blocks: nur in deren Player zählt sie
                        'block' => $index,
                        'roles' => $roles,
                    ];
                    $marks++;
                    return;
                }
                if ($type === 'text') {
                    $buffer .= $node['text'] ?? '';
                    return;
                }
                if ($type === 'hardBreak') {
                    $buffer .= "\n";
                    return;
                }
                foreach ($node['content'] ?? [] as $child) {
                    if (is_array($child)) {
                        $walk($child);
                    }
                }
                // Listenpunkte und Absätze innerhalb eines Blocks: neue Zeile
                if (in_array($type, ['paragraph', 'listItem', 'heading'], true)) {
                    $buffer = rtrim($buffer) . "\n";
                }
            };
            $walk($block);
            $flush();
        }
        return $marks ? $tokens : [];
    }

    /**
     * Alle Werte eines Attributs im Dokument (z.B. imageId, pageId, roleIds).
     * @return int[]
     */
    public static function collectIds(array $doc, string $attr): array
    {
        $ids = [];
        $walk = function (array $node) use (&$walk, &$ids, $attr) {
            $value = $node['attrs'][$attr] ?? null;
            if (is_array($value)) {
                foreach ($value as $v) {
                    $ids[(int) $v] = true;
                }
            } elseif ($value !== null && is_numeric($value)) {
                $ids[(int) $value] = true;
            }
            foreach ($node['content'] ?? [] as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };
        $walk($doc);
        return array_keys($ids);
    }

    /**
     * Entfernt eine Rollen-ID aus allen Blöcken (beim Löschen einer Skript-Rolle).
     */
    public static function withoutRole(array $doc, int $roleID): array
    {
        if (isset($doc['attrs']['roleIds'])) {
            $doc['attrs']['roleIds'] = array_values(array_filter($doc['attrs']['roleIds'], fn ($id) => (int) $id !== $roleID));
            if (!$doc['attrs']['roleIds']) {
                unset($doc['attrs']['roleIds']);
            }
            if (!$doc['attrs']) {
                unset($doc['attrs']);
            }
        }
        if (isset($doc['content'])) {
            $doc['content'] = array_map(fn ($child) => self::withoutRole($child, $roleID), $doc['content']);
        }
        return $doc;
    }
}
