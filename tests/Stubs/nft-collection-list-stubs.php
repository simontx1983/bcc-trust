<?php

declare(strict_types=1);

/**
 * Stand-ins for the pasted-list flow on NFT Discovery. Loaded only in separate
 * processes. The routes, the list, the confirm-and-create service, the address
 * rules and the picture rules are the real ones.
 */

namespace BCC\Trust\Onchain\Repositories {
    final class ChainRepository
    {
        /** @var list<object> */
        public static array $chains = [];

        public static function getAll(): array { return self::$chains; }

        public static function getActive(): array
        {
            return array_values(array_filter(self::$chains, static fn (object $c): bool => (int) $c->is_active === 1));
        }

        public static function getById(int $id): ?object
        {
            foreach (self::$chains as $chain) {
                if ((int) $chain->id === $id) {
                    return $chain;
                }
            }

            return null;
        }
    }

    final class CollectionRepository
    {
        public static function writeMark(): int { return 0; }
        public static function rewindTo(int $mark): void {}

        public static function findForAdminDetail(int $id): ?object
        {
            if (in_array($id, \NftListSpy::$unreadable, true)) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'unavailable');
            }

            return \NftListSpy::$rows[$id] ?? null;
        }

        public static function readProvisioningRow(int $id): array
        {
            if (\NftListSpy::$provisioningUnavailable) {
                return ['row' => null, 'available' => false];
            }

            return ['row' => \NftListSpy::$rows[$id] ?? null, 'available' => true];
        }

        public static function hasOtherVerifiedNamed(string $name, int $exceptId): bool
        {
            return in_array($name, \NftListSpy::$verifiedNames, true);
        }

        public static function applyEnrichment(int $id, array $fields): bool
        {
            \NftListSpy::$calls[] = ['name', $id, $fields['collection_name']];
            \NftListSpy::$rows[$id]->collection_name = $fields['collection_name'];

            return true;
        }
    }

    final class GatedGroupRepository
    {
        public static function findGroupForCollection(int $chainId, string $contract): ?int
        {
            return \NftListSpy::$groups[$chainId . '|' . $contract] ?? null;
        }
    }
}

namespace BCC\Trust\Onchain\Support {
    final class OnchainCircuitBreaker
    {
        public static function isResting(int $chainId): bool { return in_array($chainId, \NftListSpy::$resting, true); }
    }
}

namespace BCC\Trust\Onchain\Services {
    final class ManualCollectionIntakeService
    {
        public const REFUSED_BAD_IDENTIFIER       = 'identifier_invalid';
        public const REFUSED_KEY_COLLISION        = 'identifier_key_collision';
        public const REFUSED_NOT_CW721            = 'cw721_validation_failed';
        public const REFUSED_WRITE_FAILED         = 'write_failed';
        public const REFUSED_UNSUPPORTED_STANDARD = 'standard_not_supported_yet';
        public const REFUSED_UNAVAILABLE          = 'could_not_validate';
        public const REFUSED_NO_CONTRACT          = 'no_contract_at_address';
        public const REFUSED_NOT_DECLARED         = 'nft_not_declared';

        public function add(string $family, int $chainId, string $identifier, int $operatorId): array
        {
            \NftListSpy::$calls[] = ['add', $family, $chainId, $identifier, $operatorId];
            \NftListSpy::$stateDuringCall = \NftListSpy::$meta[$operatorId]['_bcc_nftd_list']['lines'] ?? [];
            $answer = \NftListSpy::$answers[$identifier] ?? ['ok' => false, 'reason' => self::REFUSED_UNAVAILABLE, 'evidence' => ['provider_timeout']];
            if ($answer instanceof \Throwable) {
                throw $answer;
            }

            return $answer;
        }
    }

    final class CommunityRequestService
    {
        public function applyVerification(array $verify, array $unverify, int $operator): array
        {
            \NftListSpy::$calls[] = ['verify', $verify, $operator];

            return ['ok' => true, 'changed' => 1, 'withdrawn' => 0];
        }

        public function request(int $id, int $operator): array
        {
            \NftListSpy::$calls[] = ['request', $id, $operator];

            return ['ok' => true, 'status' => 'requested'];
        }
    }

    final class GatedGroupProvisioningService
    {
        public function provisionOne(int $id): array
        {
            \NftListSpy::$calls[] = ['provision', $id];
            \NftListSpy::$stateDuringCall = \NftListSpy::$meta[\BccAdminTestState::$userId]['_bcc_nftd_list']['lines'] ?? [];
            $status = \NftListSpy::$provision[$id] ?? 'created';
            if ($status instanceof \Throwable) {
                throw $status;
            }

            return ['status' => $status, 'group_id' => 23];
        }
    }
}

namespace BCC\Core\DB {
    final class AdvisoryLock
    {
        public static function acquire(string $key, int $timeout = 0): bool
        {
            if (\NftListSpy::$lockTaken) {
                return false;
            }
            \NftListSpy::$locks[] = $key;

            return true;
        }

        public static function release(string $key): void
        {
            \NftListSpy::$locks = array_values(array_diff(\NftListSpy::$locks, [$key]));
        }
    }
}

namespace {
    require_once __DIR__ . '/onchain-admin-action-stubs.php';

    defined('BCC_TRUST_URL') || define('BCC_TRUST_URL', 'https://example.test/plugin/');
    defined('BCC_TRUST_PATH') || define('BCC_TRUST_PATH', dirname(__DIR__, 2) . '/');
    defined('BCC_TRUST_VERSION') || define('BCC_TRUST_VERSION', 'test');

    final class NftListSpy
    {
        /** @var array<int, array<string, mixed>> */
        public static array $meta = [];
        public static bool $metaFails = false;
        public static array $calls = [];
        /** @var array<int, object> */
        public static array $rows = [];
        public static array $answers = [];
        public static array $groups = [];
        public static array $verifiedNames = [];
        public static array $unreadable = [];
        public static array $provision = [];
        public static bool $provisioningUnavailable = false;
        public static bool $lockTaken = false;
        public static array $locks = [];
        public static array $stateDuringCall = [];
        public static array $scripts = [];
        /** @var list<int> chains whose breaker is open */
        public static array $resting = [];
    }

    /** As WordPress: slashes removed on the way in, false for an unchanged value. */
    function update_user_meta(int $userId, string $key, mixed $value): bool
    {
        if (NftListSpy::$metaFails) {
            return false;
        }
        $value = bcc_test_unslash_deep($value);
        if ((NftListSpy::$meta[$userId][$key] ?? null) === $value) {
            return false;
        }
        NftListSpy::$meta[$userId][$key] = $value;

        return true;
    }

    function bcc_test_unslash_deep(mixed $value): mixed
    {
        return is_array($value) ? array_map('bcc_test_unslash_deep', $value) : (is_string($value) ? stripslashes($value) : $value);
    }

    function wp_slash(mixed $value): mixed
    {
        return is_array($value) ? array_map('wp_slash', $value) : (is_string($value) ? addslashes($value) : $value);
    }

    function get_user_meta(int $userId, string $key, bool $single): mixed
    {
        return NftListSpy::$meta[$userId][$key] ?? '';
    }

    function delete_user_meta(int $userId, string $key): bool
    {
        unset(NftListSpy::$meta[$userId][$key]);

        return true;
    }

    function esc_url(string $url): string { return htmlspecialchars($url, ENT_QUOTES); }
    function number_format_i18n(float $number, int $decimals = 0): string { return number_format($number, $decimals); }
    function esc_attr(string $value): string { return htmlspecialchars($value, ENT_QUOTES); }
    function wp_create_nonce(string $action): string { return 'nonce:' . $action; }
    function wp_nonce_field(string $action, string $name = '_wpnonce', bool $referer = true): void
    {
        echo '<input type="hidden" name="' . $name . '" value="' . esc_attr(wp_create_nonce($action)) . '">';
    }
    function wp_enqueue_script(string $handle, string $src = '', array $deps = [], string $version = '', bool $footer = false): void
    {
        NftListSpy::$scripts[] = $handle;
    }
}
