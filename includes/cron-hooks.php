<?php
/**
 * Canonical bcc-trust cron hook list — single source of truth.
 *
 * Consumed by THREE places that previously each kept their own drifting
 * copy:
 *   - bcc-trust.php  → the `bcc_expected_cron_hooks` drift-detector
 *     contributor (uses `recurring`, adds `source`).
 *   - bcc_trust_deactivate()  → clears recurring + cleanup_only, then
 *     calls the two service unschedulers for the dynamic/prefixed hooks.
 *   - uninstall.php  → runs WITHOUT the autoloader, so this file MUST
 *     stay pure literals: no class references, no WP calls, no constants.
 *
 * The `recurring` map is the drift-tracked set (interval + description).
 * `cleanup_only` are fire-once / retired / legacy hooks that must still
 * be cleared on deactivate/uninstall but are NOT drift-tracked (a
 * "missing" fire-once hook means "no recent queue activity," not drift).
 *
 * Dynamic per-chain hooks (`bcc_chain_refresh_*`) are NOT listed here —
 * they are registered at runtime and cleared by ChainRefreshService on
 * deactivate, or by prefix sweep in uninstall.php.
 *
 * @return array{recurring: array<string, array{interval: string, description: string}>, cleanup_only: list<string>}
 */

return [
    'recurring' => [
        // Core domain
        'bcc_trust_daily_cleanup'               => ['interval' => 'daily',                        'description' => 'audit-log retention + daily housekeeping'],
        'bcc_trust_hourly_recalc'               => ['interval' => 'hourly',                       'description' => 'page-score recalculation sweep'],
        'bcc_trust_daily_ml_update'             => ['interval' => 'daily',                        'description' => 'fraud-detection ML refresh'],
        'bcc_trust_daily_graph_update'          => ['interval' => 'daily',                        'description' => 'trust-graph rank + vote/endorsement ring detection'],
        'bcc_trust_process_recalculations'      => ['interval' => 'bcc_five_minutes',             'description' => 'recalc queue worker'],
        'bcc_trust_daily_maintenance'           => ['interval' => 'daily',                        'description' => 'read-model sync safety net'],
        'bcc_trust_daily_contribution_recovery' => ['interval' => 'daily',                        'description' => 'trust recovery through contribution (caution/risky cohort)'],
        'bcc_trust_weekly_digest'               => ['interval' => 'bcc_weekly',                   'description' => 'weekly digest mailer'],
        // Recurring, not a legacy drain: CronService::scheduleAll() has always
        // scheduled this weekly. It was filed under cleanup_only, so the
        // drift detector never expected it — and when it silently went
        // missing, nothing noticed. Kept in step with CronService::ownedJobs()
        // by CronScheduleSelfHealTest.
        'bcc_trust_weekly_slow_ring_scan'       => ['interval' => 'bcc_weekly',                   'description' => 'slow endorsement-ring detection (scale hardening)'],
        'bcc_trust_deferred_rm_sync'            => ['interval' => 'bcc_thirty_seconds',           'description' => 'read-model deferred-rebuild for staleness recovery'],
        'bcc_trust_post_reach_dedupe_sweep'     => ['interval' => 'hourly',                       'description' => 'post-view dedupe: 36h age TTL + row-cap trim (F-324)'],
        'bcc_trust_divergence_state_sweep'      => ['interval' => 'daily',                        'description' => 'divergence-state classification + §J.7 notifications'],
        'bcc_trust_daily_attestation_decay'     => ['interval' => 'daily',                        'description' => 'attestation_bonus decay recompute sweep (Slice E)'],
        'bcc_attestor_reliability_sweep'        => ['interval' => 'daily',                        'description' => 'operator-reliability cache recompute (Slice 3)'],
        'bcc_trust_elite_eligibility_sweep'     => ['interval' => 'daily',                        'description' => '§J.12 elite-eligibility gate recompute (tenure crossings + dispute-window expiry)'],
        'bcc_trust_feed_hot_warm'               => ['interval' => 'bcc_one_minute',               'description' => 'anon /feed/hot first-page payload warm'],
        'bcc_trust_peepso_upkeep'               => ['interval' => 'bcc_five_minutes',             'description' => 'PeepSo upkeep BCC depends on: hashtags, expired mayfly rows, registration-avatar temp files'],
        'bcc_trust_peepso_ban_expiry'           => ['interval' => 'hourly',                       'description' => 'ends PeepSo bans whose end date is reached'],
        'bcc_trust_removal_request_watch'       => ['interval' => 'bcc_five_minutes',             'description' => 'rings when a removal request waits'],
        // Onchain domain
        'bcc_onchain_daily_refresh'             => ['interval' => 'daily',                        'description' => 'onchain holdings refresh sweep'],
        'bcc_onchain_retry_bonus'               => ['interval' => 'hourly',                       'description' => 'onchain bonus-application retry'],
        // ChainRefreshService::schedule_crons() schedules these three
        // unconditionally, with exactly these intervals; ChainRefreshServiceCronRegistryTest
        // keeps the two in step. They were missing here, so the drift detector
        // never expected them (a missing refresh job was invisible) and
        // uninstall.php, which only knows this list, left the events behind.
        // `bcc_refresh_collections` is the wallet-linked refresh only: the
        // chain-wide discovery sweep is retired (see cleanup_only below).
        'bcc_refresh_validators'                => ['interval' => 'hourly',                       'description' => 'validator enrichment refresh (ChainRefreshService)'],
        'bcc_index_validators'                  => ['interval' => 'every_4_hours',                'description' => 'validator index: active set per Cosmos chain (ChainRefreshService)'],
        'bcc_refresh_collections'               => ['interval' => 'every_4_hours',                'description' => 'wallet-linked collection refresh (ChainRefreshService)'],
        'bcc_gated_group_provision'             => ['interval' => 'daily',                        'description' => 'holder-group provisioning from the requested queue (PeepSo write surface)'],
        // ⚠ `bcc_hall_provision` was here until Halls became
        // administrator-created. It swept the active chain registry daily and
        // created a public open group for every chain that lacked one, so
        // adding a chain published a public space within ~24h with nobody
        // deciding it should exist. It is now in `cleanup_only` below; a Hall
        // is created one named chain at a time from ChainsPage.
        'bcc_gated_group_reconcile_sweep'       => ['interval' => 'twicedaily',                   'description' => 'holder-group reconcile sweep'],
        'bcc_gated_group_revoke_sweep'          => ['interval' => 'twicedaily',                   'description' => 'holder-group + delegator-community revoke re-verification sweeps'],
        'bcc_onchain_claim_reverify_sweep'      => ['interval' => 'bcc_weekly',                   'description' => 'F-14 weekly re-verify of verified validator/collection claims (report mode by default)'],
        'bcc_validator_page_owner_align_sweep'  => ['interval' => 'bcc_five_minutes',             'description' => 'validator page ownership align: bounded retry of pages still to align (PageOwnershipAligner::SWEEP_HOOK)'],
        'bcc_validator_step_up_purge'           => ['interval' => 'daily',                        'description' => 'validator staff step-ups: bounded purge of expired rows'],
        'bcc_validator_relationship_log_health' => ['interval' => 'daily',                        'description' => 'validator relationship log: verify the hash chain (read-only), warn on a missing anchor, alert admins on a break'],
        'bcc_nft_eth_indexer_tick'              => ['interval' => 'bcc_one_minute',               'description' => 'NFT EVM indexer per-chain tick'],
        'bcc_helius_dedupe_sweep'               => ['interval' => 'bcc_five_minutes',             'description' => 'Helius signature replay LRU eviction'],
        'bcc_helius_subscription_reconcile'     => ['interval' => 'twicedaily',                   'description' => 'Helius subscription address-list reconcile (covers dropped subscribe/unsubscribe)'],
        // ⚠ `bcc_nft_enrichment_tick` was here until PR 7.1. It is now in
        // `cleanup_only` below: a five-minute loop that selected every
        // active chain and called providers with no administrator-created
        // run cannot coexist with the operator-initiated discovery rule.
        // ⚠ `bcc_discovery_run_maintenance` was here from PR 7A until S6. It
        // is now in `cleanup_only` below. Leaving it in THIS list after
        // deleting its scheduler would report it permanently MISSING, because
        // this map is what populates the `bcc_expected_cron_hooks` drift
        // detector — the same trap PR 7A fell into from the other direction,
        // declaring a hook nothing scheduled.
        'bcc_watch_batch_sweep'                 => ['interval' => 'bcc_minute',                   'description' => 'WatchBatchAggregator sweep (WatchBatchAggregator::SWEEP_HOOK / ::SWEEP_INTERVAL)'],
        // Disputes domain
        'bcc_disputes_auto_resolve'             => ['interval' => 'daily',                        'description' => 'dispute auto-resolve sweep'],
        'bcc_disputes_reconcile_orphans'        => ['interval' => 'bcc_five_minutes',             'description' => 'dispute reconcile (covers cron + AS enqueue failures)'],
        // Rank domain (redesign Phase 1 data planes)
        'bcc_rank_daily_tier_snapshot'          => ['interval' => 'daily',                        'description' => 'rank tier-day snapshot (per-user daily trust-tier qualification rows)'],
        // Rank domain (redesign Phase 5 cutover)
        'bcc_rank_confirmation_sweep'           => ['interval' => 'bcc_five_minutes',             'description' => '24h Apprentice confirmation resolver (R1 predicate)'],
        'bcc_rank_daily_evaluate'               => ['interval' => 'daily',                        'description' => 'rank promotion/demotion evaluate over ranked members'],
        // Rank domain (redesign Phase 6 meaningful voting)
        'bcc_rank_poll_close_sweep'             => ['interval' => 'hourly',                       'description' => 'meaningful-vote poll close sweep (quorum/majority evaluation + day-90 inconclusive)'],
        // Rank domain (helping emitters) — weekly community-upkeep credit
        'bcc_rank_stewardship_sweep'            => ['interval' => 'bcc_weekly',                   'description' => 'weekly stewardship sweep — credits owners of active User-kind communities (helping + contribution)'],
    ],

    // Fire-once / retired / legacy hooks — cleared on deactivate/uninstall
    // but deliberately excluded from drift detection.
    'cleanup_only' => [
        // Fire-once bootstrap jobs.
        'bcc_trust_initial_user_sync',
        'bcc_trust_initial_read_model_sync',
        // F-618: the admin "Run now" background digest run. FIRE-ONCE, so it
        // belongs here and NOT in `recurring` — the drift detector would
        // otherwise report a one-shot as permanently MISSING. Carries no
        // args, so wp_clear_scheduled_hook() alone clears it.
        'bcc_trust_digest_run_now',
        // The mail for one feedback message. Fire-once, with the entry's number.
        'bcc_feedback_mail',
        // The confirmation of one removal request. Fire-once, with the row's id.
        'bcc_removal_request_mail',
        // F-13: same-day continuations of a budget-cut daily rank sweep
        // (RankScheduler). Fire-once; cleared here so a deactivate between
        // a sweep and its continuation leaves nothing queued.
        'bcc_rank_daily_evaluate_continue',
        // F-278: per-member re-check after a holding is lost. It carries
        // [user_id, group_id] args, so deactivate/uninstall ALSO call
        // wp_unschedule_hook() for it (wp_clear_scheduled_hook() without
        // args leaves events that have args).
        'bcc_gated_group_member_recheck',
        // The clean-up after a member removed a wallet (WalletRemovalCleanup).
        // Fire-once, scheduled WITH args.
        'bcc_wallet_removal_cleanup',
        // Its check of one member in one community (WalletRemovalCommunityCheck).
        'bcc_wallet_removal_community_check',
        // F-14: same-tick continuation of a budget-cut claim re-verify sweep.
        'bcc_onchain_claim_reverify_continue',
        // Validator relationships: the one-off align of one page a minute
        // after an owner change. Scheduled WITH args (page id).
        'bcc_validator_page_owner_align',
        'bcc_rank_daily_tier_snapshot_continue',
        // F-307: the deferred author bell for an announcement takedown or
        // restore. Fire-once, scheduled WITH args (notice id, action), so it
        // is cleared with wp_unschedule_hook (see the deactivate/uninstall
        // loops); wp_clear_scheduled_hook() would miss arg-carrying events.
        'bcc_announcement_moderation_notice',
        // Retired automatic NFT collection discovery. These five ran
        // unattended chain-wide sweeps: `bcc_index_collections` walked
        // every active EVM/Solana/Cosmos chain for "top collections", and
        // the four `bcc_cosmwasm_*` hooks walked every opted-in Cosmos
        // chain for CW-721 code families. Chain-wide discovery is now
        // operator-initiated, one named chain at a time, so none of them
        // has a handler any more.
        //
        // They are listed here — not merely deleted from `recurring` —
        // because installs that ran an earlier build still carry these
        // events in `wp_options.cron`. Removing the registration does not
        // remove the event; a scheduled hook with no handler simply fires
        // into nothing on every cron run, forever. Deactivation clears
        // them from here, and
        // includes/database/unschedule-automatic-nft-discovery.php clears
        // them on installs that are never deactivated.
        'bcc_index_collections',
        'bcc_cosmwasm_backfill_tick',
        'bcc_cosmwasm_daily_discovery',
        'bcc_cosmwasm_weekly_retry',
        'bcc_cosmwasm_metadata_refresh',
        // PR 7.1 (2026-09-03). Retired for the SAME reason as the five
        // above, found by the audit that cleared them: it ran every five
        // minutes, iterated every active chain and called that chain's
        // metadata provider, with no capability gate, no per-chain opt-in
        // and no discovery-run row. It was dormant only because no row had
        // a NULL `collection_name` — a condition the first successful scan
        // would have ended.
        'bcc_nft_enrichment_tick',
        // Retired when Halls became administrator-created. Same shape of
        // problem as the discovery hooks above: it enumerated every active
        // chain on a timer and created a PUBLIC group per chain, so the act
        // of registering a chain — not any decision to open a space —
        // published one. Creation is now explicit and per-chain
        // (ChainsPage::ACTION_HALL_CREATE), gated on manage_options, a
        // per-chain nonce and POST.
        //
        // Listed here rather than merely deleted from `recurring` because
        // installs that ran an earlier build still carry the event in
        // `wp_options.cron`, and removing the registration does not remove
        // the event. Deactivation clears it from here;
        // includes/database/unschedule-hall-provision.php clears it on
        // installs that are never deactivated.
        'bcc_hall_provision',
        // S6 — the discovery-run ledger maintenance sweep, every five minutes
        // from PR 7A until the scanner retirement. MAINTENANCE, never
        // discovery: it re-dispatched runs an administrator had already
        // requested, recovered expired leases and pruned terminal history,
        // with no chain-selection logic of its own.
        //
        // Retired because the surface that CREATED those runs is gone (S4),
        // so there is nothing left to re-dispatch, and because the sweep had
        // in any case been a no-op since the freeze — tick() returns its zero
        // counts before triaging anything.
        //
        // ⚠ Retention goes with it. `DiscoveryRunRepository::pruneTerminal()`
        // has exactly one production caller, this sweep, so terminal run
        // history is no longer pruned. That is deliberate: the rows are kept
        // for the table-drop stage rather than deleted while the surface is
        // being withdrawn.
        //
        // ⚠ NOT the executor. `bcc_discovery_run_execute` is a one-shot async
        // hook, has never been in either list here, and keeps its binding
        // while a queued action can still exist.
        //
        // Listed here rather than merely deleted from `recurring` because
        // installs that ran an earlier build still carry the event in
        // `wp_options.cron`. Deactivation and uninstall clear it from this
        // list; includes/database/unschedule-discovery-maintenance.php clears
        // it on installs that are never deactivated.
        'bcc_discovery_run_maintenance',
        // Scale-hardening / legacy drains still worth clearing on long-lived installs.
        'bcc_pull_batch_sweep',
        // Retired hooks (kept for uninstall hygiene on installs that scheduled them pre-retirement).
        // bcc_trust_daily_vesting retired 2026-07-31 (Rank Phase 2, audit #10):
        // the graduation recompute erased velocity-capped vested_weight values.
        'bcc_trust_daily_vesting',
        'bcc_trust_hourly_graph_update',
        'bcc_trust_hourly_ring_detection',
        'bcc_trust_hourly_risk_refresh',
        'bcc_trust_backfill_edges',
        'bcc_trust_archive_activity_event',
    ],
];
