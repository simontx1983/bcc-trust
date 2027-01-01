<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Repositories;

use BCC\Core\Feed\FeedItemNormalizer;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Onchain\Repositories\GuardsReadFailures;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Reads for posts on other members' profiles.
 *
 * Such a post is a `peepso-post` (post_author = the WRITER) and one activity
 * row of its own kind (209) whose act_owner_id is the member whose PROFILE it
 * is on. The kind is not on the feed list, so no feed, no single-post page
 * and no profile of the author shows it.
 *
 * This class says nothing about who may see a post: that is ProfilePostAccess.
 *
 * FAIL-CLOSED: every read throws RepositoryReadFailure when it did not run.
 *
 * @phpstan-type ProfilePost array{act_id: int, post_id: int, author_id: int, owner_id: int, body: string, posted_at: string}
 */
final class ProfilePostRepository
{
    use GuardsReadFailures;

    public const MODULE_NAME = 'profile_post';

    private const COLUMNS = 'a.act_id, p.ID AS post_id, p.post_author AS author_id, a.act_owner_id AS owner_id,
                    p.post_content AS body, p.post_date_gmt AS posted_at';

    /** Bound for one read. */
    private const MAX_ROWS = 51;

    /**
     * The posts on one profile, newest first, without those that staff or
     * reports have hidden.
     *
     * @param int $beforeActId only posts older than this one; 0 = from the newest
     * @return list<ProfilePost>
     * @throws RepositoryReadFailure
     */
    public function pageOn(int $ownerId, int $limit, int $beforeActId = 0): array
    {
        if ($ownerId <= 0 || $limit <= 0) {
            return [];
        }

        return $this->shown(
            'a.act_owner_id = %d' . ($beforeActId > 0 ? ' AND a.act_id < %d' : ''),
            $beforeActId > 0 ? [$ownerId, $beforeActId] : [$ownerId],
            min($limit, self::MAX_ROWS)
        );
    }

    /**
     * One post as the section would show it: published and not hidden.
     *
     * @return ProfilePost|null
     * @throws RepositoryReadFailure
     */
    public function findShown(int $actId): ?array
    {
        return $actId > 0 ? ($this->shown('a.act_id = %d', [$actId], 1)[0] ?? null) : null;
    }

    /**
     * One post for deleting it: hidden ones too, trashed ones not.
     *
     * @return ProfilePost|null
     * @throws RepositoryReadFailure
     */
    public function findUndeleted(int $actId): ?array
    {
        return $actId > 0 ? ($this->read('a.act_id = %d', [$actId], 1)[0] ?? null) : null;
    }

    /**
     * Of these activities, the ones that are a post on somebody's profile,
     * each with that member. For links: says nothing about who may see them,
     * nor whether they are still there.
     *
     * @param list<int> $actIds
     * @return array<int, int> act id => the profile's owner
     * @throws RepositoryReadFailure
     */
    public function ownersOf(array $actIds): array
    {
        $ids = array_values(array_unique(array_filter($actIds, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        global $wpdb;
        /** @var list<object{act_id: numeric-string, act_owner_id: numeric-string}> $rows */
        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT act_id, act_owner_id
               FROM {$wpdb->prefix}peepso_activities
              WHERE act_id IN (" . implode(',', array_fill(0, count($ids), '%d')) . ')
                AND act_module_id = %d
                AND act_comment_object_id = 0',
            ...[...$ids, FeedItemNormalizer::PROFILE_POST_MODULE_ID]
        ), __FUNCTION__, true);

        $owners = [];
        foreach ($rows as $row) {
            $owners[(int) $row->act_id] = (int) $row->act_owner_id;
        }

        return $owners;
    }

    /**
     * How many of these posts a member has written since $sinceGmt: on one
     * profile, and on all of them. Deleted ones count, or deleting would
     * give a new one.
     *
     * @param string $sinceGmt UTC, `Y-m-d H:i:s`
     * @return array{on_profile: int, total: int}
     * @throws RepositoryReadFailure
     */
    public function writtenSince(int $authorId, int $ownerId, string $sinceGmt): array
    {
        global $wpdb;

        $table = $wpdb->prefix . 'peepso_activities';
        /** @var object{total: numeric-string, on_profile: numeric-string|null}|null $row */
        $row = self::runReadRow((string) $wpdb->prepare(
            "SELECT COUNT(*) AS total, SUM(a.act_owner_id = %d) AS on_profile
               FROM {$wpdb->posts} p
               INNER JOIN {$table} a ON a.act_external_id = p.ID AND a.act_module_id = %d
              WHERE p.post_author = %d
                AND p.post_type = 'peepso-post'
                AND p.post_date_gmt >= %s",
            $ownerId,
            FeedItemNormalizer::PROFILE_POST_MODULE_ID,
            $authorId,
            $sinceGmt
        ), __FUNCTION__, true);
        if ($row === null) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'a count came back without a row');
        }

        return ['on_profile' => (int) $row->on_profile, 'total' => (int) $row->total];
    }

    /**
     * {@see read()} without what moderation has hidden. Only a CONFIRMED
     * missing table drops that condition; an unknown one keeps it, and the
     * read then fails rather than showing a hidden post.
     *
     * @param literal-string $where
     * @param list<int>      $args
     * @return list<ProfilePost>
     * @throws RepositoryReadFailure
     */
    private function shown(string $where, array $args, int $limit): array
    {
        $hidden = TableRegistry::hiddenActivities();
        if (TableRegistry::existsOrUnknown($hidden) !== false) {
            $where .= " AND NOT EXISTS (SELECT 1 FROM {$hidden} h WHERE h.act_id = a.act_id)";
        }

        return $this->read($where, $args, $limit);
    }

    /**
     * @param string    $where conditions of this class, never a caller's text
     * @param list<int> $args
     * @return list<ProfilePost>
     * @throws RepositoryReadFailure
     */
    private function read(string $where, array $args, int $limit): array
    {
        global $wpdb;

        $table = $wpdb->prefix . 'peepso_activities';
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $sql = $wpdb->prepare(
            'SELECT ' . self::COLUMNS . "
               FROM {$table} a
               INNER JOIN {$wpdb->posts} p ON p.ID = a.act_external_id
              WHERE a.act_module_id = %d
                AND p.post_type = 'peepso-post'
                AND p.post_status = 'publish'
                AND {$where}
              ORDER BY a.act_id DESC
              LIMIT %d",
            ...[FeedItemNormalizer::PROFILE_POST_MODULE_ID, ...$args, $limit]
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        /** @var list<object{act_id: numeric-string, post_id: numeric-string, author_id: numeric-string, owner_id: numeric-string, body: string, posted_at: string}> $rows */
        $rows = self::runRead((string) $sql, __FUNCTION__, true);

        return array_map(static fn (object $row): array => [
            'act_id'    => (int) $row->act_id,
            'post_id'   => (int) $row->post_id,
            'author_id' => (int) $row->author_id,
            'owner_id'  => (int) $row->owner_id,
            'body'      => (string) $row->body,
            'posted_at' => (string) $row->posted_at,
        ], $rows);
    }
}
