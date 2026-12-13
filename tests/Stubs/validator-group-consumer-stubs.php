<?php

declare(strict_types=1);

namespace {
    function get_current_user_id(): int { return $GLOBALS['consumer_actor']; }
    function get_post(int $id): mixed { return null; }
    function wp_cache_delete(mixed $key, string $group = ''): bool { return true; }
    function wp_delete_post(int $id, bool $force = false): object { return (object) ['ID' => $id]; }
    final class PeepSoGroup
    {
        public function __construct(?int $id = null, ?array $data = null) { $GLOBALS['consumer_legacy_creates']++; }
        public function get(string $key): int { return 801; }
    }
    final class PeepSoGroupUser
    {
        public function __construct(int $groupId, ?int $userId = null, mixed $group = null) {}
        public function member_leave(): bool { return true; }
    }
}
namespace BCC\Core\Log {
    final class Logger
    {
        public static function info(string $message, array $context = []): void {}
        public static function error(string $message, array $context = []): void {}
        public static function warning(string $message, array $context = []): void {}
    }
}
namespace BCC\Core\Observability { final class DegradationMetrics { public static function record(string $system, string $event): void {} } }
namespace BCC\Core\DB {
    final class AdvisoryLock
    {
        public static function acquire(string $name, int $timeout): bool
        {
            $GLOBALS['consumer_locks'][] = ['acquire', $name];
            return ($GLOBALS['consumer_busy'] ?? '') !== $name;
        }
        public static function release(string $name): void { $GLOBALS['consumer_locks'][] = ['release', $name]; }
    }
}
namespace BCC\Trust\Core\Security {
    final class AuditLogger
    {
        public static function log(string $action, ?int $targetId = null, array $meta = [], ?string $targetType = null, ?int $userId = null): void
        { $GLOBALS['consumer_audits'][] = compact('action', 'targetId', 'meta', 'targetType', 'userId'); }
    }
}
namespace BCC\Trust\Onchain\Services {
    final class PagePowerAccess
    {
        public static function read(int $pageId, int $actorId): ?PagePowerContext
        {
            $GLOBALS['consumer_power_reads']++;
            if (is_callable($GLOBALS['consumer_on_power_read'] ?? null)) { ($GLOBALS['consumer_on_power_read'])(); }
            return $GLOBALS['consumer_context'];
        }
        public static function requirePower(int $pageId, int $actorId, string $power): PagePowerContext
        {
            $context = self::read($pageId, $actorId);
            if ($context === null || !$context->may($power)) { throw new RelationshipRefusal('forbidden', 403); }
            return $context;
        }
        public static function write(int $pageId, int $actorId, string $power, callable $write): mixed
        {
            $GLOBALS['consumer_power_writes'][] = [$pageId, $actorId, $power];
            $name = 'bcc_claim:page:' . $pageId . ':operator';
            if (!\BCC\Core\DB\AdvisoryLock::acquire($name, 5)) { throw new RelationshipRefusal('busy', 503); }
            try { return $write(self::requirePower($pageId, $actorId, $power)); }
            finally { \BCC\Core\DB\AdvisoryLock::release($name); }
        }
    }
}
namespace BCC\Trust\Onchain\Repositories {
    final class ClaimRepository
    {
        public static function accountExistsStrict(int $userId): bool
        {
            $GLOBALS['consumer_owner_checks'][] = $userId;
            if ($GLOBALS['consumer_account'] === null) { throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Unavailable account.'); }
            return $GLOBALS['consumer_account'];
        }
    }
    final class ValidatorRepository
    {
        public static function findAllByPageId(int $pageId): array { return $GLOBALS['consumer_bindings']; }
        public static function findAllByPageIdStrict(int $pageId): array
        {
            if ($GLOBALS['consumer_bindings_fault']) { throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Unavailable bindings.'); }
            return $GLOBALS['consumer_bindings'];
        }
        public static function getByIdWithChain(int $id): ?object { return (object) $GLOBALS['consumer_validator']; }
        public static function provisioningByIdStrict(int $id): ?array
        {
            if (is_callable($GLOBALS['consumer_on_snapshot'] ?? null)) { ($GLOBALS['consumer_on_snapshot'])(); }
            return $GLOBALS['consumer_validator'];
        }
        public static function publishedPageTitleStrict(int $id): ?string { return $GLOBALS['consumer_page_title']; }
    }
    final class ValidatorGroupRepository
    {
        public const META_KIND = '_bcc_group_kind';
        public const META_CHAIN_ID = '_bcc_gate_chain_id';
        public const META_VALIDATOR_ID = '_bcc_gate_validator_id';
        public const META_OPERATOR = '_bcc_gate_operator_address';
        public const META_MIN_STAKE = '_bcc_gate_min_stake';
        public const KIND_DELEGATORS = 'delegators';
        public const MAX_CREATION_RESERVATION_BYTES = 2048;
        public static function findGroupIdsForValidators(array $ids): array { return $GLOBALS['consumer_groups']; }
        public static function findGroupIdsForValidatorsStrict(array $ids): array
        {
            if ($GLOBALS['consumer_groups_fault']) { throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Unavailable groups.'); }
            return $GLOBALS['consumer_groups'];
        }
        public static function readCreationReservation(int $pageId): ?array
        {
            if ($GLOBALS['consumer_reservation_fault']) { throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Unavailable reservation.'); }
            return $GLOBALS['consumer_reservation'];
        }
        public static function reserveCreationIfAbsent(int $pageId, string $raw): bool
        {
            $GLOBALS['consumer_writes'][] = 'reserve';
            if ($GLOBALS['consumer_reservation'] !== null || $GLOBALS['consumer_reserve_fail']) { return false; }
            $GLOBALS['consumer_reservation'] = ['meta_id' => 91, 'post_id' => $pageId, 'meta_key' => '_bcc_delegator_creation', 'meta_value' => $raw];
            return true;
        }
        public static function advanceCreationReservation(int $pageId, int $metaId, string $expected, string $next): bool
        {
            $GLOBALS['consumer_writes'][] = 'advance';
            $GLOBALS['consumer_advance_calls']++;
            if (($GLOBALS['consumer_reservation']['meta_id'] ?? null) !== $metaId || ($GLOBALS['consumer_reservation']['meta_value'] ?? null) !== $expected || $GLOBALS['consumer_advance_fail']
                || $GLOBALS['consumer_advance_fail_on'] === $GLOBALS['consumer_advance_calls']) { return false; }
            $GLOBALS['consumer_reservation']['meta_value'] = $next;
            if ($GLOBALS['consumer_advance_unknown_after_write']) { return false; }
            return true;
        }
        public static function clearCompensatedCreationReservation(int $pageId, int $metaId, string $raw): bool
        {
            $GLOBALS['consumer_writes'][] = 'clear';
            if (($GLOBALS['consumer_reservation']['meta_id'] ?? null) !== $metaId || ($GLOBALS['consumer_reservation']['meta_value'] ?? null) !== $raw || $GLOBALS['consumer_clear_fail']) { return false; }
            $GLOBALS['consumer_reservation'] = null;
            if ($GLOBALS['consumer_clear_unknown_after_delete']) { return false; }
            return true;
        }
        public static function writeGateConfig(int $groupId, int $chainId, int $validatorId, string $operatorAddress, string $minimum = '1'): void
        {
            $GLOBALS['consumer_writes'][] = 'gate';
            $GLOBALS['consumer_gate'] = [self::META_KIND => ['delegators'], self::META_CHAIN_ID => [(string) $chainId], self::META_VALIDATOR_ID => [(string) $validatorId], self::META_OPERATOR => [strtolower($operatorAddress)], self::META_MIN_STAKE => [$minimum]];
            if (is_callable($GLOBALS['consumer_on_gate'] ?? null)) { ($GLOBALS['consumer_on_gate'])(); }
        }
        public static function readGateValuesStrict(int $groupId): array { return $GLOBALS['consumer_gate']; }
        public static function getGateConfig(int $groupId): mixed { return null; }
        public static function minStakeIsStored(int $groupId, string $minimum): bool { return true; }
        public static function deleteGateConfig(int $groupId): void {}
        public static function readMinStake(int $groupId): string { return $GLOBALS['consumer_minimum'][0] ?? '1'; }
        public static function readMinStakeValuesStrict(int $groupId): array
        {
            if ($GLOBALS['consumer_minimum_fault']) { throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Unavailable minimum.'); }
            return $GLOBALS['consumer_minimum'];
        }
        public static function normalizeStoredMinStake(string $raw): ?string
        { $value = trim($raw); return is_numeric($value) && (float) $value > 0 ? $value : null; }
        public static function writeMinStake(int $groupId, string $minimum): bool
        {
            $GLOBALS['consumer_writes'][] = 'minimum';
            $GLOBALS['consumer_minimum'] = [$minimum];
            if (is_callable($GLOBALS['consumer_on_minimum'] ?? null)) { ($GLOBALS['consumer_on_minimum'])(); }
            return true;
        }
    }
}
namespace BCC\Core\Repositories {
    final class PeepSoGroupRepository
    {
        public static function getNewGroupState(int $groupId): ?array { return $GLOBALS['consumer_state_fault'] ? null : $GLOBALS['consumer_group_state']; }
    }
}
namespace BCC\Core\PeepSo {
    final class PeepSoAddPostGuard { public static function pinOnly(array $intended, callable $write): mixed { return $write(); } }
    final class PeepSoGroupWriter
    {
        public static function createClosedGroupForOwner(int $actorId, int $ownerId, string $name, string $description, callable $configureDraft): array
        {
            $GLOBALS['consumer_core_calls'][] = [$actorId, $ownerId, $name, $description];
            $GLOBALS['consumer_group_state'] = ['post' => ['owner_id' => $ownerId, 'status' => 'draft', 'type' => 'peepso-group'], 'members' => [$ownerId => 'member_owner']];
            if ($GLOBALS['consumer_core_mode'] === 'unknown_before_id') { return ['ok' => false, 'group_id' => 0, 'committed' => true, 'compensated' => false]; }
            if (!$configureDraft(801)) {
                $compensated = $GLOBALS['consumer_compensate'];
                if ($compensated) { $GLOBALS['consumer_group_state'] = ['post' => null, 'members' => []]; }
                return ['ok' => false, 'group_id' => 801, 'committed' => !$compensated, 'compensated' => $compensated];
            }
            $GLOBALS['consumer_group_state']['post']['status'] = 'publish';
            $GLOBALS['consumer_groups'] = [71 => 801];
            if ($GLOBALS['consumer_core_mode'] === 'unknown_after_publish') { return ['ok' => false, 'group_id' => 801, 'committed' => true, 'compensated' => false]; }
            return ['ok' => true, 'group_id' => 801, 'committed' => true, 'compensated' => false];
        }
    }
}
