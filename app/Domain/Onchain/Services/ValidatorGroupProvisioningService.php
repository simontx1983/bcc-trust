<?php
/**
 * Explicit validator/delegator community creation and minimum delegation.
 * Actual actors use the live page policy; a new native group's owner is the
 * current verified operator. No claim event or cron creates a community.
 *
 * @package BCC\Trust\Onchain\Services
 */

namespace BCC\Trust\Onchain\Services;

use BCC\Core\DB\AdvisoryLock;
use BCC\Core\Log\Logger;
use BCC\Core\PeepSo\PeepSoGroupWriter;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorGroupRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type ProvisionResult array{status:string,group_id:int,committed?:true}
 * @phpstan-type ValidatorSnapshot array{id:int,chain_id:int,chain_type:string,operator_address:string,moniker:?string}
 * @phpstan-type CreationReservation array{version:1,page_id:int,validator_id:int,owner_user_id:int,actor_user_id:int,nonce:string,state:'reserved'|'draft'|'complete',group_id:int|null}
 * @phpstan-type PageScope array{bindings:array<int,string>,groups:array<int,int>}
 */
final class ValidatorGroupProvisioningService
{
    public const STATUS_CREATED = 'created';
    public const STATUS_EXISTS = 'exists';
    public const STATUS_UPDATED = 'updated';
    public const STATUS_UNCHANGED = 'unchanged';
    public const STATUS_NO_GROUP = 'no_group';
    public const STATUS_BUSY = 'busy';
    public const STATUS_ERROR = 'error';

    private const TITLE_PREFIX = 'Delegators: ';
    private const MIN_STAKE_CEILING = '1000000000';
    private const LOCK_WAIT_SECONDS = 5;
    private const MAX_GROUP_TEXT_BYTES = 4096;
    private const RESERVATION_KEYS = ['version', 'page_id', 'validator_id', 'owner_user_id', 'actor_user_id', 'nonce', 'state', 'group_id'];

    /**
     * A plain positive decimal string, at most 6 places and at most the
     * ceiling. Comparison is exact on digits; trailing fractional zeros drop.
     *
     * @param mixed $raw Anything a request body can carry.
     */
    public static function parseMinStake($raw): ?string
    {
        if (!is_string($raw) || preg_match('/\A(0|[1-9][0-9]*)(?:\.([0-9]{1,6}))?\z/', $raw, $m) !== 1) {
            return null;
        }
        $whole = $m[1];
        $fraction = rtrim($m[2] ?? '', '0');
        if ($whole === '0' && $fraction === '') {
            return null;
        }
        $ceiling = self::MIN_STAKE_CEILING;
        if (strlen($whole) > strlen($ceiling)
            || (strlen($whole) === strlen($ceiling) && strcmp($whole, $ceiling) > 0)
            || ($whole === $ceiling && $fraction !== '')) {
            return null;
        }
        return $fraction === '' ? $whole : $whole . '.' . $fraction;
    }

    /**
     * The first argument is the actual actor, never a client-supplied owner.
     * Native hooks run under page→group locks, without a claim transaction.
     *
     * @return ProvisionResult
     * @throws RepositoryReadFailure
     * @throws RelationshipRefusal
     */
    public function createForPage(int $actorUserId, int $pageId, int $validatorId, string $minStake): array
    {
        self::requireActor($actorUserId);
        if ($pageId <= 0 || $validatorId <= 0 || self::parseMinStake($minStake) !== $minStake) {
            return self::result(self::STATUS_ERROR);
        }
        return PagePowerAccess::write($pageId, $actorUserId, 'edit_community', function (PagePowerContext $context) use ($actorUserId, $pageId, $validatorId, $minStake): array {
            return self::withGroupLock($pageId, function () use ($context, $actorUserId, $pageId, $validatorId, $minStake): array {
                $ownerId = self::verifiedOwner($context, $pageId, $actorUserId);
                $scope = self::scope($pageId);
                $held = ValidatorGroupRepository::readCreationReservation($pageId);
                if ($held !== null) {
                    $reservation = self::decodeReservation($held['meta_value'], $pageId);
                    if ($reservation['state'] === 'complete'
                        && $reservation['group_id'] !== null
                        && ($scope['groups'][$reservation['validator_id']] ?? null) === $reservation['group_id']) {
                        return self::result(self::STATUS_EXISTS, $reservation['group_id']);
                    }
                    return self::result(self::STATUS_ERROR, $reservation['group_id'] ?? 0, true);
                }
                if ($scope['groups'] !== []) {
                    return self::result(self::STATUS_EXISTS, min($scope['groups']));
                }
                $snapshot = self::selectedSnapshot($validatorId, $scope['bindings']);
                if ($snapshot === null) {
                    return self::result(self::STATUS_ERROR);
                }
                $name = trim($snapshot['moniker'] ?? '');
                if ($name === '') {
                    $name = trim(ValidatorRepository::publishedPageTitleStrict($pageId) ?? '');
                }
                $title = self::TITLE_PREFIX . $name;
                $description = sprintf('Delegation-verified community for %s delegators.', $name);
                if ($name === '' || !self::boundedText($title) || !self::boundedText($description) || !self::creationAvailable()) {
                    return self::result(self::STATUS_ERROR);
                }
                try {
                    $reservation = ['version' => 1, 'page_id' => $pageId, 'validator_id' => $validatorId,
                        'owner_user_id' => $ownerId, 'actor_user_id' => $actorUserId, 'nonce' => bin2hex(random_bytes(16)),
                        'state' => 'reserved', 'group_id' => null];
                    $raw = self::encodeReservation($reservation);
                } catch (\Throwable) {
                    return self::result(self::STATUS_ERROR);
                }
                return $this->createReserved($reservation, $raw, $snapshot, $title, $description, $minStake);
            });
        });
    }

    /**
     * Update only the minimum. Existing native ownership/membership stays
     * unchanged even when the page has since gained a different operator.
     *
     * @return ProvisionResult
     * @throws RepositoryReadFailure
     * @throws RelationshipRefusal
     */
    public function updateMinStake(int $actorUserId, int $pageId, string $minStake): array
    {
        self::requireActor($actorUserId);
        if ($pageId <= 0 || self::parseMinStake($minStake) !== $minStake) {
            return self::result(self::STATUS_ERROR);
        }
        return PagePowerAccess::write($pageId, $actorUserId, 'edit_community', static function (PagePowerContext $context) use ($actorUserId, $pageId, $minStake): array {
            return self::withGroupLock($pageId, static function () use ($context, $actorUserId, $pageId, $minStake): array {
                $ownerId = self::verifiedOwner($context, $pageId, $actorUserId);
                $scope = self::scope($pageId);
                if ($scope['groups'] === []) {
                    return self::result(self::STATUS_NO_GROUP);
                }
                $groupId = min($scope['groups']);
                $current = self::currentMinimum(ValidatorGroupRepository::readMinStakeValuesStrict($groupId));
                if ($current === $minStake) {
                    return self::result(self::STATUS_UNCHANGED, $groupId);
                }
                self::sameOwner($pageId, $actorUserId, $ownerId);
                $fresh = self::scope($pageId);
                if ($fresh['groups'] === [] || min($fresh['groups']) !== $groupId) {
                    return self::result(self::STATUS_ERROR);
                }
                try {
                    // The existing writer's cached return is not saved-state
                    // proof. Every actual row must contain the requested bytes.
                    ValidatorGroupRepository::writeMinStake($groupId, $minStake);
                    $values = ValidatorGroupRepository::readMinStakeValuesStrict($groupId);
                    if ($values === [] || array_filter($values, static fn (string $value): bool => $value !== $minStake) !== []) {
                        return self::result(self::STATUS_ERROR, $groupId, true);
                    }
                    AuditLogger::log('validator_group_min_stake_changed', $groupId, [
                        'page_id' => $pageId, 'old_min_stake' => $current, 'new_min_stake' => $minStake,
                    ], 'group', $actorUserId);
                    return self::result(self::STATUS_UPDATED, $groupId, true);
                } catch (\Throwable) {
                    return self::result(self::STATUS_ERROR, $groupId, true);
                }
            });
        });
    }

    /**
     * A confirmed reservation is required before invoking Core once. From
     * the first possible write, unknown outcomes retain their saved-result marker.
     *
     * @param CreationReservation $reservation
     * @param ValidatorSnapshot $snapshot
     * @return ProvisionResult
     */
    private function createReserved(array $reservation, string $raw, array $snapshot, string $title, string $description, string $minimum): array
    {
        $pageId = $reservation['page_id'];
        $groupId = 0;
        try {
            if (!ValidatorGroupRepository::reserveCreationIfAbsent($pageId, $raw)) {
                return self::result(self::STATUS_ERROR, 0, true);
            }
            $held = ValidatorGroupRepository::readCreationReservation($pageId);
            if ($held === null || $held['meta_value'] !== $raw) {
                return self::result(self::STATUS_ERROR, 0, true);
            }
            $created = PeepSoGroupWriter::createClosedGroupForOwner(
                $reservation['actor_user_id'], $reservation['owner_user_id'], $title, $description,
                static function (int $draftId) use (&$held, $reservation, $snapshot, $minimum): bool {
                    try {
                        if ($draftId <= 0) {
                            return false;
                        }
                        $draft = $reservation;
                        $draft['state'] = 'draft';
                        $draft['group_id'] = $draftId;
                        $next = self::encodeReservation($draft);
                        if (!ValidatorGroupRepository::advanceCreationReservation($reservation['page_id'], $held['meta_id'], $held['meta_value'], $next)) {
                            return false;
                        }
                        $held['meta_value'] = $next;
                        self::sameOwner($reservation['page_id'], $reservation['actor_user_id'], $reservation['owner_user_id']);
                        if (!self::sameSnapshot($reservation['page_id'], $snapshot)) {
                            return false;
                        }
                        ValidatorGroupRepository::writeGateConfig($draftId, $snapshot['chain_id'], $snapshot['id'], $snapshot['operator_address'], $minimum);
                        if (!self::gateMatches($draftId, $snapshot, $minimum)) {
                            return false;
                        }
                        self::sameOwner($reservation['page_id'], $reservation['actor_user_id'], $reservation['owner_user_id']);
                        return self::sameSnapshot($reservation['page_id'], $snapshot);
                    } catch (\Throwable) {
                        // Core alone may compensate its strictly proven draft.
                        return false;
                    }
                }
            );
            $groupId = $created['group_id'];
            if (!$created['ok']) {
                \BCC\Core\Observability\DegradationMetrics::record('gated_group_provision', 'group_create_failed');
                if ($created['compensated'] && $groupId > 0 && self::clearCompensated($reservation, $held['meta_id'], $groupId)) {
                    return self::result(self::STATUS_ERROR);
                }
                return self::result(self::STATUS_ERROR, $groupId, true);
            }
            self::sameOwner($pageId, $reservation['actor_user_id'], $reservation['owner_user_id']);
            $scope = self::scope($pageId);
            $state = PeepSoGroupRepository::getNewGroupState($groupId);
            if (!self::sameSnapshot($pageId, $snapshot, $scope, $groupId)
                || !self::gateMatches($groupId, $snapshot, $minimum) || $state === null
                || $state['post'] !== ['owner_id' => $reservation['owner_user_id'], 'status' => 'publish', 'type' => 'peepso-group']
                || $state['members'] !== [$reservation['owner_user_id'] => 'member_owner']) {
                return self::result(self::STATUS_ERROR, $groupId, true);
            }
            $complete = $reservation;
            $complete['state'] = 'complete';
            $complete['group_id'] = $groupId;
            if (!ValidatorGroupRepository::advanceCreationReservation($pageId, $held['meta_id'], $held['meta_value'], self::encodeReservation($complete))) {
                return self::result(self::STATUS_ERROR, $groupId, true);
            }
            AuditLogger::log('validator_group_created', $groupId, [
                'page_id' => $pageId, 'validator_id' => $snapshot['id'], 'chain_id' => $snapshot['chain_id'], 'min_stake' => $minimum,
            ], 'group', $reservation['actor_user_id']);
            Logger::info('[bcc-trust] Created delegator community', [
                'group_id' => $groupId, 'page_id' => $pageId, 'validator_id' => $snapshot['id'],
                'chain_id' => $snapshot['chain_id'], 'owner_id' => $reservation['owner_user_id'],
            ]);
            return self::result(self::STATUS_CREATED, $groupId, true);
        } catch (\Throwable) {
            return self::result(self::STATUS_ERROR, $groupId, true);
        }
    }

    /** @return PageScope */
    private static function scope(int $pageId): array
    {
        $bindings = [];
        foreach (ValidatorRepository::findAllByPageIdStrict($pageId) as $row) {
            $bindings[$row->validator_id] = strtolower($row->operator_address);
        }
        return ['bindings' => $bindings, 'groups' => ValidatorGroupRepository::findGroupIdsForValidatorsStrict(array_keys($bindings))];
    }

    /**
     * @param array<int,string> $bindings
     * @return ValidatorSnapshot|null
     */
    private static function selectedSnapshot(int $validatorId, array $bindings): ?array
    {
        if (!isset($bindings[$validatorId])) {
            return null;
        }
        $snapshot = ValidatorRepository::provisioningByIdStrict($validatorId);
        if ($snapshot === null || $snapshot['chain_type'] !== 'cosmos' || $snapshot['operator_address'] === ''
            || strtolower($snapshot['operator_address']) !== $bindings[$validatorId]) {
            return null;
        }
        $snapshot['operator_address'] = strtolower($snapshot['operator_address']);
        return $snapshot;
    }

    /**
     * @param ValidatorSnapshot $expected
     * @param PageScope|null $scope
     */
    private static function sameSnapshot(int $pageId, array $expected, ?array $scope = null, ?int $expectedGroupId = null): bool
    {
        $scope ??= self::scope($pageId);
        if ($expectedGroupId === null ? $scope['groups'] !== [] : array_values(array_unique($scope['groups'])) !== [$expectedGroupId]) {
            return false;
        }
        $actual = self::selectedSnapshot($expected['id'], $scope['bindings']);
        return $actual !== null && $actual['id'] === $expected['id'] && $actual['chain_id'] === $expected['chain_id']
            && $actual['chain_type'] === $expected['chain_type'] && $actual['operator_address'] === $expected['operator_address'];
    }

    /** @param ValidatorSnapshot $snapshot */
    private static function gateMatches(int $groupId, array $snapshot, string $minimum): bool
    {
        $values = ValidatorGroupRepository::readGateValuesStrict($groupId);
        $expected = [ValidatorGroupRepository::META_KIND => ValidatorGroupRepository::KIND_DELEGATORS,
            ValidatorGroupRepository::META_CHAIN_ID => (string) $snapshot['chain_id'],
            ValidatorGroupRepository::META_VALIDATOR_ID => (string) $snapshot['id'],
            ValidatorGroupRepository::META_OPERATOR => $snapshot['operator_address'],
            ValidatorGroupRepository::META_MIN_STAKE => $minimum];
        foreach ($expected as $key => $value) {
            if (($values[$key] ?? []) === [] || array_filter($values[$key], static fn (string $raw): bool => $raw !== $value) !== []) {
                return false;
            }
        }
        return true;
    }

    /** @param CreationReservation $expected */
    private static function clearCompensated(array $expected, int $metaId, int $groupId): bool
    {
        $state = PeepSoGroupRepository::getNewGroupState($groupId);
        if ($state === null || $state['post'] !== null || $state['members'] !== []) {
            return false;
        }
        $row = ValidatorGroupRepository::readCreationReservation($expected['page_id']);
        if ($row === null || $row['meta_id'] !== $metaId) {
            return false;
        }
        $actual = self::decodeReservation($row['meta_value'], $expected['page_id']);
        if ($actual['state'] === 'complete' || ($actual['state'] === 'draft' && $actual['group_id'] !== $groupId)) {
            return false;
        }
        foreach (['version', 'page_id', 'validator_id', 'owner_user_id', 'actor_user_id', 'nonce'] as $key) {
            if ($actual[$key] !== $expected[$key]) {
                return false;
            }
        }
        return ValidatorGroupRepository::clearCompensatedCreationReservation($expected['page_id'], $row['meta_id'], $row['meta_value']);
    }

    /** @param list<string> $values */
    private static function currentMinimum(array $values): string
    {
        if ($values === []) {
            return '1';
        }
        $current = null;
        foreach ($values as $raw) {
            $value = ValidatorGroupRepository::normalizeStoredMinStake($raw);
            if ($value === null) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Stored minimum is malformed.');
            }
            $normalized = self::parseMinStake($value) ?? $value;
            if ($current !== null && $normalized !== $current) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Stored minimum is ambiguous.');
            }
            $current = $normalized;
        }
        return $current;
    }

    private static function requireActor(int $actorId): void
    {
        if ($actorId <= 0 || get_current_user_id() !== $actorId) {
            throw new RelationshipRefusal('forbidden', 403);
        }
    }

    private static function verifiedOwner(PagePowerContext $context, int $pageId, int $actorId): int
    {
        if ($context->pageId !== $pageId || $context->actorId !== $actorId || $context->ownerUserId === null
            || $context->ownerUserId <= 0 || !ClaimRepository::accountExistsStrict($context->ownerUserId)) {
            throw new RelationshipRefusal('forbidden', 403);
        }
        return $context->ownerUserId;
    }

    private static function sameOwner(int $pageId, int $actorId, int $ownerId): void
    {
        self::requireActor($actorId);
        if (self::verifiedOwner(PagePowerAccess::requirePower($pageId, $actorId, 'edit_community'), $pageId, $actorId) !== $ownerId) {
            throw new RelationshipRefusal('forbidden', 403);
        }
    }

    private static function boundedText(string $text): bool
    {
        return strlen($text) <= self::MAX_GROUP_TEXT_BYTES && mb_check_encoding($text, 'UTF-8');
    }

    private static function creationAvailable(): bool
    {
        if (!class_exists('PeepSoGroup') || !class_exists('PeepSoGroupUser')) {
            \BCC\Core\Observability\DegradationMetrics::record('gated_group_provision', 'peepso_absent');
            return false;
        }
        return is_callable([PeepSoGroupWriter::class, 'createClosedGroupForOwner']);
    }

    /**
     * @param callable():ProvisionResult $write
     * @return ProvisionResult
     */
    private static function withGroupLock(int $pageId, callable $write): array
    {
        $lock = 'bcc_delegator_group:' . $pageId;
        if (!AdvisoryLock::acquire($lock, self::LOCK_WAIT_SECONDS)) {
            return self::result(self::STATUS_BUSY);
        }
        try { return $write(); }
        finally { AdvisoryLock::release($lock); }
    }

    /** @return ProvisionResult */
    private static function result(string $status, int $groupId = 0, bool $committed = false): array
    {
        $result = ['status' => $status, 'group_id' => $groupId];
        if ($committed) {
            $result['committed'] = true;
        }
        return $result;
    }

    /** @param CreationReservation $value */
    private static function encodeReservation(array $value): string
    {
        $raw = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        if (strlen($raw) > ValidatorGroupRepository::MAX_CREATION_RESERVATION_BYTES) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Creation state exceeds its bound.');
        }
        return $raw;
    }

    /** @return CreationReservation */
    private static function decodeReservation(string $raw, int $pageId): array
    {
        if ($raw === '' || strlen($raw) > ValidatorGroupRepository::MAX_CREATION_RESERVATION_BYTES) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Creation state exceeds its bound.');
        }
        try {
            $value = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Creation state is unreadable.');
        }
        if (!is_array($value) || array_keys($value) !== self::RESERVATION_KEYS || $value['version'] !== 1
            || $value['page_id'] !== $pageId || !is_int($value['validator_id']) || $value['validator_id'] <= 0
            || !is_int($value['owner_user_id']) || $value['owner_user_id'] <= 0 || !is_int($value['actor_user_id']) || $value['actor_user_id'] <= 0
            || !is_string($value['nonce']) || preg_match('/\A[a-f0-9]{32}\z/', $value['nonce']) !== 1
            || !in_array($value['state'], ['reserved', 'draft', 'complete'], true)
            || ($value['state'] === 'reserved' ? $value['group_id'] !== null : !is_int($value['group_id']) || $value['group_id'] <= 0)) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Creation state is malformed.');
        }
        $normalized = ['version' => 1, 'page_id' => $pageId, 'validator_id' => $value['validator_id'],
            'owner_user_id' => $value['owner_user_id'], 'actor_user_id' => $value['actor_user_id'], 'nonce' => $value['nonce'],
            'state' => $value['state'], 'group_id' => $value['group_id']];
        if (self::encodeReservation($normalized) !== $raw) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Creation state bytes are not canonical.');
        }
        return $normalized;
    }
}
