<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Repositories;

use BCC\Core\DB\DB;
use BCC\Core\Repositories\ProbesReads;
use BCC\Trust\Onchain\Services\PageClaimRolePolicy;
use BCC\Trust\Onchain\Services\ValidatorPageMinter;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The stored titles of validator pages, for ValidatorPageTitleSync.
 *
 * A title is written as one compare-and-set UPDATE, never wp_update_post():
 * no post-save handler runs, the web address and the modified date stay, and
 * a title somebody changed in the meantime is not overwritten. The caller
 * clears the post cache.
 *
 * @phpstan-type TitleRow array{page_id: int, title: string, untouched: bool, claimed: bool, moniker: string, operator_address: string, former_addresses: list<string>, saved: string|null}
 * @phpstan-type SavedRow array{page_id: int, title: string, saved: string}
 */
final class ValidatorPageTitleRepository
{
    use ProbesReads;

    /** Post meta: JSON `{first, last}`, the title before the first sync and the last one the sync wrote. */
    public const SAVED_META = '_bcc_validator_page_saved_title';

    public const PAGE_MAX = 500;

    /**
     * Published validator pages after $afterId, ascending, each with the name
     * stored for its validator. `claimed` is a page with an owner: an author,
     * or a verified owner claim on the page or on its validator. `untouched`
     * is a page nobody has saved since it was created.
     *
     * A page with two validator meta rows comes back twice, its first meta row
     * first (what get_post_meta() reads); the caller uses the first.
     *
     * @return list<TitleRow>|null null = the read failed
     */
    public static function pagesAfter(int $afterId, int $limit): ?array
    {
        global $wpdb;

        $validators = ValidatorRepository::table();
        $claims     = DB::table('onchain_claims');
        $former     = FormerAddressRepository::table();
        $roles      = PageClaimRolePolicy::OWNER_ROLES;
        $roleSql    = implode(',', array_fill(0, count($roles), '%s'));

        $rows = self::trustedRowsAssoc((string) $wpdb->prepare(
            "SELECT p.ID AS page_id, p.post_title AS title, p.post_author AS author,
                    (p.post_modified_gmt = p.post_date_gmt) AS untouched,
                    v.moniker, v.operator_address,
                    (SELECT GROUP_CONCAT(DISTINCT f.address) FROM {$former} f WHERE f.validator_id = v.id) AS former,
                    (EXISTS (SELECT 1 FROM {$claims} cp
                              WHERE cp.entity_type = 'page' AND cp.entity_id = p.ID
                                AND cp.status = 'verified' AND cp.claim_role IN ({$roleSql}))
                     OR EXISTS (SELECT 1 FROM {$claims} cv
                                 WHERE cv.entity_type = 'validator' AND cv.entity_id = v.id
                                   AND cv.status = 'verified' AND cv.claim_role IN ({$roleSql}))) AS claimed,
                    (SELECT s.meta_value FROM {$wpdb->postmeta} s
                      WHERE s.post_id = p.ID AND s.meta_key = %s
                      ORDER BY s.meta_id ASC LIMIT 1) AS saved
               FROM {$wpdb->posts} p
               JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
               JOIN {$validators} v ON v.id = CAST(pm.meta_value AS UNSIGNED)
              WHERE p.post_type = 'peepso-page' AND p.post_status = 'publish' AND p.ID > %d
              ORDER BY p.ID ASC, pm.meta_id ASC
              LIMIT %d",
            ...[...$roles, ...$roles, self::SAVED_META, ValidatorPageMinter::VALIDATOR_ID_META, max(0, $afterId), self::bounded($limit)]
        ));
        if ($rows === null) {
            return null;
        }

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'page_id'          => (int) $row['page_id'],
                'title'            => (string) $row['title'],
                'untouched'        => (int) $row['untouched'] === 1,
                'claimed'          => (int) $row['author'] !== 0 || (int) $row['claimed'] === 1,
                'moniker'          => (string) ($row['moniker'] ?? ''),
                'operator_address' => (string) $row['operator_address'],
                'former_addresses' => is_string($row['former'] ?? null) ? explode(',', $row['former']) : [],
                'saved'            => is_string($row['saved'] ?? null) ? $row['saved'] : null,
            ];
        }

        return $out;
    }

    /**
     * Pages whose first title was saved, after $afterId, ascending.
     *
     * @return list<SavedRow>|null null = the read failed
     */
    public static function savedAfter(int $afterId, int $limit): ?array
    {
        global $wpdb;

        $rows = self::trustedRowsAssoc((string) $wpdb->prepare(
            "SELECT p.ID AS page_id, p.post_title AS title, s.meta_value AS saved
               FROM {$wpdb->postmeta} s
               JOIN {$wpdb->posts} p ON p.ID = s.post_id AND p.post_type = 'peepso-page'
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
            $out[] = ['page_id' => (int) $row['page_id'], 'title' => (string) $row['title'], 'saved' => (string) $row['saved']];
        }

        return $out;
    }

    /**
     * Set a page's title ONLY while it is still exactly $from and, unless
     * $anyAuthor, the page still has no author.
     *
     * @return bool|null true = written; false = it changed meanwhile; null = the write failed
     */
    public static function compareAndSetTitle(int $pageId, string $from, string $to, bool $anyAuthor = false): ?bool
    {
        if ($pageId <= 0) {
            return false;
        }

        global $wpdb;
        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->posts} SET post_title = %s
              WHERE ID = %d AND post_type = 'peepso-page' AND BINARY post_title = BINARY %s"
                . ($anyAuthor ? '' : ' AND post_author = 0'),
            $to,
            $pageId,
            $from
        ));

        return $changed === false ? null : (int) $changed === 1;
    }

    private static function bounded(int $limit): int
    {
        return max(1, min(self::PAGE_MAX, $limit));
    }
}
