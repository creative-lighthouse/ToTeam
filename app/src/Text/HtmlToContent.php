<?php

namespace App\Text;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * Wandelt HTML in TipTap-Blöcke (JSON-Arrays) um — für die Migration der
 * alten Skript-Absätze und den Markdown-Import (Markdown → HTML → hier).
 * Das Ergebnis ist noch nicht bereinigt; es geht danach wie jeder Inhalt
 * durch {@see TextContent::sanitize()}.
 *
 * Bilder kennt der Inhalt nur als `imageId`: `$resolveImage(src, alt)` liefert
 * die ID eines (z.B. gerade hochgeladenen) TextImage oder null (dann entfällt
 * das Bild). Links auf andere importierte Seiten kann `$resolveLink(href)` in
 * einen Seitenlink (`pageId`) umwandeln.
 */
class HtmlToContent
{
    private const MARK_TAGS = [
        'strong' => 'bold', 'b' => 'bold',
        'em' => 'italic', 'i' => 'italic',
        'u' => 'underline', 'ins' => 'underline',
        's' => 'strike', 'del' => 'strike', 'strike' => 'strike',
        'code' => 'code', 'mark' => 'highlight',
    ];

    /** @var callable|null */
    private $resolveImage;
    /** @var callable|null */
    private $resolveLink;

    public function __construct(?callable $resolveImage = null, ?callable $resolveLink = null)
    {
        $this->resolveImage = $resolveImage;
        $this->resolveLink = $resolveLink;
    }

    /** Ganzes Dokument */
    public function toDoc(string $html): array
    {
        $blocks = $this->toBlocks($html);
        return ['type' => 'doc', 'content' => $blocks ?: [['type' => 'paragraph']]];
    }

    /** Liste von Block-Nodes */
    public function toBlocks(string $html): array
    {
        if (trim($html) === '') {
            return [];
        }
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8"><html><body>' . $html . '</body></html>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $body = $dom->getElementsByTagName('body')->item(0);
        return $body ? $this->blocks($body) : [];
    }

    /** Kinder eines Elements als Blöcke; loser Text wird zu Absätzen zusammengefasst */
    private function blocks(DOMNode $parent): array
    {
        $blocks = [];
        $inline = [];
        $flush = function () use (&$blocks, &$inline) {
            $inline = $this->trimInline($inline);
            if ($inline) {
                $blocks[] = ['type' => 'paragraph', 'content' => $inline];
            }
            $inline = [];
        };

        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $this->isBlock($child)) {
                $flush();
                array_push($blocks, ...$this->block($child));
                continue;
            }
            foreach ($this->inline($child, []) as $node) {
                if (($node['type'] ?? '') === 'image') {
                    $flush();
                    $blocks[] = $node;
                } else {
                    $inline[] = $node;
                }
            }
        }
        $flush();
        return $blocks;
    }

    private function isBlock(DOMElement $el): bool
    {
        return in_array(strtolower($el->tagName), [
            'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'blockquote', 'pre', 'hr',
            'table', 'div', 'section', 'article', 'header', 'footer', 'main', 'aside', 'figure',
            'details', 'summary', 'li', 'dl', 'dt', 'dd',
        ], true);
    }

    /** Ein Block-Element (kann mehrere Blöcke ergeben, z.B. ein <div>) */
    private function block(DOMElement $el): array
    {
        $tag = strtolower($el->tagName);
        switch ($tag) {
            case 'p':
            case 'dt':
            case 'dd':
            case 'summary':
                return $this->paragraphs($el, 'paragraph');
            case 'h1':
            case 'h2':
            case 'h3':
            case 'h4':
            case 'h5':
            case 'h6':
                return $this->paragraphs($el, 'heading', ['level' => min(4, (int) $tag[1])]);
            case 'ul':
            case 'ol':
                return [$this->listNode($el)];
            case 'blockquote':
                $inner = $this->blocks($el);
                return [['type' => 'blockquote', 'content' => $inner ?: [['type' => 'paragraph']]]];
            case 'pre':
                $code = $el->getElementsByTagName('code')->item(0);
                $language = null;
                if ($code instanceof DOMElement && preg_match('/language-([a-z0-9+#-]+)/i', $code->getAttribute('class'), $m)) {
                    $language = $m[1];
                }
                $text = rtrim($el->textContent, "\n");
                $node = ['type' => 'codeBlock'];
                if ($language) {
                    $node['attrs'] = ['language' => $language];
                }
                if ($text !== '') {
                    $node['content'] = [['type' => 'text', 'text' => $text]];
                }
                return [$node];
            case 'hr':
                return [['type' => 'horizontalRule']];
            case 'table':
                $table = $this->table($el);
                return $table ? [$table] : [];
            case 'li':
                return $this->blocks($el);
            default:
                // div, section, figure …: nur der Inhalt zählt
                return $this->blocks($el);
        }
    }

    /**
     * Absatz/Überschrift aus einem Element; enthaltene Bilder werden zu eigenen
     * Blöcken dazwischen (Bilder sind in TipTap Blöcke).
     */
    private function paragraphs(DOMElement $el, string $type, array $attrs = []): array
    {
        $result = [];
        $current = [];
        $flush = function (bool $force = false) use (&$result, &$current, $type, $attrs) {
            $current = $this->trimInline($current);
            if ($current || $force) {
                $node = ['type' => $type];
                if ($attrs) {
                    $node['attrs'] = $attrs;
                }
                if ($current) {
                    $node['content'] = $current;
                }
                $result[] = $node;
            }
            $current = [];
        };
        foreach ($el->childNodes as $child) {
            if ($child instanceof DOMElement && $this->isBlock($child)) {
                $flush();
                array_push($result, ...$this->block($child));
                continue;
            }
            foreach ($this->inline($child, []) as $node) {
                if (($node['type'] ?? '') === 'image') {
                    $flush();
                    $result[] = $node;
                } else {
                    $current[] = $node;
                }
            }
        }
        $flush(!$result);
        return $result;
    }

    private function listNode(DOMElement $el): array
    {
        $items = [];
        $isTask = false;
        foreach ($el->childNodes as $li) {
            if (!$li instanceof DOMElement || strtolower($li->tagName) !== 'li') {
                continue;
            }
            $checked = null;
            // GFM-Aufgaben: <input type="checkbox" [checked]> am Anfang des Eintrags
            foreach ($li->getElementsByTagName('input') as $input) {
                if (strtolower($input->getAttribute('type')) === 'checkbox') {
                    $checked = $input->hasAttribute('checked');
                    $input->parentNode?->removeChild($input);
                    break;
                }
            }
            if ($checked === null) {
                // "[ ] Text" / "[x] Text" als reiner Text
                $first = $li->firstChild;
                while ($first instanceof DOMElement && strtolower($first->tagName) === 'p') {
                    $first = $first->firstChild;
                }
                if ($first instanceof DOMText && preg_match('/^\s*\[([ xX])\]\s?/', $first->data, $m)) {
                    $checked = strtolower($m[1]) === 'x';
                    $first->data = substr($first->data, strlen($m[0]));
                }
            }
            $content = $this->blocks($li) ?: [['type' => 'paragraph']];
            if (($content[0]['type'] ?? '') !== 'paragraph') {
                array_unshift($content, ['type' => 'paragraph']);
            }
            if ($checked !== null) {
                $isTask = true;
                $items[] = ['type' => 'taskItem', 'attrs' => ['checked' => $checked], 'content' => $content];
            } else {
                $items[] = ['type' => 'listItem', 'content' => $content];
            }
        }
        if ($isTask) {
            // Gemischte Listen: alles zu Aufgaben
            $items = array_map(fn ($item) => $item['type'] === 'taskItem'
                ? $item
                : ['type' => 'taskItem', 'attrs' => ['checked' => false], 'content' => $item['content']], $items);
            return ['type' => 'taskList', 'content' => $items ?: [['type' => 'taskItem', 'content' => [['type' => 'paragraph']]]]];
        }
        $type = strtolower($el->tagName) === 'ol' ? 'orderedList' : 'bulletList';
        $node = ['type' => $type, 'content' => $items ?: [['type' => 'listItem', 'content' => [['type' => 'paragraph']]]]];
        if ($type === 'orderedList' && (int) $el->getAttribute('start') > 1) {
            $node['attrs'] = ['start' => (int) $el->getAttribute('start')];
        }
        return $node;
    }

    private function table(DOMElement $el): ?array
    {
        $rows = [];
        foreach ($el->getElementsByTagName('tr') as $tr) {
            $cells = [];
            foreach ($tr->childNodes as $cell) {
                if (!$cell instanceof DOMElement || !in_array(strtolower($cell->tagName), ['td', 'th'], true)) {
                    continue;
                }
                $node = [
                    'type'    => strtolower($cell->tagName) === 'th' ? 'tableHeader' : 'tableCell',
                    'content' => $this->blocks($cell) ?: [['type' => 'paragraph']],
                ];
                $attrs = [];
                foreach (['colspan', 'rowspan'] as $span) {
                    if ((int) $cell->getAttribute($span) > 1) {
                        $attrs[$span] = (int) $cell->getAttribute($span);
                    }
                }
                if ($attrs) {
                    $node['attrs'] = $attrs;
                }
                $cells[] = $node;
            }
            if ($cells) {
                $rows[] = ['type' => 'tableRow', 'content' => $cells];
            }
        }
        return $rows ? ['type' => 'table', 'content' => $rows] : null;
    }

    /**
     * Inline-Inhalt eines Knotens mit den bisher aktiven Marks.
     * @return array<int, array>
     */
    private function inline(DOMNode $node, array $marks): array
    {
        if ($node instanceof DOMText) {
            // Mehrfache Leerzeichen/Zeilenumbrüche wie im Browser zusammenfassen
            $text = preg_replace('/[ \t\r\n]+/u', ' ', $node->data) ?? '';
            if ($text === '') {
                return [];
            }
            $entry = ['type' => 'text', 'text' => $text];
            if ($marks) {
                $entry['marks'] = array_values($marks);
            }
            return [$entry];
        }
        if (!$node instanceof DOMElement) {
            return [];
        }
        $tag = strtolower($node->tagName);
        if ($tag === 'br') {
            return [['type' => 'hardBreak']];
        }
        if ($tag === 'img') {
            $id = $this->resolveImage ? ($this->resolveImage)($node->getAttribute('src'), $node->getAttribute('alt')) : null;
            if (!$id) {
                return [];
            }
            $image = ['type' => 'image', 'attrs' => ['imageId' => (int) $id]];
            if (trim($node->getAttribute('alt')) !== '') {
                $image['attrs']['alt'] = trim($node->getAttribute('alt'));
            }
            return [$image];
        }
        if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'input', 'button', 'select', 'textarea'], true)) {
            return [];
        }
        if ($tag === 'a') {
            $href = trim($node->getAttribute('href'));
            $pageID = $this->resolveLink && $href !== '' ? ($this->resolveLink)($href) : null;
            if ($pageID) {
                return [['type' => 'pageLink', 'attrs' => ['pageId' => (int) $pageID]]];
            }
            if ($href !== '') {
                $marks['link'] = ['type' => 'link', 'attrs' => ['href' => $href]];
            }
        } elseif (isset(self::MARK_TAGS[$tag])) {
            $mark = self::MARK_TAGS[$tag];
            $marks[$mark] = ['type' => $mark];
        }
        $result = [];
        foreach ($node->childNodes as $child) {
            array_push($result, ...$this->inline($child, $marks));
        }
        return $result;
    }

    /** Leerraum am Anfang/Ende eines Absatzes entfernen, leere Text-Nodes verwerfen */
    private function trimInline(array $nodes): array
    {
        $count = count($nodes);
        if ($count && ($nodes[0]['type'] ?? '') === 'text') {
            $nodes[0]['text'] = ltrim($nodes[0]['text']);
        }
        if ($count && ($nodes[$count - 1]['type'] ?? '') === 'text') {
            $nodes[$count - 1]['text'] = rtrim($nodes[$count - 1]['text']);
        }
        return array_values(array_filter($nodes, fn ($n) => ($n['type'] ?? '') !== 'text' || $n['text'] !== ''));
    }
}
