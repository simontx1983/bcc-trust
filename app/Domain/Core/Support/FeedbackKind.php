<?php
/**
 * The kinds of feedback a member can choose, and the staff words for them.
 *
 * The only list on the server. A new kind is one line here, plus the contract
 * and the website; the table holds plain text.
 *
 * @package BCC\Trust\Core\Support
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

if (!defined('ABSPATH')) {
    exit;
}

final class FeedbackKind
{
    /** @var array<string, string> */
    public const LABELS = [
        'good' => 'The good',
        'bad'  => 'The bad',
        'ugly' => 'The ugly',
        'idea' => 'The wish list',
    ];

    public static function label(string $kind): string
    {
        return self::LABELS[$kind] ?? $kind;
    }
}
