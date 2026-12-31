<?php

declare(strict_types=1);

/**
 * MemberErasure for the tests of its callers: which way in they took, and
 * WordPress's deletion as that test's own stand-in has it.
 */

namespace BCC\Trust\Core\Services {
    if (!class_exists(MemberErasure::class, false)) {
        final class MemberErasure
        {
            /** @var list<string> */
            public static array $calls = [];
            /** Whether the account is known to be gone. */
            public static bool $proven = true;

            public static function deleteAccount(int $userId): bool
            {
                self::$calls[] = 'deleteAccount:' . $userId;

                return \wp_delete_user($userId) && self::$proven;
            }

            public static function discardSignup(int $userId): bool
            {
                self::$calls[] = 'discardSignup:' . $userId;

                return \wp_delete_user($userId);
            }
        }
    }
}
