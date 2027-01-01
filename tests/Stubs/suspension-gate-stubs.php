<?php
/**
 * Fixture-backed stubs for SuspensionGateParityTest.
 *
 * Loaded ONLY inside a PHPUnit subprocess (RunTestsInSeparateProcesses),
 * never in the main test process, so the fake FQN classes below cannot
 * shadow the real bcc-core / bcc-trust classes anywhere else.
 *
 * Fixture shape ($GLOBALS['__bcc_susp_fixture']):
 *   user_id      int              value get_current_user_id() returns
 *   suspended    bool             true → Permissions::is_not_suspended() = false
 *   user_meta    array<int,array> get_user_meta($uid, $key, true) map
 *   bypass_args  list<bool>       records $allowAdminBypass per gate call
 *   repo_reached bool             set when GatedGroupRepository is queried
 *   throttled    bool             true → Throttle::allow() returns false (429)
 *   throttled_actions list<string> the same, for these actions only (optional)
 *   throttle_calls list<array{string,int,int,?string}> records [key, limit, window, bucket key]
 */

declare(strict_types=1);

namespace BCC\Core\Security {
    if (!class_exists(Throttle::class, false)) {
        class Throttle
        {
            public static function allow(string $key, int $limit, int $window, ?string $bucketKey = null): bool
            {
                $GLOBALS['__bcc_susp_fixture']['throttle_calls'][] = [$key, $limit, $window, $bucketKey];
                return empty($GLOBALS['__bcc_susp_fixture']['throttled'])
                    && !in_array($key, $GLOBALS['__bcc_susp_fixture']['throttled_actions'] ?? [], true);
            }
        }
    }
}

namespace BCC\Trust\Core\Security {
    // WatchingEndpoint::watch throttles through bcc-trust's own RateLimiter
    // (DB-backed in production). Same fixture switch as Throttle above.
    if (!class_exists(RateLimiter::class, false)) {
        class RateLimiter
        {
            public static function allow(string $action, ?int $limit = null, ?int $window = null): bool
            {
                $GLOBALS['__bcc_susp_fixture']['throttle_calls'][] = [$action, (int) $limit, (int) $window];
                return empty($GLOBALS['__bcc_susp_fixture']['throttled']);
            }
        }
    }
}

namespace BCC\Core\Permissions {
    if (!class_exists(Permissions::class, false)) {
        class Permissions
        {
            public static function is_not_suspended(?int $user_id = null, bool $allowAdminBypass = true): bool
            {
                $GLOBALS['__bcc_susp_fixture']['bypass_args'][] = $allowAdminBypass;
                return empty($GLOBALS['__bcc_susp_fixture']['suspended']);
            }

            /**
             * Tri-state mirror of bcc-core Permissions::suspensionState() (#84):
             * TRUE suspended, FALSE not, NULL unknown. Ids listed in
             * $GLOBALS['__bcc_suspension_unknown'] read as UNKNOWN.
             */
            public static function suspensionState(?int $userId = null, bool $allowAdminBypass = true): ?bool
            {
                if (in_array($userId, $GLOBALS['__bcc_suspension_unknown'] ?? [], true)) {
                    return null;
                }
                return !self::is_not_suspended((int) $userId, $allowAdminBypass);
            }
        }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    if (!class_exists(WalletRepository::class, false)) {
        class WalletRepository
        {
            /** @return list<object> */
            public static function getForUserOrThrow(int $userId, ?string $walletType = null, bool $verifiedOnly = false): array
            {
                return [];
            }
        }
    }

    if (!class_exists(GatedGroupRepository::class, false)) {
        class GatedGroupRepository
        {
            /** @return list<mixed> */
            public static function listAllGatedGroupConfigs(): array
            {
                $GLOBALS['__bcc_susp_fixture']['repo_reached'] = true;
                return [];
            }
        }
    }
}

namespace {
    // H7: the opt-out map is read through bcc-core's UserMetaRepository and
    // written through UserMetaSwapRepository; this world's stand-ins use
    // the user-meta fixture below.
    require_once __DIR__ . '/user-meta-fixture-stand-ins.php';

    if (!function_exists('get_current_user_id')) {
        function get_current_user_id(): int
        {
            return (int) ($GLOBALS['__bcc_susp_fixture']['user_id'] ?? 0);
        }
    }

    if (!function_exists('get_user_meta')) {
        /** @return mixed */
        function get_user_meta(int $user_id, string $key = '', bool $single = false)
        {
            return $GLOBALS['__bcc_susp_fixture']['user_meta'][$user_id][$key] ?? '';
        }
    }

    if (!class_exists('WP_REST_Request')) {
        class WP_REST_Request
        {
            /** @return mixed */
            public function get_param(string $key)
            {
                return null;
            }
        }
    }

    if (!class_exists('WP_REST_Response')) {
        class WP_REST_Response
        {
            /** @var mixed */
            public $data;
            public int $status;

            /**
             * @param mixed                $data
             * @param array<string, mixed> $headers
             */
            public function __construct($data = null, int $status = 200, array $headers = [])
            {
                $this->data   = $data;
                $this->status = $status;
            }

            /** @return mixed */
            public function get_data()
            {
                return $this->data;
            }

            public function get_status(): int
            {
                return $this->status;
            }

            public function header(string $key, string $value, bool $replace = true): void
            {
            }
        }
    }
}
