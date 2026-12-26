<?php

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/onchain-admin-action-stubs.php';

    final class NftCommunityIntakeSpy
    {
        public static array $transients = [];
        public static array $calls = [];
        public static ?object $row = null;
        public static bool $verificationOk = true;
        public static bool $requestOk = true;
        public static string $provisionStatus = 'created';
        public static bool $enrichmentOk = true;
        public static bool $throwRead = false;
        public static bool $transientUnchanged = false;
        public static string $requestStatus = 'requested';
        public static array $addResult = ['ok' => true, 'collection_id' => 41];
    }

    function set_transient(string $key, mixed $value, int $ttl = 0): bool
    {
        if (NftCommunityIntakeSpy::$transientUnchanged && (NftCommunityIntakeSpy::$transients[$key] ?? null) === $value) {
            return false;
        }
        NftCommunityIntakeSpy::$transients[$key] = $value;
        return true;
    }

    function get_transient(string $key): mixed
    {
        return NftCommunityIntakeSpy::$transients[$key] ?? false;
    }

    function delete_transient(string $key): bool
    {
        unset(NftCommunityIntakeSpy::$transients[$key]);
        return true;
    }

    function esc_url(string $url): string { return htmlspecialchars($url, ENT_QUOTES); }
    function number_format_i18n(float $number, int $decimals = 0): string { return number_format($number, $decimals); }
    function esc_attr(string $value): string { return htmlspecialchars($value, ENT_QUOTES); }
    function wp_create_nonce(string $action): string { return 'nonce:' . $action; }
    function wp_nonce_field(string $action): void
    {
        echo '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce($action)) . '">';
    }
}

namespace BCC\Trust\Onchain\Repositories {
    final class CollectionRepository
    {
        public static function writeMark(): int { return count(\NftCommunityIntakeSpy::$calls); }
        public static function rewindTo(int $mark): void
        {
            \NftCommunityIntakeSpy::$calls = array_slice(\NftCommunityIntakeSpy::$calls, 0, $mark);
        }
        public static function findForAdminDetail(int $id): ?object
        {
            if (\NftCommunityIntakeSpy::$throwRead) {
                throw new RepositoryReadFailure('unavailable');
            }
            return \NftCommunityIntakeSpy::$row;
        }

        public static function applyEnrichment(int $id, array $fields): bool
        {
            \NftCommunityIntakeSpy::$calls[] = ['metadata', $id, $fields];
            if (\NftCommunityIntakeSpy::$enrichmentOk && \NftCommunityIntakeSpy::$row !== null) {
                \NftCommunityIntakeSpy::$row->collection_name = $fields['collection_name'];
            }
            return \NftCommunityIntakeSpy::$enrichmentOk;
        }
    }
}

namespace BCC\Trust\Onchain\Services {
    final class ManualCollectionIntakeService
    {
        public const REFUSED_WRITE_FAILED = 'write_failed';
        public function add(string $family, int $chain, string $identifier, int $operator): array
        {
            return \NftCommunityIntakeSpy::$addResult;
        }
    }

    final class CommunityRequestService
    {
        public function applyVerification(array $verify, array $unverify, int $operator): array
        {
            \NftCommunityIntakeSpy::$calls[] = ['verify', $verify, $unverify, $operator];
            return ['ok' => \NftCommunityIntakeSpy::$verificationOk, 'changed' => 1, 'withdrawn' => 0];
        }

        public function request(int $id, int $operator): array
        {
            \NftCommunityIntakeSpy::$calls[] = ['request', $id, $operator];
            return ['ok' => \NftCommunityIntakeSpy::$requestOk, 'status' => \NftCommunityIntakeSpy::$requestStatus];
        }
    }

    final class GatedGroupProvisioningService
    {
        public function provisionOne(int $id): array
        {
            \NftCommunityIntakeSpy::$calls[] = ['provision', $id];
            return ['status' => \NftCommunityIntakeSpy::$provisionStatus, 'group_id' => 23];
        }
    }
}
