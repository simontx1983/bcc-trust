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

    public const META_KIND         = '_bcc_group_kind';
    public const META_CHAIN_ID     = '_bcc_gate_chain_id';
    public const META_VALIDATOR_ID = '_bcc_gate_validator_id';
    public const META_OPERATOR     = '_bcc_gate_operator_address';
    public const META_MIN_STAKE    = '_bcc_gate_min_stake';

    public const KIND_DELEGATORS = 'delegators';

    private const MAX_VALIDATOR_LOOKUP = 1600;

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
        $placeholders = implode(',', array_fill(0, count($idList), '%s'));

        // Only a published community counts, the same rule the revoke sweep
        // walks by: a trashed group must not block a new one with a 409 or
        // put a dead link on the card.
        /** @var list<object{validator_id: numeric-string, group_id: numeric-string}>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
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
            ...[self::META_VALIDATOR_ID, ...$idList, self::META_KIND, self::KIND_DELEGATORS, 'peepso-group', 'publish', count($idList)]
        ));

        $out = [];
        foreach ($rows ?: [] as $row) {
            $out[(int) $row->validator_id] = (int) $row->group_id;
        }
        return $out;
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
                $raw            = $rows === null ? '' : trim((string) ($rows[$groupId][self::META_MIN_STAKE][0] ?? ''));
                $out[$groupId] = (is_numeric($raw) && (float) $raw > 0.0) ? $raw : '1';
            }
        }

        return $out;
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
     * The delegator communities whose members the revoke sweep may remove for
     * having no wallet, with their chain: published, a complete gate (see
     * configFromRows()), and a Cosmos chain. On any other kind of chain the
     * answer is "unknown" and nobody goes (DelegationEligibilityService).
     * A switched-off chain counts: the check still reads it and removes
     * there. For a count over all of them at once.
     *
     * @return string a SELECT of (group_id, chain_id), for a derived table
     */
    public static function communitiesWithWalletRuleSql(): string {
        global $wpdb;
        $chains = ChainRepository::table();

        return (string) $wpdb->prepare(
            "SELECT DISTINCT p.ID AS group_id, ch.id AS chain_id
               FROM {$wpdb->postmeta} pk
         INNER JOIN {$wpdb->posts} p ON p.ID = pk.post_id AND p.post_type = %s AND p.post_status = %s
         INNER JOIN {$wpdb->postmeta} pc ON pc.post_id = p.ID AND pc.meta_key = %s
         INNER JOIN {$chains} ch ON ch.id = CAST(pc.meta_value AS UNSIGNED) AND ch.chain_type = 'cosmos'
         INNER JOIN {$wpdb->postmeta} pv ON pv.post_id = p.ID AND pv.meta_key = %s AND CAST(pv.meta_value AS UNSIGNED) > 0
         INNER JOIN {$wpdb->postmeta} po ON po.post_id = p.ID AND po.meta_key = %s AND po.meta_value <> ''
              WHERE pk.meta_key = %s AND pk.meta_value = %s",
            'peepso-group',
            'publish',
            self::META_CHAIN_ID,
            self::META_VALIDATOR_ID,
            self::META_OPERATOR,
            self::META_KIND,
            self::KIND_DELEGATORS
        );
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
