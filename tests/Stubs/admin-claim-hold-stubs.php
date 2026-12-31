<?php

/**
 * AdminClaimHoldEndpoint alone: the services behind it answer what the test
 * puts in $GLOBALS['claim_hold'] and note what they were asked.
 */

namespace {
    require_once __DIR__ . '/admin-validator-write-stubs.php';
}

namespace BCC\Trust\Core\Services {
    final class AdminClaimHoldReadService
    {
        public static function state(int $pageId, int $staffId): ?array
        {
            $GLOBALS['claim_hold']['asked'][] = ['state', $pageId, $staffId];

            return self::answer('state');
        }

        public static function all(): array
        {
            return self::answer('all');
        }

        private static function answer(string $what): ?array
        {
            if ($GLOBALS['claim_hold']['fails']) {
                throw new \RuntimeException('private detail');
            }

            return $GLOBALS['claim_hold'][$what];
        }
    }
}

namespace BCC\Trust\Onchain\Services {
    final class ClaimHoldService
    {
        public const HOLD     = 'hold_claiming';
        public const END      = 'end_claim_hold';
        public const MAX_NOTE = 1000;

        public static function prepare(int $staffId, int $pageId, array $fields): array
        {
            return self::noted('prepare', func_get_args());
        }

        public static function set(int $staffId, int $pageId, array $fields, string $stepUpId, ?string $code): array
        {
            return self::noted('set', func_get_args());
        }

        public static function endable(int $pageId, int $holdId): ?array
        {
            return self::noted('endable', func_get_args());
        }

        public static function endDigest(int $holdId, string $reason): string
        {
            return 'end:' . $holdId . ':' . $reason;
        }

        public static function end(int $staffId, int $pageId, int $holdId, string $reason, string $stepUpId, ?string $code): array
        {
            return self::noted('end', func_get_args());
        }

        private static function noted(string $what, array $args): ?array
        {
            if ($GLOBALS['claim_hold']['fails']) {
                throw new \RuntimeException('private detail');
            }
            $GLOBALS['claim_hold']['asked'][] = [$what, ...$args];

            return $GLOBALS['claim_hold'][$what];
        }
    }
}
