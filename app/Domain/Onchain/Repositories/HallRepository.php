<?php
/**
 * Marker storage for administrator-created Hall peepso-groups.
 *
 * Simpler sibling of {@see GatedGroupRepository} / {@see ValidatorGroupRepository}
 * — a Hall carries NO gate config (open membership), just two post-meta
 * keys that mark it and tie it to a chain:
 *   _bcc_group_kind  = 'hall'
 *   _bcc_chain_tag   (numeric FK to onchain_chains) — the SAME key
 *                     user-created plain groups use, so
 *                     ChainRepository::resolveSlugsForGroups already
 *                     resolves a Hall's chain slug with no special-casing.
 *
 * ...plus ONE repair marker, written only on the failure path:
 *   _bcc_hall_owner_incomplete = '1'
 *
 * One open Hall per chain; membership stays in PeepSo's
 * peepso_group_members (single-graph rule). No parallel ledger.
 *
 * @package BCC\Trust\Onchain\Repositories
 */

namespace BCC\Trust\Onchain\Repositories;

if (!defined('ABSPATH')) {
    exit;
}

final class HallRepository {

    use GuardsReadFailures;

    public const META_KIND      = '_bcc_group_kind';
    public const META_CHAIN_TAG = '_bcc_chain_tag';

    /**
     * A topic Hall's topic: its slug and the label an admin gave it. A topic
     * Hall has a topic and no chain tag naming a chain (paired with bcc-core
     * PeepSoGroupRepository's Hall-kind filter, which reads the same keys).
     */
    public const META_TOPIC       = '_bcc_hall_topic';
    public const META_TOPIC_LABEL = '_bcc_hall_topic_label';

    /**
     * Repair marker — set when a Hall was created but its ownership could
     * NOT be moved to the intended deterministic owner.
     *
     * The Hall stays discoverable (so the create action remains idempotent
     * and cannot mint a duplicate); this key is what makes the inconsistency
     * VISIBLE instead of silent, and what the admin surface reads to offer a
     * retry. Absence is the healthy state, so nothing is written on the happy
     * path and no existing Hall needs a backfill.
     */
    public const META_OWNER_INCOMPLETE = '_bcc_hall_owner_incomplete';

    public const KIND_HALL = 'hall';

    /** An archived Hall's post status (topic Halls 3b): unpublished, date and address kept. */
    public const STATUS_ARCHIVED = 'private';

    /**
     * Reverse lookup: find the Hall for a chain. Returns the WP post ID
     * or null. Bounded LIMIT 1 — the provisioner's idempotency check.
     * Mirrors GatedGroupRepository::findGroupForCollection.
     */
    public static function findHallForChain(int $chainId): ?int {
        if ($chainId <= 0) {
            return null;
        }

        global $wpdb;

        $row = $wpdb->get_var($wpdb->prepare(
            "SELECT pm_chain.post_id
               FROM {$wpdb->postmeta} pm_chain
          INNER JOIN {$wpdb->postmeta} pm_kind ON pm_kind.post_id = pm_chain.post_id
              WHERE pm_chain.meta_key   = %s
                AND pm_chain.meta_value = %d
                AND pm_kind.meta_key    = %s
                AND pm_kind.meta_value  = %s
              LIMIT 1",
            self::META_CHAIN_TAG,
            $chainId,
            self::META_KIND,
            self::KIND_HALL
        ));

        return $row !== null ? (int) $row : null;
    }

    /**
     * Of $groupIds, the ones that are published, non-secret Halls: a
     * `peepso-group` post with status `publish`, a `_bcc_group_kind` row
     * of 'hall' and no row of any other kind, and no secret privacy row
     * (the shared PeepSoGroupPrivacy rule). Bounded by the given list.
     *
     * A home Hall accepts only published Halls; this is the one read that
     * says which ids qualify, for the write and for every reader.
     *
     * @param list<int> $groupIds
     * @return list<int>
     * @throws RepositoryReadFailure when the read cannot be verified
     */
    public static function publishedHallIds(array $groupIds): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $groupIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        global $wpdb;
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $notSecret    = \BCC\Core\Repositories\PeepSoGroupPrivacy::notSecretSql('p.ID');

        /** @var list<object{ID: numeric-string}> $rows */
        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT p.ID
               FROM {$wpdb->posts} p
              WHERE p.ID IN ({$placeholders})
                AND p.post_type   = %s
                AND p.post_status = %s
                AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} k
                             WHERE k.post_id = p.ID AND k.meta_key = %s AND k.meta_value = %s)
                AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} o
                                 WHERE o.post_id = p.ID AND o.meta_key = %s AND o.meta_value <> %s)
                AND {$notSecret}
              LIMIT %d",
            ...[...$ids, 'peepso-group', 'publish', self::META_KIND, self::KIND_HALL, self::META_KIND, self::KIND_HALL, count($ids)]
        ), __FUNCTION__, true);

        return array_values(array_map(static fn (object $r): int => (int) $r->ID, $rows));
    }

    /**
     * Each user's home Hall, for list surfaces (member cards, the feed's
     * cold-start panel): bcc-core's batched pointer read, kept only where
     * the pointer names a published, non-secret Hall. A read that cannot
     * be verified shows no home Hall for anyone, never an unchecked group.
     *
     * @param list<int> $userIds
     * @return array<int, object{id: numeric-string, post_name: string, post_title: string, post_content: string, member_count: numeric-string}>
     */
    public static function primaryHallsForUsers(array $userIds): array {
        $byUser = \BCC\Core\Repositories\PeepSoGroupRepository::getPrimaryHallForUsers($userIds);
        if ($byUser === []) {
            return [];
        }

        try {
            $halls = array_flip(self::publishedHallIds(array_map(static fn (object $g): int => (int) $g->id, array_values($byUser))));
        } catch (RepositoryReadFailure) {
            return [];
        }

        return array_filter($byUser, static fn (object $g): bool => isset($halls[(int) $g->id]));
    }

    /**
     * All Hall group IDs. Bounded (§4): `LIMIT %d`, meta filter.
     *
     * @return list<int>
     */
    public static function listAllHallIds(int $limit = 500): array {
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
              ORDER BY p.ID ASC
              LIMIT %d",
            self::META_KIND,
            self::KIND_HALL,
            'peepso-group',
            'publish',
            $limit
        ));

        return array_values(array_map('intval', $rows ?: []));
    }

    /**
     * Write the two marker post-meta keys (PeepSo group post must exist).
     * `_bcc_chain_tag` is written with add-if-absent semantics elsewhere
     * (user-created groups), but the provisioner owns the whole lifecycle
     * of a Hall so update_post_meta is safe + idempotent here.
     */
    public static function writeHallMeta(int $groupId, int $chainId): void {
        update_post_meta($groupId, self::META_KIND,      self::KIND_HALL);
        update_post_meta($groupId, self::META_CHAIN_TAG, $chainId);
    }

    /**
     * Halls for MANY chains in one bounded query — the admin listing's
     * lookup, so rendering N chains costs one query rather than N.
     *
     * Bounded (§4): `IN (...)` over a caller-supplied, integer-cast and
     * length-capped id list, plus `LIMIT`. An empty input short-circuits
     * without touching the database.
     *
     * @param  list<int> $chainIds
     * @return array<int, int> chain id => Hall post id, absent when none
     */
    public static function findHallsForChains(array $chainIds): array {
        $ids = [];
        foreach ($chainIds as $chainId) {
            $chainId = (int) $chainId;
            if ($chainId > 0) {
                $ids[$chainId] = true;
            }
        }
        $ids = array_keys($ids);

        if ($ids === []) {
            return [];
        }

        // Cap the fan-out so a caller cannot turn this into an unbounded IN.
        $ids = array_slice($ids, 0, 500);

        global $wpdb;

        $placeholders = implode(',', array_fill(0, count($ids), '%d'));

        /** @var list<string|int> $args */
        $args = array_merge(
            [self::META_CHAIN_TAG],
            $ids,
            [self::META_KIND, self::KIND_HALL, 'peepso-group', 'publish', count($ids)]
        );

        // ⚠ GROUPED, NOT ORDERED-AND-CAPPED.
        //
        // One-Hall-per-chain is procedural — there is no unique index — so a
        // chain CAN carry two Halls. A flat `ORDER BY p.ID ASC LIMIT <n>` over
        // n chains would then spend rows on the duplicate and truncate a LATER
        // chain out of the result entirely. The admin page reads absence as
        // "this chain does not have a Hall" and offers Create, so that
        // truncation would invite an operator to create a SECOND Hall for a
        // chain that already has one — the exact thing this lookup exists to
        // prevent.
        //
        // Grouping collapses each chain to one row, so the LIMIT is exact, and
        // MIN() states the lowest-post-id tie-break in SQL rather than relying
        // on the order rows happen to arrive in. Aggregate + LIMIT, so still
        // bounded per §4.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT pm_chain.meta_value AS chain_id, MIN(pm_chain.post_id) AS group_id
               FROM {$wpdb->postmeta} pm_chain
         INNER JOIN {$wpdb->postmeta} pm_kind ON pm_kind.post_id = pm_chain.post_id
         INNER JOIN {$wpdb->posts} p          ON p.ID = pm_chain.post_id
              WHERE pm_chain.meta_key   = %s
                AND pm_chain.meta_value IN ({$placeholders})
                AND pm_kind.meta_key    = %s
                AND pm_kind.meta_value  = %s
                AND p.post_type         = %s
                AND p.post_status       = %s
           GROUP BY pm_chain.meta_value
              LIMIT %d",
            ...$args
        ));

        $out = [];
        foreach (($rows ?: []) as $row) {
            $chainId = (int) $row->chain_id;
            $groupId = (int) $row->group_id;
            if ($chainId > 0 && $groupId > 0) {
                $out[$chainId] = $groupId;
            }
        }

        return $out;
    }

    /**
     * Mark a Hall whose ownership could not be reconciled.
     *
     * Deliberately a marker, not a message: the WHY belongs in the durable
     * audit row and the file log, both of which are bounded and redacted.
     */
    public static function markOwnerIncomplete(int $groupId): void {
        update_post_meta($groupId, self::META_OWNER_INCOMPLETE, '1');
    }

    /** Clear the repair marker once ownership has been reconciled. */
    public static function clearOwnerIncomplete(int $groupId): void {
        delete_post_meta($groupId, self::META_OWNER_INCOMPLETE);
    }

    public static function isOwnerIncomplete(int $groupId): bool {
        if ($groupId <= 0) {
            return false;
        }

        return get_post_meta($groupId, self::META_OWNER_INCOMPLETE, true) === '1';
    }

    /**
     * Each Hall's kind and topic, by the same rule as bcc-core's Hall-kind
     * filter (PeepSoGroupRepository::listHalls() `$hallKind`), so a Hall's
     * `hall_kind` always matches the filter that listed it:
     *  - 'chain': a `_bcc_chain_tag` value naming a chain (a positive id);
     *  - 'topic': a non-empty `_bcc_hall_topic` value and no such chain tag;
     *  - null: neither (a chainless Hall from before topic Halls).
     * `topic` is set only for a topic Hall: the first non-empty topic value,
     * labelled by the first non-empty label value (the slug when it has none).
     *
     * One batched, bounded read through bcc-core's PostMetaRepository. Every
     * requested id is in the result; null when that read cannot be trusted.
     *
     * @param list<int> $groupIds
     * @return array<int, array{hall_kind: 'chain'|'topic'|null, topic: array{slug: string, label: string}|null}>|null
     */
    public static function kindFactsForHalls(array $groupIds): ?array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $groupIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $meta = \BCC\Core\Repositories\PostMetaRepository::valuesOrUnknown(
            $ids,
            [self::META_CHAIN_TAG, self::META_TOPIC, self::META_TOPIC_LABEL]
        );
        if ($meta === null) {
            return null;
        }

        // The raw values, as the core filter compares them.
        $first = static fn (array $values): string => (string) (array_values(array_filter(
            $values,
            static fn (string $v): bool => $v !== ''
        ))[0] ?? '');

        $out = [];
        foreach ($ids as $id) {
            $rows  = $meta[$id] ?? [];
            $chain = array_filter(
                $rows[self::META_CHAIN_TAG] ?? [],
                static fn (string $v): bool => preg_match('/^[1-9][0-9]*$/', $v) === 1
            ) !== [];
            $topic = $first($rows[self::META_TOPIC] ?? []);
            $label = $first($rows[self::META_TOPIC_LABEL] ?? []);

            if ($chain) {
                $out[$id] = ['hall_kind' => 'chain', 'topic' => null];
            } elseif ($topic !== '') {
                $out[$id] = ['hall_kind' => 'topic', 'topic' => ['slug' => $topic, 'label' => $label !== '' ? $label : $topic]];
            } else {
                $out[$id] = ['hall_kind' => null, 'topic' => null];
            }
        }

        return $out;
    }

    /**
     * Reverse lookup: the Hall that owns a topic (`_bcc_hall_topic`), in any
     * post status, so an archived topic Hall keeps its topic. The topic
     * provisioner's idempotency check, run inside its per-topic lock, as
     * findHallForChain() is for a chain. Bounded LIMIT 1.
     *
     * Verified: a read that cannot be trusted throws, so the provisioner never
     * reads "no Hall" from a failed query and creates a second one.
     *
     * @throws RepositoryReadFailure
     */
    public static function findHallForTopic(string $topicSlug): ?int {
        if ($topicSlug === '') {
            return null;
        }

        global $wpdb;
        $id = self::runReadVar((string) $wpdb->prepare(
            "SELECT pm_topic.post_id
               FROM {$wpdb->postmeta} pm_topic
         INNER JOIN {$wpdb->postmeta} pm_kind ON pm_kind.post_id = pm_topic.post_id
              WHERE pm_topic.meta_key   = %s
                AND pm_topic.meta_value = %s
                AND pm_kind.meta_key    = %s
                AND pm_kind.meta_value  = %s
              ORDER BY pm_topic.post_id ASC
              LIMIT 1",
            self::META_TOPIC,
            $topicSlug,
            self::META_KIND,
            self::KIND_HALL
        ), __FUNCTION__, true);

        return $id !== null ? (int) $id : null;
    }

    /**
     * Whether any `peepso-group`, in any post status, already has this
     * address (`post_name`). Bounded LIMIT 1.
     *
     * @throws RepositoryReadFailure when the read cannot be verified
     */
    public static function groupSlugInUse(string $slug): bool {
        global $wpdb;

        return self::runReadVar((string) $wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_name = %s LIMIT 1",
            'peepso-group',
            $slug
        ), __FUNCTION__, true) !== null;
    }

    /**
     * A group's address (`post_name`), read back from the database; null when
     * there is no such group.
     *
     * @throws RepositoryReadFailure when the read cannot be verified
     */
    public static function groupSlug(int $groupId): ?string {
        if ($groupId <= 0) {
            return null;
        }

        global $wpdb;

        return self::runReadVar((string) $wpdb->prepare(
            "SELECT post_name FROM {$wpdb->posts} WHERE ID = %d AND post_type = %s LIMIT 1",
            $groupId,
            'peepso-group'
        ), __FUNCTION__, true);
    }

    /**
     * Mark a group as a topic Hall: the Hall kind, the topic's slug and its
     * label. The caller passes values it has already validated and trimmed
     * (HallProvisioningService::provisionTopic()). wp_slash(): post meta
     * takes one level of backslashes off.
     */
    public static function writeTopicHallMeta(int $groupId, string $topicSlug, string $topicLabel): void {
        update_post_meta($groupId, self::META_KIND, self::KIND_HALL);
        update_post_meta($groupId, self::META_TOPIC, $topicSlug);
        update_post_meta($groupId, self::META_TOPIC_LABEL, wp_slash($topicLabel));
    }

    /** Rename a topic Hall's topic (its label; the slug never changes). */
    public static function writeTopicLabel(int $groupId, string $topicLabel): void {
        update_post_meta($groupId, self::META_TOPIC_LABEL, wp_slash($topicLabel));
    }

    /**
     * Whether a group is a Hall, in any post status (the admin edit reaches
     * archived Halls too): a `_bcc_group_kind` value of 'hall' and no value
     * of any other kind, the publishedHallIds() rule without the status and
     * privacy legs. Null when the read cannot be trusted.
     */
    public static function isHallOrUnknown(int $groupId): ?bool {
        if ($groupId <= 0) {
            return false;
        }

        $meta = \BCC\Core\Repositories\PostMetaRepository::valuesOrUnknown([$groupId], [self::META_KIND]);
        if ($meta === null) {
            return null;
        }

        $kinds = $meta[$groupId][self::META_KIND] ?? [];

        return $kinds !== [] && array_diff($kinds, [self::KIND_HALL]) === [];
    }

    // ── Topic Halls 3b: archive / unarchive (F-597) ─────────────────────

    /**
     * The `post_status` of each of these groups, read back from the database
     * (an id that is not a `peepso-group` is left out). The archive and
     * unarchive writes decide from it, and the admin view's `archived` comes
     * from it. Bounded by the given list.
     *
     * @param list<int> $groupIds
     * @return array<int, string>
     * @throws RepositoryReadFailure when the read cannot be verified
     */
    public static function postStatuses(array $groupIds): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $groupIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        global $wpdb;
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));

        /** @var list<object{ID: numeric-string, post_status: string}> $rows */
        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT p.ID, p.post_status
               FROM {$wpdb->posts} p
              WHERE p.ID IN ({$placeholders})
                AND p.post_type = %s
              LIMIT %d",
            ...[...$ids, 'peepso-group', count($ids)]
        ), __FUNCTION__, true);

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->ID] = (string) $row->post_status;
        }

        return $out;
    }

    /**
     * Each Hall's chain id: its first `_bcc_chain_tag` value naming a chain
     * (a positive id), by kindFactsForHalls()' rule. A Hall without one is
     * left out. Null when the read cannot be trusted.
     *
     * @param list<int> $groupIds
     * @return array<int, int>|null
     */
    public static function chainIdsForHalls(array $groupIds): ?array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $groupIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $meta = \BCC\Core\Repositories\PostMetaRepository::valuesOrUnknown($ids, [self::META_CHAIN_TAG]);
        if ($meta === null) {
            return null;
        }

        $out = [];
        foreach ($ids as $id) {
            foreach ($meta[$id][self::META_CHAIN_TAG] ?? [] as $value) {
                if (preg_match('/^[1-9][0-9]*$/', $value) === 1) {
                    $out[$id] = (int) $value;
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * Of $groupIds, the Halls that are not published (an archived Hall is
     * `private`), in any privacy. RestrictedGroups keeps these restricted
     * for their own members too: an archived Hall's posts are hidden from
     * everyone. Bounded by the given list.
     *
     * @param list<int> $groupIds
     * @return list<int>
     * @throws RepositoryReadFailure when the read cannot be verified
     */
    public static function unpublishedHallIdsAmong(array $groupIds): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $groupIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        global $wpdb;
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));

        /** @var list<object{ID: numeric-string}> $rows */
        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT p.ID
               FROM {$wpdb->posts} p
              WHERE p.ID IN ({$placeholders})
                AND p.post_type    = %s
                AND p.post_status <> %s
                AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} k
                             WHERE k.post_id = p.ID AND k.meta_key = %s AND k.meta_value = %s)
              LIMIT %d",
            ...[...$ids, 'peepso-group', 'publish', self::META_KIND, self::KIND_HALL, count($ids)]
        ), __FUNCTION__, true);

        return array_values(array_map(static fn (object $r): int => (int) $r->ID, $rows));
    }

    /**
     * Every archived Hall (`private`, a 'hall' kind row), by name, for the
     * admin list's `status=archived`. `$query` narrows by name as GET /halls'
     * `q` does. Bounded: null when more than `$limit` match, so a short list
     * is never shown as the whole one.
     *
     * @return list<int>|null
     * @throws RepositoryReadFailure when the read cannot be verified
     */
    public static function archivedHallIds(string $query, int $limit = 500): ?array {
        if ($limit <= 0) {
            return null;
        }

        global $wpdb;
        $nameSql = '';
        $params  = ['peepso-group', self::STATUS_ARCHIVED, self::META_KIND, self::KIND_HALL];
        if ($query !== '') {
            $nameSql  = ' AND p.post_title LIKE %s';
            $params[] = '%' . $wpdb->esc_like($query) . '%';
        }
        $params[] = $limit + 1;

        /** @var list<object{ID: numeric-string}> $rows */
        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT p.ID
               FROM {$wpdb->posts} p
              WHERE p.post_type   = %s
                AND p.post_status = %s
                AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} k
                             WHERE k.post_id = p.ID AND k.meta_key = %s AND k.meta_value = %s){$nameSql}
              ORDER BY p.post_title ASC, p.ID ASC
              LIMIT %d",
            ...$params
        ), __FUNCTION__, true);

        if (count($rows) > $limit) {
            return null;
        }

        return array_values(array_map(static fn (object $r): int => (int) $r->ID, $rows));
    }
}
