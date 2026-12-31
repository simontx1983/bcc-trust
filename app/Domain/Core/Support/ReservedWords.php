<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The words that say "I am staff": nobody may choose them for a public
 * handle or, unless they are staff, for a display name.
 *
 *   - A HANDLE may not contain "admin" or "support" anywhere. "badminton"
 *     and "supporter" are refused with it, on purpose. Hyphens don't hide a
 *     word ("ad-min", "bccad-min"), but one that only comes about where two
 *     others meet, inside both, is fine ("nomad-mint", "nomad-miner").
 *   - A DISPLAY NAME may not hold one of the words in IN_NAME as a whole
 *     word. A capital starts a word ("SupportTeam", "SiteAdmin"). "Badminton
 *     Ben" and "Supporter of Atoms" are fine. Letters written apart ("a d m
 *     i n", "sup port") are read together.
 *
 * Both are compared after letters and digits that are drawn alike are read
 * as the plain letter. The table covers the letters these words need, not
 * every look-alike. SolanaValidatorNames has a table too, but for another
 * question (are two names the same?): it drops the spaces between words and
 * reads "i" as "l", so it can't answer this one.
 *
 * Pure: the callers decide who is staff and what a refusal says.
 */
final class ReservedWords
{
    /** @var list<string> */
    private const IN_HANDLE = ['admin', 'support'];

    /** The last three are our own name in small letters. @var list<string> */
    private const IN_NAME = [
        'admin', 'admins', 'administrator', 'administrators', 'support',
        'bccadmin', 'bccadministrator', 'bccsupport',
    ];

    /** Letters drawn like the plain one, in lower case. @var array<string, string> */
    private const LETTERS = [
        'а' => 'a', 'α' => 'a', 'λ' => 'a', 'ɑ' => 'a', 'ᴀ' => 'a', 'ꭺ' => 'a', 'ꓮ' => 'a',
        'cl' => 'd', 'ԁ' => 'd', 'đ' => 'd', 'ɗ' => 'd', 'ᴅ' => 'd', 'ꭰ' => 'd', 'ꓓ' => 'd',
        'l' => 'i', 'і' => 'i', 'ӏ' => 'i', 'ι' => 'i', 'ı' => 'i', 'ɪ' => 'i', 'ꓲ' => 'i',
        'rn' => 'm', 'м' => 'm', 'μ' => 'm', 'ᴍ' => 'm', 'ꮇ' => 'm', 'ꓟ' => 'm',
        'п' => 'n', 'ν' => 'n', 'η' => 'n', 'ո' => 'n', 'ɴ' => 'n', 'ꓠ' => 'n',
        'о' => 'o', 'ο' => 'o', 'օ' => 'o', 'ø' => 'o', 'ᴏ' => 'o', 'ꓳ' => 'o',
        'р' => 'p', 'ρ' => 'p', 'ᴘ' => 'p', 'ꮲ' => 'p', 'ꓑ' => 'p',
        'г' => 'r', 'ʀ' => 'r', 'ꮢ' => 'r', 'ꓣ' => 'r',
        'ѕ' => 's', 'ꜱ' => 's', 'ꮪ' => 's', 'ꓢ' => 's',
        'т' => 't', 'τ' => 't', 'ŧ' => 't', 'ᴛ' => 't', 'ꭲ' => 't', 'ꓔ' => 't',
        'υ' => 'u', 'ս' => 'u', 'ᴜ' => 'u', 'ꓴ' => 'u',
    ];

    /** Digits and signs that stand in for a letter. @var array<string, string> */
    private const DIGITS = ['a' => '4', 'i' => '1!|', 'o' => '0', 's' => '5$', 't' => '7'];

    /** wp_users.display_name holds no more: what comes after is never stored. */
    private const NAME_COLUMN = 250;

    public static function inHandle(string $handle): bool
    {
        $handle  = strtr(strtolower($handle), self::LETTERS);
        $letters = strtr($handle, '01457', 'oiast');
        foreach (self::IN_HANDLE as $word) {
            $apart = self::apart($word, '-');
            if (str_contains($letters, $word) || preg_match("/(?<![a-z]){$apart}|{$apart}(?![a-z])/", $handle) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Expects the text as it will be stored, after sanitize_text_field(). */
    public static function inName(string $name): bool
    {
        // The name as other people read it: the API decodes it once, too.
        $text = PlainTextFields::decode(mb_substr(mb_scrub($name, 'UTF-8'), 0, self::NAME_COLUMN, 'UTF-8'));
        if (class_exists(\Normalizer::class)) {
            // Accents come apart; wide, bold and circled letters become plain.
            $plain = \Normalizer::normalize($text, \Normalizer::FORM_KD);
            $text  = is_string($plain) ? $plain : $text;
        }
        // Accents, and characters that draw nothing.
        $text = (string) preg_replace('/[\p{M}\p{Cf}]+/u', '', $text);
        // A capital starts a word: "TechSupport", "BCCSupport".
        $text = (string) preg_replace('/(?<=\p{Ll})(?=\p{Lu})|(?<=\p{Lu})(?=\p{Lu}\p{Ll})/u', ' ', $text);
        $text = strtr(mb_strtolower($text, 'UTF-8'), self::LETTERS);

        foreach (self::IN_NAME as $word) {
            // A check that could not be finished counts as a hit.
            if (preg_match('/(?<![a-z])' . self::apart($word, '[^a-z]') . '(?![a-z])/', $text) !== 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * The word as a pattern: any number of $between from letter to letter, and
     * a digit in place of a letter. A letter inside the word is settled the
     * first time it is found, so a long row of digits costs no more than its
     * length.
     */
    private static function apart(string $word, string $between): string
    {
        $pattern = '';
        $last    = strlen($word) - 1;
        foreach (str_split($word) as $at => $letter) {
            $digits   = self::DIGITS[$letter] ?? '';
            $pattern .= match (true) {
                $at === 0                       => "[{$letter}{$digits}]",
                $at === $last || $digits === '' => "{$between}*[{$letter}{$digits}]",
                default                         => "(?>{$between}*{$letter}|{$between}*?[{$digits}])",
            };
        }

        return $pattern;
    }
}
