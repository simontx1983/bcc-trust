<?php
/**
 * AnnouncementBlockedCommentsTest: secret-page-announcement-stubs.php has no
 * operator. This one answers from $GLOBALS['__bcc_operators'] (page => user;
 * 'throws' => true: it cannot be read), records who asked in
 * $GLOBALS['__bcc_operator_asked'], and must be loaded FIRST, so that file's own double is skipped. The audit
 * log is silent.
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Security {
    if (!class_exists(__NAMESPACE__ . '\\AuditLogger', false)) {
        final class AuditLogger
        {
            public static function log(mixed ...$args): void
            {
            }
        }
    }
}

namespace BCC\Trust\Onchain\Services {
    if (!class_exists(__NAMESPACE__ . '\\ValidatorPageOperatorAuthority', false)) {
        final class ValidatorPageOperatorAuthority
        {
            public const DECISION_OPERATOR = 'operator';
            public const DECISION_DENIED   = 'denied';
            public const PUBLIC_REASON     = 'not_claimer';

            /** @return array{decision: string, reason: string|null, operator_user_id: int|null} */
            public static function decide(int $pageId, int $viewerId): array
            {
                $GLOBALS['__bcc_operator_asked'][] = $viewerId;
                if (!empty($GLOBALS['__bcc_operators']['throws'])) {
                    throw new \RuntimeException('claims unreadable');
                }
                $operator = $GLOBALS['__bcc_operators'][$pageId] ?? null;

                return $viewerId > 0 && $viewerId === $operator
                    ? ['decision' => self::DECISION_OPERATOR, 'reason' => null, 'operator_user_id' => $operator]
                    : ['decision' => self::DECISION_DENIED, 'reason' => 'not_claimer', 'operator_user_id' => $operator];
            }
        }
    }
}
