<?php
/**
 * Gate-config storage for validator/delegator peepso-groups.
 *
 * Exact sibling of {@see GatedGroupRepository} (the NFT holder gate).
 * Five post-meta keys per delegator community:
 *   _bcc_group_kind             = 'delegators'
 *   _bcc_gate_chain_id          (numeric FK to onchain_chains)
 *   _bcc_gate_validator_id      (FK to onchain_validators.id)
 *   _bcc_gate_operator_address  (lowercase valoper)
 *   _bcc_gate_min_stake         (display units, set by the page's operator)
 *
 * No parallel ledger — membership stays in PeepSo's peepso_group_members.
 *
 * @package BCC\Trust\Onchain\Repositories
 */

namespace BCC\Trust\Onchain\Repositories;

use BCC\Core\Repositories\PostMetaRepository;
use BCC\Trust\Onchain\ValueObjects\ValidatorGatedGroupConfig;

if (!defined('ABSPATH')) {
    exit;
}

final class ValidatorGroupRepository {

    use GuardsReadFailures;

    public const META_KIND         = '_bcc_group_kind';
    public const META_CHAIN_ID     = '_bcc_gate_chain_id';
    public const META_VALIDATOR_ID = '_bcc_gate_validator_id';
    public const META_OPERATOR     = '_bcc_gate_operator_address';
    public const META_MIN_STAKE    = '_bcc_gate_min_stake';

    public const KIND_DELEGATORS = 'delegators';

    private const MAX_VALIDATOR_LOOKUP = 1600;

    /** Private duplicate-prevention state; never a public group field. */
    public const META_CREATION_RESERVATION = '_bcc_delegator_creation';
    public const MAX_CREATION_RESERVATION_BYTES = 2048;

    /**
     * A Card needs exact-key absence only, never reservation state policy.
     * Every requested page must have one named answer; any retained payload
     * (including malformed bytes) blocks ordinary creation.
     * @param list<int> $pageIds
     * @return array<int,bool>
     * @throws RepositoryReadFailure
     */
    public static function creationAbsenceForPagesStrict(array $pageIds): array
    {
        if (count($pageIds) > 50 || array_filter($pageIds, static function (mixed $id): bool {
            $parsed = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            return $parsed === false || $parsed !== $id;
        }) !== []) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Creation absence scope exceeds its bound.');
        }
        $ids = array_values(array_unique($pageIds));
        if ($ids === []) { return []; }
        global $wpdb;
        $requested = implode(' UNION ALL ', array_map(static fn(int $id): string => "SELECT {$id} AS page_id", $ids));
        $rows = self::runRead($wpdb->prepare(
            "SELECT requested.page_id, NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} WHERE post_id = requested.page_id"
                . ' AND BINARY meta_key = BINARY %s LIMIT 1) AS reservation_absent'
                . " FROM ({$requested}) requested LIMIT %d",
            self::META_CREATION_RESERVATION, count($ids) + 1
        ), __FUNCTION__, true);
        $rawRows = $wpdb->last_result;
        if (!is_array($rawRows) || count($rows) !== count($rawRows) || count($rawRows) !== count($ids)) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Creation absence facts are incomplete.');
        }
        $out = [];
        foreach ($rawRows as $row) {
            $id = is_object($row) ? self::reservationPositiveId($row->page_id ?? null) : null;
            $absent = is_object($row) ? ($row->reservation_absent ?? null) : null;
            if ($id === null || !in_array($id, $ids, true) || array_key_exists($id, $out)
                || !in_array($absent, [0, 1, '0', '1'], true)) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Creation absence fact is malformed or foreign.');
            }
            $out[$id] = $absent === 1 || $absent === '1';
        }
        return $out;
    }

    /**
     * Exact private reservation row. Null is confirmed absence; unreadable,
     * duplicate, foreign or malformed results throw and never mean absent.
     * State/version policy belongs to the provisioning service.
     *
     * @return array{meta_id:int,post_id:int,meta_key:string,meta_value:string}|null
     * @throws RepositoryReadFailure
     */
    public static function readCreationReservation(int $pageId): ?array
    {
        if ($pageId <= 0) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Reservation requires a positive page.');
        }
        global $wpdb;
        $rows = self::runRead($wpdb->prepare(
            "SELECT meta_id, post_id, meta_key, meta_value FROM {$wpdb->postmeta}"
                . ' WHERE post_id = %d AND BINARY meta_key = BINARY %s ORDER BY meta_id ASC LIMIT 2',
            $pageId,
            self::META_CREATION_RESERVATION
        ), __FUNCTION__, true);
        if (!is_array($wpdb->last_result) || count($rows) > 1) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Reservation rows are not a confirmed single value.');
        }
        if ($rows === []) {
            return null;
        }
        $row = $rows[0];
        $metaId = is_object($row) ? self::reservationPositiveId($row->meta_id ?? null) : null;
        if ($metaId === null || self::reservationPositiveId($row->post_id ?? null) !== $pageId
            || ($row->meta_key ?? null) !== self::META_CREATION_RESERVATION
            || !is_string($row->meta_value ?? null) || !self::reservationBytesAreBounded($row->meta_value)) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Reservation row is malformed or foreign.');
        }
        return ['meta_id' => $metaId, 'post_id' => $pageId, 'meta_key' => self::META_CREATION_RESERVATION, 'meta_value' => $row->meta_value];
    }

    /**
     * Insert only while the exact private key is absent. False means this
     * request did not confirm its reservation, never permission to create.
     * The caller must hold the canonical page lock.
     */
    public static function reserveCreationIfAbsent(int $pageId, string $raw): bool
    {
        if ($pageId <= 0 || !self::reservationBytesAreBounded($raw)) {
            return false;
        }
        global $wpdb;
        $written = self::writeCreationReservation($pageId, $wpdb->prepare(
            "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) SELECT %d, %s, %s FROM DUAL"
                . " WHERE NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} WHERE post_id = %d AND BINARY meta_key = BINARY %s LIMIT 1)",
            $pageId, self::META_CREATION_RESERVATION, $raw, $pageId, self::META_CREATION_RESERVATION
        ));
        $metaId = self::reservationPositiveId($wpdb->insert_id);
        return $written && $metaId !== null && self::creationReservationMatches($pageId, $metaId, $raw);
    }

    /** Exact byte CAS: failure cannot erase the earlier reservation state. */
    public static function advanceCreationReservation(int $pageId, int $metaId, string $expected, string $next): bool
    {
        if ($pageId <= 0 || $metaId <= 0 || $expected === $next
            || !self::reservationBytesAreBounded($expected) || !self::reservationBytesAreBounded($next)) {
            return false;
        }
        global $wpdb;
        return self::writeCreationReservation($pageId, $wpdb->prepare(
            "UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_id = %d AND post_id = %d"
                . ' AND BINARY meta_key = BINARY %s AND BINARY meta_value = BINARY %s LIMIT 1',
            $next, $metaId, $pageId, self::META_CREATION_RESERVATION, $expected
        )) && self::creationReservationMatches($pageId, $metaId, $next);
    }

    /**
     * Caller must first prove same-request compensation of its exact new
     * draft. False may mean the DELETE happened but its result/readback is
     * unknown; never claim physical retention or retry creation from it.
     */
    public static function clearCompensatedCreationReservation(int $pageId, int $metaId, string $expected): bool
    {
        if ($pageId <= 0 || $metaId <= 0 || !self::reservationBytesAreBounded($expected)) {
            return false;
        }
        global $wpdb;
        if (!self::writeCreationReservation($pageId, $wpdb->prepare(
            "DELETE FROM {$wpdb->postmeta} WHERE meta_id = %d AND post_id = %d"
                . ' AND BINARY meta_key = BINARY %s AND BINARY meta_value = BINARY %s LIMIT 1',
            $metaId, $pageId, self::META_CREATION_RESERVATION, $expected
        ))) {
            return false;
        }
        try {
            return self::readCreationReservation($pageId) === null;
        } catch (RepositoryReadFailure) {
            return false;
        }
    }

    /** Probe actual affected-row count; invalidate cache after any attempt. */
    private static function writeCreationReservation(int $pageId, string $sql): bool
    {
        global $wpdb;
        $wpdb->last_error = '';
        $written = $wpdb->query($sql);
        $error = self::lastReadError();
        wp_cache_delete($pageId, 'post_meta');
        return $written === 1 && $error === '';
    }

    private static function creationReservationMatches(int $pageId, int $metaId, string $raw): bool
    {
        try {
            $row = self::readCreationReservation($pageId);
            return $row !== null && $row['meta_id'] === $metaId && $row['meta_value'] === $raw;
        } catch (RepositoryReadFailure) {
            return false;
        }
    }

    private static function reservationBytesAreBounded(string $raw): bool
    {
        return $raw !== '' && strlen($raw) <= self::MAX_CREATION_RESERVATION_BYTES;
    }

    private static function reservationPositiveId(mixed $value): ?int
    {
        if (!is_int($value) && (!is_string($value) || preg_match('/^[1-9][0-9]*$/D', $value) !== 1)) {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return is_int($id) ? $id : null;
    }

    /**
     * Reverse lookup: the delegator community of each validator that has one.
     * One query for any number of validators, so a page bound to several and a
     * grid of pages cost the same. Lowest group id wins if a validator ever
     * carries two, so every reader names the same one.
     *
     * Bounded (§4): the caller's id list is capped here and `LIMIT %d` matches
     * it, one row per validator.
     *
     * @param list<int> $validatorIds
     * @return array<int, int> validator_id => group_id
     */
    public static function findGroupIdsForValidators(array $validatorIds): array {
        $ids = [];
        foreach ($validatorIds as $id) {
            if ($id > 0) {
                $ids[(string) $id] = true;
            }
        }
        if ($ids === []) {
            return [];
        }
        $idList = array_slice(array_map('strval', array_keys($ids)), 0, self::MAX_VALIDATOR_LOOKUP);

        global $wpdb;

        // Only a published community counts, the same rule the revoke sweep
        // walks by: a trashed group must not block a new one with a 409 or
        // put a dead link on the card.
        /** @var list<object{validator_id: numeric-string, group_id: numeric-string}>|null $rows */
        $rows = $wpdb->get_results(self::groupsForValidatorsSql($idList, count($idList)));

        $out = [];
        foreach ($rows ?: [] as $row) {
            $out[(int) $row->validator_id] = (int) $row->group_id;
        }
        return $out;
    }

    /**
     * Same published-group/MIN selection, for a mutation's at-most32 bindings.
     * Confirmed absence is []; malformed/foreign/overflow/unknown throws.
     *
     * @param list<int> $validatorIds
     * @return array<int,int>
     * @throws RepositoryReadFailure
     */
    public static function findGroupIdsForValidatorsStrict(array $validatorIds): array
    {
        return self::groupIdsStrict($validatorIds, 32);
    }

    /** Same selection for one Card batch, at most50 pages ×32 bindings.
     * @param list<int> $validatorIds
     * @return array<int,int>
     */
    public static function findGroupIdsForValidatorsBatchStrict(array $validatorIds): array
    {
        return self::groupIdsStrict($validatorIds, self::MAX_VALIDATOR_LOOKUP);
    }

    /**
     * @param list<int> $validatorIds
     * @return array<int,int>
     */
    private static function groupIdsStrict(array $validatorIds, int $maximum): array
    {
        if (count($validatorIds) > $maximum || array_filter($validatorIds, static fn(mixed $id): bool => self::reservationPositiveId($id) !== $id) !== []) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Validator group lookup exceeds its binding scope.');
        }
        $ids = array_values(array_unique($validatorIds));
        if ($ids === []) {
            return [];
        }
        $sql = self::groupsForValidatorsSql(array_map('strval', $ids), count($ids) + 1);
        if ($sql === null || $sql === '') {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Validator group SQL unavailable.');
        }
        global $wpdb;
        $rows = self::runRead($sql, __FUNCTION__, true);
        if (!is_array($wpdb->last_result) || count($rows) > count($ids)) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Validator group rows unreadable or over bound.');
        }
        $out = [];
        foreach ($rows as $row) {
            $data = is_object($row) ? get_object_vars($row) : [];
            $validator = self::reservationPositiveId($data['validator_id'] ?? null);
            $group = self::reservationPositiveId($data['group_id'] ?? null);
            if ($validator === null || $group === null || !in_array($validator, $ids, true) || isset($out[$validator])) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Validator group projection is malformed or foreign.');
            }
            $out[$validator] = $group;
        }
        return $out;
    }

    /**
     * @param list<string> $idList
     */
    private static function groupsForValidatorsSql(array $idList, int $limit): ?string
    {
        global $wpdb;
        $placeholders = implode(',', array_fill(0, count($idList), '%s'));
        return $wpdb->prepare(
            "SELECT pm_validator.meta_value AS validator_id, MIN(pm_validator.post_id) AS group_id
               FROM {$wpdb->postmeta} pm_validator
         INNER JOIN {$wpdb->postmeta} pm_kind ON pm_kind.post_id = pm_validator.post_id
         INNER JOIN {$wpdb->posts} p ON p.ID = pm_validator.post_id
              WHERE pm_validator.meta_key = %s
                AND pm_validator.meta_value IN ({$placeholders})
                AND pm_kind.meta_key   = %s
                AND pm_kind.meta_value = %s
                AND p.post_type   = %s
                AND p.post_status = %s
              GROUP BY pm_validator.meta_value
              LIMIT %d",
            ...[self::META_VALIDATOR_ID, ...$idList, self::META_KIND, self::KIND_DELEGATORS, 'peepso-group', 'publish', $limit]
        );
    }

    /**
     * The meta keys one gate config is built from, read in ONE call.
     *
     * @var list<string>
     */
    private const GATE_META_KEYS = [
        self::META_KIND,
        self::META_CHAIN_ID,
        self::META_VALIDATOR_ID,
        self::META_OPERATOR,
        self::META_MIN_STAKE,
    ];

    /**
     * Read the gate config for a group. Null when it is not a delegator
     * community (or its config is incomplete) AND when the read cannot be
     * trusted: every caller of this shape treats null as "no gate to
     * apply", which grants nothing. A caller that must tell the two apart
     * (the eviction hook's permanent rejoin block, F-487) asks
     * {@see isDelegatorCommunityOrUnknown()}.
     *
     * One probed read through bcc-core's PostMetaRepository (ProbesReads),
     * never get_post_meta(): WP's post-meta cache is not consulted, so a
     * failed load can neither be cached nor served.
     */
    public static function getGateConfig(int $groupId): ?ValidatorGatedGroupConfig {
        if ($groupId <= 0) {
            return null;
        }
        $configs = self::findManyByGroupIdsOrUnknown([$groupId]);

        return $configs[$groupId] ?? null;
    }

    /**
     * F-487: is this group a delegator community? Tri-state: null when the
     * read cannot be trusted, so a caller whose CLOSED answer is "treat it
     * as gated" (the eviction hook recording a rejoin block) can do that
     * instead of reading "not gated". Any kind row saying 'delegators'
     * counts.
     */
    public static function isDelegatorCommunityOrUnknown(int $groupId): ?bool {
        if ($groupId <= 0) {
            return false;
        }
        $rows = PostMetaRepository::valuesOrUnknown([$groupId], [self::META_KIND]);
        if ($rows === null) {
            return null;
        }

        return in_array(self::KIND_DELEGATORS, $rows[$groupId][self::META_KIND] ?? [], true);
    }

    /**
     * Gate configs for a set of groups from ONE probed read per chunk of
     * PostMetaRepository::BATCH_MAX ids; null when any chunk cannot be
     * trusted. A group that is not a delegator community, or whose config
     * is incomplete, is absent.
     *
     * @param  int[] $groupIds
     * @return array<int, ValidatorGatedGroupConfig>|null map keyed by group_id
     */
    public static function findManyByGroupIdsOrUnknown(array $groupIds): ?array {
        $ids = [];
        foreach ($groupIds as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if ($ids === []) {
            return [];
        }

        $map = [];
        foreach (array_chunk(array_values($ids), PostMetaRepository::BATCH_MAX) as $chunk) {
            $rows = PostMetaRepository::valuesOrUnknown($chunk, self::GATE_META_KEYS);
            if ($rows === null) {
                return null;
            }
            foreach ($chunk as $groupId) {
                $cfg = self::configFromRows($groupId, $rows[$groupId] ?? []);
                if ($cfg !== null) {
                    $map[$groupId] = $cfg;
                }
            }
        }

        return $map;
    }

    /**
     * One group's config from its stored rows: the FIRST row of each key
     * (lowest meta_id), what get_post_meta(..., true) answered before.
     *
     * @param array<string, list<string>> $rows meta key => stored values
     */
    private static function configFromRows(int $groupId, array $rows): ?ValidatorGatedGroupConfig {
        $first = static fn (string $key): string => $rows[$key][0] ?? '';

        if ($first(self::META_KIND) !== self::KIND_DELEGATORS) {
            return null;
        }

        $chainId     = (int) $first(self::META_CHAIN_ID);
        $validatorId = (int) $first(self::META_VALIDATOR_ID);
        $operator    = $first(self::META_OPERATOR);
        if ($chainId <= 0 || $validatorId <= 0 || $operator === '') {
            return null;
        }

        $minStake = (float) $first(self::META_MIN_STAKE);
        if ($minStake <= 0.0) {
            $minStake = 1.0;
        }

        return new ValidatorGatedGroupConfig(
            $groupId,
            $chainId,
            $validatorId,
            strtolower($operator),
            $minStake
        );
    }

    /**
     * The stored minimum as a decimal string, for the wire. Same fallback as
     * {@see getGateConfig()}: a missing or unusable value is enforced as 1, so
     * it reads as 1. The gate compares against the parsed float; this keeps
     * what the operator typed free of float formatting.
     */
    public static function readMinStake(int $groupId): string {
        return self::readMinStakes([$groupId])[$groupId] ?? '1';
    }

    /**
     * {@see readMinStake()} for a whole list surface: ONE probed read per
     * {@see PostMetaRepository::BATCH_MAX} groups (F-477), so a card grid pays
     * no per-card query. The batched config read no longer warms WordPress's
     * meta cache, which is what used to make a per-card get_post_meta() a
     * cache hit, so the minimum is batched the same way. Every requested id
     * is answered. A read that could not be trusted answers the same '1' a
     * raw read answers for a row it could not fetch: this value is display
     * and the operator's edit form, never the gate, which reads its own
     * config and grants nothing on an untrusted read.
     *
     * @param list<int> $groupIds
     * @return array<int, string>
     */
    public static function readMinStakes(array $groupIds): array {
        $ids = [];
        foreach ($groupIds as $groupId) {
            if ($groupId > 0) {
                $ids[$groupId] = true;
            }
        }
        if ($ids === []) {
            return [];
        }

        $out = [];
        foreach (array_chunk(array_keys($ids), PostMetaRepository::BATCH_MAX) as $chunk) {
            $rows = PostMetaRepository::valuesOrUnknown($chunk, [self::META_MIN_STAKE]);
            foreach ($chunk as $groupId) {
                $raw = $rows === null ? '' : (string) ($rows[$groupId][self::META_MIN_STAKE][0] ?? '');
                $out[$groupId] = self::normalizeStoredMinStake($raw) ?? '1';
            }
        }

        return $out;
    }

    /**
     * Every stored value for a mutation. [] alone is confirmed absence;
     * unknown/malformed/overflow throws, never the display default.
     * The service applies its existing comparison normalizer to each value.
     *
     * @return list<string>
     * @throws RepositoryReadFailure
     */
    public static function readMinStakeValuesStrict(int $groupId): array
    {
        $rows = self::gateValuesStrict($groupId, [self::META_MIN_STAKE]);
        $values = $rows[self::META_MIN_STAKE] ?? [];
        foreach ($values as $value) {
            if (self::normalizeStoredMinStake($value) === null) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Stored minimum is malformed.');
            }
        }
        return $values;
    }

    /**
     * Actual saved gate values, without first-value or default projections.
     * The writer proves required presence and exact expected bytes.
     *
     * @return array<string,list<string>>
     * @throws RepositoryReadFailure
     */
    public static function readGateValuesStrict(int $groupId): array
    {
        return self::gateValuesStrict($groupId, self::GATE_META_KEYS);
    }

    /**
     * @param list<string> $keys
     * @return array<string,list<string>>
     * @throws RepositoryReadFailure
     */
    private static function gateValuesStrict(int $groupId, array $keys): array
    {
        if ($groupId <= 0) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Gate values require a positive group.');
        }
        global $wpdb;
        $rows = PostMetaRepository::valuesOrUnknown([$groupId], $keys);
        if ($rows === null || !is_array($wpdb->last_result)) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Stored gate values are unreadable.');
        }
        // The shared legacy reader normalizes row values. A mutation must
        // additionally prove its immediate raw projection before using that
        // normalized map, so malformed IDs/types cannot become valid data.
        foreach ($wpdb->last_result as $row) {
            if (!is_object($row) || self::reservationPositiveId($row->post_id ?? null) !== $groupId
                || !in_array($row->meta_key ?? null, $keys, true) || !is_string($row->meta_value ?? null)) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Stored gate projection is malformed or foreign.');
            }
        }
        return $rows[$groupId] ?? [];
    }

    /** The existing stored-value recognition, without a display fallback. */
    public static function normalizeStoredMinStake(string $raw): ?string
    {
        $trimmed = trim($raw);
        return is_numeric($trimmed) && (float) $trimmed > 0.0 ? $trimmed : null;
    }

    /**
     * Replace the minimum on an existing community and prove it landed.
     *
     * `update_post_meta` is the one write path on purpose: it clears the post's
     * meta cache for every WP-level reader, and {@see getGateConfig()} reads
     * the table directly (F-487), so neither the join gate nor the revoke
     * sweep can see the old value after this returns. Its own return value
     * can't be the check, because it answers false for an unchanged value as
     * well as for a failure.
     */
    public static function writeMinStake(int $groupId, string $minStake): bool {
        update_post_meta($groupId, self::META_MIN_STAKE, $minStake);

        return self::minStakeIsStored($groupId, $minStake);
    }

    /**
     * Whether exactly this value is in the row. Reads the raw meta, not
     * {@see readMinStake()}, whose fallback to 1 would make a lost write of '1'
     * look like a success.
     */
    public static function minStakeIsStored(int $groupId, string $minStake): bool {
        return (string) get_post_meta($groupId, self::META_MIN_STAKE, true) === $minStake;
    }

    /**
     * Remove the gate from a community whose creation is being undone.
     */
    public static function deleteGateConfig(int $groupId): void {
        foreach ([
            self::META_KIND,
            self::META_CHAIN_ID,
            self::META_VALIDATOR_ID,
            self::META_OPERATOR,
            self::META_MIN_STAKE,
        ] as $key) {
            delete_post_meta($groupId, $key);
        }
    }

    /**
     * All delegator communities, hydrated to ValidatorGatedGroupConfig.
     * One SELECT for IDs, then one probed meta read per BATCH_MAX chunk
     * ({@see findManyByGroupIds()}).
     *
     * @return list<ValidatorGatedGroupConfig>
     */
    public static function listAllValidatorGroupConfigs(int $limit = 500): array {
        $ids = self::listAllValidatorGroupIds($limit);
        if ($ids === []) {
            return [];
        }

        return array_values(self::findManyByGroupIds($ids));
    }

    /**
     * Bulk-fetch ValidatorGatedGroupConfig for a caller-supplied set of
     * group_ids in ONE probed read per BATCH_MAX chunk. Non-delegator
     * group_ids are dropped, and so is EVERY id when the read cannot be
     * trusted: this shape serves the enrichment and list surfaces, where
     * "no config" grants nothing. A caller that must act on the unknown
     * reads {@see findManyByGroupIdsOrUnknown()}.
     *
     * @param int[] $groupIds
     * @return array<int, ValidatorGatedGroupConfig> map keyed by group_id
     */
    public static function findManyByGroupIds(array $groupIds): array {
        return self::findManyByGroupIdsOrUnknown($groupIds) ?? [];
    }

    /**
     * Bounded (§4): `LIMIT %d`, unique-key meta filter.
     *
     * @return list<int>
     */
    public static function listAllValidatorGroupIds(int $limit = 500): array {
        global $wpdb;

        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT pm.post_id
               FROM {$wpdb->postmeta} pm
         INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
              WHERE pm.meta_key   = %s
                AND pm.meta_value = %s
                AND p.post_type   = %s
                AND p.post_status = %s
              ORDER BY p.ID ASC
              LIMIT %d",
            self::META_KIND,
            self::KIND_DELEGATORS,
            'peepso-group',
            'publish',
            $limit
        ));

        return array_values(array_map('intval', $rows ?: []));
    }

    /**
     * Delegator communities with an id above $afterId, ascending. The revoke
     * sweep's walk: keyset, so it reaches every group however many there are,
     * and a group deleted between two calls can't make it skip or repeat one.
     *
     * Bounded (§4): `LIMIT %d`, unique-key meta filter.
     *
     * @return list<int>
     */
    public static function listValidatorGroupIdsAfter(int $afterId, int $limit): array {
        if ($limit <= 0) {
            return [];
        }

        global $wpdb;

        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT pm.post_id
               FROM {$wpdb->postmeta} pm
         INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
              WHERE pm.meta_key   = %s
                AND pm.meta_value = %s
                AND p.post_type   = %s
                AND p.post_status = %s
                AND p.ID > %d
              ORDER BY p.ID ASC
              LIMIT %d",
            self::META_KIND,
            self::KIND_DELEGATORS,
            'peepso-group',
            'publish',
            max(0, $afterId),
            $limit
        ));

        return array_values(array_map('intval', $rows ?: []));
    }

    /**
     * Write the five gate post-meta keys (PeepSo group post must exist).
     *
     * @param int    $groupId         Existing peepso-group post ID.
     * @param int    $chainId         FK to onchain_chains.
     * @param int    $validatorId     FK to onchain_validators.id.
     * @param string $operatorAddress Will be lowercased.
     * @param string $minStake        Display-unit threshold.
     */
    public static function writeGateConfig(
        int $groupId,
        int $chainId,
        int $validatorId,
        string $operatorAddress,
        string $minStake = '1'
    ): void {
        if ((float) $minStake <= 0.0) {
            $minStake = '1';
        }
        update_post_meta($groupId, self::META_KIND,         self::KIND_DELEGATORS);
        update_post_meta($groupId, self::META_CHAIN_ID,     $chainId);
        update_post_meta($groupId, self::META_VALIDATOR_ID, $validatorId);
        update_post_meta($groupId, self::META_OPERATOR,     strtolower($operatorAddress));
        update_post_meta($groupId, self::META_MIN_STAKE,    $minStake);
    }
}
