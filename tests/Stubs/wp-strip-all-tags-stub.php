<?php
/**
 * WordPress's wp_strip_all_tags(), as wp-includes/formatting.php defines it:
 * script and style elements removed with their contents, every other tag
 * stripped, optionally line breaks collapsed, then trimmed.
 *
 * Required from setUp() of a #[RunTestsInSeparateProcesses] class, never at
 * file scope, so no other suite sees it.
 */

declare(strict_types=1);

if (!function_exists('wp_strip_all_tags')) {
    function wp_strip_all_tags(string $text, bool $remove_breaks = false): string
    {
        $text = (string) preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', $text);
        $text = strip_tags($text);
        if ($remove_breaks) {
            $text = (string) preg_replace('/[\r\n\t ]+/', ' ', $text);
        }

        return trim($text);
    }
}
