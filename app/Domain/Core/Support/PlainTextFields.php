<?php
/**
 * PlainTextFields — the API hands out plain text for the fields a member types.
 *
 * WordPress stores a member's display name and About text (the `bio`) through
 * `wp_update_user()`, whose `pre_user_*` filters (kses, `_wp_specialchars`) turn
 * "&" into "&amp;" for anyone without `unfiltered_html`. Community and page
 * names and descriptions are WordPress posts and take the same path. Read back
 * raw, the website drew a literal "&amp;" for a member who typed "&".
 *
 * The stored form stays as WordPress and PeepSo expect it. The response
 * envelope (REST\Envelope) reads it back as the text the member typed, for an
 * exact list of keys, so the one place every `/bcc/v1` success answer passes
 * through is the one place that is right. Nothing becomes HTML on the way: the
 * result is a JSON string, and every reader draws it as text (a React text
 * node, Next.js metadata, the JSON-LD serialiser that escapes `<`, `>` and `&`).
 *
 * Decoding is ONE pass, as the encoding was: "&amp;amp;" is the text "&amp;".
 *
 * Keys not listed here are never touched, so a field that holds HTML or
 * Markdown is safe. Add a key only when its value is text a person or an
 * admin typed and WordPress stored encoded.
 *
 * @package BCC\Trust\Core\Support
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

if (!defined('ABSPATH')) {
    exit;
}

final class PlainTextFields
{
    /**
     * @var list<string>
     */
    public const KEYS = ['display_name', 'name', 'bio', 'description'];

    /** The text as it was typed: stored entities read back as the characters they stand for. */
    public static function decode(string $stored): string
    {
        if (!str_contains($stored, '&')) {
            return $stored;
        }

        return html_entity_decode($stored, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * $data with every listed key's string value decoded, at any depth.
     * Arrays only: a value under a listed key that is not a string is left as it is.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    public static function inResponse(array $data): array
    {
        return self::walk($data, array_flip(self::KEYS));
    }

    /**
     * The walk runs on every success answer, so the listed keys are looked up
     * by key (one hash probe), not searched for on every string leaf.
     *
     * @param array<array-key, mixed>  $data
     * @param array<string, int>       $lookup KEYS flipped
     * @return array<array-key, mixed>
     */
    private static function walk(array $data, array $lookup): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::walk($value, $lookup);
            } elseif (is_string($value) && isset($lookup[$key])) {
                $data[$key] = self::decode($value);
            }
        }

        return $data;
    }
}
