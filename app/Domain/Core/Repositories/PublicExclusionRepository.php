<?php
/**
 * PublicExclusionRepository — the accounts an administrator has marked as
 * not for public surfaces (test and demo accounts).
 *
 * The project keeps its test data (owner decision, 2026-12-02 A3) and
 * NOTHING here deletes anything. What this provides is a way to keep that
 * data off the surfaces a newcomer sees first, which is the only place it
 * does any harm: the landing page's floor peek showed a test account's
 * "Thanks for joining out testnet!!!" under a "right now" banner.
 *
 * ## The flag is set by STAFF, on an account, and never by the member
 *
 * One user meta key, {@see self::META_KEY}, written only by
 * {@see \BCC\Trust\Core\Admin\PublicExclusionUserField} behind
 * `manage_options` — the capability every other BCC admin surface
 * requires, and the one that field actually checks. There is deliberately
 * no REST route, no self-service control and no per-post variant:
 *
 *   - **account-level, not post-level** — it covers every post the account
 *     has already made and every one it makes later, with no backfill and
 *     no write on the posting path. The thing being excluded is a test
 *     ACCOUNT, not a post that happens to look like a test.
 *   - **staff-only** — a member-settable "hide me from the landing page"
 *     is a different feature with different rules, and this must not
 *     become it by accident.
 *   - **no content heuristic** — nothing here reads what a post says.
 *
 * ## Reads fail CLOSED, in the strong sense
 *
 * ⚠⚠ A failed read answers `null`, NEVER `[]`. "Nobody is excluded" and
 * "I could not find out who is excluded" are the same value in `[]`, and
 * the caller that cannot tell them apart publishes exactly the content it
 * was told to hide. The hot feed's caller turns null into a 503 rather
 * than serve an unfiltered public page — the same posture as the caution
 * list and the moderation hidden list, which that build path already takes
 * for the same reason.
 *
 * ## Bounded, and the bound is honest
 *
 * The read is capped at {@see self::MAX_EXCLUDED} ids. A real deployment
 * has a handful of test accounts; the cap exists so a mistaken bulk flag
 * cannot build an unbounded `IN (...)`. ⚠ It is a safety valve and NOT a
 * silent truncation of a policy: past the cap the read answers null — the
 * same as a failure — because an exclusion list that is missing entries
 * would quietly publish the accounts past the cap.
 *
 * ## ⭐ NOT CACHED HERE, ON PURPOSE
 *
 * The obvious thing to do with a small, rarely-changing list is to cache
 * it. This does not, for two reasons that both point the same way:
 *
 *   1. **It would be a cache under a cache.** The only hot caller is the
 *      shared `/feed/hot` payload, which is itself cached for five minutes
 *      and primed by a cron warm — so this read already happens about once
 *      per BUILD, not once per request. One bounded, indexed, two-column
 *      read per build buys nothing worth an invalidation path.
 *   2. **The invalidation path is the expensive part.** A cached list needs
 *      a bust on every write, and the §5 generation-counter idiom this
 *      repository would otherwise follow needs `wp_cache_add()` and
 *      `wp_cache_incr()`. This class is read from inside the hot-feed
 *      build, which a dozen unit suites exercise with namespace-scoped
 *      object-cache doubles that implement only what the code already
 *      needed; reaching for more there broke 15 of them at once. A read
 *      with no cache has no such dependency, and nothing to go stale.
 *
 * The shared hot-feed pages still have to be dropped when the flag
 * changes — the flagged account's posts are already IN them, and the warm
 * cron would keep writing them back. That is
 * {@see \BCC\Trust\Core\Services\Feed\FeedRankingService::forgetHotFeed()}'s
 * job, on the `bcc_public_exclusion_changed` action.
 *
 * @package BCC\Trust\Core\Repositories
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Repositories;

use BCC\Core\Repositories\ProbesReads;

if (!defined('ABSPATH')) {
    exit;
}

final class PublicExclusionRepository
{
    use ProbesReads;

    /**
     * The user meta key. `_`-prefixed so it is not editable through the
     * generic custom-fields box, and so WordPress protects it the way every
     * other private BCC meta key is protected.
     */
    public const META_KEY = '_bcc_excluded_from_public';

    /** The only value that counts as set. Anything else is "not excluded". */
    public const META_ON = '1';

    /**
     * Hard cap on the list. See the class docblock: past it the read
     * answers null, it does not truncate.
     */
    public const MAX_EXCLUDED = 500;

    /**
     * Every account flagged as not-for-public-surfaces.
     *
     * @return list<int>|null null = the read could not be trusted, or there
     *                        are more than {@see self::MAX_EXCLUDED}. The
     *                        caller MUST NOT read either as "nobody".
     */
    public static function excludedAuthorIds(): ?array
    {
        global $wpdb;

        // Over-read by one so a list AT the cap can be told from one past
        // it, without a second COUNT query.
        $rows = self::trustedRows((string) $wpdb->prepare(
            "SELECT user_id
               FROM {$wpdb->usermeta}
              WHERE meta_key = %s
                AND meta_value = %s
              ORDER BY user_id ASC
              LIMIT %d",
            self::META_KEY,
            self::META_ON,
            self::MAX_EXCLUDED + 1
        ));
        if ($rows === null) {
            return null;
        }
        if (count($rows) > self::MAX_EXCLUDED) {
            return null;
        }

        $ids = [];
        foreach ($rows as $row) {
            $id = (int) ($row->user_id ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Is this one account flagged? Reads the SAME list the feed reads, so
     * the admin screen's checkbox and the feed's exclusion can never
     * disagree about who is flagged.
     *
     * @return bool|null null = the read could not be trusted
     */
    public static function isExcluded(int $userId): ?bool
    {
        if ($userId <= 0) {
            return false;
        }

        $ids = self::excludedAuthorIds();

        return $ids === null ? null : in_array($userId, $ids, true);
    }
}
