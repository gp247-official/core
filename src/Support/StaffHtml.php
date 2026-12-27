<?php

namespace GP247\Core\Support;

use Illuminate\Validation\ValidationException;

/**
 * Rich HTML saved by staff who are not administrators. It is printed on the storefront, which
 * shares its address with the admin area, so a script in it could act as the administrator who
 * opens the page.
 *
 * Anything that runs code or asks for data is refused with its name, so nothing disappears
 * silently; harmless leftovers are cleaned. A text that did not change is left alone: staff can
 * still edit the rest of a page whose map or widget an administrator put in.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-staff-html-no-active-content
 * @aidlc-adr compat-foundation_staff-html-refuses-active-content
 */
final class StaffHtml
{
    /** Parts reported by RichHtmlCleaner::removals() that make a text more than formatting. */
    private const ACTIVE = '~^(unreadable$|(script|iframe|frame|frameset|object|embed|applet|form|input|button|select|textarea|style|link|meta|base|svg|math|template|noscript|portal)(\[|$)'
        . '|[^\[]*\[(on|x-|v-|wire:|@|:|srcdoc|formaction|[^=\]]+=(javascript|vbscript|data|file):))~i';

    /**
     * The text to store.
     *
     * @param string $html          As typed.
     * @param string $stored        What the record holds now.
     * @param bool   $administrator Whether the writer is an administrator (kept as typed).
     * @param string $field         Form field the refusal is shown on.
     * @return string
     * @throws ValidationException When the text holds something only an administrator may use.
     */
    public static function accept(string $html, string $stored, bool $administrator, string $field): string
    {
        if ($administrator || $html === $stored) {
            return $html;
        }
        $cleaner = app(RichHtmlCleaner::class);
        $active = array_values(array_filter($cleaner->removals($html), static fn (string $part) => preg_match(self::ACTIVE, $part) === 1));
        if ($active !== []) {
            throw ValidationException::withMessages([$field => str_replace(':parts', implode(', ', array_slice(self::names($active), 0, 5)), (string) gp247_language_quickly(
                'admin.staff_html_refused',
                'Only an administrator can use this in a text: :parts. Remove it, or ask an administrator to save.'
            ))]);
        }

        return $cleaner->clean($html);
    }

    /**
     * The refused parts as a person would name them: `<iframe>`, `onclick`, `javascript:`.
     *
     * @param array<int, string> $parts As RichHtmlCleaner::removals() names them.
     * @return array<int, string>
     */
    private static function names(array $parts): array
    {
        $names = [];
        foreach ($parts as $part) {
            [$tag, $attribute] = explode('[', rtrim($part, ']'), 2) + [1 => ''];
            $names[] = match (true) {
                $part === 'unreadable' => 'HTML',
                preg_match(self::ACTIVE, $tag) === 1 => '<' . $tag . '>',
                str_contains($attribute, '=') => substr((string) strrchr($attribute, '='), 1),
                default => $attribute,
            };
        }

        return array_values(array_unique($names));
    }
}
