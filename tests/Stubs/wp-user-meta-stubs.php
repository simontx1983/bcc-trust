<?php
/**
 * User meta as WordPress keeps it, for tests of what a value looks like after
 * a save: update_metadata() removes one level of backslashes from what it is
 * given (`wp_unslash()`), stores that, and answers false for an unchanged
 * value. wp_slash() and the unslashing are WordPress's own rules for strings.
 *
 * ⚠ Required from a test's setUp(), inside its separate process, never at file
 * level: the functions are global.
 *
 * Fixture ($GLOBALS['__bcc_user_meta']): user id => meta key => stored string.
 */

declare(strict_types=1);

namespace {
    function wp_slash(string $value): string
    {
        return addslashes($value);
    }

    function get_user_meta(int $userId, string $key, bool $single = false): mixed
    {
        return $GLOBALS['__bcc_user_meta'][$userId][$key] ?? '';
    }

    /** @param string|array<string, string> $value */
    function update_user_meta(int $userId, string $key, string|array $value): bool
    {
        $stored = is_array($value) ? array_map('stripslashes', $value) : stripslashes($value);
        if (($GLOBALS['__bcc_user_meta'][$userId][$key] ?? null) === $stored) {
            return false;
        }
        $GLOBALS['__bcc_user_meta'][$userId][$key] = $stored;

        return true;
    }
}

namespace BCC\Core\Log {
    final class Logger
    {
        /** @var list<string> */
        public static array $errors = [];

        /** @param array<string, mixed> $context */
        public static function error(string $message, array $context = []): void
        {
            self::$errors[] = $message;
        }
    }
}
