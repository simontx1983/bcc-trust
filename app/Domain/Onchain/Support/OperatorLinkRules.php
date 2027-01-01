<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * What an operator may link to from their validator pages: the five fixed
 * addresses of their profile, and up to five links of their own.
 *
 * An address is taken as it was typed or refused, never repaired: a repaired
 * address can lead somewhere else than the operator meant. The host is read
 * with one strict pattern, so there is no address that this class and a
 * browser could read differently.
 *
 * Own links are stored as JSON text in one column ({@see toStore()}), because
 * they are always read and replaced together.
 */
final class OperatorLinkRules
{
    public const MAX_LINKS = 5;
    public const LABEL_MAX = 30;
    public const URL_MAX   = 255;

    /** After a page that shows an account: whatever the service's own Share button adds. */
    private const TAIL = '/?(?:[?#].*)?';

    /**
     * Address fields of the profile, and what each may lead to: the site
     * without "www." or "m.", and a page that shows an account, a group or
     * something they posted. None of the service's other pages. '' = any
     * address. Telegram takes nothing after the address, Discord only an event.
     *
     * The website checks the same: both are tested with
     * tests/Fixtures/operator-link-cases.json.
     */
    public const FIELDS = [
        'website_url'  => '',
        'x_url'        => '(?:x|twitter)\.com/(?:i/communities/\d+'
            . '|(?!(?:home|login|logout|redirect|search|settings|share)(?:[/?#]|\z))\w{1,15}(?:/status/\d+)?)' . self::TAIL,
        'discord_url'  => 'discord\.(?:gg/[\w-]{2,}|com/(?:invite/[\w-]{2,}|servers/[\w-]+|users/\d+|channels/\d+(?:/\d+){0,2}))/?(?:\?event=\d+)?',
        'telegram_url' => '(?:t|telegram)\.me/(?:\+[\w-]{16,}|joinchat/[\w-]{16,}'
            . '|(?:s/)?(?!(?:addemoji|addlist|addstickers|addtheme|boost|confirmphone|contact|giftcode|invoice|joinchat|login|proxy|setlanguage|share|socks)(?:/|\z))[a-z]\w{3,31}(?:/\d+){0,2})/?',
        'youtube_url'  => '(?:youtu\.be/[\w-]+|youtube\.com/(?:watch|playlist|(?:live|shorts)/[\w-]+'
            . '|(?:@|(?:c|channel|user)/)(?:[\w.-]|%[89a-f][0-9a-f])+(?:/[a-z]+)?))' . self::TAIL,
    ];

    /** Names with a dot whose last part starts with a letter: no IP address in any spelling, no "localhost". */
    private const HOST = '/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])\z/i';

    /**
     * Characters nobody sees, blank letters included, or that turn the reading
     * direction around. The two joiners (U+200C, U+200D) stay: scripts and
     * emoji need them.
     */
    private const UNSEEN = '/[\p{Cc}\x{00AD}\x{061C}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180E}\x{200B}\x{200E}\x{200F}'
        . '\x{2028}-\x{202E}\x{2060}-\x{206F}\x{2800}\x{3164}\x{FEFF}\x{FFA0}\x{FFF9}-\x{FFFB}]/u';

    /**
     * A typed address for one of the fields above, or for an own link ('links').
     *
     * @return string|null '' when nothing was typed, null when it is refused
     */
    public static function address(string $field, string $typed): ?string
    {
        $typed = trim($typed, " \t\r\n");
        if ($typed === '') {
            return '';
        }
        // What a browser does with letters outside ASCII. In the host they are
        // then refused; its own form ("xn--…") is accepted.
        $url = (string) preg_replace_callback('/[\x80-\xFF]/', static fn (array $m): string => rawurlencode($m[0]), $typed);
        if (strlen($url) > self::URL_MAX || preg_match('~\Ahttps://([^/?#]+)[a-z0-9\-\~+_.?#=!&;,/:%@$|*\'()\[\]]*\z~i', $url, $m) !== 1) {
            return null;
        }
        $url = 'https://' . substr($url, strlen('https://'));
        if (preg_match(self::HOST, $m[1]) !== 1 || strlen($m[1]) > 253) {
            return null;
        }

        return self::belongs($field, $url) ? $url : null;
    }

    /**
     * Is a stored address one its field may lead to? Rows saved before the
     * rule may hold others; a card leaves those out.
     */
    public static function belongs(string $field, string $url): bool
    {
        $shape = self::FIELDS[$field] ?? '';
        if ($shape === '') {
            return preg_match('~\Ahttps?://.~i', $url) === 1;
        }

        // A browser follows "/./" and "/../" to another page than the one written.
        return preg_match('~\A[^?#]*/\.{1,2}(?:[/?#]|\z)~', $url) === 0
            && preg_match('~\Ahttps?://(?:(?:www|m)\.)?' . $shape . '\z~i', $url) === 1;
    }

    /**
     * The operator's own links as they were sent.
     *
     * @return array{links: list<array{label: string, url: string}>}|array{refused: string}
     *         refused = the place of the first mistake, such as "links[2].url"
     */
    public static function links(mixed $sent): array
    {
        if (!is_array($sent) || !array_is_list($sent) || count($sent) > self::MAX_LINKS) {
            return ['refused' => 'links'];
        }

        $links = [];
        foreach ($sent as $i => $link) {
            if (!is_array($link) || array_diff(array_keys($link), ['label', 'url']) !== []) {
                return ['refused' => "links[{$i}]"];
            }
            $label = self::label($link['label'] ?? null);
            if ($label === null) {
                return ['refused' => "links[{$i}].label"];
            }
            $url = is_string($link['url'] ?? null) ? self::address('links', $link['url']) : null;
            if ($url === null || $url === '') {
                return ['refused' => "links[{$i}].url"];
            }
            $links[] = ['label' => $label, 'url' => $url];
        }

        return ['links' => $links];
    }

    /** One line of plain text with something to see in it, or null. */
    private static function label(mixed $typed): ?string
    {
        if (!is_string($typed) || strlen($typed) > self::LABEL_MAX * 8) {
            return null;
        }
        $label = trim($typed);
        // On broken characters preg_match() answers false: refused as well.
        if (preg_match(self::UNSEEN, $label) !== 0
            || preg_match('/[\p{L}\p{N}\p{P}\p{S}]/u', $label) !== 1
            || mb_strlen($label, 'UTF-8') > self::LABEL_MAX
        ) {
            return null;
        }

        return $label;
    }

    /** @param list<array{label: string, url: string}> $links */
    public static function toStore(array $links): string
    {
        return $links === []
            ? ''
            : json_encode($links, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * What is stored → the list. A value that can't be read is an empty list.
     *
     * @return list<array{label: string, url: string}>
     */
    public static function fromStored(string $stored): array
    {
        $links = [];
        $rows  = $stored === '' ? [] : json_decode($stored, true);
        foreach (is_array($rows) ? array_slice($rows, 0, self::MAX_LINKS) : [] as $row) {
            $label = is_array($row) ? ($row['label'] ?? null) : null;
            $url   = is_array($row) ? ($row['url'] ?? null) : null;
            if (is_string($label) && is_string($url) && str_starts_with($url, 'https://')) {
                $links[] = ['label' => $label, 'url' => $url];
            }
        }

        return $links;
    }
}
