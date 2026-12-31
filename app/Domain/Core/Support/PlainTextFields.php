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
 * Decoding is ONE pass over what is stored. WordPress saves these fields without
 * double-encoding (`_wp_specialchars(…, double_encode=false)`), so a typed "&amp;"
 * is stored as "&amp;" and reads back as "&" (the contract's §1.10 says the same);
 * a stored "&amp;amp;", which only another path writes, reads as the text "&amp;".
 * A value that is already plain and goes through the envelope is escaped first
 * (CardViewService::bioForResponse), so the envelope's pass returns it unchanged.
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

    /**
     * How an article's title, excerpt and text stand in the database.
     *
     * WordPress's cleaning reads every `<` as the start of a tag and drops what follows, so "5 < 6",
     * `Map<string, int>` or a code sample lost words. Coded, there is nothing for it to take out.
     * Coded TWICE, so the text is still plain text for a reader that decodes HTML entities once.
     * ⚠ Safe for ONE decode only: a reader that decodes twice gets real tags back.
     */
    private const STORED_AS = ['&' => '&amp;amp;', '<' => '&amp;lt;', '>' => '&amp;gt;'];

    /** The same for a percent sign, in a title only: {@see titleToStore()}. */
    private const STORED_PERCENT = '&amp;#37;';

    /** What the cleaning left in articles saved before the coding. */
    private const STORED_BEFORE = ['&amp;' => '&', '&lt;' => '<', '&gt;' => '>'];

    /** What the author typed → what is stored. Every write of an article's title, excerpt or text. */
    public static function textToStore(string $typed): string
    {
        return strtr($typed, self::STORED_AS);
    }

    /**
     * {@see textToStore()} for a title, which also goes through sanitize_text_field(). That takes out
     * every `%` with two characters of 0-9 and a-f behind it, so "a 5%fee" became "a 5ee". Only such a
     * `%` is coded; any other stays as it is.
     */
    public static function titleToStore(string $typed): string
    {
        return (string) preg_replace('/%(?=[a-f0-9]{2})/i', self::STORED_PERCENT, self::textToStore($typed));
    }

    /**
     * What is stored → what the author typed. Every read of an article's title, excerpt or text; for
     * the fields above it is {@see decode()}.
     *
     * One pass, so nothing is decoded twice. ⚠ The result is plain text and may hold `<`: never print
     * it as HTML.
     */
    public static function textFromStored(string $stored): string
    {
        return strtr($stored, array_flip(self::STORED_AS) + [self::STORED_PERCENT => '%'] + self::STORED_BEFORE);
    }

    /** The text as it was typed: stored entities read back as the characters they stand for. */
    public static function decode(string $stored): string
    {
        if (!str_contains($stored, '&')) {
            return $stored;
        }

        return html_entity_decode($stored, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * A member's name as it goes into an email: the text as typed, with control
     * characters and line breaks turned into single spaces, so a name can never
     * add a line to a subject or header. An HTML mail still escapes it, as it
     * did before; a plain-text mail now shows "Tom & Jerry", not "Tom &amp; Jerry".
     */
    public static function forMail(string $name): string
    {
        return trim((string) preg_replace('~[\p{C}\s]+~u', ' ', self::decode($name)));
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
