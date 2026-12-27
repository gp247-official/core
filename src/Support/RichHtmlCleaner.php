<?php

namespace GP247\Core\Support;

use HTMLPurifier;
use HTMLPurifier_Config;

/**
 * Cleans rich HTML written by someone the site owner does not fully trust (a marketplace
 * vendor, for example): the formatting made with the editor stays, everything that can run
 * code, ask for data or cover the page goes. Built on HTMLPurifier (allowlist of tags,
 * attributes, CSS properties and URL schemes).
 *
 * Meant for the save boundary. Building the rules takes tens of milliseconds, so reuse one
 * instance for a batch and do not call it while rendering a page.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-rich-html-cleaner
 * @aidlc-adr compat-foundation_rich-html-cleaner
 */
final class RichHtmlCleaner
{
    /**
     * Entities of the cleaned text, in a spelling gp247_html_render() leaves alone.
     *
     * WHY: that helper runs htmlspecialchars_decode() on output, so `&lt;img …&gt;` typed as
     * text, or `&amp;#58;` inside a link, would turn into live markup after the cleaning.
     * HTML also defines the upper-case names; browsers read them, the PHP function does not.
     */
    private const RENDER_SAFE = ['&amp;' => '&AMP;', '&lt;' => '&LT;', '&gt;' => '&GT;', '&quot;' => '&QUOT;'];

    /** Players a video may be embedded from. */
    private const IFRAME_SOURCES = '%^(https:)?//(www\.youtube(-nocookie)?\.com/embed/|player\.vimeo\.com/video/)%';

    private ?HTMLPurifier $purifier = null;

    /**
     * @param string $html Rich HTML as typed.
     * @return string HTML safe to print raw or through gp247_html_render(); cleaning it again changes nothing.
     */
    public function clean(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        // Back to the common spelling first: the purifier does not know the upper-case names.
        $clean = $this->purifier()->purify(strtr($html, array_flip(self::RENDER_SAFE)));

        return strtr($clean, self::RENDER_SAFE);
    }

    /**
     * What cleaning takes out of a text, for a report: tag names, `tag[attribute]`,
     * `tag[attribute=scheme:]` and `style:property`.
     *
     * @param string $html Rich HTML as stored.
     * @return array<int, string> Sorted; empty when only the notation would change.
     */
    public function removals(string $html): array
    {
        $gone = [];
        $before = $this->parts($html);
        if (isset($before['unreadable'])) {
            return ['unreadable'];
        }
        $after = $this->parts($this->clean($html));
        foreach ($before as $part => $count) {
            if ($count > ($after[$part] ?? 0)) {
                $gone[] = (string) $part;
            }
        }
        sort($gone);

        return $gone;
    }

    /**
     * Count the parts of a text as a browser would see it on the page.
     *
     * WHY not DOMDocument: it silently drops attributes with names XML does not allow
     * (`@click` of Alpine), so a text holding code would be reported as harmless. The two
     * patterns follow the tokenizer of the HTML standard: a tag starts at `<` + letter, an
     * attribute name runs up to whitespace, `/`, `>` or `=`.
     *
     * @param string $html
     * @return array<string, int>
     */
    private function parts(string $html): array
    {
        $parts = [];
        $attributes = '(?:[\s/]+|[^\s/>=][^\s/>=]*(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>"\'][^\s>]*)?)?|=)*+';
        if (preg_match_all('~<([a-z][^\s/>]*)('.$attributes.')~i', htmlspecialchars_decode($html), $tags, PREG_SET_ORDER) === false) {
            // Too large or malformed to read: report it rather than call it harmless.
            return ['unreadable' => 1];
        }
        foreach ($tags as [, $tag, $rest]) {
            $tag = strtolower($tag);
            // A parser adds this one by itself.
            if ($tag === 'tbody') {
                continue;
            }
            $parts[] = $tag;
            preg_match_all('~([^\s/>=][^\s/>=]*)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]*)))?~', $rest, $found, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
            foreach ($found as $attribute) {
                $name = strtolower($attribute[1]);
                $value = html_entity_decode($attribute[2] ?? $attribute[3] ?? $attribute[4] ?? '', ENT_QUOTES | ENT_HTML5);
                if ($name === 'style') {
                    foreach (explode(';', $value) as $rule) {
                        $property = strtolower(trim(explode(':', $rule)[0]));
                        if ($property !== '') {
                            $parts[] = 'style:'.$property;
                        }
                    }

                    continue;
                }
                $parts[] = $tag.'['.$name.']';
                // The scheme counts on its own: cleaning may keep a link and only make it harmless.
                if (preg_match('/^([a-z][a-z0-9+.-]*):/i', (string) preg_replace('/[\p{C}\p{Z}\s]+/u', '', $value), $scheme)) {
                    $parts[] = $tag.'['.$name.'='.strtolower($scheme[1]).':]';
                }
            }
        }

        return array_count_values($parts);
    }

    /**
     * @return HTMLPurifier
     */
    private function purifier(): HTMLPurifier
    {
        return $this->purifier ??= new HTMLPurifier($this->config());
    }

    /**
     * @return HTMLPurifier_Config
     */
    private function config(): HTMLPurifier_Config
    {
        $config = HTMLPurifier_Config::createDefault();
        $config->loadArray([
            // WHY no cache: the default folder is inside vendor/, often read-only on a host.
            'Cache.DefinitionImpl' => null,
            'HTML.Doctype' => 'HTML 4.01 Transitional',
            'HTML.DefinitionID' => 'gp247-rich-html',
            'HTML.DefinitionRev' => 1,
            // WHY no class: the storefront bundle has classes such as `fixed inset-0` that
            // would let a text cover the page.
            'Attr.AllowedClasses' => [],
            'Attr.AllowedFrameTargets' => ['_blank'],
            'Attr.AllowedRel' => ['nofollow', 'noopener', 'noreferrer', 'sponsored', 'ugc'],
            'HTML.SafeIframe' => true,
            'URI.SafeIframeRegexp' => self::IFRAME_SOURCES,
            // `data` is for pictures pasted into the editor; the library accepts it only as
            // the source of a real gif, jpeg or png, never in a link.
            'URI.AllowedSchemes' => ['http' => true, 'https' => true, 'mailto' => true, 'tel' => true, 'data' => true],
            // Keep picture sizes as typed (the library caps them at 1200px).
            'HTML.MaxImgLength' => null,
            'CSS.MaxImgLength' => null,
        ]);
        $definition = $config->maybeGetRawHTMLDefinition();
        if ($definition !== null) {
            $definition->addAttribute('iframe', 'allowfullscreen', 'Bool');
            $definition->addElement('figure', 'Block', 'Flow', 'Common');
            $definition->addElement('figcaption', 'Block', 'Flow', 'Common');
            $definition->addElement('mark', 'Inline', 'Inline', 'Common');
        }

        return $config;
    }
}
