<?php

namespace GP247\Core\Tests\Unit\Compat;

use GP247\Core\Support\RichHtmlCleaner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Rich HTML from someone the owner does not fully trust keeps its formatting and loses
 * whatever could run, ask for data or cover the page.
 *
 * @aidlc-unit compat-foundation
 */
class RichHtmlCleanerTest extends TestCase
{
    /** The text as the storefront prints it: gp247_html_render() decodes entities once. */
    private function printed(string $html): string
    {
        return htmlspecialchars_decode((new RichHtmlCleaner)->clean($html));
    }

    /**
     * Tags and [attributes] a browser builds from a text, attribute values decoded once.
     *
     * WHY the renaming: browsers read &AMP; as &amp;, libxml does so only from 2.14 on. Without
     * it the value would be decoded once or twice depending on the libxml of the machine.
     */
    private function browserView(string $printed): string
    {
        $printed = strtr($printed, ['&AMP;' => '&amp;', '&LT;' => '&lt;', '&GT;' => '&gt;', '&QUOT;' => '&quot;']);
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8"><body>'.$printed.'</body>');
        libxml_clear_errors();
        $seen = '';
        foreach ($dom->getElementsByTagName('*') as $element) {
            $seen .= '<'.strtolower($element->nodeName);
            foreach ($element->attributes as $attribute) {
                $seen .= ' ['.strtolower($attribute->nodeName).']='.$attribute->nodeValue;
            }
            $seen .= '>';
        }

        return $seen;
    }

    /** @return array<string, array{0:string, 1:string}> html => what a browser must not see */
    public static function unwanted(): array
    {
        return [
            'script' => ['<script>alert(1)</script>', '<script'],
            'event handler' => ['<img src="/a.png" onerror="alert(1)">', 'onerror'],
            'Alpine attribute' => ['<div x-data x-init="alert(1)">a</div>', 'x-init'],
            'Livewire attribute' => ['<div wire:click="save">a</div>', 'wire:'],
            'script link' => ['<a href="javascript:alert(1)">a</a>', 'javascript'],
            'script link, colon as an entity' => ['<a href="javascript&#58;alert(1)">a</a>', 'javascript:'],
            'script link, entity encoded twice' => ['<a href="javascript&amp;#58;alert(1)">a</a>', 'javascript:'],
            'markup typed as entities' => ['&lt;img src=x onerror=alert(1)&gt;', '<img'],
            'markup in numeric entities' => ['&#60;img src=x onerror=alert(1)&#62;', '<img'],
            'quote inside an attribute' => ['<img src="/a.png" alt="&quot; onerror=&quot;alert(1)">', '[onerror]'],
            'svg' => ['<svg onload="alert(1)"><a xlink:href="javascript:alert(1)"></a></svg>', '<svg'],
            'form' => ['<form action="https://example.org"><input name="p" type="password"></form>', '<form'],
            'input' => ['<input name="p" type="password">', '<input'],
            'style sheet' => ['<style>body{display:none}</style>', '<style'],
            'layer over the page' => ['<div style="position:fixed;top:0;width:100%">a</div>', 'position'],
            'layer made with a class' => ['<div class="fixed inset-0 z-50">a</div>', 'fixed'],
            'frame of another site' => ['<iframe src="https://example.org/embed/"></iframe>', 'example.org'],
            'frame that looks like a player' => ['<iframe src="https://www.youtube.com.example.org/embed/1"></iframe>', 'example.org'],
            'page as data' => ['<a href="data:text/html,<b>x</b>">a</a>', 'data:'],
            'base' => ['<base href="https://example.org/">', '<base'],
            'meta refresh' => ['<meta http-equiv="refresh" content="0;url=https://example.org">', '<meta'],
        ];
    }

    #[DataProvider('unwanted')]
    public function test_a_browser_never_sees_code_forms_or_layers(string $html, string $unwanted): void
    {
        $this->assertStringContainsString($unwanted, $this->browserView(htmlspecialchars_decode($html)), 'without cleaning the browser does see it');
        $this->assertStringNotContainsString($unwanted, $this->browserView($this->printed($html)));
    }

    /** @return array<string, array{0:string}> harmless as typed, live after a careless cleaning */
    public static function tricks(): array
    {
        return [
            'encoded twice' => ['&amp;lt;img src=x onerror=alert(1)&amp;gt;'],
            'upper-case entities' => ['&LT;img src=x onerror=alert(1)&GT;'],
            'upper-case and encoded' => ['&AMP;lt;img src=x onerror=alert(1)&AMP;gt;'],
            'left after a tag is removed' => ['<<script></script>img src=x onerror=alert(1)>'],
            'left after nested tags are removed' => ['<scr<script></script>ipt>alert(1)</script><img src=x onerror=alert(1)//'],
        ];
    }

    #[DataProvider('tricks')]
    public function test_text_does_not_turn_into_markup_through_the_cleaning(string $html): void
    {
        $view = $this->browserView($this->printed($html));

        $this->assertStringNotContainsString('onerror]', $view);
        $this->assertStringNotContainsString('<script', $view);
    }

    public function test_attributes_php_cannot_parse_are_removed_and_reported(): void
    {
        $html = '<div @click="alert(1)" :class="alert(1)">a</div>';

        $this->assertSame('<div>a</div>', $this->printed($html));
        $this->assertSame(['div[:class]', 'div[@click]'], (new RichHtmlCleaner)->removals($html));
    }

    public function test_every_unwanted_text_is_reported(): void
    {
        $cleaner = new RichHtmlCleaner;
        foreach (self::unwanted() as $name => [$html]) {
            $this->assertNotSame([], $cleaner->removals($html), $name);
        }
    }

    /** @return array<string, array{0:string}> */
    public static function formatting(): array
    {
        $pixel = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

        return [
            'headings and lists' => ['<h2 style="text-align:center;">Size</h2><ul><li>One</li></ul><ol><li>Two</li></ol>'],
            'text styles' => ['<p><strong>a</strong> <em>b</em> <span style="text-decoration:line-through;">c</span> <span style="color:rgb(224,62,45);background-color:#f1c40f;font-size:14pt;">d</span></p>'],
            'table' => ['<table style="border-collapse:collapse;width:100%;" border="1"><tbody><tr><td style="width:50%;">S</td></tr></tbody></table>'],
            'wide picture' => ['<p><img src="/data/product/a.jpg" alt="A" width="1600" height="900"></p>'],
            'pasted picture' => ['<p><img src="'.$pixel.'" alt="A"></p>'],
            'links' => ['<p><a href="https://example.com/a?b=1&amp;c=2">a</a> <a href="/shop">b</a> <a href="tel:0909090909">c</a></p>'],
            'figure' => ['<figure><img src="/a.jpg" alt="A"><figcaption>A</figcaption></figure>'],
            'YouTube player' => ['<iframe width="560" height="315" src="https://www.youtube.com/embed/abc" allowfullscreen></iframe>'],
            'Vimeo player' => ['<iframe src="https://player.vimeo.com/video/123" width="640" height="360"></iframe>'],
            'text with signs' => ['<p>a &lt; b &amp; c "d" Tiếng Việt 日本語</p>'],
        ];
    }

    #[DataProvider('formatting')]
    public function test_formatting_made_with_the_editor_is_kept(string $html): void
    {
        $this->assertSame($this->browserView($html), $this->browserView($this->printed($html)));
        $this->assertSame([], (new RichHtmlCleaner)->removals($html), 'nothing to report');
    }

    public function test_cleaning_twice_changes_nothing_more(): void
    {
        $cleaner = new RichHtmlCleaner;
        foreach (array_merge(array_values(self::unwanted()), array_values(self::formatting())) as [$html]) {
            $once = $cleaner->clean($html);
            $this->assertSame($once, $cleaner->clean($once), $html);
        }
    }

    public function test_text_with_signs_reads_the_same_after_cleaning(): void
    {
        $this->assertSame('a < b & c "d" é', html_entity_decode(strip_tags($this->printed('<p>a &lt; b &amp; c "d" é</p>')), ENT_QUOTES | ENT_HTML5));
    }

    public function test_the_report_names_what_would_be_removed(): void
    {
        $removals = (new RichHtmlCleaner)->removals('<p class="x" style="color:red;position:fixed">a</p><img src="/a.png" onerror="alert(1)"><script>alert(1)</script>');

        $this->assertSame(['img[onerror]', 'p[class]', 'script', 'style:position'], $removals);
    }

    public function test_an_empty_text_stays_empty(): void
    {
        $this->assertSame('', (new RichHtmlCleaner)->clean("  \n"));
    }
}
