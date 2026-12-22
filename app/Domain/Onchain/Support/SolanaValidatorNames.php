<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Support;

/**
 * The names Solana operators publish on-chain, made safe to show.
 *
 * An operator can publish a name, website and icon through the Config program
 * ("validator info"). The account is signed by the node identity, so a name
 * cannot be put on SOMEONE ELSE'S identity, but the TEXT is free: anyone can
 * publish any string under their own key. Everything here is written by
 * strangers, so nothing in this class trusts it.
 *
 * The same read also carries the icon address and Keybase name an operator
 * published; they are kept (bounded, unchecked) for the logo step, which is
 * where they are judged.
 *
 * Three jobs, all pure (no WordPress, no network):
 *
 *  - {@see fromConfigAccounts()}: read the parsed accounts into
 *    `identity => raw name`, FAIL CLOSED. An identity that published two info
 *    accounts gets no name (which one is current is not decidable here); an
 *    account that is not a one-signer validator-info account is skipped.
 *
 *  - {@see clean()}: make one name displayable, or refuse it. Control,
 *    zero-width, bidirectional-override and other blank-drawing characters are
 *    removed (they let a name print as something else, reorder the text around
 *    it, or look empty), so are angle brackets and a trailing shortened-address
 *    group (that form is how THIS class marks a shared name), whitespace
 *    collapses, the length is capped, and a name that is an address or a link
 *    is refused. NOT a verification of anything.
 *
 *  - {@see resolve()}: when two or more identities publish the same name, EVERY
 *    one of them is shown with its short address, none is hidden. Hiding the
 *    duplicates would let a copycat blank the original. A name written to look
 *    like one of those marked names is marked too.
 *
 * ── WHAT THE COMPARISON COVERS ──────────────────────────────────────────
 * Names are compared after Unicode compatibility folding (when the intl
 * extension is present), case folding, removal of everything that is not a
 * letter or digit, and a small table of the look-alikes copycats use (digit
 * zero and one, Cyrillic and Greek letters that draw like Latin ones). It does
 * NOT cover every confusable character in Unicode. An over-eager match is
 * cheap by design: it only adds an address suffix.
 *
 * A name is never evidence of anything. The only proof on a validator page is
 * the claim.
 */
final class SolanaValidatorNames
{
    /** The Config program that holds validator-info accounts. */
    public const CONFIG_PROGRAM = 'Config1111111111111111111111111111111111111';

    /** The tag key every validator-info account carries first. */
    private const INFO_TAG = 'Va1idator1nfo111111111111111111111111111111';

    /** Longest name kept. The chain's own limit is the same order of size. */
    public const MAX_LENGTH = 64;

    /** Longest icon address kept: the column it ends up in holds no more. */
    private const MAX_ICON_LENGTH = 2048;

    /**
     * Characters that draw nothing but are NOT in the control or format
     * classes (some count as letters or marks), as a character-class body:
     * combining grapheme joiner, Hangul and Khmer fillers, Mongolian and other
     * variation selectors, braille blank, blank hieroglyphs, tag characters.
     */
    private const BLANK = '\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{2800}'
        . '\x{3164}\x{FE00}-\x{FE0F}\x{FFA0}\x{13441}\x{13442}\x{E0000}-\x{E0FFF}';

    /** A trailing bracketed group holding an ellipsis: the shortened-address form. */
    private const TRAILING_FRAGMENT =
        '/\s*\p{Ps}[^\p{Ps}\p{Pe}]*(?:\.{2,}|[\x{2025}\x{2026}\x{22EF}])[^\p{Ps}\p{Pe}]*\p{Pe}$/u';

    /**
     * Look-alikes folded together for the collision test only. Lower case,
     * after case folding. Digits that read as letters are included on purpose.
     *
     * (PHP stores the digit keys as integers.)
     *
     * @var array<int|string, string>
     */
    private const LOOKALIKES = [
        '0' => 'o', '1' => 'l', 'i' => 'l', 'ı' => 'l', 'ǀ' => 'l', 'і' => 'l', 'ј' => 'j',
        'а' => 'a', 'е' => 'e', 'о' => 'o', 'р' => 'p', 'с' => 'c', 'х' => 'x', 'у' => 'y',
        'ѕ' => 's', 'һ' => 'h', 'ԁ' => 'd', 'ԛ' => 'q', 'ԝ' => 'w', 'ɡ' => 'g',
        'α' => 'a', 'ε' => 'e', 'ο' => 'o', 'ρ' => 'p', 'ν' => 'v', 'κ' => 'k', 'τ' => 't',
        'υ' => 'u', 'ι' => 'l', 'β' => 'b', 'η' => 'n', 'χ' => 'x',
    ];

    /**
     * `identity => raw name` from a `getProgramAccounts` result for the Config
     * program, parsed (`jsonParsed`).
     *
     * `null` is "this answer cannot be used" (not a list, or it held no
     * validator-info account at all, which a healthy cluster never does), and
     * the caller keeps every stored name. An empty ARRAY of names is a
     * different answer ("read fine, nobody has a name") and is not null.
     *
     * @param  mixed $result the decoded JSON-RPC `result`
     * `logos` holds, per identity, what it published for a picture: an icon
     * address and/or a Keybase name. Same rule as the names: two info
     * accounts for one identity give neither.
     *
     * @return array{names: array<string, string>, logos: array<string, array{icon: string, keybase: string}>, accounts: int, ambiguous: int}|null
     */
    public static function fromConfigAccounts(mixed $result): ?array
    {
        if (!is_array($result)) {
            return null;
        }

        /** @var array<string, list<array{identity: string, name: string, icon: string, keybase: string}>> $byIdentity */
        $byIdentity = [];
        $accounts   = 0;

        foreach ($result as $entry) {
            $info = self::validatorInfo($entry);
            if ($info === null) {
                continue;
            }
            $accounts++;
            $byIdentity[$info['identity']][] = $info;
        }

        if ($accounts === 0) {
            return null;
        }

        $names     = [];
        $logos     = [];
        $ambiguous = 0;
        foreach ($byIdentity as $identity => $published) {
            if (count($published) > 1) {
                $ambiguous++;
                continue;
            }
            if ($published[0]['name'] !== '') {
                $names[$identity] = $published[0]['name'];
            }
            if ($published[0]['icon'] !== '' || $published[0]['keybase'] !== '') {
                $logos[$identity] = ['icon' => $published[0]['icon'], 'keybase' => $published[0]['keybase']];
            }
        }

        return ['names' => $names, 'logos' => $logos, 'accounts' => $accounts, 'ambiguous' => $ambiguous];
    }

    /**
     * One entry of the result as `{identity, name, icon, keybase}`, or null
     * when it is not a validator-info account signed by exactly one key.
     *
     * @return array{identity: string, name: string, icon: string, keybase: string}|null
     */
    private static function validatorInfo(mixed $entry): ?array
    {
        if (!is_array($entry) || !is_array($entry['account'] ?? null) || !is_array($entry['account']['data'] ?? null)) {
            return null;
        }

        $parsed = $entry['account']['data']['parsed'] ?? null;
        if (!is_array($parsed) || ($parsed['type'] ?? null) !== 'validatorInfo' || !is_array($parsed['info'] ?? null)) {
            return null;
        }

        $keys = $parsed['info']['keys'] ?? null;
        if (!is_array($keys)) {
            return null;
        }

        $signers = [];
        $tagged  = false;
        foreach ($keys as $key) {
            if (!is_array($key) || !is_string($key['pubkey'] ?? null)) {
                return null;
            }
            if (($key['signer'] ?? false) === true) {
                $signers[] = $key['pubkey'];
            } elseif ($key['pubkey'] === self::INFO_TAG) {
                $tagged = true;
            }
        }

        // Exactly one signer, and it is the validator-info tag's partner.
        if (!$tagged || count($signers) !== 1) {
            return null;
        }

        $data = $parsed['info']['configData'] ?? null;
        $data = is_array($data) ? $data : [];
        $name = is_string($data['name'] ?? null) ? $data['name'] : '';

        $icon = is_string($data['iconUrl'] ?? null) ? trim($data['iconUrl']) : '';
        if (strlen($icon) > self::MAX_ICON_LENGTH) {
            $icon = '';
        }

        $keybase = is_string($data['keybaseUsername'] ?? null) ? trim($data['keybaseUsername']) : '';
        if (preg_match('/^[A-Za-z0-9_]{1,16}$/', $keybase) !== 1) {
            $keybase = '';
        }

        return ['identity' => $signers[0], 'name' => $name, 'icon' => $icon, 'keybase' => $keybase];
    }

    /**
     * A name fit to show, or null when it must not be.
     *
     * Refuses: invalid UTF-8; an empty result once stripped; a name that is an
     * address (base58, 32-44 characters, no spaces); a name that is, or
     * contains, a URL with a scheme or `www.` (a bare domain such as
     * `name.com` is shown as plain text: operators use it as their name).
     *
     * Angle brackets and percent-encoded bytes are removed so that every
     * writer stores the same text, whether or not it sanitizes.
     */
    public static function clean(string $raw): ?string
    {
        // preg with /u fails on invalid UTF-8 (returns null): refuse it whole.
        $stripped = preg_replace('/[\p{Cc}\p{Cf}\p{Co}\p{Cn}\p{Zl}\p{Zp}' . self::BLANK . ']+/u', '', $raw);
        if (!is_string($stripped)) {
            return null;
        }

        $stripped = str_replace(['<', '>'], '', $stripped);
        do {
            $stripped = (string) preg_replace('/%[a-f0-9]{2}/i', '', $stripped, -1, $removed);
        } while ($removed > 0);

        $collapsed = preg_replace('/\p{Z}+/u', ' ', $stripped);
        if (!is_string($collapsed)) {
            return null;
        }

        $name = trim($collapsed);
        if ($name === '') {
            return null;
        }

        $name = trim(mb_substr($name, 0, self::MAX_LENGTH, 'UTF-8'));
        // After the cap, so that cutting a longer name cannot leave one behind.
        do {
            $name = trim((string) preg_replace(self::TRAILING_FRAGMENT, '', $name, -1, $removed));
        } while ($removed > 0);
        if ($name === '') {
            return null;
        }

        if (preg_match('/^[1-9A-HJ-NP-Za-km-z]{32,44}$/', $name) === 1) {
            return null; // an address, not a name
        }

        if (preg_match('~(?:[a-z][a-z0-9+.\-]*://|\bwww\.)~i', $name) === 1) {
            return null; // a link, not a name
        }

        return $name;
    }

    /**
     * The comparison form of a name, for the collision test only.
     */
    public static function skeleton(string $name): string
    {
        if (class_exists(\Normalizer::class)) {
            $folded = \Normalizer::normalize($name, \Normalizer::FORM_KC);
            if (is_string($folded)) {
                $name = $folded;
            }
        }

        $lower = mb_strtolower($name, 'UTF-8');
        $lower = strtr($lower, self::LOOKALIKES);

        // Letters and digits only: spaces, punctuation and combining marks
        // are not part of what a name looks like.
        $kept = preg_replace('/[^\p{L}\p{N}]+/u', '', $lower);

        return is_string($kept) ? $kept : $lower;
    }

    /**
     * What to store as each identity's moniker, for the identities in
     * `$identities`: its cleaned name, with the short address added when the
     * name is shared; and NOTHING for an identity with no usable name (the
     * caller keeps the short address for it).
     *
     * @param  array<string, string> $rawNames   identity => raw published name
     * @param  list<string>          $identities the identities listed this run
     * @return array{monikers: array<string, string>, rejected: int, shared: int}
     */
    public static function resolve(array $rawNames, array $identities): array
    {
        $cleaned  = [];
        $rejected = 0;
        foreach ($identities as $identity) {
            if (!isset($rawNames[$identity])) {
                continue;
            }
            $name = self::clean($rawNames[$identity]);
            if ($name === null) {
                $rejected++;
                continue;
            }
            $cleaned[$identity] = $name;
        }

        /** @var array<string, list<string>> $groups */
        $groups = [];
        foreach ($cleaned as $identity => $name) {
            $groups[self::skeleton($name)][] = $identity;
        }

        // How the marked forms of the shared names compare. A name published
        // by one identity only, but written to look like one of them, is
        // marked as well.
        $marked = [];
        foreach ($groups as $skeleton => $members) {
            if ($skeleton === '' || count($members) === 1) {
                continue;
            }
            foreach ($members as $identity) {
                $marked[self::skeleton(self::withShortAddress($cleaned[$identity], $identity))] = true;
            }
        }

        $monikers = [];
        $shared   = 0;
        foreach ($groups as $skeleton => $members) {
            if ($skeleton === '') {
                // Nothing left to compare (punctuation only): no usable name.
                $rejected += count($members);
                continue;
            }
            if (count($members) === 1 && !isset($marked[$skeleton])) {
                $monikers[$members[0]] = $cleaned[$members[0]];
                continue;
            }
            foreach ($members as $identity) {
                $shared++;
                $monikers[$identity] = self::withShortAddress($cleaned[$identity], $identity);
            }
        }

        return ['monikers' => $monikers, 'rejected' => $rejected, 'shared' => $shared];
    }

    /** `Name (abcd...wxyz)`: the short address, in the form the placeholder uses. */
    public static function withShortAddress(string $name, string $identity): string
    {
        $short = strlen($identity) > 8
            ? substr($identity, 0, 4) . '...' . substr($identity, -4)
            : $identity;

        return $name . ' (' . $short . ')';
    }
}
