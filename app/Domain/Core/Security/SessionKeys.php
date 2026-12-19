<?php
/**
 * SessionKeys: are the secrets that sessions rest on safe to use? (S2)
 *
 * Two checks, both read-only and both answered from wp-config constants
 * alone, never from the database:
 *
 *   - wordPressKeysAreSafe(): the bearer tokens are signed with
 *     wp_salt('auth') = AUTH_KEY . AUTH_SALT (JwtToken). wp_salt() SILENTLY
 *     falls back to a value stored in the database (the auth_key / auth_salt
 *     site options, created on first use) whenever a constant is missing,
 *     empty, WordPress's placeholder phrase, or shares its value with any
 *     other of the ten key and salt constants (WP 7.0.2
 *     wp-includes/pluggable.php:2581). A signing key that lives in the
 *     database is held by anyone holding a copy of it. So tokens are issued
 *     and trusted only while AUTH_KEY and AUTH_SALT are proper constants by
 *     those same rules; otherwise JwtToken refuses (encode throws, decode
 *     answers ERR_KEYS_UNSAFE).
 *     Stricter than wp_salt() on one point: it would also accept SECRET_KEY /
 *     SECRET_SALT in their place. Here AUTH_KEY and AUTH_SALT themselves
 *     must be proper.
 *
 *   - encryptionKeyIsUsable(): BCC_ENCRYPTION_KEY is defined and at least
 *     MIN_ENCRYPTION_KEY_LENGTH bytes once trimmed. bcc-trust.php's boot
 *     treats an unusable key exactly like a missing one (inert mode and its
 *     notice). That also rules out the documented placeholders, which are
 *     shorter.
 *
 * Neither check ever reads, prints or logs a value.
 *
 * @package BCC\Trust\Core\Security
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Security;

if (!defined('ABSPATH')) {
    exit;
}

final class SessionKeys
{
    /** Bytes, after trimming. */
    public const MIN_ENCRYPTION_KEY_LENGTH = 32;

    /**
     * The ten constants wp_salt() compares with one another: a value any two
     * of them share counts as unset there.
     */
    public const WORDPRESS_KEY_CONSTANTS = [
        'AUTH_KEY', 'AUTH_SALT',
        'SECURE_AUTH_KEY', 'SECURE_AUTH_SALT',
        'LOGGED_IN_KEY', 'LOGGED_IN_SALT',
        'NONCE_KEY', 'NONCE_SALT',
        'SECRET_KEY', 'SECRET_SALT',
    ];

    /** The two constants the bearer tokens are signed with (wp_salt('auth')). */
    public const SIGNING_CONSTANTS = ['AUTH_KEY', 'AUTH_SALT'];

    /** wp-config-sample.php's placeholder, which wp_salt() never uses. */
    public const PLACEHOLDER = 'put your unique phrase here';

    public static function wordPressKeysAreSafe(): bool
    {
        $defined = [];
        foreach (self::WORDPRESS_KEY_CONSTANTS as $name) {
            if (defined($name)) {
                $defined[$name] = constant($name);
            }
        }

        // wp_salt() also refuses the placeholder as translated for the site.
        $placeholders = [self::PLACEHOLDER];
        if (function_exists('__')) {
            $placeholders[] = (string) __(self::PLACEHOLDER);
        }

        return self::signingKeysAreSafeIn($defined, $placeholders);
    }

    /**
     * The rule itself, over given values (testable without constants).
     *
     * @param array<string, mixed> $defined      the defined key constants, by name
     * @param list<string>         $placeholders values that never count
     */
    public static function signingKeysAreSafeIn(array $defined, array $placeholders): bool
    {
        // How many of the defined constants hold each value, as wp_salt()
        // counts them.
        $holders = [];
        foreach ($defined as $value) {
            if (is_scalar($value)) {
                $holders[(string) $value] = ($holders[(string) $value] ?? 0) + 1;
            }
        }

        foreach (self::SIGNING_CONSTANTS as $name) {
            $value = $defined[$name] ?? null;
            // A string, and one wp_salt() would take: '' and '0' are falsy there.
            if (!is_string($value) || $value === '' || $value === '0') {
                return false;
            }
            if (in_array($value, $placeholders, true)) {
                return false;
            }
            if (($holders[$value] ?? 0) > 1) {
                return false;
            }
        }

        return true;
    }

    public static function encryptionKeyIsUsable(): bool
    {
        return defined('BCC_ENCRYPTION_KEY') && self::isUsableEncryptionKey(constant('BCC_ENCRYPTION_KEY'));
    }

    public static function isUsableEncryptionKey(mixed $value): bool
    {
        return is_string($value) && strlen(trim($value)) >= self::MIN_ENCRYPTION_KEY_LENGTH;
    }
}
