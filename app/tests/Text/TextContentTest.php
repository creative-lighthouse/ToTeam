<?php

namespace App\Tests\Text;

use App\Text\TextContent;
use SilverStripe\Dev\SapphireTest;

/**
 * Die Allowlist-Bereinigung des Seiteninhalts (TipTap-JSON).
 */
class TextContentTest extends SapphireTest
{
    protected $usesDatabase = false;

    public function testKeepsAllowedStructure(): void
    {
        $doc = [
            'type' => 'doc',
            'content' => [
                ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Titel']]],
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'fett', 'marks' => [['type' => 'bold']]],
                    ['type' => 'text', 'text' => ' link', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://example.com', 'target' => '_blank']]]],
                ]],
                ['type' => 'taskList', 'content' => [
                    ['type' => 'taskItem', 'attrs' => ['checked' => true], 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'erledigt']]]]],
                ]],
            ],
        ];
        $clean = TextContent::sanitize($doc);
        $this->assertSame(2, $clean['content'][0]['attrs']['level']);
        $this->assertSame(['href' => 'https://example.com'], $clean['content'][1]['content'][1]['marks'][0]['attrs']);
        $this->assertTrue($clean['content'][2]['content'][0]['attrs']['checked']);
    }

    public function testDropsUnknownNodesMarksAndAttributes(): void
    {
        $doc = [
            'type' => 'doc',
            'content' => [
                ['type' => 'script', 'content' => [['type' => 'text', 'text' => 'alert(1)']]],
                ['type' => 'paragraph', 'attrs' => ['onclick' => 'x', 'style' => 'color:red', 'textAlign' => 'center'], 'content' => [
                    ['type' => 'text', 'text' => 'a', 'marks' => [['type' => 'evil'], ['type' => 'italic']]],
                ]],
            ],
        ];
        $clean = TextContent::sanitize($doc);
        $this->assertCount(1, $clean['content']);
        $this->assertSame(['textAlign' => 'center'], $clean['content'][0]['attrs']);
        $this->assertSame([['type' => 'italic']], $clean['content'][0]['content'][0]['marks']);
    }

    public function testRejectsDangerousLinks(): void
    {
        foreach (['javascript:alert(1)', 'JaVaScRiPt:alert(1)', 'data:text/html,x', '//evil.com', 'java script:x', "java\nscript:x", 'vbscript:x'] as $href) {
            $this->assertNull(TextContent::cleanUrl($href), $href);
        }
        foreach (['https://example.com/a?b=c', 'http://x.de', 'mailto:a@b.de', 'tel:+49123', '/app/text/abc', '#anker'] as $href) {
            $this->assertSame($href, TextContent::cleanUrl($href), $href);
        }
        // Link mit gefährlicher URL: Mark fällt weg, Text bleibt
        $clean = TextContent::sanitize(['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'klick', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']]]],
        ]]]]);
        $this->assertSame(['type' => 'text', 'text' => 'klick'], $clean['content'][0]['content'][0]);
    }

    public function testImagesAndPageLinksOnlyWithKnownIds(): void
    {
        $doc = ['type' => 'doc', 'content' => [
            ['type' => 'image', 'attrs' => ['imageId' => 5, 'src' => 'https://evil.com/x.png', 'alt' => 'Bild']],
            ['type' => 'image', 'attrs' => ['imageId' => 6]],
            ['type' => 'image', 'attrs' => ['src' => 'https://evil.com/x.png']],
            ['type' => 'paragraph', 'content' => [['type' => 'pageLink', 'attrs' => ['pageId' => 9]], ['type' => 'pageLink', 'attrs' => ['pageId' => 10]]]],
        ]];
        $clean = TextContent::sanitize($doc, ['imageIds' => [5], 'pageIds' => [9]]);
        $this->assertCount(2, $clean['content']);
        $this->assertSame(['imageId' => 5, 'alt' => 'Bild'], $clean['content'][0]['attrs']);
        $this->assertSame([['type' => 'pageLink', 'attrs' => ['pageId' => 9]]], $clean['content'][1]['content']);
    }

    public function testScriptAttributesOnlyForScripts(): void
    {
        $doc = ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'attrs' => ['roleIds' => [1, 2, 99], 'isDirection' => false], 'content' => [['type' => 'text', 'text' => 'Text']]],
            ['type' => 'paragraph', 'attrs' => ['isDirection' => true], 'content' => [['type' => 'text', 'text' => 'Regie']]],
        ]];
        $script = TextContent::sanitize($doc, ['roleIds' => [1, 2]]);
        $this->assertSame([1, 2], $script['content'][0]['attrs']['roleIds']);
        $this->assertTrue($script['content'][1]['attrs']['isDirection']);

        $document = TextContent::sanitize($doc);
        $this->assertArrayNotHasKey('attrs', $document['content'][0]);
        $this->assertArrayNotHasKey('attrs', $document['content'][1]);
    }

    public function testGarbageBecomesEmptyDoc(): void
    {
        $this->assertSame(TextContent::emptyDoc(), TextContent::sanitize('nicht json'));
        $this->assertSame(TextContent::emptyDoc(), TextContent::sanitize(['type' => 'paragraph']));
        $this->assertSame(TextContent::emptyDoc(), TextContent::sanitize(null));
    }

    public function testDepthIsLimited(): void
    {
        $node = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'tief']]];
        for ($i = 0; $i < 100; $i++) {
            $node = ['type' => 'blockquote', 'content' => [$node]];
        }
        $clean = TextContent::sanitize(['type' => 'doc', 'content' => [$node]]);
        $this->assertStringNotContainsString('tief', json_encode($clean));
    }

    public function testPlainText(): void
    {
        $doc = ['type' => 'doc', 'content' => [
            ['type' => 'heading', 'attrs' => ['level' => 1], 'content' => [['type' => 'text', 'text' => 'Kopf']]],
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'Siehe '],
                ['type' => 'pageLink', 'attrs' => ['pageId' => 3]],
            ]],
        ]];
        $this->assertSame("Kopf\nSiehe Technik", TextContent::plainText($doc, [3 => 'Technik']));
    }

    public function testWithoutRole(): void
    {
        $doc = ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'attrs' => ['roleIds' => [1, 2]]],
            ['type' => 'paragraph', 'attrs' => ['roleIds' => [2]]],
        ]];
        $result = TextContent::withoutRole($doc, 2);
        $this->assertSame([1], $result['content'][0]['attrs']['roleIds']);
        $this->assertArrayNotHasKey('attrs', $result['content'][1]);
    }
}
