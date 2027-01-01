<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Repositories;

use BCC\Core\DB\DB;
use BCC\Trust\Onchain\Services\ValidatorPageMinter;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Which validator page a delegator group belongs to, in both directions.
 *
 * A group names its validator ({@see ValidatorGroupRepository::META_VALIDATOR_ID}).
 * The validator's page is the one its wallet link names; without one, the page
 * whose own meta names the validator. The same two steps, in the same order,
 * as every other reader of that pair
 * ({@see ClaimRepository::resolveVerifiedOperatorForPages()}).
 *
 * Published groups only. EVERY group of a page, not one per page as
 * {@see ValidatorGroupRepository::findGroupIdsForValidators()} answers: a page
 * can still carry several from before the rule of one.
 *
 * Both reads FAIL CLOSED ({@see RepositoryReadFailure}): who owns a group is
 * decided from them, and "could not read" is not "no group".
 *
 * @package BCC\Trust\Onchain\Repositories
 */
final class DelegatorGroupPageRepository
{
    use GuardsReadFailures;

    /** Groups answered for one page. bcc-core reads the owners of 100 at once. */
    public const MAX_PER_PAGE = 100;

    /**
     * @return list<int> ascending
     * @throws RepositoryReadFailure
     */
    public static function groupsOfPage(int $pageId): array
    {
        if ($pageId <= 0) {
            return [];
        }
        global $wpdb;

        /** @var list<object{group_id: numeric-string}> $rows */
        $rows = self::runRead((string) $wpdb->prepare(
            'SELECT DISTINCT g.ID AS group_id ' . self::groupsWithValidator() . "
          LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = %d AND pm.meta_key = %s
                AND CAST(pm.meta_value AS UNSIGNED) = v.id
              WHERE g.post_type = 'peepso-group' AND g.post_status = 'publish'
                AND (w.post_id = %d OR (w.post_id IS NULL AND pm.post_id IS NOT NULL))
              ORDER BY g.ID ASC
              LIMIT %d",
            ValidatorGroupRepository::META_KIND,
            ValidatorGroupRepository::KIND_DELEGATORS,
            ValidatorGroupRepository::META_VALIDATOR_ID,
            $pageId,
            ValidatorPageMinter::VALIDATOR_ID_META,
            $pageId,
            self::MAX_PER_PAGE
        ), __FUNCTION__, true);

        return array_map(static fn (object $row): int => (int) $row->group_id, $rows);
    }

    /**
     * The next $limit groups after $afterGroupId, each with its page (0 = its
     * validator has none).
     *
     * @return array<int, int> group id => page id, ascending
     * @throws RepositoryReadFailure
     */
    public static function pagesOfGroupsAfter(int $afterGroupId, int $limit): array
    {
        global $wpdb;

        /** @var list<object{group_id: numeric-string, page_id: numeric-string|null}> $rows */
        $rows = self::runRead((string) $wpdb->prepare(
            'SELECT g.ID AS group_id, COALESCE(MIN(w.post_id), MIN(pm.post_id)) AS page_id ' . self::groupsWithValidator() . "
          LEFT JOIN {$wpdb->postmeta} pm ON w.post_id IS NULL AND pm.meta_key = %s
                AND CAST(pm.meta_value AS UNSIGNED) = v.id
              WHERE g.post_type = 'peepso-group' AND g.post_status = 'publish' AND g.ID > %d
              GROUP BY g.ID
              ORDER BY g.ID ASC
              LIMIT %d",
            ValidatorGroupRepository::META_KIND,
            ValidatorGroupRepository::KIND_DELEGATORS,
            ValidatorGroupRepository::META_VALIDATOR_ID,
            ValidatorPageMinter::VALIDATOR_ID_META,
            max(0, $afterGroupId),
            max(1, min(self::MAX_PER_PAGE, $limit))
        ), __FUNCTION__, true);

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->group_id] = (int) $row->page_id;
        }

        return $out;
    }

    /** Placeholders: the kind's key, the kind, the validator's key. */
    private static function groupsWithValidator(): string
    {
        global $wpdb;
        $validators = DB::table('onchain_validators');
        $wallets    = DB::table('wallet_links');

        return "FROM {$wpdb->posts} g
               JOIN {$wpdb->postmeta} kind ON kind.post_id = g.ID AND kind.meta_key = %s AND kind.meta_value = %s
               JOIN {$wpdb->postmeta} gate ON gate.post_id = g.ID AND gate.meta_key = %s
               JOIN {$validators} v ON v.id = CAST(gate.meta_value AS UNSIGNED)
          LEFT JOIN {$wallets} w ON w.id = v.wallet_link_id AND w.post_id > 0";
    }
}
