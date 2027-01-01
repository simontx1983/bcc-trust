<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Repositories;

use BCC\Core\Repositories\ProbesReads;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The stored names of communities, for NftCommunityRename.
 *
 * A name is written as one compare-and-set UPDATE, never wp_update_post(): no
 * post-save handler runs, the web address and the modified date stay, and a
 * name somebody changed in the meantime is not overwritten. The caller clears
 * the post cache.
 *
 * @phpstan-type CommunityRow array{id: int, name: string, slug: string, status: string, description: string, kind: string, collection_name: string|null}
 * @phpstan-type SavedNameRow array{id: int, name: string, slug: string, status: string, saved: string}
 */
final class NftCommunityNameRepository
{
    use ProbesReads;

    /** Post meta: JSON `{first, last}`, the name before the rename and the one it wrote. */
    public const SAVED_META = '_bcc_nft_community_saved_name';

    public const PAGE_MAX = 500;

    /**
     * Every community after $afterId, ascending. `kind` is '' for a community
     * a member made. `collection_name` is the name of the collection its gate
     * points at, null when there is none.
     *
     * @return list<CommunityRow>|null null = the read failed
     */
    public static function communitiesAfter(int $afterId, int $limit): ?array
    {
        global $wpdb;

        $collections = CollectionRepository::table();

        $rows = self::trustedRowsAssoc((string) $wpdb->prepare(
            "SELECT p.ID AS id, p.post_title AS name, p.post_name AS slug, p.post_status AS status,
                    LEFT(p.post_content, 1000) AS description,
                    (SELECT k.meta_value FROM {$wpdb->postmeta} k
                      WHERE k.post_id = p.ID AND k.meta_key = %s
                      ORDER BY k.meta_id ASC LIMIT 1) AS kind,
                    (SELECT c.collection_name FROM {$wpdb->postmeta} g
                       JOIN {$collections} c ON c.id = CAST(g.meta_value AS UNSIGNED)
                      WHERE g.post_id = p.ID AND g.meta_key = %s
                      ORDER BY g.meta_id ASC LIMIT 1) AS collection_name
               FROM {$wpdb->posts} p
              WHERE p.post_type = 'peepso-group' AND p.post_status <> 'auto-draft' AND p.ID > %d
              ORDER BY p.ID ASC
              LIMIT %d",
            GatedGroupRepository::META_KIND,
            GatedGroupRepository::META_COLLECTION,
            max(0, $afterId),
            self::bounded($limit)
        ));
        if ($rows === null) {
            return null;
        }

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id'              => (int) $row['id'],
                'name'            => (string) $row['name'],
                'slug'            => (string) $row['slug'],
                'status'          => (string) $row['status'],
                'description'     => (string) $row['description'],
                'kind'            => (string) ($row['kind'] ?? ''),
                'collection_name' => isset($row['collection_name']) ? (string) $row['collection_name'] : null,
            ];
        }

        return $out;
    }

    /**
     * Communities whose earlier name was saved, after $afterId, ascending.
     *
     * @return list<SavedNameRow>|null null = the read failed
     */
    public static function savedAfter(int $afterId, int $limit): ?array
    {
        global $wpdb;

        $rows = self::trustedRowsAssoc((string) $wpdb->prepare(
            "SELECT p.ID AS id, p.post_title AS name, p.post_name AS slug, p.post_status AS status,
                    s.meta_value AS saved
               FROM {$wpdb->postmeta} s
               JOIN {$wpdb->posts} p ON p.ID = s.post_id AND p.post_type = 'peepso-group'
              WHERE s.meta_key = %s AND p.ID > %d
              ORDER BY p.ID ASC, s.meta_id ASC
              LIMIT %d",
            self::SAVED_META,
            max(0, $afterId),
            self::bounded($limit)
        ));
        if ($rows === null) {
            return null;
        }

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id'     => (int) $row['id'],
                'name'   => (string) $row['name'],
                'slug'   => (string) $row['slug'],
                'status' => (string) $row['status'],
                'saved'  => (string) $row['saved'],
            ];
        }

        return $out;
    }

    /**
     * Set a community's name ONLY while it is still exactly $from.
     *
     * @return bool|null true = written; false = it changed meanwhile; null = the write failed
     */
    public static function compareAndSetName(int $groupId, string $from, string $to): ?bool
    {
        if ($groupId <= 0 || $to === '') {
            return false;
        }

        global $wpdb;
        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->posts} SET post_title = %s
              WHERE ID = %d AND post_type = 'peepso-group' AND BINARY post_title = BINARY %s",
            $to,
            $groupId,
            $from
        ));

        return $changed === false ? null : (int) $changed === 1;
    }

    private static function bounded(int $limit): int
    {
        return max(1, min(self::PAGE_MAX, $limit));
    }
}
