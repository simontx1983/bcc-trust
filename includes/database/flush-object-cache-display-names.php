<?php
/**
 * One-shot object-cache flush — display-name backfill companion
 * (2026-08-06).
 *
 * The v2 display-name backfill wrote wp_users directly WITHOUT
 * clean_user_cache(), so on hosts with a persistent object cache
 * (LSMCD) already-cached WP_User objects kept serving the old leaky
 * display_name from get_userdata() after the DB was rewritten. The
 * callback now cleans per-user for environments where it hasn't run
 * yet (production); this migration heals environments where v2
 * ALREADY completed against a warm cache (staging) by flushing the
 * object cache once. Deliberately blunt for the same reason the
 * edge-cache purge was: a one-time rebuild beats indefinitely stale
 * identity data. Silent no-op where no persistent backend exists.
 *
 * Status contract: wp_cache_flush() is fire-and-forget → completes
 * unconditionally.
 *
 * @package BCC_Trust
 * @subpackage Database
 * @since 2026-08-06 (display-name hygiene follow-up)
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!function_exists('bcc_trust_flush_object_cache_for_display_names')) {

    function bcc_trust_flush_object_cache_for_display_names(): string
    {
        wp_cache_flush();
        return BCC_TRUST_MIGRATION_COMPLETE;
    }
}

if (!function_exists('bcc_trust_forget_cached_member_rows')) {

    /**
     * One-off (2026-12-28): drop the cached copy of every member's wp_users
     * row, so get_userdata() reads the stored display_name again.
     *
     * While PeepSo's `use_name_everywhere` was on, WordPress could cache a
     * row carrying PeepSo's computed name, and that entry has no expiry.
     * PeepSoNameParts now holds the option at 0; this removes what was
     * cached before.
     *
     * Only the `users` entries, never wp_cache_flush(): the cache is shared.
     * One bounded query and one multi-delete per batch, ids ascending.
     *
     * Two passes. A request that began on the previous code can cache such
     * a row again after the first one, so everything is dropped once more
     * when no request from before can still be running.
     *
     * Status contract: option not held yet (old code still being replaced)
     * → WAITING; DB error → INCOMPLETE; batch cap → MORE; first pass done
     * → WAITING until the second is due; second pass done → COMPLETE.
     */
    function bcc_trust_forget_cached_member_rows(): string
    {
        global $wpdb;

        $batchSize       = 500;
        $maxBatches      = 20;
        $secondPassAfter = 600; // longer than any request or cron run
        $cursorOption    = 'bcc_trust_forget_member_rows_cursor';
        $firstPassOption = 'bcc_trust_forget_member_rows_first_pass';

        // Clearing before the option is held would only let the computed
        // names be cached again.
        if ((int) apply_filters('peepso_filter_get_option_use_name_everywhere', 1) !== 0) {
            return BCC_TRUST_MIGRATION_WAITING;
        }

        $firstPassAt = (int) get_option($firstPassOption, 0);
        if ($firstPassAt > 0 && time() - $firstPassAt < $secondPassAfter) {
            return BCC_TRUST_MIGRATION_WAITING;
        }

        $cursor = (int) get_option($cursorOption, 0);
        for ($i = 0; $i < $maxBatches; $i++) {
            $ids = $wpdb->get_col($wpdb->prepare(
                "SELECT ID FROM {$wpdb->users} WHERE ID > %d ORDER BY ID ASC LIMIT %d",
                $cursor,
                $batchSize
            ));
            if ($wpdb->last_error !== '') {
                return BCC_TRUST_MIGRATION_INCOMPLETE;
            }

            $ids = array_map('intval', $ids);
            if ($ids !== []) {
                wp_cache_delete_multiple($ids, 'users');
                $cursor = (int) end($ids);
                update_option($cursorOption, $cursor, false);
            }
            if (count($ids) < $batchSize) {
                delete_option($cursorOption);
                if ($firstPassAt === 0) {
                    update_option($firstPassOption, time(), false);
                    return BCC_TRUST_MIGRATION_WAITING;
                }
                delete_option($firstPassOption);
                return BCC_TRUST_MIGRATION_COMPLETE;
            }
        }

        return BCC_TRUST_MIGRATION_MORE;
    }
}
