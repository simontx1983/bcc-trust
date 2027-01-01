<?php

namespace BCC\Trust\Core\Repositories;

use BCC\Trust\Onchain\Repositories\GuardsReadFailures;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Centralises all raw queries against PeepSo-owned tables.
 *
 * PeepSo does not expose a PHP API for page ownership or existence checks,
 * so direct $wpdb access is required. This repository isolates that access
 * so no service class touches $wpdb directly.
 */
final class PeepSoQueryRepository
{
    use GuardsReadFailures;

    /**
     * Where PeepSo versions keep a page's owner, the current one first:
     * table => [page, member, which rows are owners, order].
     */
    private const OWNER_TABLES = [
        'peepso_page_members' => ['pm_page_id', 'pm_user_id', "pm_user_status = 'member_owner'", 'pm_id'],
        'peepso_page_users'   => ['page_id', 'user_id', "(role = 'owner' OR role = 'admin')", 'user_id'],
        'peepso_pages_users'  => ['page_id', 'user_id', "(role = 'owner' OR role = 'admin')", 'user_id'],
    ];

    /** Owner rows one read returns. A page has one owner, a list 50 pages or so. */
    private const MAX_OWNER_ROWS = 1000;

    /**
     * Check whether a PeepSo table exists (request memo + object cache
     * via the shared TableRegistry::exists seam).
     */
    public static function tableExists(string $tableName): bool
    {
        return \BCC\Trust\Core\Database\TableRegistry::exists($tableName);
    }

    /**
     * Check if a PeepSo page exists by ID.
     *
     * @return bool True if found in peepso_pages table.
     */
    public static function pageExists(int $pageId): bool
    {
        global $wpdb;
        $table = $wpdb->prefix . 'peepso_pages';

        if (!self::tableExists($table)) {
            return false;
        }

        return (bool) $wpdb->get_var(
            $wpdb->prepare("SELECT ID FROM {$table} WHERE ID = %d LIMIT 1", $pageId)
        );
    }

    /**
     * Who owns each of these pages by PeepSo's own records, oldest first. A
     * page nobody owns there is left out. More than one person can be listed:
     * the table has no unique key.
     *
     * @param list<int> $pageIds
     * @return array<int, non-empty-list<int>> page id => different members
     * @throws RepositoryReadFailure when a read did not run; "nobody" is only
     *         ever an answer the database gave
     */
    public static function ownersOrFail(array $pageIds): array
    {
        global $wpdb;

        $owners = [];
        foreach (self::OWNER_TABLES as $suffix => [$pageColumn, $userColumn, $isOwner, $order]) {
            $rest = array_values(array_diff($pageIds, array_keys($owners)));
            if ($rest === []) {
                break;
            }
            $table  = $wpdb->prefix . $suffix;
            $exists = \BCC\Trust\Core\Database\TableRegistry::existsOrUnknown($table);
            if ($exists === null) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'could not tell whether the table exists');
            }
            if (!$exists) {
                continue;
            }

            $rows = self::runRead($wpdb->prepare(
                "SELECT {$pageColumn} AS page_id, {$userColumn} AS user_id FROM {$table}
                  WHERE {$pageColumn} IN (" . implode(',', array_fill(0, count($rest), '%d')) . ") AND {$isOwner}
                  ORDER BY {$order} ASC
                  LIMIT %d",
                ...[...$rest, self::MAX_OWNER_ROWS]
            ), __FUNCTION__, true);
            if (count($rows) >= self::MAX_OWNER_ROWS) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'there are more owner rows than one read returns');
            }
            foreach ($rows as $row) {
                $pageId = (int) ($row->page_id ?? 0);
                $userId = (int) ($row->user_id ?? 0);
                if ($userId > 0 && !in_array($userId, $owners[$pageId] ?? [], true)) {
                    $owners[$pageId][] = $userId;
                }
            }
        }

        return $owners;
    }

    /**
     * The authors of these posts, for posts WordPress did not find: it gives
     * the same answer for "no such post" and for a failed read.
     *
     * @param non-empty-list<int> $postIds
     * @return array<int, int> post id => author
     * @throws RepositoryReadFailure when the read did not run
     */
    public static function postAuthorsOrFail(array $postIds): array
    {
        global $wpdb;

        $authors = [];
        foreach (self::runRead($wpdb->prepare(
            "SELECT ID, post_author FROM {$wpdb->posts} WHERE ID IN (" . implode(',', array_fill(0, count($postIds), '%d')) . ') LIMIT %d',
            ...[...$postIds, count($postIds)]
        ), __FUNCTION__, true) as $row) {
            $authors[(int) ($row->ID ?? 0)] = (int) ($row->post_author ?? 0);
        }

        return $authors;
    }

    /**
     * F-299 backfill: claimed pages whose claimer has no PeepSo
     * `member_owner` row — the rows a claim made before F-299 never wrote.
     *
     * A candidate is a VERIFIED operator/creator PAGE claim (the page-mirror
     * row) whose claimer IS the page's author (published `peepso-page`), with
     * no `member_owner` row for that pair. Pages whose author is not the
     * claimer are excluded on purpose: ownership is never assigned by a
     * repair (onPageClaimed's no-automatic-transfer rule), and an author-0
     * page heals when its claim is resubmitted.
     *
     * Keyset by page id, bounded by $limit (capped at 500). NULL = the read
     * did not run (e.g. PeepSo Pages' table is missing) — never an empty
     * list, so a caller cannot report "nothing to do" on a failure.
     *
     * Each row also carries what the backfill needs to decide and to be
     * rolled back exactly: `current_role` (the claimer's existing
     * peepso_page_members status on the page, null = no row; F-360: ranked
     * by claimerStatusOrder(), so with several rows a `banned` one wins and
     * the backfill's ban skip can never be hidden behind an older non-banned
     * row — the same read as the live path's claimerPageStatus()) and
     * `other_owner` (a DIFFERENT user already holding `member_owner` on the
     * page, 0 = none).
     *
     * @return list<array{page_id: int, user_id: int, current_role: ?string, other_owner: int}>|null
     */
    public static function claimedPagesMissingOwnerRow(int $afterPageId, int $limit): ?array
    {
        global $wpdb;
        $limit   = max(1, min(500, $limit));
        $claims  = \BCC\Core\DB\DB::table('onchain_claims');
        $members = $wpdb->prefix . 'peepso_page_members';

        self::clearLastError();
        $ok = $wpdb->query($wpdb->prepare(
            "SELECT c.entity_id AS page_id, c.user_id,
                    (SELECT cur.pm_user_status FROM {$members} cur
                      WHERE cur.pm_page_id = c.entity_id AND cur.pm_user_id = c.user_id
                      ORDER BY " . self::claimerStatusOrder('cur') . "
                      LIMIT 1) AS claimer_status,
                    (SELECT oth.pm_user_id FROM {$members} oth
                      WHERE oth.pm_page_id = c.entity_id AND oth.pm_user_status = 'member_owner'
                        AND oth.pm_user_id <> c.user_id
                      ORDER BY oth.pm_id ASC LIMIT 1) AS other_owner
               FROM {$claims} c
               JOIN {$wpdb->posts} p
                 ON p.ID = c.entity_id
                AND p.post_type = 'peepso-page'
                AND p.post_status = 'publish'
                AND p.post_author = c.user_id
              WHERE c.entity_type = 'page'
                AND c.status = 'verified'
                AND c.claim_role IN ('operator', 'creator')
                AND c.entity_id > %d
                AND NOT EXISTS (
                    SELECT 1 FROM {$members} pm
                     WHERE pm.pm_page_id = c.entity_id
                       AND pm.pm_user_id = c.user_id
                       AND pm.pm_user_status = 'member_owner'
                )
              ORDER BY c.entity_id ASC
              LIMIT %d",
            max(0, $afterPageId),
            $limit
        ));
        if ($ok === false || self::lastError() !== '') {
            return null;
        }

        $out = [];
        foreach (is_array($wpdb->last_result) ? $wpdb->last_result : [] as $row) {
            if (is_object($row) && isset($row->page_id, $row->user_id)) {
                $out[] = [
                    'page_id'      => (int) $row->page_id,
                    'user_id'      => (int) $row->user_id,
                    // SQL alias `claimer_status`, NOT `current_role`: that is a
                    // reserved word in MariaDB (CURRENT_ROLE()), a syntax error
                    // there while MySQL 8 accepts it. Production is MariaDB.
                    'current_role' => isset($row->claimer_status) && is_string($row->claimer_status) ? $row->claimer_status : null,
                    'other_owner'  => isset($row->other_owner) ? (int) $row->other_owner : 0,
                ];
            }
        }

        return $out;
    }

    /**
     * F-245: which of these activity ids still back a LIVE post — the
     * activity row exists and its post is published (not trashed, drafted
     * or deleted). Bounded by the caller's list (one bell page, <= 50).
     *
     * This is the "is the post gone" half of a notification's
     * `target_available`. Per-viewer visibility (blocks, gated groups) is
     * deliberately NOT judged here: the permalink applies those and answers
     * 404, which the client already handles.
     *
     * Fail-closed in the sense that matters: a read that did not run returns
     * NULL ("unknown"), never [] — `query()` is called explicitly because
     * wpdb has failure paths that return false without setting last_error
     * and leave the previous query's rows in last_result.
     *
     * @param list<int> $actIds
     * @return list<int>|null the live subset, or null when the read failed
     */
    public static function liveActivityIds(array $actIds): ?array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $actIds),
            static fn(int $id): bool => $id > 0
        )));
        if ($ids === []) {
            return [];
        }

        global $wpdb;
        $acts = $wpdb->prefix . 'peepso_activities';
        $ph   = implode(',', array_fill(0, count($ids), '%d'));

        self::clearLastError();
        $ok = $wpdb->query($wpdb->prepare(
            "SELECT a.act_id
               FROM {$acts} a
               JOIN {$wpdb->posts} p ON p.ID = a.act_external_id
              WHERE a.act_id IN ({$ph})
                AND p.post_status = 'publish'",
            ...$ids
        ));
        if ($ok === false || self::lastError() !== '') {
            return null;
        }

        $out = [];
        foreach (is_array($wpdb->last_result) ? $wpdb->last_result : [] as $row) {
            if (is_object($row) && isset($row->act_id)) {
                $out[] = (int) $row->act_id;
            }
        }

        return $out;
    }

    /**
     * F-299 live guard: a DIFFERENT user holding `member_owner` on the page
     * (0 = none), so a verified claim never creates a second owner. NULL =
     * the read did not run; the caller then writes nothing.
     */
    public static function otherPageOwnerId(int $pageId, int $userId): ?int
    {
        if ($pageId <= 0) {
            return 0;
        }

        global $wpdb;
        $members = $wpdb->prefix . 'peepso_page_members';

        self::clearLastError();
        $owner = $wpdb->get_var($wpdb->prepare(
            "SELECT pm_user_id FROM {$members}
              WHERE pm_page_id = %d AND pm_user_status = 'member_owner' AND pm_user_id <> %d
              ORDER BY pm_id ASC
              LIMIT 1",
            $pageId,
            $userId
        ));
        if (self::lastError() !== '') {
            return null;
        }

        return $owner === null ? 0 : (int) $owner;
    }

    /**
     * F-360 live read: the claimer's OWN status on the page, ranked by
     * claimerStatusOrder() — the same read the backfill makes. The live
     * claim path (ensurePageOwnerMembership) and the revoke release
     * (releaseClaimedPage) decide on this, never on PeepSoPageUser's flags:
     * PeepSo's model reads ONE arbitrary row of the pair (`LIMIT 1`, no
     * ORDER BY), and peepso_page_members has no unique (page, user) key.
     *
     * `status` is null when the pair has no row. NULL overall = the read did
     * not run; the caller then writes nothing.
     *
     * @return array{status: ?string}|null
     */
    public static function claimerPageStatus(int $pageId, int $userId): ?array
    {
        if ($pageId <= 0 || $userId <= 0) {
            return ['status' => null];
        }

        global $wpdb;
        $members = $wpdb->prefix . 'peepso_page_members';

        self::clearLastError();
        $ok = $wpdb->query($wpdb->prepare(
            "SELECT cur.pm_user_status FROM {$members} cur
              WHERE cur.pm_page_id = %d AND cur.pm_user_id = %d
              ORDER BY " . self::claimerStatusOrder('cur') . "
              LIMIT 1",
            $pageId,
            $userId
        ));
        if ($ok === false || self::lastError() !== '') {
            return null;
        }

        $row = is_array($wpdb->last_result) ? ($wpdb->last_result[0] ?? null) : null;

        return [
            'status' => is_object($row) && isset($row->pm_user_status) && is_string($row->pm_user_status)
                ? $row->pm_user_status
                : null,
        ];
    }

    /**
     * Move a page's post_author from $fromUserId to $toUserId ONLY if it is
     * still $fromUserId: one compare-and-set UPDATE, so no post-save handler
     * runs and a concurrent change is never overwritten. The caller clears
     * the post cache.
     *
     * @return bool|null true = moved; false = the author was not $fromUserId;
     *   null = the write failed (nothing is known to have changed)
     */
    public static function compareAndSetPageAuthor(int $pageId, int $fromUserId, int $toUserId): ?bool
    {
        if ($pageId <= 0 || $fromUserId <= 0 || $toUserId <= 0) {
            return false;
        }

        global $wpdb;
        self::clearLastError();
        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->posts} SET post_author = %d
              WHERE ID = %d AND post_author = %d AND post_type = 'peepso-page'",
            $toUserId,
            $pageId,
            $fromUserId
        ));
        if ($changed === false || self::lastError() !== '') {
            return null;
        }

        return (int) $changed === 1;
    }

    /**
     * F-360: the ONE order for "the claimer's status on a page" when the pair
     * has several peepso_page_members rows: a `banned` row first (a ban is
     * never hidden), then a `member_owner` row (an owner is never missed),
     * then the oldest. So `banned` means a ban exists, `member_owner` means
     * an owner row exists and no ban, and anything else means neither.
     * $alias is always a literal from this class.
     */
    private static function claimerStatusOrder(string $alias): string
    {
        return "({$alias}.pm_user_status = 'banned') DESC, "
            . "({$alias}.pm_user_status = 'member_owner') DESC, "
            . "{$alias}.pm_id ASC";
    }

    // Separate helpers (bcc-core's shape) so static analysis does not narrow
    // last_error to '' across the query() call that sets it.
    private static function clearLastError(): void
    {
        global $wpdb;
        $wpdb->last_error = '';
    }

    private static function lastError(): string
    {
        global $wpdb;
        return (string) $wpdb->last_error;
    }

    /**
     * Resolve a PeepSo page by ID from peepso_pages table.
     *
     * @return object|null Object with ID, name, owner_id, or null.
     * @phpstan-return object{ID: int|numeric-string, name: string, owner_id: int|numeric-string}|null
     */
    public static function resolvePage(int $pageId): ?object
    {
        global $wpdb;
        $table = $wpdb->prefix . 'peepso_pages';

        if (!self::tableExists($table)) {
            return null;
        }

        return $wpdb->get_row($wpdb->prepare(
            "SELECT ID, name, owner_id FROM {$table} WHERE ID = %d LIMIT 1",
            $pageId
        ));
    }

    /**
     * Count filled PeepSo user profile fields for a user.
     *
     * Queries wp_usermeta for peepso_user_field_* keys with non-empty
     * values, excluding the _acc (access control) meta entries.
     *
     * Used by QuestValidator to check profile completion.
     */
    public static function countFilledProfileFields(int $userId): int
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->usermeta}
             WHERE user_id = %d
               AND meta_key LIKE 'peepso_user_field_%%'
               AND meta_key NOT LIKE '%%_acc'
               AND meta_value != ''
               AND meta_value IS NOT NULL",
            $userId
        ));
    }
}
