<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The address of one post on our website, found in a text:
 * `/u/<handle>/post/<eight letters>` or `/post/<number>`.
 *
 * Only on our own host: other sites have addresses that look the same.
 */
final class PostAddress
{
    /** @return list<string> the number or the letters of every post a text names, each once */
    public static function allIn(string $text): array
    {
        $found = [];
        foreach (FrontendOrigin::exactOrigins() as $origin) {
            $host = (string) parse_url($origin, PHP_URL_HOST);
            if ($host === '') {
                continue;
            }
            preg_match_all(
                '#(?<![A-Za-z0-9.@-])(?:www\.)?' . preg_quote($host, '#') . '(?::\d+)?/(?:post/\d{1,19}|u/[^/\s]+/post/[A-Za-z]{8})(?![A-Za-z0-9])#i',
                rawurldecode($text),
                $matches
            );
            foreach ($matches[0] as $address) {
                $found[] = basename($address);
            }
        }

        return array_values(array_unique($found));
    }
}
