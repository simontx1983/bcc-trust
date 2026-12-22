<?php
/**
 * SolanaValidatorInfoResolver — Solana validator logo source.
 *
 * An operator publishes an icon address and/or a Keybase username in its
 * validator info. Both are free text written by a stranger, so:
 *
 *   - an icon address is used only when it is `https` on the standard port,
 *     with no user part. Where it points and what it returns are checked by
 *     the download itself (ValidatorLogoService);
 *   - otherwise the Keybase username is looked up.
 *
 * Neither proves anything: two validators may publish the same picture.
 *
 * @package BCC\Trust\Onchain\Services
 */

namespace BCC\Trust\Onchain\Services;

use BCC\Trust\Onchain\Contracts\LogoResolver;

if (!defined('ABSPATH')) {
    exit;
}

final class SolanaValidatorInfoResolver implements LogoResolver
{
    /**
     * @param array<string, array{icon: string, keybase: string}> $sources identity => what it published
     */
    public function __construct(
        private readonly array $sources,
        private readonly KeybaseLogoResolver $keybase = new KeybaseLogoResolver()
    ) {
    }

    /** @param string $identity the validator's node identity pubkey */
    public function resolveImageUrl(string $identity): ?string
    {
        $published = $this->sources[$identity] ?? null;
        if ($published === null) {
            return null;
        }

        if (self::isFetchableUrl($published['icon'])) {
            return $published['icon'];
        }

        if ($published['keybase'] === '') {
            return null;
        }

        return $this->keybase->resolveByUsername($published['keybase']);
    }

    /**
     * What to record as tried when nothing was stored, so that the next try
     * waits for the next check.
     */
    public function sourceKey(string $identity): string
    {
        $published = $this->sources[$identity] ?? ['icon' => '', 'keybase' => ''];

        return $published['icon'] !== '' ? $published['icon'] : 'keybase:' . $published['keybase'];
    }

    public static function isFetchableUrl(string $url): bool
    {
        if ($url === '') {
            return false;
        }

        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['host'])) {
            return false;
        }

        return strtolower($parts['scheme'] ?? '') === 'https'
            && !isset($parts['user'])
            && !isset($parts['pass'])
            && ($parts['port'] ?? 443) === 443;
    }
}
