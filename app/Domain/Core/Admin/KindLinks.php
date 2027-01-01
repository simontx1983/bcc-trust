<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Admin;

if (!defined('ABSPATH')) {
    exit;
}

/** The row of links above a staff list, one per kind, as WordPress draws it. */
final class KindLinks
{
    /**
     * Escaped HTML. A kind that is only sometimes there is left out while
     * nothing has it, unless it is the one being looked at.
     *
     * @param array<string, array{label: string, url: string, count: int|null, always: bool}> $links by kind; a count of null could not be read
     */
    public static function html(array $links, string $current): string
    {
        $items = [];
        foreach ($links as $kind => $link) {
            if (!$link['always'] && $link['count'] === 0 && $kind !== $current) {
                continue;
            }
            $items[] = '<li><a href="' . esc_url($link['url']) . '"' . ($kind === $current ? ' class="current" aria-current="page"' : '') . '>'
                . esc_html($link['label'])
                . ($link['count'] === null ? '' : ' <span class="count">(' . number_format_i18n($link['count']) . ')</span>') . '</a>';
        }

        return '<ul class="subsubsub">' . implode(" |</li>\n", $items) . '</li></ul>';
    }
}
