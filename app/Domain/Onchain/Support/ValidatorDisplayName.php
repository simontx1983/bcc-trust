<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Support;

use BCC\Trust\Onchain\Services\ValidatorPageTitleSync;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The one rule for the name a validator is SHOWN under, claimed or not:
 *
 *   1. its stored name;
 *   2. else the page's title, where a person or an earlier name gave it one;
 *   3. else "Unnamed validator" and its short address; a THORChain node only
 *      its short address, because nobody can name a node there.
 *
 * A stored name or title that is only the operator address, in full or
 * shortened, is no name ({@see ValidatorPageTitleSync::isAddressForm()}).
 *
 * Display only. Nothing stored changes: search matches the page title, so an
 * unnamed validator stays findable by its address.
 */
final class ValidatorDisplayName
{
    public const UNNAMED = 'Unnamed validator';

    /** Every THORChain address starts with it, and no other network's does. */
    private const THORCHAIN_PREFIX = 'thor1';

    /** The stored name, trimmed, or '' when there is none. */
    public static function stored(?string $moniker, string $operatorAddress): string
    {
        $name = trim((string) $moniker);

        return ValidatorPageTitleSync::isAddressForm($name, $operatorAddress) ? '' : $name;
    }

    /**
     * @param string $title the page's title, where the caller has it; returned as stored
     */
    public static function shown(?string $moniker, string $operatorAddress, string $title = ''): string
    {
        $name = self::stored($moniker, $operatorAddress);
        if ($name !== '') {
            return $name;
        }
        if (trim($title) !== '' && !ValidatorPageTitleSync::isAddressForm(trim($title), $operatorAddress)) {
            return $title;
        }

        if ($operatorAddress === '') {
            return $title;
        }

        return str_starts_with($operatorAddress, self::THORCHAIN_PREFIX)
            ? self::shortAddress($operatorAddress, 8)
            : self::UNNAMED . ' ' . self::shortAddress($operatorAddress, 6);
    }

    /**
     * What a picture made from the name is made from: the address, not the
     * words in front of it, which would give every unnamed validator the same
     * letters and colour. Any other name comes back as it is.
     */
    public static function forCrest(string $shown): string
    {
        return preg_match('/^' . self::UNNAMED . ' (\S+)$/D', $shown, $m) === 1 ? $m[1] : $shown;
    }

    /** The first characters and the last 4: 6 and 4, on THORChain 8 and 4, as the fetchers shorten them. */
    private static function shortAddress(string $address, int $first): string
    {
        return strlen($address) <= $first + 7 ? $address : substr($address, 0, $first) . '...' . substr($address, -4);
    }
}
