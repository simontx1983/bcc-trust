<?php
/**
 * Pending-data-migration runner.
 *
 * WHY THIS EXISTS
 * ---------------
 * The two one-shot data backfills — canonical-handle assignment and the
 * wallet placeholder-email rewrite — were only ever invoked from
 * `bcc_trust_create_tables()`, which the bootstrap fires *only when
 * `BCC_TRUST_SCHEMA_VERSION` changes* (an md5 of the `schema-*.php` files).
 * A pull request that adds a backfill but touches no schema file therefore
 * leaves it DORMANT: the version hash is unchanged, the schema gate
 * early-returns, and the migration never runs on a files-only deploy. That
 * is exactly what happened to the wallet backfill — it shipped in the merge
 * but never executed, because nothing bumped the schema hash.
 *
 * This runner decouples data migrations from the schema-version gate. It
 * runs from the ordinary `plugins_loaded` hook on every request, but is a
 * negligible-cost no-op once its work is done (a single autoloaded option
 * read short-circuits the whole thing).
 *
 * GUARANTEES
 * ----------
 *  - Runs independently of BCC_TRUST_SCHEMA_VERSION (files-only deploy is enough).
 *  - Explicit, deterministic order (the registry array order).
 *  - Each migration has its own durable completion option; completions are
 *    independent — one migration failing never marks another complete.
 *  - A migration is marked complete ONLY when it reports every eligible row
 *    processed successfully. A batch-cap hit with rows still remaining
 *    (MORE) resumes on the next request; any failure (INCOMPLETE) leaves it
 *    retryable after a one-hour backoff (F-151), never on every request.
 *  - A crash-safe, session-scoped advisory lock per migration
 *    ({@see \BCC\Core\DB\AdvisoryLock}, GET_LOCK) stops two concurrent
 *    requests from processing the same migration. MySQL releases the lock
 *    automatically if the worker dies, so a crash cannot wedge it forever.
 *  - Work is bounded per request by each migration's own deterministic
 *    batching; progress is persisted (rewritten rows / assigned meta), so a
 *    partial run resumes on the next request.
 *
 * SCHEMA-PATH COMPATIBILITY
 * -------------------------
 * `bcc_trust_create_tables()` also routes through this same runner (see
 * tables.php), so the schema-install path and the runtime path share one
 * idempotent implementation and one lock — they cannot race or double-mark.
 *
 * UPGRADE FROM THE DORMANT IMPLEMENTATION
 * ---------------------------------------
 * On the first request after this ships, the runner sees each migration's
 * completion option and acts: the wallet backfill (option unset, never ran)
 * executes and completes; the canonical-handle backfill (option already set
 * on most environments from a past schema deploy) is a no-op. Completion
 * option NAMES are unchanged, so already-completed migrations stay completed.
 *
 * @package BCC_Trust
 * @subpackage Database
 * @since 2026-07-24 (dormant-backfill remediation)
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A migration reports one of these from its callback.
 *
 *  - COMPLETE   — every eligible row done; the done-option is stamped.
 *  - MORE       — the per-request batch cap was hit and rows remain. NOT a
 *                 failure: progress is persisted and the next request
 *                 resumes, with no backoff.
 *  - WAITING    — blocked on a deliberate OPERATOR action (e.g. the
 *                 scanner-schema drop's arming option). NOT a failure: no
 *                 runner backoff and no runner error log, so arming takes
 *                 effect on the very next request. The migration owns its
 *                 own throttling while it waits.
 *  - INCOMPLETE — anything else that is not done: a failed statement, an
 *                 unreadable probe, a missing dependency.
 *                 F-151: the runner backs the migration off for an hour
 *                 (bcc_trust_migration_step_failed), so a migration that
 *                 fails PERMANENTLY is retried hourly, not on every request.
 *                 An unknown return value is treated the same way.
 */
if (!defined('BCC_TRUST_MIGRATION_COMPLETE')) {
    define('BCC_TRUST_MIGRATION_COMPLETE', 'complete');
}
if (!defined('BCC_TRUST_MIGRATION_INCOMPLETE')) {
    define('BCC_TRUST_MIGRATION_INCOMPLETE', 'incomplete');
}
if (!defined('BCC_TRUST_MIGRATION_MORE')) {
    define('BCC_TRUST_MIGRATION_MORE', 'more');
}
if (!defined('BCC_TRUST_MIGRATION_WAITING')) {
    define('BCC_TRUST_MIGRATION_WAITING', 'waiting');
}

if (!function_exists('bcc_trust_migration_backoff_active')) {
    /**
     * Retry backoff for the standalone `init`-hooked migrations (F-150).
     *
     * Those migrations stamp a done-option of their own instead of going
     * through the runner, and they used to stamp it even when a statement
     * had failed — so a failed FK drop, DROP or ALTER was never retried.
     * They now leave the option unstamped on failure. This backoff keeps a
     * statement that fails PERMANENTLY from being re-run (and re-logged) on
     * every request: one attempt per hour per migration.
     */
    function bcc_trust_migration_backoff_active(string $migrationId): bool
    {
        return (bool) get_transient('bcc_trust_migration_backoff_' . $migrationId);
    }

    /**
     * Record a failed migration step: log the server error and start the
     * one-hour retry backoff. The caller then returns WITHOUT stamping its
     * done-option, so the next attempt re-runs the whole idempotent body.
     */
    function bcc_trust_migration_step_failed(string $migrationId, string $step): void
    {
        global $wpdb;
        set_transient('bcc_trust_migration_backoff_' . $migrationId, 1, HOUR_IN_SECONDS);
        if (class_exists('\\BCC\\Core\\Log\\Logger')) {
            \BCC\Core\Log\Logger::error('[bcc-trust] migration step failed; not marking done, retrying in 1h', [
                'migration' => $migrationId,
                'step'      => $step,
                'db_error'  => $wpdb->last_error,
            ]);
        }
    }

    /**
     * Run a single-value SELECT and return its value ONLY when the result can
     * be trusted (#69 runProbe shape; #418 review L1). Returns [false, null]
     * on any failure.
     *
     * last_error alone is not an exhaustive failure signal: wpdb::query() can
     * return false WITHOUT setting it (the `! $this->ready` guard after a
     * failed reconnect, or a `query` filter emptying the SQL), and get_var()
     * discards query()'s return — so on those paths get_var() would read the
     * PREVIOUS statement's last_result (e.g. the table name a SHOW TABLES
     * just returned) and (int) it to a plausible 0, which reads a populated
     * retired table as "empty". Run the statement through query(), check
     * BOTH the return and last_error, then read the value with get_var(null).
     *
     * @return array{0: bool, 1: string|null}
     */
    function bcc_trust_migration_probe(string $sql): array
    {
        global $wpdb;
        $wpdb->last_error = '';
        $ok = $wpdb->query($sql);
        if ($ok === false || (string) $wpdb->last_error !== '') {
            return [false, null];
        }
        $value = $wpdb->get_var(null);
        return [true, $value === null ? null : (string) $value];
    }

    /**
     * Refuse to destroy data (F-149): start the retry backoff and log WHAT
     * was spared, so an operator can decide. Distinct from a failed step —
     * nothing errored; the migration declined to delete rows.
     *
     * @param array<string, mixed> $context
     */
    function bcc_trust_migration_refuse_destructive(string $migrationId, string $reason, array $context): void
    {
        set_transient('bcc_trust_migration_backoff_' . $migrationId, 1, HOUR_IN_SECONDS);
        if (class_exists('\\BCC\\Core\\Log\\Logger')) {
            \BCC\Core\Log\Logger::error('[bcc-trust] migration refused to destroy data; not marking done, re-checking in 1h', [
                'migration' => $migrationId,
                'reason'    => $reason,
            ] + $context);
        }
    }

    /**
     * Drop a RETIRED table only when it is empty (F-149).
     *
     * The resurrection-proof drops re-probe hourly and remove any retired
     * table that reappears. A table that reappears WITH ROWS is not drift to
     * be silently cleaned: it is what a tarball rollback to older code
     * produces, and rolling forward again must not delete that data. So:
     *
     *   'absent'  — the table is not there; nothing to do.
     *   'dropped' — it was there and empty; it is gone now.
     *   'refused' — it holds rows; left in place, logged with the count,
     *               backoff started. The caller must not stamp done.
     *   'failed'  — a probe, the count or the DROP errored; backoff
     *               started. The caller must not stamp done.
     *
     * @return 'absent'|'dropped'|'refused'|'failed'
     */
    function bcc_trust_drop_retired_table_if_empty(string $table, string $migrationId): string
    {
        global $wpdb;

        [$ok, $exists] = bcc_trust_migration_probe($wpdb->prepare('SHOW TABLES LIKE %s', $table));
        if (!$ok) {
            bcc_trust_migration_step_failed($migrationId, "probe {$table}");
            return 'failed';
        }
        if ($exists !== $table) {
            return 'absent';
        }

        // Table name is $wpdb->prefix + a hard-coded suffix — no user input.
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        [$ok, $rows] = bcc_trust_migration_probe("SELECT COUNT(*) FROM `{$table}`");
        if (!$ok || $rows === null) {
            bcc_trust_migration_step_failed($migrationId, "count {$table}");
            return 'failed';
        }
        if ((int) $rows > 0) {
            bcc_trust_migration_refuse_destructive($migrationId, 'retired table reappeared with rows', [
                'table' => $table,
                'rows'  => (int) $rows,
            ]);
            return 'refused';
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if ($wpdb->query("DROP TABLE IF EXISTS `{$table}`") === false) {
            bcc_trust_migration_step_failed($migrationId, "drop {$table}");
            return 'failed';
        }
        return 'dropped';
    }
}

if (!function_exists('bcc_trust_pending_migrations')) {

    /**
     * The migration registry, in explicit execution order.
     *
     * Each entry:
     *   - id          — stable, version-carrying identifier. Bump the `_vN`
     *                   suffix to force a re-evaluation (it changes the
     *                   fast-path signature); a genuinely re-runnable
     *                   migration would also point at a fresh done_option.
     *   - done_option — durable wp_options key marking completion. NAMES ARE
     *                   PRESERVED from the original backfills for upgrade
     *                   compatibility.
     *   - callback    — a callable returning BCC_TRUST_MIGRATION_COMPLETE
     *                   when every eligible row is processed, or
     *                   BCC_TRUST_MIGRATION_INCOMPLETE otherwise.
     *
     * Order: canonical-handles first (matches the historical
     * create_tables() order), wallet placeholder-emails second. They are
     * independent, but the order is fixed and deterministic.
     *
     * @return list<array{id: string, done_option: string, callback: callable}>
     */
    function bcc_trust_pending_migrations(): array
    {
        return [
            [
                // v2 re-arms the backfill once: v1 completed long ago and
                // never saw accounts created outside BCC signup since then
                // (wp-admin, WP-CLI). The derivation no longer uses
                // user_login. New accounts are covered at creation by the
                // user_register hook in Plugin.php.
                'id'          => 'canonical_handles_v2',
                'done_option' => 'bcc_trust_canonical_handles_backfilled_v2',
                'callback'    => 'bcc_trust_backfill_canonical_handles',
            ],
            [
                'id'          => 'wallet_placeholder_emails_v1',
                'done_option' => 'bcc_trust_wallet_placeholder_emails_backfilled',
                'callback'    => 'bcc_trust_backfill_wallet_placeholder_emails',
            ],
            [
                'id'          => 'elite_eligibility_backfill_v1',
                'done_option' => 'bcc_trust_elite_eligibility_backfilled',
                'callback'    => 'bcc_trust_backfill_elite_eligibility',
            ],
            [
                'id'          => 'watch_tier_vocabulary_v1',
                'done_option' => 'bcc_trust_watch_tier_vocabulary_migrated',
                'callback'    => 'bcc_trust_backfill_watch_tier_vocabulary',
            ],
            [
                'id'          => 'cleanup_last_login_usermeta_v1',
                'done_option' => 'bcc_trust_last_login_usermeta_cleaned',
                'callback'    => 'bcc_trust_cleanup_last_login_usermeta',
            ],
            [
                'id'          => 'cleanup_feature_override_usermeta_v1',
                'done_option' => 'bcc_trust_feature_override_usermeta_cleaned',
                'callback'    => 'bcc_trust_cleanup_feature_override_usermeta',
            ],
            [
                'id'          => 'cleanup_last_seen_rank_usermeta_v1',
                'done_option' => 'bcc_trust_last_seen_rank_usermeta_cleaned',
                'callback'    => 'bcc_trust_cleanup_last_seen_rank_usermeta',
            ],
            [
                'id'          => 'cleanup_dispute_panel_v1',
                'done_option' => 'bcc_trust_dispute_panel_cleaned',
                'callback'    => 'bcc_trust_cleanup_dispute_panel',
            ],
            // Stamps every reporter-result email that already carries a claim
            // as settled (resolved_emailed_at), so the new settled-marker
            // logic does not re-mail past reporters. done_option MUST equal
            // DisputeRepository::EMAILED_MARKER_DONE_OPTION: the scheduler
            // holds the stuck-claim reset and the pending sweep until it is
            // set. A unit test pins the two together.
            [
                'id'          => 'dispute_emailed_marker_v1',
                'done_option' => 'bcc_trust_dispute_emailed_marker_backfilled',
                'callback'    => 'bcc_trust_backfill_dispute_emailed_marker',
            ],
            [
                'id'          => 'cleanup_dispute_participations_v1',
                'done_option' => 'bcc_trust_dispute_participations_cleaned',
                'callback'    => 'bcc_trust_cleanup_dispute_participations',
            ],
            [
                'id'          => 'purge_edge_cache_rest_exclusion_v1',
                'done_option' => 'bcc_trust_edge_cache_rest_exclusion_purged',
                'callback'    => 'bcc_trust_purge_edge_cache_for_rest_exclusion',
            ],
            [
                'id'          => 'display_name_placeholders_v2',
                'done_option' => 'bcc_trust_display_name_placeholders_backfilled_v2',
                'callback'    => 'bcc_trust_backfill_display_name_placeholders',
            ],
            [
                'id'          => 'flush_object_cache_display_names_v1',
                'done_option' => 'bcc_trust_display_name_object_cache_flushed',
                'callback'    => 'bcc_trust_flush_object_cache_for_display_names',
            ],
            [
                'id'          => 'repair_orphaned_cosmos_gates_v1',
                'done_option' => 'bcc_trust_orphaned_cosmos_gates_repaired',
                'callback'    => 'bcc_trust_repair_orphaned_cosmos_gates',
            ],
            // Retires the pre-2026-08 CW-721 discovery scan state (the
            // per-chain option cursor + the 7-day code-ID transient).
            // Superseded by wp_bcc_chain_checkpoints.cw_* and the two
            // cosmwasm tables; leaving them would be a second, stale
            // cursor store beside the new one.
            [
                'id'          => 'cleanup_cw721_scan_options_v1',
                'done_option' => 'bcc_trust_cw721_scan_options_cleaned',
                'callback'    => 'bcc_trust_cleanup_cw721_scan_options',
            ],
            // Clears the five retired automatic NFT discovery schedules from
            // wp_options.cron. Deleting the wp_schedule_event() calls stops
            // new installs from creating them; installs that already have
            // them keep firing a handler-less hook forever unless the event
            // itself is removed. Fail-closed: COMPLETE only once
            // wp_next_scheduled() proves all five are gone.
            [
                'id'          => 'unschedule_automatic_nft_discovery_v1',
                'done_option' => 'bcc_trust_automatic_nft_discovery_unscheduled',
                'callback'    => 'bcc_trust_unschedule_automatic_nft_discovery',
            ],
            // PR 7.1 adds `bcc_nft_enrichment_tick` to
            // bcc_trust_retired_discovery_hooks().
            //
            // ⚠ A SECOND ENTRY IS REQUIRED, NOT OPTIONAL. v1's done_option
            // is already set on every install that ran it — measured
            // 2026-09-03 on staging AND production — and this runner skips
            // any migration whose done_option exists. Extending the hook
            // list WITHOUT a fresh done_option would clear the new hook on
            // new installs only, and leave the live five-minute event
            // running forever on exactly the installs that have it. The
            // header of this file says as much: "a new migration would also
            // point at a fresh done_option".
            //
            // Same callback on purpose. It clears every hook in the shared
            // list and proves the postcondition for all six, so re-running
            // it is both the correct action and a no-op for the five that
            // are already gone.
            [
                'id'          => 'unschedule_automatic_nft_discovery_v2',
                'done_option' => 'bcc_trust_nft_enrichment_tick_unscheduled',
                'callback'    => 'bcc_trust_unschedule_automatic_nft_discovery',
            ],
            // Clears the retired `bcc_hall_provision` schedule. Its own
            // done_option and its own callback: the hook list is unrelated to
            // the discovery hooks, so folding it into
            // bcc_trust_retired_discovery_hooks() would have coupled two
            // retirements that share nothing but a mechanism — and would have
            // needed a v3 done_option anyway, since v1/v2 are already set on
            // every install that ran them. Fail-closed: COMPLETE only once
            // wp_next_scheduled() proves the event is gone.
            [
                'id'          => 'unschedule_hall_provision_v1',
                'done_option' => 'bcc_trust_hall_provision_unscheduled',
                'callback'    => 'bcc_trust_unschedule_hall_provision',
            ],
            // S6 — clears the retired `bcc_discovery_run_maintenance`
            // schedule. Its OWN done_option and its OWN callback, for the
            // same reason the Hall entry has them: the hook list is unrelated
            // to the discovery hooks above, and folding it into either
            // existing unschedule migration would be a silent no-op because
            // both have already completed on every install, so the runner
            // short-circuits before reaching the new hook.
            //
            // ⚠ Clears ONE hook and no data. The executor hook
            // (`bcc_discovery_run_execute`) is deliberately left scheduled
            // and bound. Fail-closed: COMPLETE only once wp_next_scheduled()
            // proves the event is gone.
            [
                'id'          => 'unschedule_discovery_maintenance_v1',
                'done_option' => 'bcc_trust_discovery_maintenance_unscheduled',
                'callback'    => 'bcc_trust_unschedule_discovery_maintenance',
            ],
            // ⚠⚠⚠ S9b — THE ONE DESTRUCTIVE MIGRATION IN THE SCANNER
            // RETIREMENT. It drops three tables and eight columns holding
            // real rows; everything before it was a pure code revert.
            //
            // `add_discovery_run_chunks_used_v1` USED TO BE REGISTERED HERE
            // and was removed in the same change. It added
            // `bcc_discovery_runs.chunks_used` — a column on a table this
            // migration drops — so leaving it registered would have had the
            // runner re-create nothing useful and, worse, kept a migration
            // pointing at a table that no longer exists. Its done_option
            // (`bcc_trust_discovery_run_chunks_used_added`) is left in
            // wp_options deliberately: it is a completion marker, not state,
            // and deleting it would make a re-registered migration re-run.
            //
            // Fail-closed in both directions: any DB error or unreadable
            // probe returns INCOMPLETE so the runner retries without
            // stamping, and COMPLETE is returned only after every
            // postcondition is RE-PROBED — including that the retained
            // columns on the two surviving parent tables are still there.
            //
            // ⚠ A FRESH, VERIFIED BACKUP IS REQUIRED IMMEDIATELY BEFORE THIS
            // RUNS (scripts/scanner-schema-backup.php). How to restore it:
            // docs/scanner-schema-drop-runbook.md.
            [
                'id'          => 'drop_scanner_schema_v1',
                'done_option' => 'bcc_trust_scanner_schema_dropped',
                'callback'    => 'bcc_trust_drop_scanner_schema',
            ],
            // Public handles that equal the member's login get a new
            // handle; the old one is kept as a retired handle so old
            // /u/ links still resolve. See rotate-login-handles.php.
            // Runs BEFORE display_name_placeholders_v3, so that one
            // rewrites login-equal display names to the NEW handle.
            [
                'id'          => 'rotate_login_handles_v1',
                'done_option' => 'bcc_trust_login_handles_rotated',
                'callback'    => 'bcc_trust_rotate_login_handles',
            ],
            // v3 of the display-name hygiene backfill: v2's predicate
            // plus display_name = user_login for any login.
            [
                'id'          => 'display_name_placeholders_v3',
                'done_option' => 'bcc_trust_display_name_placeholders_backfilled_v3',
                'callback'    => 'bcc_trust_backfill_display_name_placeholders',
            ],
            // F-280: members who renamed before a rename retired the old
            // handle get their ORIGINAL handle (from the u_<handle> login)
            // recorded as retired, so its old /u/ links resolve again and
            // nobody else can take it. See retire-renamed-original-handles.php.
            [
                'id'          => 'retire_renamed_original_handles_v1',
                'done_option' => 'bcc_trust_renamed_original_handles_retired',
                'callback'    => 'bcc_trust_retire_renamed_original_handles',
            ],
            // F-257: hide_from_search becomes the one hidden-from-search
            // flag; every discovery opt-out that is ON is copied into it.
            // Search honours the legacy key too until this is stamped done.
            // See fold-discovery-optout.php.
            [
                'id'          => 'fold_discovery_optout_v1',
                'done_option' => \BCC\Trust\Core\Support\PrivacySettings::FOLD_DONE_OPTION,
                'callback'    => 'bcc_trust_fold_discovery_optout',
            ],
            // F-294: addresses wallet sign-ups typed but never verified move
            // out of user_email into the pending sign-up address, so they
            // stop reserving the address against its real owner. See
            // release-wallet-signup-unverified-emails.php.
            [
                'id'          => 'release_wallet_signup_unverified_emails_v1',
                'done_option' => 'bcc_trust_wallet_signup_unverified_emails_released',
                'callback'    => 'bcc_trust_release_wallet_signup_unverified_emails',
            ],
            // THORChain's and Polkadot's chain rows still on a retired seeded
            // endpoint (one that no longer serves their validator list) move
            // to the live default, so their validator index runs again. A
            // customised row is never touched. Separate entries, so one
            // chain's outage cannot hold the other back. See
            // repoint-validator-feed-endpoints.php.
            [
                'id'          => 'repoint_thorchain_endpoint_v1',
                'done_option' => 'bcc_trust_thorchain_endpoint_repointed_v1',
                'callback'    => 'bcc_trust_repoint_thorchain_endpoint',
            ],
            [
                'id'          => 'repoint_polkadot_endpoint_v1',
                'done_option' => 'bcc_trust_polkadot_endpoint_repointed_v1',
                'callback'    => 'bcc_trust_repoint_polkadot_endpoint',
            ],
            // NEAR's row still on the deprecated seeded address moves the same
            // way (`rpc_url`).
            [
                'id'          => 'repoint_near_endpoint_v1',
                'done_option' => 'bcc_trust_near_endpoint_repointed_v1',
                'callback'    => 'bcc_trust_repoint_near_endpoint',
            ],
            // Replaces the seeded Hall descriptions, and Polygon's MATIC token,
            // only where the stored value is still the old seeded one.
            [
                'id'          => 'hall_identity_2026_12_v1',
                'done_option' => 'bcc_trust_hall_identity_2026_12_refreshed',
                'callback'    => 'bcc_trust_refresh_chain_identity',
            ],
            // Juno's text once more, for an install that already ran the step
            // above: only where the stored text is still the one it wrote.
            [
                'id'          => 'juno_description_2026_12_v1',
                'done_option' => 'bcc_trust_juno_description_2026_12_refreshed',
                'callback'    => 'bcc_trust_refresh_juno_description',
            ],
            // Cached wp_users rows may carry PeepSo's computed name instead
            // of the stored one. Drops those entries only, once. See
            // flush-object-cache-display-names.php.
            [
                'id'          => 'forget_cached_member_rows_v1',
                'done_option' => 'bcc_trust_cached_member_rows_forgotten_v1',
                'callback'    => 'bcc_trust_forget_cached_member_rows',
            ],
            // Address changes from before the table of former addresses. See
            // copy-former-addresses.php.
            [
                'id'          => 'copy_former_addresses_v1',
                'done_option' => 'bcc_onchain_former_addresses_copied_v1',
                'callback'    => 'bcc_onchain_copy_former_addresses',
            ],
        ];
    }

    /**
     * Run every pending migration in order. Cheap no-op once all are done.
     *
     * Signature is `mixed` on purpose: this is a `plugins_loaded` callback,
     * and WordPress invokes hook callbacks with the action's first argument
     * (an empty string for plugins_loaded). Anything that is not an
     * explicitly-injected registry array is ignored and the real registry is
     * used — so the hook call and the test-injection call both work, and a
     * mis-registered accepted_args cannot fatal.
     *
     * @param mixed $migrations Test-only registry override
     *        (list<array{id: string, done_option: string, callback: callable}>);
     *        any non-array (incl. WP's hook argument) falls back to the registry.
     */
    function bcc_trust_run_pending_migrations($migrations = null): void
    {
        /** @var list<array{id: string, done_option: string, callback: callable}> $migrations */
        $migrations = is_array($migrations) ? $migrations : bcc_trust_pending_migrations();

        // Fast path: one autoloaded read. When every registered migration is
        // complete AND the registry is unchanged, short-circuit entirely.
        // The signature includes the ids, so adding a migration invalidates
        // the marker and forces a re-evaluation.
        $signature = bcc_trust_migrations_signature($migrations);
        if (get_option('bcc_trust_migrations_all_done_signature') === $signature) {
            return;
        }

        $allDone = true;
        foreach ($migrations as $migration) {
            bcc_trust_execute_migration($migration);
            if (!get_option($migration['done_option'])) {
                $allDone = false;
            }
        }

        if ($allDone) {
            // Autoloaded so the next request's fast-path read is free even
            // when the individual completion options are autoload=no (as the
            // pre-existing ones were).
            update_option('bcc_trust_migrations_all_done_signature', $signature, true);
        }
    }

    /**
     * Execute a single migration: guard → lock → run → complete-on-success.
     *
     * @param array{id: string, done_option: string, callback: callable} $migration
     */
    function bcc_trust_execute_migration(array $migration): void
    {
        $doneOption = (string) $migration['done_option'];

        // 1. Already complete → nothing to do.
        if (get_option($doneOption)) {
            return;
        }

        // 2. Migration code not loaded (defensive) → skip, stay retryable.
        if (!is_callable($migration['callback'])) {
            return;
        }

        // 2b. F-151: a migration that reported a failure (INCOMPLETE) within
        //     the last hour is skipped. Checked before the lock so a backed-off
        //     migration costs one transient read per request, nothing more.
        $migrationId = (string) $migration['id'];
        if (bcc_trust_migration_backoff_active($migrationId)) {
            return;
        }

        // 3. Crash-safe, session-scoped, non-blocking lock. If another
        //    request holds it, that request is processing this migration —
        //    skip this pass rather than double-process.
        $lockKey = 'bcc_trust_mig_' . (string) $migration['id'];
        if (!bcc_trust_migration_lock_acquire($lockKey)) {
            return;
        }

        try {
            // 4. Re-check under the lock: a peer may have completed it between
            //    step 1 and acquiring the lock.
            if (get_option($doneOption)) {
                return;
            }

            // 5. Run one bounded batch. The migration persists its own
            //    progress, so an INCOMPLETE result resumes next request.
            $status = (string) call_user_func($migration['callback']);

            // 6. Mark complete ONLY on a fully-successful drain. Autoload=yes
            //    keeps future no-op checks free.
            if ($status === BCC_TRUST_MIGRATION_COMPLETE) {
                update_option($doneOption, time(), true);
            } elseif ($status !== BCC_TRUST_MIGRATION_MORE && $status !== BCC_TRUST_MIGRATION_WAITING) {
                // 7. F-151: not done and not mere batch progress — back off
                //    for an hour instead of re-running on every request.
                bcc_trust_migration_step_failed($migrationId, 'returned ' . $status);
            }
        } finally {
            // Always release — including on a thrown error — so a caught
            // failure never wedges the lock for the rest of the request.
            bcc_trust_migration_lock_release($lockKey);
        }
    }

    /**
     * Deterministic fingerprint of the registry (its ids). Used only for the
     * autoloaded all-done fast-path marker.
     *
     * @param list<array{id: string, done_option: string, callback: callable}> $migrations
     */
    function bcc_trust_migrations_signature(array $migrations): string
    {
        $ids = array_map(
            static fn(array $m): string => (string) $m['id'],
            $migrations
        );
        sort($ids);
        return substr(md5(implode('|', $ids)), 0, 12);
    }

    /**
     * Acquire the per-migration advisory lock.
     *
     * Reuses {@see \BCC\Core\DB\AdvisoryLock} (MySQL GET_LOCK) — the same
     * crash-safe primitive the cron dedup and schema-migration guards use.
     * Session-scoped: MySQL frees it automatically if the PHP worker dies,
     * so a crash mid-migration cannot block execution permanently. Falls
     * back to "not acquired" (skip) if the lock class is unavailable, which
     * keeps the migration retryable rather than running unguarded.
     */
    function bcc_trust_migration_lock_acquire(string $key): bool
    {
        if (!class_exists('\\BCC\\Core\\DB\\AdvisoryLock')) {
            return false;
        }
        return \BCC\Core\DB\AdvisoryLock::acquire($key, 0);
    }

    function bcc_trust_migration_lock_release(string $key): void
    {
        if (class_exists('\\BCC\\Core\\DB\\AdvisoryLock')) {
            \BCC\Core\DB\AdvisoryLock::release($key);
        }
    }
}
