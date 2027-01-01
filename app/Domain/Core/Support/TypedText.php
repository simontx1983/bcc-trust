<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

if (!defined('ABSPATH')) {
    exit;
}

/** What somebody typed into a form, before it is checked and kept. */
final class TypedText
{
    /**
     * Plain text as typed: one kind of line end, no control characters and no
     * marks that turn the reading direction around. Empty when nothing in it
     * can be seen, null when it is no text.
     */
    public static function clean(#[\SensitiveParameter] mixed $typed): ?string
    {
        if ($typed === null) {
            return '';
        }
        if (!is_string($typed) || preg_match('//u', $typed) !== 1) {
            return null;
        }
        $text = str_replace(["\r\n", "\r"], "\n", $typed);
        $text = (string) preg_replace('/(?![\n\t])\p{Cc}|[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text);

        if (preg_match('/[^\s\p{Z}\p{Cf}]/u', $text) !== 1) {
            return '';
        }

        // The second half starts only where a run of blanks starts, so a long run is read once.
        return (string) preg_replace('/^[\s\p{Z}]++|(?<![\s\p{Z}])[\s\p{Z}]++\z/u', '', $text);
    }
}
