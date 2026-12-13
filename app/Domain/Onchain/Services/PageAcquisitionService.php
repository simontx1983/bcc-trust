<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Services;

use BCC\Trust\Core\Security\TransactionGuard;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\PageAcquisitionRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\ValueObjects\PageAcquisitionState;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Private continuity proof only. Live page powers remain a separate gate.
 * No ownership mutation or consumer is wired to this producer yet.
 *
 * @phpstan-import-type Acquisition from PageAcquisitionState
 * @phpstan-import-type HeldAcquisition from PageAcquisitionRepository
 * @phpstan-type ResourceBinding array{source:'wallet'|'meta',validator_id:int,chain_id:int,operator_address:string,wallet_link_id:int|null}
 * @phpstan-type OwnerBinding array{validator_id:int,wallet_link_id:int|null}
 * @phpstan-type AcquisitionFacts array{page_id:int,owner:array{state:'resolved'|'unclaimed'|'ambiguous',user_id:int|null},resource_bindings:list<ResourceBinding>,owner_bindings:array{source:'wallet'|'meta'|'none',rows:list<OwnerBinding>}}
 */
final class PageAcquisitionService
{
    /**
     * A write planner's bounded fact set, never a persistent authority cache.
     * Each resource selection retains its existing single-page query bounds.
     * @param list<int> $pageIds
     * @return array<int,AcquisitionFacts>
     */
    public static function captureCurrent(array $pageIds): array
    {
        $owners = ClaimRepository::operatorFactsForPagesStrict($pageIds);
        $out = [];
        foreach ($owners as $pageId => $owner) {
            $out[$pageId] = self::checkedFacts([
                'page_id' => $pageId,
                'owner' => $owner['owner'],
                'resource_bindings' => ValidatorRepository::acquisitionBindingsForPageStrict($pageId),
                'owner_bindings' => $owner['owner_bindings'],
            ]);
        }
        return $out;
    }

    /**
     * Caller holds vrl -> validator -> ascending pages and its transaction.
     * This method acquires neither locks nor a transaction, and emits no event.
     * All old storage identities are confirmed before the first possible write.
     * @param array<int,AcquisitionFacts> $before
     * @param array<int,AcquisitionFacts> $after
     * @param array<int,HeldAcquisition|null> $held
     * @return array<int,HeldAcquisition>
     */
    public static function synchronizeLocked(array $before, array $after, array $held): array
    {
        if (!TransactionGuard::inside(__METHOD__)) {
            throw new \LogicException('Acquisition transitions require the current transaction.');
        }
        if (count($after) > PageAcquisitionRepository::MAX_PAGES
            || count($before) !== count($after) || count($held) !== count($after)
            || array_diff_key($after, $before) !== [] || array_diff_key($after, $held) !== []) {
            throw self::failure(__FUNCTION__);
        }
        $checkedBefore = [];
        $checkedAfter = [];
        foreach ($after as $pageId => $facts) {
            if (!is_int($pageId) || $pageId <= 0) {
                throw self::failure(__FUNCTION__);
            }
            $checkedBefore[$pageId] = self::checkedFacts($before[$pageId]);
            $checkedAfter[$pageId] = self::checkedFacts($facts);
            if ($checkedBefore[$pageId]['page_id'] !== $pageId || $checkedAfter[$pageId]['page_id'] !== $pageId) {
                throw self::failure(__FUNCTION__);
            }
        }
        $actual = PageAcquisitionRepository::readMany(array_keys($after));
        foreach ($actual as $pageId => $record) {
            if ($record !== $held[$pageId]) {
                throw self::failure(__FUNCTION__);
            }
        }
        $out = [];
        foreach ($checkedAfter as $pageId => $facts) {
            $old = $actual[$pageId];
            $next = self::nextState($old, $checkedBefore[$pageId], $facts);
            if ($old === null) {
                $out[$pageId] = PageAcquisitionRepository::insertIfAbsentInTransaction($pageId, $next);
            } elseif (PageAcquisitionState::encode($next) === $old['raw']) {
                $out[$pageId] = $old;
            } else {
                $out[$pageId] = PageAcquisitionRepository::replaceHeldInTransaction($pageId, $old, $next);
            }
        }
        return $out;
    }

    /**
     * Read only: missing, invalidated or mismatched state never heals itself.
     * The caller supplies fresh canonical facts, not an optional identity DTO.
     * This continuity proof alone grants no page or message access.
     * @param AcquisitionFacts $facts
     * @return HeldAcquisition
     */
    public static function requireCurrent(int $pageId, array $facts): array
    {
        $current = self::checkedFacts($facts);
        if ($pageId <= 0 || $current['page_id'] !== $pageId || $current['owner']['state'] === 'ambiguous') {
            throw self::failure(__FUNCTION__);
        }
        $held = PageAcquisitionRepository::readMany([$pageId])[$pageId];
        if ($held === null || !self::matches($held['state'], $current)) {
            throw self::failure(__FUNCTION__);
        }
        $owner = $current['owner']['user_id'];
        if ($owner !== null && !ClaimRepository::accountExistsStrict($owner)) {
            throw self::failure(__FUNCTION__);
        }
        return $held;
    }

    /**
     * @param HeldAcquisition|null $held
     * @param AcquisitionFacts $before
     * @param AcquisitionFacts $after
     * @return Acquisition
     */
    private static function nextState(?array $held, array $before, array $after): array
    {
        $hash = self::bindingHash($after);
        $continuous = false;
        if ($held !== null && self::matches($held['state'], $before)) {
            $continuous = $before['owner']['state'] === 'resolved'
                && $after['owner']['state'] === 'resolved'
                && $before['owner']['user_id'] === $after['owner']['user_id'];
            if ($before['owner']['state'] === 'unclaimed' && $after['owner']['state'] === 'unclaimed'
                && $held['state']['binding_hash'] === $hash) {
                $continuous = true;
            }
        }
        try {
            $token = $continuous && $held !== null ? $held['state']['token'] : bin2hex(random_bytes(16));
        } catch (\Exception) {
            throw self::failure(__FUNCTION__);
        }
        return ['version' => 1, 'state' => $after['owner']['state'] === 'ambiguous' ? 'invalidated' : 'current',
            'owner_user_id' => $after['owner']['user_id'], 'binding_hash' => $hash, 'token' => $token];
    }

    /**
     * @param Acquisition $state
     * @param AcquisitionFacts $facts
     */
    private static function matches(array $state, array $facts): bool
    {
        return $state['state'] === 'current' && $facts['owner']['state'] !== 'ambiguous'
            && $state['owner_user_id'] === $facts['owner']['user_id']
            && $state['binding_hash'] === self::bindingHash($facts);
    }

    /** @param AcquisitionFacts $facts */
    private static function bindingHash(array $facts): string
    {
        $resource = $facts['resource_bindings'];
        $owners = $facts['owner_bindings']['rows'];
        usort($resource, static fn (array $a, array $b): int => $a['validator_id'] <=> $b['validator_id']);
        usort($owners, static fn (array $a, array $b): int => [$a['validator_id'], $a['wallet_link_id']] <=> [$b['validator_id'], $b['wallet_link_id']]);
        try {
            return hash('sha256', json_encode(['resource' => $resource,
                'owner_source' => $facts['owner_bindings']['source'], 'owner_rows' => $owners], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        } catch (\JsonException) {
            throw self::failure(__FUNCTION__);
        }
    }

    /** @return AcquisitionFacts */
    private static function checkedFacts(mixed $raw): array
    {
        if (!is_array($raw) || !is_int($raw['page_id'] ?? null) || $raw['page_id'] <= 0
            || !is_array($raw['owner'] ?? null) || !is_array($raw['owner_bindings'] ?? null)) {
            throw self::failure(__FUNCTION__);
        }
        $owner = $raw['owner'];
        $state = $owner['state'] ?? null;
        if (!array_key_exists('user_id', $owner)
            || ($state !== 'resolved' && $state !== 'unclaimed' && $state !== 'ambiguous')
            || ($state === 'resolved' && (!is_int($owner['user_id']) || $owner['user_id'] <= 0))
            || ($state !== 'resolved' && $owner['user_id'] !== null)) {
            throw self::failure(__FUNCTION__);
        }
        $resource = self::resourceRows($raw['resource_bindings'] ?? null);
        $source = $raw['owner_bindings']['source'] ?? null;
        $rows = $raw['owner_bindings']['rows'] ?? null;
        if (($source !== 'wallet' && $source !== 'meta' && $source !== 'none') || !is_array($rows) || !array_is_list($rows)
            || ($state === 'unclaimed' && ($source !== 'none' || $rows !== []))
            || ($state !== 'unclaimed' && ($source === 'none' || $rows === []))) {
            throw self::failure(__FUNCTION__);
        }
        $bindings = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_int($row['validator_id'] ?? null) || $row['validator_id'] <= 0
                || !array_key_exists('wallet_link_id', $row)
                || ($source === 'wallet' && (!is_int($row['wallet_link_id']) || $row['wallet_link_id'] <= 0))
                || ($source !== 'wallet' && $row['wallet_link_id'] !== null)) {
                throw self::failure(__FUNCTION__);
            }
            $key = $row['validator_id'] . ':' . ($row['wallet_link_id'] ?? 'meta');
            if (isset($bindings[$key])) {
                throw self::failure(__FUNCTION__);
            }
            $bindings[$key] = ['validator_id' => $row['validator_id'], 'wallet_link_id' => $row['wallet_link_id']];
        }
        return ['page_id' => $raw['page_id'], 'owner' => ['state' => $state, 'user_id' => $owner['user_id']],
            'resource_bindings' => $resource, 'owner_bindings' => ['source' => $source, 'rows' => array_values($bindings)]];
    }

    /** @return list<ResourceBinding> */
    private static function resourceRows(mixed $rows): array
    {
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > 32) {
            throw self::failure(__FUNCTION__);
        }
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_int($row['validator_id'] ?? null) || $row['validator_id'] <= 0
                || !is_int($row['chain_id'] ?? null) || $row['chain_id'] <= 0
                || !is_string($row['operator_address'] ?? null) || !array_key_exists('wallet_link_id', $row)) {
                throw self::failure(__FUNCTION__);
            }
            $source = $row['source'] ?? null;
            if (($source !== 'wallet' && $source !== 'meta') || isset($out[$row['validator_id']])
                || ($source === 'wallet' && (!is_int($row['wallet_link_id']) || $row['wallet_link_id'] <= 0))
                || ($source === 'meta' && $row['wallet_link_id'] !== null)) {
                throw self::failure(__FUNCTION__);
            }
            $out[$row['validator_id']] = ['source' => $source, 'validator_id' => $row['validator_id'],
                'chain_id' => $row['chain_id'], 'operator_address' => $row['operator_address'], 'wallet_link_id' => $row['wallet_link_id']];
        }
        return array_values($out);
    }

    private static function failure(string $method): RepositoryReadFailure
    {
        return new RepositoryReadFailure(self::class, $method, 'Private acquisition proof is unavailable.');
    }
}
