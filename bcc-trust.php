<?php
/**
 * Plugin Name: Blue Collar Crypto – Trust
 * Description: Unified reputation, dispute, and on-chain signal plugin. Merges bcc-trust-engine, bcc-disputes, and bcc-onchain-signals into a single bounded-context codebase.
 * Version: 1.2.34
 * Author: Blue Collar Labs LLC
 * Text Domain: bcc-trust
 * Domain Path: /languages
 * Requires at least: 5.8
 * Requires PHP: 8.2
 * GitHub Plugin URI: https://github.com/simontx1983/bcc-trust
 * Primary Branch: main
 */

if (!defined('ABSPATH')) {
    exit;
}

/*
|--------------------------------------------------------------------------
| CONSTANTS
|--------------------------------------------------------------------------
*/

define('BCC_TRUST_VERSION', '1.2.34');
define('BCC_TRUST_PATH', plugin_dir_path(__FILE__));
define('BCC_TRUST_URL', plugin_dir_url(__FILE__));
define('BCC_TRUST_FILE', __FILE__);

// Onchain signal-score caps (ageScore max=8, depthScore max=7,
// contractScore max=8*0.6=4.8 → total ~20). Total on-chain bonus per
// page is capped across all wallets and chains.
define('BCC_ONCHAIN_MAX_AGE_SCORE',       8);
define('BCC_ONCHAIN_MAX_DEPTH_SCORE',     7);
define('BCC_ONCHAIN_MAX_CONTRACT_SCORE',  4.8);
define('BCC_ONCHAIN_CACHE_HOURS',        24);
define('BCC_ONCHAIN_MAX_TOTAL_BONUS',    20);

// Disputes domain limits. (Panel size + TTL constants retired with the
// five-member panel — Rank Phase 6 Wave 3; the poll engine's config
// owns the dispute-vote windows now.)
define('BCC_DISPUTES_MAX_PER_PAGE',        3);      // max disputes per page per 30 days
define('BCC_DISPUTES_REPORTER_MAX_ACTIVE', 5);      // max active disputes per reporter
define('BCC_DISPUTES_MIN_REASON_LENGTH',   20);     // min chars for dispute reason
define('BCC_DISPUTES_MAX_REASON_LENGTH',   1000);   // max chars for dispute reason
define('BCC_DISPUTES_MIN_DETAIL_LENGTH',   10);     // min chars for admin-report detail
// Reconciliation retry ceiling. A failed adjudication is re-run by the
// reconcile cron up to this many times before the dispute is
// quarantined for manual operator attention.
if (!defined('BCC_DISPUTES_MAX_REOPEN_ATTEMPTS')) {
    define('BCC_DISPUTES_MAX_REOPEN_ATTEMPTS', 10);
}

/**
 * Schema version — derived from the content hash of every
 * includes/database/schema-*.php file. Any edit to a schema definition
 * automatically triggers dbDelta on the next request; since F-151a an
 * edit to comments or whitespace alone does not.
 *
 * Computed live on every request via md5_file() of each schema file.
 * Reads ~30 small files (<10KB each) from disk; warm OS-cache cost is
 * ~1ms total — negligible vs the cost of the alternative (an mtime+size
 * signature cache stored in `bcc_trust_schema_version_cache`), which
 * we ran in 2026-05 and which silently mis-fired during deploys where
 * mtime stayed stable (rsync --times, atomic symlink swap, fast file
 * replacement). The stale-signature path left `ChainRepository::COLUMNS`
 * referencing a column the migration hadn't yet added, poisoning the
 * chains cache with an ERROR_SENTINEL. Live-computation removes that
 * failure class entirely. Per-deploy md5 thrash is ~1ms; we keep it.
 */
// F-151a: the inputs are unchanged (every schema-*.php plus the two
// self-installing repositories, DisputeRepository and SignalRepository),
// but each is hashed with comments stripped and inter-token whitespace
// collapsed, so a comment-only edit no longer fires dbDelta everywhere.
// SQL lives in strings, which are hashed verbatim. See the file below.
require_once __DIR__ . '/includes/database/compute-schema-version.php';
define('BCC_TRUST_SCHEMA_VERSION', bcc_trust_compute_schema_version(__DIR__));

// Best-effort cleanup of the old version-cache option. Harmless to call
// when the option doesn't exist; eventually-removed once every site has
// upgraded past the 2026-05 PR-B deploy that retired the cache.
add_action('plugins_loaded', static function (): void {
    if (get_option('bcc_trust_schema_version_cache') !== false) {
        delete_option('bcc_trust_schema_version_cache');
    }
}, 4); // priority 4 — strictly before the schema migration at priority 5

/*
|--------------------------------------------------------------------------
| AUTOLOADER
|--------------------------------------------------------------------------
*/

if (!file_exists(__DIR__ . '/vendor/autoload.php')) {
    add_action('admin_notices', function () {
        echo '<div class="notice notice-error"><p><strong>BCC Trust:</strong> Run <code>composer install</code> in the plugin directory to generate the autoloader.</p></div>';
    });
    return;
}

require_once __DIR__ . '/vendor/autoload.php';

/*
|--------------------------------------------------------------------------
| DEPENDENCY CHECK — bcc-core must be active
|--------------------------------------------------------------------------
*/

if (!defined('BCC_CORE_VERSION')) {
    add_action('admin_notices', function () {
        echo '<div class="notice notice-error"><p>'
           . '<strong>BCC Trust:</strong> '
           . 'The <strong>BCC Core</strong> plugin must be activated first. '
           . 'Please activate BCC Core, then re-activate Trust.'
           . '</p></div>';
    });
    return;
}

/*
|--------------------------------------------------------------------------
| INERT-MODE GUARD — a usable BCC_ENCRYPTION_KEY required
|--------------------------------------------------------------------------
| Without this constant, every non-admin user receives 403 on trust,
| dispute, and onchain REST calls (NullTrustReadService::isSuspended()
| returns true across the board). Notices are aggressive and cron is
| cleared so scheduled events do not fire into the void.
|
| S2: a key that is defined but unusable (under 32 bytes once trimmed,
| which includes the documented placeholders; SessionKeys) is treated
| exactly like a missing one. The value is never printed or logged.
*/

if (!\BCC\Trust\Core\Security\SessionKeys::encryptionKeyIsUsable()) {
    add_action('admin_notices', function () {
        echo '<div class="notice notice-error" style="border-left-color:#dc3232;border-left-width:6px;background:#fff5f5;">'
           . '<p style="font-size:14px;"><strong>⛔ CRITICAL: BCC Trust is DISABLED — ALL USERS ARE LOCKED OUT.</strong></p>'
           . '<p>Define <code>BCC_ENCRYPTION_KEY</code> in <code>wp-config.php</code> as a random value of at least 32 characters to activate. '
           . 'It is missing, or shorter than 32 characters. '
           . 'Without a usable key, every non-admin user receives 403 on all trust, dispute, and onchain API calls. '
           . 'All trust scoring, fraud detection, and vote processing are currently offline.</p>'
           . '<p><code>define(\'BCC_ENCRYPTION_KEY\', \'&lt;a random value of at least 32 characters&gt;\');</code></p>'
           . '</div>';
    });
    add_action('admin_bar_menu', function ($bar) {
        if (!is_object($bar) || !current_user_can('manage_options')) {
            return;
        }
        $bar->add_node([
            'id'    => 'bcc-trust-inert',
            'title' => '⛔ Trust DISABLED (BCC_ENCRYPTION_KEY missing or too short)',
            'href'  => admin_url('plugins.php'),
            'meta'  => [
                'class' => 'bcc-trust-inert-warning',
                'title' => 'BCC Trust is inert. All non-admin users receive 403 on trust, dispute, and onchain API calls. Define BCC_ENCRYPTION_KEY in wp-config.php as a random value of at least 32 characters.',
            ],
        ]);
    }, 100);
    add_action('wp_head', function () {
        if (current_user_can('manage_options')) {
            echo '<style>#wpadminbar #wp-admin-bar-bcc-trust-inert > .ab-item{background:#dc3232!important;color:#fff!important;font-weight:bold;}</style>';
        }
    });
    add_action('admin_head', function () {
        if (current_user_can('manage_options')) {
            echo '<style>#wpadminbar #wp-admin-bar-bcc-trust-inert > .ab-item{background:#dc3232!important;color:#fff!important;font-weight:bold;}</style>';
        }
    });
    if (function_exists('error_log')) {
        error_log('[BCC CRITICAL] BCC_ENCRYPTION_KEY is missing or shorter than 32 characters. Trust is inert. All non-admin users are locked out.');
    }
    if (!get_option('bcc_trust_inert_since')) {
        update_option('bcc_trust_inert_since', time(), false);
    }
    $hooks_to_clear = [
        'bcc_trust_daily_cleanup', 'bcc_trust_hourly_recalc',
        'bcc_trust_daily_ml_update', 'bcc_trust_daily_graph_update',
        'bcc_trust_daily_vesting', 'bcc_trust_process_recalculations',
        'bcc_trust_daily_maintenance', 'bcc_trust_deferred_rm_sync',
        'bcc_trust_daily_contribution_recovery',
    ];
    foreach ($hooks_to_clear as $hook) {
        wp_clear_scheduled_hook($hook);
    }
    return;
}

if (get_option('bcc_trust_inert_since')) {
    delete_option('bcc_trust_inert_since');
}

/*
|--------------------------------------------------------------------------
| CONFIGURATION + DATABASE
|--------------------------------------------------------------------------
*/

require_once BCC_TRUST_PATH . 'includes/config.php';
require_once BCC_TRUST_PATH . 'includes/database/tables.php';
// Data-preserving pull→watch physical table/column rename. Defines
// bcc_trust_rename_pull_to_watch(), called at the top of
// bcc_trust_create_tables() (before dbDelta). Idempotent; no-op on fresh
// installs and after it has run once.
require_once BCC_TRUST_PATH . 'includes/database/rename-pull-to-watch.php';
// One-shot canonical-handle backfill. Defines
// bcc_trust_backfill_canonical_handles(), called at the end of
// bcc_trust_create_tables(). Option-guarded (bcc_trust_canonical_handles_
// backfilled); assigns bcc_handle usermeta to legacy accounts so
// /u/{handle} and /u/{handle}/post/{code} resolve for every author.
require_once BCC_TRUST_PATH . 'includes/database/backfill-canonical-handles.php';
// One-shot wallet placeholder-email backfill. Defines
// bcc_trust_backfill_wallet_placeholder_emails(); rewrites pre-2026-07-23
// md5(address)-derived placeholder emails to salt-keyed tokens, closing the
// Gravatar member↔wallet oracle (docs/wallet-privacy-policy.md). Invoked by
// the migration runner below (and, for compatibility, the schema path).
require_once BCC_TRUST_PATH . 'includes/database/backfill-wallet-placeholder-emails.php';
require_once BCC_TRUST_PATH . 'includes/database/backfill-elite-eligibility.php';
require_once BCC_TRUST_PATH . 'includes/database/backfill-watch-tier-vocabulary.php';
require_once BCC_TRUST_PATH . 'includes/database/cleanup-last-login-usermeta.php';
require_once BCC_TRUST_PATH . 'includes/database/cleanup-feature-override-usermeta.php';
require_once BCC_TRUST_PATH . 'includes/database/cleanup-last-seen-rank-usermeta.php';
require_once BCC_TRUST_PATH . 'includes/database/cleanup-dispute-panel.php';
// Stamps already-claimed reporter-result emails as settled (registered in migration-runner.php).
require_once BCC_TRUST_PATH . 'includes/database/backfill-dispute-emailed-marker.php';
require_once BCC_TRUST_PATH . 'includes/database/cleanup-dispute-participations.php';
require_once BCC_TRUST_PATH . 'includes/database/purge-edge-cache.php';
require_once BCC_TRUST_PATH . 'includes/database/backfill-display-name-placeholders.php';
require_once BCC_TRUST_PATH . 'includes/database/rotate-login-handles.php';
// F-280: retire the original handle of members who renamed before renames
// retired the outgoing handle (registered in migration-runner.php).
require_once BCC_TRUST_PATH . 'includes/database/retire-renamed-original-handles.php';
// F-257: fold the discovery opt-out into hide_from_search (registered in migration-runner.php).
require_once BCC_TRUST_PATH . 'includes/database/fold-discovery-optout.php';
// F-294: release unverified wallet sign-up emails (registered in migration-runner.php).
require_once BCC_TRUST_PATH . 'includes/database/release-wallet-signup-unverified-emails.php';
// Repoint THORChain and Polkadot off retired seeded endpoints (registered in migration-runner.php).
require_once BCC_TRUST_PATH . 'includes/database/repoint-validator-feed-endpoints.php';
require_once BCC_TRUST_PATH . 'includes/database/flush-object-cache-display-names.php';
require_once BCC_TRUST_PATH . 'includes/database/copy-former-addresses.php';
// One-shot repair of NFT-gate pointers orphaned by retire-stargaze-chain.php
// (deleted chain + collections, surviving PeepSo group posts). Repoints only
// groups whose _bcc_gate_chain_id no longer resolves; healthy groups are left
// untouched.
require_once BCC_TRUST_PATH . 'includes/database/repair-orphaned-cosmos-gates.php';
// One-time refresh of the stored Hall descriptions and Polygon's token.
require_once BCC_TRUST_PATH . 'includes/database/refresh-chain-identity.php';
// One-shot retirement of the pre-2026-08 CW-721 discovery scan state:
// the per-chain `bcc_trust_cw721_scan_{id}` option cursor and the
// `bcc_trust_cw721_code_ids_{id}` transient. Both belonged to the closed
// curated-sampling loop and are superseded by
// wp_bcc_chain_checkpoints.cw_* + the two cosmwasm tables.
require_once BCC_TRUST_PATH . 'includes/database/cleanup-cw721-scan-options.php';
// One-shot removal of the five retired automatic NFT discovery schedules
// (bcc_index_collections + the four bcc_cosmwasm_* hooks). Chain-wide
// discovery is operator-initiated now; these events survive in
// wp_options.cron on any install that already scheduled them.
require_once BCC_TRUST_PATH . 'includes/database/unschedule-automatic-nft-discovery.php';
// One-shot removal of the retired `bcc_hall_provision` schedule. Halls are
// administrator-created now, one named chain at a time; the daily sweep that
// created a public group for every chain has no handler any more, but the
// event survives in wp_options.cron on any install that scheduled it.
require_once BCC_TRUST_PATH . 'includes/database/unschedule-hall-provision.php';
// S6 — one-shot removal of the retired `bcc_discovery_run_maintenance`
// schedule. Both halves of DiscoveryRunMaintenance::register() are gone, so
// nothing creates the event any more; but it lives in wp_options.cron, not in
// the code, and WordPress keeps firing it on any install that already
// scheduled it. Its own done_option: the existing unschedule migrations have
// already completed everywhere, so folding this hook into one of them would
// have been a no-op that never ran.
require_once BCC_TRUST_PATH . 'includes/database/unschedule-discovery-maintenance.php';
// PR 7.3 — adds bcc_discovery_runs.chunks_used to installs that already have
// ⚠⚠⚠ S9b — the destructive scanner-schema drop. Three tables and eight
// columns holding real rows. Runs through the migration runner below, NOT
// dbDelta, and requires a fresh verified backup immediately before it
// is switched on with `bcc_trust_allow_drop_scanner_schema`
// (scripts/scanner-schema-backup.php). How to restore it:
// docs/scanner-schema-drop-runbook.md.
//
// `add-discovery-run-chunks-used.php` was required here and is deleted in
// the same change: it added a column to a table this migration drops.
require_once BCC_TRUST_PATH . 'includes/database/drop-scanner-schema.php';
// Pending-data-migration runner. Defines bcc_trust_run_pending_migrations()
// and its registry, and runs the two backfills above on the ordinary
// plugins_loaded hook — INDEPENDENT of BCC_TRUST_SCHEMA_VERSION, so a
// files-only deploy triggers them (the schema gate alone would not).
// Registered on plugins_loaded at priority 20 (after the schema gate).
require_once BCC_TRUST_PATH . 'includes/database/migration-runner.php';
// accepted_args = 0: this callback takes no hook argument. (The runner is
// also defensively tolerant of WP passing one — see its signature.)
add_action('plugins_loaded', 'bcc_trust_run_pending_migrations', 20, 0);

// ── PR 7A: discovery run ledger ─────────────────────────────────────────
//
// Two hooks, deliberately different in kind:
//
//   • The EXECUTOR is a ONE-SHOT, fired by AsyncDispatcher only when a
//     named administrator has already created a run. It is never
//     scheduled recurrently, and nothing here can create a request.
//   • The MAINTENANCE sweep is recurring, but it is maintenance: it
//     re-dispatches existing runs, recovers expired leases and prunes
//     history. It has no chain-selection logic, so it cannot become
//     automatic discovery.
//
// Only the EXECUTOR is wired here, and after S6 it is the ONLY one.
//
// The maintenance sweep used to be wired and scheduled by
// DiscoveryRunMaintenance::register() from the plugins_loaded self-heal block
// below. S6 retired that hook: both halves of register() are gone, the
// declaration moved to `cleanup_only`, and
// includes/database/unschedule-discovery-maintenance.php clears the event
// from wp_options.cron on installs that already hold one.
//
// ⚠ This executor binding STAYS. Freezing what creates work does not stop
// work already queued, and an unregistered callback on a scheduled event is
// drift a health check has to explain — a registered no-op that refuses
// before claiming anything is not. It is unbound only once an operator has
// confirmed the queue is drained.
add_action(
    \BCC\Trust\Onchain\Workers\DiscoveryRunExecutor::HOOK,
    static function ($runId = 0): void {
        // The registered refusal. There is no execute() behind it any more:
        // S8 deleted the implementation, so this cannot be switched back on
        // by configuration — only by writing a new scanner.
        \BCC\Trust\Onchain\Workers\DiscoveryRunExecutor::handleQueuedAction((int) $runId);
    },
    10,
    1
);

// Onchain schema definitions — table-creation functions used by the
// activation hook and by the content-hash-gated dbDelta re-run below.
// The schema-version completion contract. Required FIRST so the gate
// below can call it however the installers behave.
require_once BCC_TRUST_PATH . 'includes/database/schema-completion.php';
require_once BCC_TRUST_PATH . 'includes/database/schema-chains.php';
require_once BCC_TRUST_PATH . 'includes/database/schema-wallets.php';
require_once BCC_TRUST_PATH . 'includes/database/schema-validators.php';
require_once BCC_TRUST_PATH . 'includes/database/schema-solana-votes.php';
require_once BCC_TRUST_PATH . 'includes/database/schema-claim-holds.php';
require_once BCC_TRUST_PATH . 'includes/database/schema-former-addresses.php';
require_once BCC_TRUST_PATH . 'includes/database/schema-delegations.php';
require_once BCC_TRUST_PATH . 'includes/database/schema-collections.php';
require_once BCC_TRUST_PATH . 'includes/database/schema-nft-selections.php';
// Per-user collection stances (waitlist / spam) — the airdrop-proof
// demand + scam signals behind the Verify Collections queue.
require_once BCC_TRUST_PATH . 'includes/database/schema-collection-signals.php';
require_once BCC_TRUST_PATH . 'includes/database/schema-claims.php';
// Shared operator branding plus optional per-validator-page overrides.
require_once BCC_TRUST_PATH . 'includes/database/schema-operator-profiles.php';
// Validator messaging — durable first-activation record (one row per
// validator page; the pre-claim backlog belongs to first activation
// only, transfers never replay it).
require_once BCC_TRUST_PATH . 'includes/database/schema-validator-msg-activation.php';
// Validator messaging — durable pre-claim message queue (messages to a
// never-claimed validator, released to its first verified operator).
require_once BCC_TRUST_PATH . 'includes/database/schema-validator-msg-queue.php';
// V2 Phase 1a — confirmation-gated NFT indexer
require_once BCC_TRUST_PATH . 'includes/database/schema-nft-holdings.php';
require_once BCC_TRUST_PATH . 'includes/database/schema-collection-pieces.php';
require_once BCC_TRUST_PATH . 'includes/database/schema-chain-checkpoints.php';
require_once BCC_TRUST_PATH . 'includes/database/schema-nft-spam-contracts.php';
// Per-chain NFT driver OVERRIDES. Narrow-only: rows disable or reorder
// drivers the code registry already offers and can never grant a new one.
// Empty on every install — an absent row means "registry default".
require_once BCC_TRUST_PATH . 'includes/database/schema-chain-nft-capabilities.php';
// ⚠ S9b DELETED THREE SCHEMA FILES HERE: schema-cosmwasm-code-families.php,
// schema-cosmwasm-contracts.php and schema-discovery-runs.php. Their tables
// are dropped by drop-scanner-schema.php, and removing the files is what
// stops dbDelta re-creating them on the next schema pass.
//
// ⚠ That removal is also what moves BCC_TRUST_SCHEMA_VERSION from
// `1a0bf150b1` to `db054e2c71` — the stamp is a content hash over
// glob('includes/database/schema-*.php'). So the drop and the schema pass
// fire on the same first request after deploy.
// V2 Phase 1b — Helius webhook replay protection (LRU)
require_once BCC_TRUST_PATH . 'includes/database/schema-helius-seen-signatures.php';
// V1.5 §D6 — crypto-blog composer chain-tag join + bcc_onchain_chains.color
require_once BCC_TRUST_PATH . 'includes/database/schema-blog-chain-tags.php';
// One-time cutover seed (Slice 1c) — NOT a schema-*.php file, so it stays
// out of the schema-version hash glob; self-guards via the
// bcc_trust_self_pages_seeded option + a per-row pristine check.
require_once BCC_TRUST_PATH . 'includes/database/seed-self-pages.php';
// Drops the retired bcc_trust_reputation table after the seed has run
// (fires on init priority 25 > the seed's 20). Guarded; no-op once done.
require_once BCC_TRUST_PATH . 'includes/database/drop-legacy-reputation.php';
// Drops the orphaned bcc_reputation_events ledger (lost its only writer in
// the reputation cutover; recent changes now read bcc_trust_score_events).
// Guarded by bcc_reputation_events_dropped; no-op once done.
require_once BCC_TRUST_PATH . 'includes/database/drop-reputation-events.php';
// Phase 5: drops the 17 verified legacy orphan tables (FK-aware — drops
// fk_endorsement_type first). Guarded by bcc_trust_legacy_orphans_dropped;
// no-op once done. Runs automatically on a fresh DB; existing dev DBs were
// pre-marked done at staging so their orphans are preserved.
require_once BCC_TRUST_PATH . 'includes/database/drop-legacy-orphans.php';
// Phase 5: trims 3 provably-redundant duplicate indexes on hot tables (dbDelta
// leftovers; fresh installs never create them). Guarded by
// bcc_trust_legacy_indexes_trimmed; non-destructive. Dev DBs pre-marked at
// staging so the local dups are left alone.
require_once BCC_TRUST_PATH . 'includes/database/drop-legacy-indexes.php';
// Slice E follow-up: drops the retired endorsement_bonus column from both score
// tables (code refs removed this release; formula already excluded it). Guarded
// by bcc_trust_endorsement_bonus_dropped + per-table column-existence; no-op once
// done / on fresh installs.
require_once BCC_TRUST_PATH . 'includes/database/drop-endorsement-bonus.php';
// Endorse-retirement final slice: drops the frozen bcc_trust_endorsements
// table (rows already materialized into bcc_trust_attestations as kind=vouch;
// every read repointed this release). Guarded by
// bcc_trust_endorsements_table_dropped + DROP TABLE IF EXISTS; no-op once
// done / on fresh installs. Runs on init priority 28, after the bonus drop.
require_once BCC_TRUST_PATH . 'includes/database/drop-endorsements-table.php';
// Role-based wallet trust boost cut (2026-07-07): drops the unread
// trust_boost / fraud_reduction columns + idx_trust_boost from
// bcc_onchain_signals. Guarded by option + hourly transient re-check;
// per-column existence-probed. Runs on init priority 29, after the
// endorsements drop.
require_once BCC_TRUST_PATH . 'includes/database/drop-onchain-role-boost-columns.php';
// Option B ranking-system slice (2026-07-09): drops the retired bcc_user_ranks
// table. The conferred-rank / Foreman-Role scaffolding it backed was never
// built (0 rows, 0 write callers, always-false flags); rank is auto-derived
// from feature-access level. UserRankRepository + schema + view-model fields
// removed this release. Guarded by option + hourly transient re-check; DROP
// TABLE IF EXISTS. Runs on init priority 30, after the role-boost drop.
require_once BCC_TRUST_PATH . 'includes/database/drop-user-ranks-table.php';
// Disputes reconciliation (2026-07-08): drops the retired bcc_trust_flags
// table. Its readers were repointed to the live bcc_disputes table
// (reporter-keyed) and FlagsRepository + CardDisputes* were deleted this
// release. Guarded by option + hourly transient re-check; DROP TABLE IF
// EXISTS. Runs on init priority 30, after the role-boost drop.
require_once BCC_TRUST_PATH . 'includes/database/drop-trust-flags-table.php';
// §1 remediation: covering indexes on PeepSo's reaction/activity tables that
// BCC's aggregation queries depend on. Moved out of ReactionSeeder (DDL
// belongs in includes/database/). Idempotent, per-index existence-checked,
// guarded by bcc_peepso_reaction_indexes_v1; runs on init priority 28.
require_once BCC_TRUST_PATH . 'includes/database/peepso-reaction-indexes.php';
// Stargaze → Cosmos Hub migration (2026-06): the stargaze-1 L1 halted and
// its CW-721 collections were re-instantiated on the Hub with new cosmos1
// addresses. Deletes the dead chain row + its collections/wallet links
// (re-curated manually against the `cosmos` chain). Guarded by
// bcc_trust_stargaze_chain_retired; runs on init priority 29.
require_once BCC_TRUST_PATH . 'includes/database/retire-stargaze-chain.php';
require_once BCC_TRUST_PATH . 'includes/block-helpers.php';

/**
 * Onchain table installer — called from activation and from the
 * content-hash schema-version hook when any schema-*.php file changes.
 *
 * ── WHY THIS NOW REPORTS COMPLETION ─────────────────────────────────────
 * It returned void, so the caller stamped `bcc_trust_schema_version`
 * unconditionally. A migration that bailed out — an unreadable probe, a
 * refused ALTER, a backfill that could not verify its postcondition — was
 * followed by a stamp saying the schema was current, and since the version
 * is a CONTENT HASH of unchanged files, nothing would ever bump it again.
 * The migration was resumable in principle and unreachable in practice.
 *
 * The return value is deliberately narrow: it reports the PR 6 provisioning
 * migration only. Every other installer here keeps its existing void
 * semantics and is untouched — retrofitting all of them is separate work
 * with its own risk, and folding it in would bury this fix inside it.
 *
 * @return bool true when every migration that REPORTS completion completed
 */
function bcc_onchain_ensure_schema(): bool {
    bcc_onchain_create_chains_table();
    bcc_onchain_create_wallet_links_table();
    bcc_onchain_create_validators_table();
    bcc_onchain_create_solana_votes_table();
    bcc_onchain_create_claim_holds_table();
    bcc_onchain_create_former_addresses_table();
    bcc_onchain_create_delegations_table();
    bcc_onchain_create_collections_table();
    // PR 5a: canonical_identifier + uq_chain_canonical. Runs on BOTH the
    // fresh-install and the upgrade path, immediately after the dbDelta
    // above, so the two paths converge on the same transitional schema
    // (both unique keys present). Idempotent — every step probes first.
    bcc_onchain_add_collections_canonical_identifier();
    // PR 6: provisioning intent columns + the composite queue index, then a
    // backfill that marks existing communities `provisioned`. Runs AFTER the
    // canonical-identity migration because the backfill's postcondition
    // reasons about live gates, and a gate is only meaningful once identity
    // is settled. Idempotent — every step probes first.
    // Its return value is the ONLY completion signal this installer
    // carries, and the schema-version stamp is gated on it.
    $provisioningComplete = bcc_onchain_add_collections_provisioning_state();
    bcc_onchain_create_user_nft_selections_table();
    bcc_onchain_create_collection_signals_table();
    bcc_onchain_create_claims_table();
    bcc_onchain_create_operator_profiles_table();
    // Validator messaging first-activation record
    bcc_create_validator_msg_activation_table();
    bcc_create_validator_msg_queue_table();
    // V2 Phase 1a NFT indexer
    bcc_onchain_create_nft_holdings_table();
    bcc_onchain_create_chain_checkpoints_table();
    bcc_onchain_create_nft_spam_contracts_table();
    // ⚠ S9b: the two CosmWasm discovery tables are no longer created. The
    // checkpoint table above no longer declares cw_* columns either, so that
    // dbDelta pass is now unrelated to the scanner.
    // V2 Phase 1b Helius replay protection
    bcc_onchain_create_helius_seen_signatures_table();
    // V2 Phase 6 (§H1) NFT-piece detail metadata cache
    bcc_onchain_create_collection_pieces_table();
    // V1.5 §D6 crypto-blog composer — chains.color column + Bitcoin seed,
    // then the post↔chain join table. Order matters: the join table
    // references chain ids that the seed may have just inserted.
    bcc_blog_extend_chains_table();
    bcc_blog_create_chain_tags_table();
    // §4.7 Hall chain_profile — per-chain "About this chain" description.
    // Idempotent, INFORMATION_SCHEMA-gated ALTER so existing DBs gain the
    // column without a reseed (fresh installs get it from the CREATE TABLE).
    // Runs after the color ALTER above; column order is anchored to the base
    // marketplace_template column, so ordering here is not load-bearing.
    bcc_onchain_add_chains_description_column();
    // ⚠⚠ S9b DELETED `bcc_onchain_add_chains_cosmwasm_discovery_column()`,
    // AND THAT DELETION IS LOAD-BEARING. It re-added
    // `cosmwasm_nft_discovery_enabled` on every schema pass. Left in place it
    // would have put the column straight back on the first request after the
    // drop migration removed it — the schema pass and the migration both run
    // on that same request.
    // Per-chain NFT capability model (PR 2). Two TINYINT(1) NOT NULL
    // DEFAULT 0 columns — BCC product support, and permission to start an
    // administrator-initiated discovery — plus the narrow-only driver
    // override table below. THIS ENABLES NOTHING: there is no backfill and
    // no UPDATE ... SET ... = 1 anywhere in either migration, so every
    // existing row lands at 0 and behaviour is unchanged.
    bcc_onchain_add_chains_nft_capability_columns();
    bcc_onchain_create_chain_nft_capabilities_table();

    // ⚠ S9b: the discovery-run ledger is dropped, so neither its create nor
    // its verify runs, and `$discoveryRunsComplete` has left the completion
    // signal below. A table that does not exist cannot be verified, and a
    // gate that waited on it would never be satisfiable.

    // PR 7 community-focused collection metadata: four bounded scalar columns
    // plus the empty-image and retired-market normalizations. Verified for the
    // same reason as the ledger above — a silently skipped ALTER must not be
    // followed by a stamp claiming the schema is current, because the stamp is
    // what stops the migration ever being retried.
    bcc_onchain_add_collections_community_metadata();
    $communityMetadataComplete = bcc_onchain_verify_collections_community_metadata();

    // PR E: metadata_state + metadata_checked_at (DECISION 13). Verified on
    // the same terms — an unstamped incomplete migration is retried, a stamped
    // one never is, so the stamp must not outrun the columns.
    bcc_onchain_add_collections_metadata_state();
    $metadataStateComplete = bcc_onchain_collections_metadata_state_ready();

    // Signals table is owned by SignalRepository — included here so its
    // column-type migrations run on version bump, not just on fresh
    // activation.
    if (class_exists('\\BCC\\Trust\\Onchain\\Repositories\\SignalRepository')) {
        \BCC\Trust\Onchain\Repositories\SignalRepository::install_own_table();
    }

    // Tables changed — drop any cached existence answers so the next
    // tableExists() call re-probes.
    \BCC\Trust\Core\Database\TableRegistry::flushExistenceCache();

    // BOTH must be complete. The calls happen above and only their results
    // are combined here — a migration must never be skipped because an
    // earlier one failed.
    // ALL must be complete. Every call happens above and only the results are
    // combined here — a migration must never be skipped because an earlier one
    // failed.
    return $provisioningComplete
        && $communityMetadataComplete
        && $metadataStateComplete;
}

// Schema migration: re-run dbDelta when any schema file changes.
// Covers Core + Onchain + Disputes schemas (the hash is derived from
// every schema-*.php file, so all domains are re-installed on any edit).
//
// The full installer is ~200 queries (dbDelta DESCRIBE/SHOW sweeps +
// chain seeds), so a persistently mismatching option — e.g. a stale
// persistent-object-cache entry serving an old value to get_option —
// silently turns it into a per-request boot tax. Hence: the firing is
// logged loudly, the write is verified through a cache-bypassed
// re-read, and a GET_LOCK guard stops concurrent requests from
// stampeding dbDelta during a legitimate deploy bump.
add_action('plugins_loaded', function (): void {
    $stored = get_option('bcc_trust_schema_version', '');
    if ($stored === BCC_TRUST_SCHEMA_VERSION) {
        return;
    }

    // F-151b: a pass at THIS version failed within the last hour — don't
    // re-run ~200 installer queries on every request until it clears.
    if (function_exists('bcc_trust_schema_retry_backed_off')
        && bcc_trust_schema_retry_backed_off(BCC_TRUST_SCHEMA_VERSION)
    ) {
        return;
    }

    if (!function_exists('bcc_trust_acquire_schema_lock') || !bcc_trust_acquire_schema_lock()) {
        return; // Another request is migrating; this one proceeds un-migrated (same race as before, minus the stampede).
    }

    try {
        if (class_exists('\\BCC\\Core\\Log\\Logger')) {
            \BCC\Core\Log\Logger::warning('[bcc-trust] schema migration firing', [
                'stored'   => $stored,
                'computed' => BCC_TRUST_SCHEMA_VERSION,
            ]);
        }

        if (function_exists('bcc_trust_create_tables')) {
            bcc_trust_create_tables();
        }

        // ⚠ The stamp is CONDITIONAL now.
        //
        // It used to be unconditional, and `bcc_onchain_ensure_schema()`
        // returned void — so a migration that bailed out was followed by a
        // version saying the schema was current. Because the version is a
        // content hash of files that had not changed, nothing would ever bump
        // it again: the migration was resumable in principle and unreachable
        // in practice.
        //
        // Declining to stamp costs one extra installer pass per request until
        // the underlying problem clears. Every step is probe-guarded and
        // idempotent, so that pass is cheap; stamping a version the schema has
        // not reached is the expensive mistake, because it is silent and
        // permanent.
        $migrationsComplete = bcc_onchain_ensure_schema();

        // Runs regardless: it is a separate installer with its own
        // (unchanged) void contract, and skipping it because the onchain
        // migration is mid-retry would be a new coupling.
        \BCC\Trust\Disputes\Repositories\DisputeRepository::install();

        bcc_trust_stamp_schema_version($migrationsComplete, BCC_TRUST_SCHEMA_VERSION);
    } finally {
        bcc_trust_release_schema_lock();
    }
}, 5);

/*
|--------------------------------------------------------------------------
| DATABASE HOOKS (user lifecycle, read model sync, vote cache)
|--------------------------------------------------------------------------
*/

add_action('plugins_loaded', function () {
    \BCC\Trust\Core\Plugin::instance()->userLifecycleService()->register();
    \BCC\Trust\Core\Services\PageReadModelSync::register();
    \BCC\Trust\Core\Services\ScoreMutationLogger::register();
}, 5);

add_action('bcc_trust_vote_cast', function (int $voterId): void {
    if ($voterId > 0) {
        \BCC\Trust\Core\Services\Vote\VoteEligibilityChecker::invalidateForUser($voterId);
    }
});
add_action('bcc_trust_vote_removed', function (int $voterId): void {
    if ($voterId > 0) {
        \BCC\Trust\Core\Services\Vote\VoteEligibilityChecker::invalidateForUser($voterId);

        $voteRepo = \BCC\Trust\Core\Plugin::instance()->voteRepository();
        $remaining = $voteRepo->countByVoter($voterId);
        if ($remaining === 0) {
            do_action('bcc_trust_quest_signal_revoke', $voterId, 'first_vote');
        }
    }
});

/*
|--------------------------------------------------------------------------
| CRON
|--------------------------------------------------------------------------
*/

// Cron interval registration — registered at plugin-load time so custom
// intervals are available during activation AND at cron run time.
add_filter('cron_schedules', [\BCC\Trust\Core\Services\CronService::class, 'addCronIntervals']);
add_filter('cron_schedules', [\BCC\Trust\Core\Services\PageReadModelSync::class, 'registerIntervals']);
add_filter('cron_schedules', [\BCC\Trust\Onchain\Services\ChainRefreshService::class, 'add_cron_intervals']);
add_filter('cron_schedules', [\BCC\Trust\Disputes\Services\DisputeScheduler::class, 'registerIntervals']);

add_action('bcc_trust_daily_cleanup', function () {
    \BCC\Trust\Core\Plugin::instance()->cronService()->dailyCleanup();
});
add_action('bcc_trust_hourly_recalc', function () {
    \BCC\Trust\Core\Plugin::instance()->cronService()->hourlyRecalc();
});
// F-324: enforce the age TTL (and the row cap) on post-view dedupe rows.
//
// ⚠ Deliberately NOT added to the inert-mode $hooks_to_clear list above. This
// sweep only DELETES; it needs no encryption key, and if a site goes inert
// while dedupe rows exist, those rows must still age out on schedule — the
// deletion backs a promise made in the user-facing privacy copy, not a
// feature that should pause with the rest of trust.
add_action('bcc_trust_post_reach_dedupe_sweep', function () {
    \BCC\Trust\Core\Repositories\PostReachRepository::sweepDedupe();
});
add_action('bcc_trust_daily_ml_update', function () {
    \BCC\Trust\Core\Plugin::instance()->cronService()->dailyFraudRefresh();
});
add_action('bcc_trust_daily_graph_update', function () {
    \BCC\Trust\Core\Plugin::instance()->cronService()->dailyGraphUpdate();
});
// bcc_trust_daily_vesting retired (Rank Phase 2, audit conflict #10): the
// graduation recompute overwrote velocity-capped vested_weight values from
// the raw weight column, erasing every correctWeight() clamp on the next
// recalc. Vote-time vesting (VoteWeightCalculator) stays live until the
// Phase 6 weight-formula cutover retires the whole legacy stack.
add_action('bcc_trust_process_recalculations', function () {
    \BCC\Trust\Core\Plugin::instance()->cronService()->processRecalculations();
});
// Slice 3: nightly operator-reliability recompute. Memoizes the expensive
// AttestationOutcomeClassifier per attestor into bcc_attestor_reliability_cache
// so the /me/reliability + standing read paths serve cache-first.
add_action('bcc_attestor_reliability_sweep', function () {
    \BCC\Trust\Core\Plugin::instance()->cronService()->sweepAttestorReliability();
});
// §J.12: nightly elite-eligibility gate recompute. Catches the two gate
// inputs that change with no event to subscribe to — tenure crossings and
// upheld disputes ageing out of the trailing window.
add_action('bcc_trust_elite_eligibility_sweep', function () {
    \BCC\Trust\Core\Plugin::instance()->cronService()->sweepEliteEligibility();
});
// §F2 hot-feed warm: minutely rebuild of the anonymous /feed/hot
// first-page payload so cold anonymous hits serve from the object
// cache instead of paying the inline build.
add_action('bcc_trust_feed_hot_warm', function () {
    \BCC\Trust\Core\Plugin::instance()->cronService()->warmHotFeed();
});
// F-581: the PeepSo upkeep BCC depends on (trending hashtags, expired
// mayfly rows, registration-avatar temp files). Only those three steps;
// see Integration\PeepSoUpkeep.
add_action(\BCC\Trust\Core\Integration\PeepSoUpkeep::CRON_HOOK, [\BCC\Trust\Core\Integration\PeepSoUpkeep::class, 'runScheduled']);
// Ends PeepSo bans whose end date is reached.
add_action(\BCC\Trust\Core\Integration\PeepSoBanExpiry::CRON_HOOK, [\BCC\Trust\Core\Integration\PeepSoBanExpiry::class, 'runScheduled']);
// F-618: the background run the admin "Run now" button queues. A one-shot
// hook of its own, because DigestScheduler::apply()/realign() both call
// wp_clear_scheduled_hook() on the WEEKLY hook and would delete a pending
// manual run.
add_action(
    \BCC\Trust\Core\Services\DigestRunDispatcher::HOOK,
    [\BCC\Trust\Core\Services\DigestRunDispatcher::class, 'runScheduled']
);
// The mail for one feedback message, and once a day those that failed or
// did not fit into the day.
add_action(\BCC\Trust\Core\Services\FeedbackMailer::HOOK, [\BCC\Trust\Core\Services\FeedbackMailer::class, 'run']);
add_action('bcc_trust_daily_cleanup', [\BCC\Trust\Core\Services\FeedbackMailer::class, 'runDaily']);
// A picture that is blocked stays away when its member removes it.
add_action('bcc_avatar_removed', [\BCC\Trust\Core\Services\PictureBlockService::class, 'onAvatarRemoved']);
// The confirmation of one removal request.
add_action(\BCC\Trust\Core\Services\RemovalRequestMailer::HOOK, [\BCC\Trust\Core\Services\RemovalRequestMailer::class, 'run']);
// Rings when one waits.
add_action(\BCC\Trust\Core\Services\RemovalRequestWatch::HOOK, [\BCC\Trust\Core\Services\RemovalRequestWatch::class, 'run']);
// Rings when the server has blocked all it may in an hour.
add_action(\BCC\Trust\Core\Services\RemovalRequestAlerts::HOOK, [\BCC\Trust\Core\Services\RemovalRequestAlerts::class, 'ringLimit']);
// F-618: age out the digest send ledger (14-day TTL + row cap).
//
// Hung on the existing daily-cleanup hook rather than a new recurring one:
// a new hook would need registering in the drift detector and the cron
// registry for a job that only DELETEs. Its own callback, not a line inside
// dailyCleanup(), so the sweep is independent of that method's internals.
add_action('bcc_trust_daily_cleanup', function () {
    \BCC\Trust\Core\Repositories\DigestSendLedgerRepository::sweep();
});
add_action('bcc_trust_weekly_digest', function () {
    \BCC\Trust\Core\Plugin::instance()->digestService()->sendWeeklyDigest(
        \BCC\Trust\Core\Services\DigestService::TRIGGER_CRON
    );
    // Keep the slot on the chosen local weekday + hour across DST.
    \BCC\Trust\Core\Services\DigestScheduler::realign();
});
// Admin-chosen digest weekday/hour + on/off (Email Digest page).
\BCC\Trust\Core\Services\DigestScheduler::register();
// Scale-hardening Phase 3 (2026-05-13): weekly slow-ring endorsement
// scan. Catches paced reciprocity patterns the burst gates miss.
add_action('bcc_trust_weekly_slow_ring_scan', function () {
    \BCC\Trust\Core\Plugin::instance()->cronService()->weeklySlowRingScan();
});
// Trust Recovery Through Contribution (2026-06-22): daily evaluation of
// the caution/risky cohort — sustained contribution + consistency feed a
// capped, ceiling'd bonus into reputation_score so users can climb out of
// Risky without popularity ever creating trust.
add_action('bcc_trust_daily_contribution_recovery', function () {
    $summary = \BCC\Trust\Core\Plugin::instance()
        ->contributionRecoveryEvaluator()
        ->runDaily();
    if ($summary['adjusted'] > 0 || $summary['failed'] > 0) {
        \BCC\Core\Log\Logger::info('[bcc-trust] contribution-recovery sweep', $summary);
    }
});

// V2: NFT-gated holder groups — daily sweep over RECORDED REQUESTS.
//
// PR 6: this used to read `is_verified = 1` and create a community for any
// verified collection that did not have one, which made ticking Verify the
// authorization to create a live community (issue #215). It now drains the
// queue of collections an administrator explicitly requested
// (`provisioning_state = 'requested'`). Verification is still required and is
// re-checked per collection; it no longer authorizes anything on its own.
// Idempotent — re-running creates no duplicates.
//
// ⚠ NFT holder groups ONLY. A delegator community is never created by this
// sweep or by any event: its page's operator chooses to create it through
// POST /pages/{id}/delegator-group and sets the minimum delegation there.
add_action('bcc_gated_group_provision', function () {
    $run    = (string) current_action(); // before the work: see CronHealthSnapshot::withhold()
    $result = \BCC\Trust\Onchain\OnchainPlugin::instance()
        ->gatedGroupProvisioningService()
        ->processRequested();

    if (!$result['available']) {
        \BCC\Trust\Core\Services\CronHealthSnapshot::recordFailure('bcc_gated_group_provision', $run); // logged there
    }

    // ⚠ `contended` is in this condition deliberately. Without it a sweep
    // that was locked out of EVERY queued row logs nothing at all — the one
    // shape where counting contention is worth anything. See #368.
    if ($result['created'] > 0 || ($result['contended'] ?? 0) > 0 || !empty($result['errors'])) {
        \BCC\Core\Log\Logger::info('[bcc-trust] Holder-group provisioning sweep', $result);
    }
});

// Halls — NO AUTOMATIC PROVISIONING. `bcc_hall_provision` used to sweep the
// active chain registry daily and create a public group for every chain that
// lacked one, which meant adding a chain published a public space within ~24h
// with nobody deciding it should exist. A Hall is an official,
// administrator-created space: it is created one named chain at a time from
// ChainsPage (`ACTION_HALL_CREATE`), behind manage_options, a per-chain nonce
// and a POST check. There is no handler here, no activation schedule and no
// self-heal registration; the hook is listed in `includes/cron-hooks.php`
// under `cleanup_only`, and
// includes/database/unschedule-hall-provision.php clears the event from
// installs that already carry it.

// V2 (PR 4): NFT-gated holder groups — reconcile sweep for users who
// opted into auto-join via `bcc_auto_join_eligible_groups` user_meta.
// Default users are NEVER touched here (suggest-don't-auto-join is the
// default).
//
// Bounded to 20 users per tick × twicedaily = 40 users/day. Each
// reconcile makes per-(wallet, contract) RPC calls via HoldingsService,
// which can take 20–30s on cold-start (transient cache empty). 20 ×
// 25s = 500s, well under typical cron worker runtimes. After the 24h
// holdings cache warms, throughput goes way up. If the active opt-in
// pool exceeds 40 users, see the `last_reconciled_at` rotation pattern
// (deferred follow-up) — the current ID-ASC ordering biases toward
// older accounts which is a reasonable v1 default.
// V2 Phase 1a: NFT ETH indexer tick. Walks confirmed Transfer events
// (N=12 confirmations) per chain and persists into wp_bcc_nft_holdings
// via NftHoldingsIndexer. The handler is intentionally thin — all
// behaviour lives in the worker class so it's testable in isolation.
add_action(
    \BCC\Trust\Onchain\Workers\NftEthIndexerWorker::CRON_HOOK,
    [\BCC\Trust\Onchain\Workers\NftEthIndexerWorker::class, 'runAllChains']
);

// V2 Phase 1a: contribute NFT-indexer + Helius-dedupe state to the
// bcc-core system-health endpoint. The filter is owned by bcc-core
// (apply_filters('bcc_system_health', ...)) and this is the
// canonical extension seam — do not invent a parallel /health/indexer.
add_filter(
    'bcc_system_health',
    [\BCC\Trust\Onchain\Services\NftIndexerHealthSnapshot::class, 'contribute']
);

// Phase 4 (ops-visibility): uniform per-cron SUCCESS heartbeat, one last
// callback on every expected recurring hook. On `init`, so every plugin's
// bcc_expected_cron_hooks contribution is present, and before wp-cron
// executes due callbacks (wp_loaded+).
add_action('init', [\BCC\Trust\Core\Services\CronHealthSnapshot::class, 'registerHeartbeats'], 5);

// Phase 4 (ops-visibility): project per-cron last-success freshness into the
// bcc-core /system/health surface (same canonical seam as the indexer above).
add_filter(
    'bcc_system_health',
    [\BCC\Trust\Core\Services\CronHealthSnapshot::class, 'contribute']
);

// Phase 4 (ops-visibility): retention-table overgrown alarm — generalises the
// Helius dedup overgrown gauge to the cleanup-pruned tables.
add_filter(
    'bcc_system_health',
    [\BCC\Trust\Core\Services\RetentionHealthSnapshot::class, 'contribute']
);

// Validator-messaging queue gauge: pending depth, oldest pending age,
// and failed_terminal count. Aggregates only — never message content.
// Complements the validator_messaging degradation counters (which are
// event-shaped) with the "is the backlog draining?" state.
add_filter(
    'bcc_system_health',
    [\BCC\Trust\Onchain\Workers\ValidatorMsgQueueWorker::class, 'contributeHealth']
);

// Solana validators whose vote account is an open question: numbers only.
add_filter(
    'bcc_system_health',
    [\BCC\Trust\Onchain\Services\SolanaVoteGate::class, 'contributeHealth']
);

// Operator OS v1 Phase 3: contribute the Read Model panel to
// bcc-core's DeveloperPage. Renders coverage / drift / dirty-queue
// state from ReadModelHealthRepository — no new domain logic.
add_filter('bcc_developer_panels', function (array $panels): array {
    $panels['bcc-trust:read-model'] = [
        'title' => 'Read Model (bcc-trust)',
        'sort'  => 10,
        'render' => function (): void {
            $repo = new \BCC\Trust\Core\Repositories\ReadModelHealthRepository();

            $published = $repo->countPublishedPages();
            $rmRows    = $repo->countReadModelRows();
            $pending   = $repo->countPendingRecalculations();
            $dirtyRows = $repo->getDirtyQueueSize();
            $lagSec    = $repo->getDirtyQueueLagSeconds();
            $drift     = $repo->countDriftedPages(100);
            $gaps      = $repo->countGapPages(1000);
            $oldest    = $repo->getOldestUpdate();
            $newest    = $repo->getNewestUpdate();

            $coverage  = $published > 0 ? round(($rmRows / $published) * 100, 1) : 0.0;

            echo '<table class="widefat striped" style="max-width:760px;"><tbody>';
            printf('<tr><th style="width:280px;">Published peepso-pages</th><td>%s</td></tr>',                esc_html(number_format($published)));
            printf('<tr><th>Read-model rows</th><td>%s &nbsp; <span style="color:#888;">(%s%% coverage)</span></td></tr>', esc_html(number_format($rmRows)), esc_html((string) $coverage));
            printf('<tr><th>Gap pages (scored, RM missing)</th><td>%s</td></tr>',                            esc_html(number_format($gaps)));
            printf('<tr><th>Drifted pages (RM vs live &gt; 1.0)</th><td>%s</td></tr>',                       esc_html(number_format($drift)));
            printf('<tr><th>Pending recalculations</th><td>%s</td></tr>',                                    esc_html(number_format($pending)));
            printf('<tr><th>Dirty queue (rows)</th><td>%s</td></tr>',                                        esc_html(number_format($dirtyRows)));
            printf('<tr><th>Dirty queue lag (seconds)</th><td>%s</td></tr>',                                 esc_html(number_format($lagSec)));
            printf('<tr><th>Oldest RM updated_at</th><td><code>%s</code></td></tr>',                          esc_html($oldest ?? '—'));
            printf('<tr><th>Newest RM updated_at</th><td><code>%s</code></td></tr>',                          esc_html($newest ?? '—'));
            echo '</tbody></table>';

            if ($drift > 0) {
                echo '<h3 style="margin-top:16px;">Top drift samples</h3>';
                $samples = $repo->getDriftSamples(5);
                if ($samples === []) {
                    echo '<p>(none returned)</p>';
                } else {
                    echo '<table class="widefat striped" style="max-width:760px;">';
                    echo '<thead><tr><th>Page ID</th><th style="text-align:right;">RM score</th><th style="text-align:right;">Live score</th><th style="text-align:right;">Drift</th><th>RM updated_at</th></tr></thead><tbody>';
                    foreach ($samples as $row) {
                        printf(
                            '<tr><td>%s</td><td style="text-align:right;">%s</td><td style="text-align:right;">%s</td><td style="text-align:right;font-weight:bold;color:#dc3232;">%s</td><td><code>%s</code></td></tr>',
                            esc_html((string) ($row->page_id   ?? '')),
                            esc_html((string) ($row->rm_score   ?? '')),
                            esc_html((string) ($row->live_score ?? '')),
                            esc_html((string) ($row->drift      ?? '')),
                            esc_html((string) ($row->rm_updated ?? '—'))
                        );
                    }
                    echo '</tbody></table>';
                }
            }
        },
    ];
    return $panels;
});

// Operator OS v1 Phase 2: contribute bcc-trust's secret/API-key
// inventory to bcc-core's ApiKeysPage. Never raw values; the page
// renders status + masked previews only. When introducing a new
// secret elsewhere in bcc-trust, add it here too so an operator
// can see its status without grepping the codebase.
add_filter('bcc_api_keys_inventory', function (array $inventory): array {
    $bccTrustKeys = [
        // Critical — missing locks out the affected subsystem entirely.
        'BCC_ENCRYPTION_KEY'        => ['severity' => 'critical',  'description' => 'Trust-engine secret-encryption key. Missing = all non-admin users locked out (NullTrustReadService).'],
        'BCC_HELIUS_WEBHOOK_SECRET' => ['severity' => 'critical',  'description' => 'Helius webhook authentication header. Missing = Solana ingestion silently dark.'],
        // Important — missing significantly degrades a subsystem.
        'BCC_ALCHEMY_API_KEY'       => ['severity' => 'important', 'description' => 'Alchemy EVM RPC + NFT-metadata API key. Missing = ETH NFT indexer + balance lookups degrade to fallback paths.'],
        'BCC_HELIUS_API_KEY'        => ['severity' => 'important', 'description' => 'Helius Solana enriched-RPC key. Missing = Solana enrichment falls back to public RPC rate limits.'],
        'BCC_INTERNAL_CRON_SECRET'  => ['severity' => 'important', 'description' => 'Internal shared challenge for the Vercel cron relay → IndexerTickEndpoint. Missing = remote-triggered cron rejected.'],
        'BCC_GITHUB_CLIENT_SECRET'  => ['severity' => 'important', 'description' => 'GitHub OAuth client secret. Missing = GitHub identity-verification flow broken.'],
        'BCC_PUSH_VAPID_PUBLIC_KEY' => ['severity' => 'important', 'description' => 'Web Push VAPID public key (browser-exposed). Triplet with VAPID_PRIVATE_KEY + _SUBJECT — all three required for push delivery.'],
        'BCC_PUSH_VAPID_PRIVATE_KEY'=> ['severity' => 'important', 'description' => 'Web Push VAPID private key. Rotating invalidates ALL existing browser subscriptions — rotate with intent.'],
        'BCC_PUSH_VAPID_SUBJECT'    => ['severity' => 'important', 'description' => 'Web Push VAPID subject (mailto: or site URL). Not secret, but required for push.'],
        // Optional — missing causes mild degradation only.
        'BCC_SUBSCAN_API_KEY'       => ['severity' => 'optional',  'description' => 'Subscan Polkadot API key. Missing = validator-info reads fall back to anonymous rate limits.'],
        'BCC_ETHERSCAN_API_KEY'     => ['severity' => 'optional',  'description' => 'Etherscan API key for validator score signal enrichment. Missing = mild degradation.'],
    ];
    foreach ($bccTrustKeys as $constant => $meta) {
        $inventory[$constant] = array_merge($meta, ['source' => 'bcc-trust']);
    }
    return $inventory;
});

// Operator OS v1 Phase 2: contribute bcc-trust's canonical cron hooks
// to bcc-core's CronPage drift detector. The hook list mirrors the
// recurring-hooks table in docs/cron-registry.md — keep in sync when
// adding/retiring a recurring hook. Dynamic hooks (per-chain
// bcc_chain_refresh_*) and single-event hooks intentionally excluded
// from drift detection (the former are registered at runtime, the
// latter are fire-once jobs whose "missing" state means "no recent
// queue activity," not "drift").
add_filter('bcc_expected_cron_hooks', function (array $hooks): array {
    // Single source of truth — shared with bcc_trust_deactivate() and
    // uninstall.php (see includes/cron-hooks.php). The disputes reconcile
    // hook must match DisputeScheduler::EVENT_RECONCILE; the monitor
    // watched the advisory-lock name until 2026-07-06 (false MISSING).
    $bccTrustHooks = (require __DIR__ . '/includes/cron-hooks.php')['recurring'];
    foreach ($bccTrustHooks as $hook => $meta) {
        $hooks[$hook] = array_merge($meta, ['source' => 'bcc-trust']);
    }
    return $hooks;
});

// F-454: the caution/risky list reaching its ceiling with risky members
// alone pages as P1 (bcc-core's DegradationAlerter reads this filter at
// alert time); caution_list's own ceiling_reached stays P2.
add_filter('bcc_degradation_p1_subsystems', [\BCC\Trust\Core\Repositories\ReputationRepository::class, 'withRiskyCeilingAsP1']);

// V2 Phase 1b: dedupe-sweep cron handler. Bounded operationally —
// see HeliusSeenSignaturesRepository for the cap + alarm rules.
// The sweep stores the table's size itself, and only when it could be counted.
add_action('bcc_helius_dedupe_sweep', static function (): void {
    \BCC\Trust\Onchain\Repositories\HeliusSeenSignaturesRepository::sweep();
});

// V2 Phase 1b: Helius subscription reconcile. resyncFromWalletLinks
// rebuilds the shared webhook's address list from the canonical
// wallet_links table, so any subscribe/unsubscribe lost to a transient
// Helius failure (beyond its bounded per-event retries) converges here.
add_action('bcc_helius_subscription_reconcile', static function (): void {
    try {
        $result = \BCC\Trust\Onchain\Services\HeliusSubscriptionManager::resyncFromWalletLinks();
        if (is_array($result) && $result['applied']) {
            \BCC\Core\Log\Logger::info('[bcc-trust] Helius subscription reconcile applied', $result);
        }
    } catch (\Throwable $e) {
        if (class_exists('BCC\\Core\\Log\\Logger')) {
            \BCC\Core\Log\Logger::warning('[bcc-trust] Helius subscription reconcile failed', [
                'error' => $e->getMessage(),
            ]);
        }
    }
});

// ── PR 7.1: THE NFT ENRICHMENT TICK IS RETIRED ──────────────────────────
//
// `bcc_nft_enrichment_tick` ran every five minutes, and its handler
// `NftEnrichmentService::runAllChains()` iterated EVERY active chain and
// called that chain's metadata provider for any row whose
// `collection_name` was NULL. No capability gate, no per-chain opt-in, no
// discovery-run row, nothing in the PR 7A ledger — and entirely
// independent of BCC_COSMWASM_DISCOVERY_ENABLED.
//
// ⚠ IT WAS ONLY DORMANT BY DATA, NOT BY DESIGN. A 2026-09-03 audit found
// zero pending rows on staging and production, so it woke every five
// minutes and did nothing. But an administrator-requested discovery scan
// emits `'collection_name' => $name` and that name is NULL whenever a
// CW-721's `contract_info` carries none — so the first scan that found an
// unnamed contract would have handed this loop provider work, on a chain
// CRON chose, minutes after the operator's single authorised action.
//
// The owner rule is that only an explicit administrator action may create
// discovery work; cron may claim, continue, retry or recover work an
// administrator created, but it may never choose a chain and invent it.
// A free-running five-minute loop that selects every active chain cannot
// satisfy that rule, so the schedule and the handler both go.
//
// The SERVICE is deliberately left in place — see the class docblock. Its
// removal is a separate decision with its own caller inventory, and future
// metadata retry belongs to an explicit administrator action or to an
// administrator-created discovery run, not to a new cron.

// V2 Phase 1 hardening: self-heal cron registration.
//
// ┌─ DO NOT REMOVE AS "REDUNDANT WITH ACTIVATION" ─────────────────┐
// │ This block looks duplicative of the schedule calls inside      │
// │ `bcc_trust_activate()`. It is not. The duplication is the      │
// │ fix.                                                           │
// │                                                                │
// │ History: the V2 Phase 1 NFT cron hooks (eth indexer, helius    │
// │ dedupe, enrichment) were originally scheduled ONLY in the      │
// │ activation hook. Phase 1a + 1c each added a new cron hook      │
// │ without triggering a reactivation. Result: on every site that  │
// │ updated the plugin via composer/git/SFTP (not via the WP       │
// │ admin's deactivate-then-activate flow), the new hooks never    │
// │ got scheduled. The empty `wp_bcc_chain_checkpoints` table was  │
// │ the only outward signal. The worker silently never ticked.     │
// │                                                                │
// │ Self-heal closes that gap: any drift is corrected on the next  │
// │ request after deployment. Removing this block re-opens the     │
// │ exact same silent-failure mode.                                │
// │                                                                │
// │ Cost: one `wp_next_scheduled()` lookup per self-healed hook    │
// │ per request — each a read of the autoloaded `cron` option, no  │
// │ DB query. The rare cold path (when something is actually       │
// │ missing) hits `wp_schedule_event` once per missing hook.       │
// └────────────────────────────────────────────────────────────────┘
//
// This path NEVER unschedules. Cleanup is owned by the plugin's
// deactivation hook (`bcc_trust_deactivate`).
add_action('plugins_loaded', static function (): void {
    \BCC\Trust\Onchain\Workers\NftEthIndexerWorker::register();
    // ⚠ PR 7.1: NftEnrichmentService::register() is NOT called here any
    // more, and must not be re-added. Self-healing a retired hook would
    // silently restore the free-running five-minute provider loop on the
    // very next request — the same failure shape as the CW-721 discovery
    // sweeps retired in PR 1. `bcc_nft_enrichment_tick` is now in the
    // cleanup-only list and is cleared by
    // includes/database/unschedule-automatic-nft-discovery.php.
    // NOTHING SCHEDULES CW-721 DISCOVERY, AND NOTHING MAY.
    // There is no longer anything to schedule: S8 deleted
    // CosmwasmDiscoveryWorker with the rest of the chain-wide scanner. The
    // note stays because the hazard it describes belongs to this BLOCK, not
    // to that class — a self-healing registration added here would run on
    // every request, which is exactly how the retired sweeps behaved.
    // Validator-messaging backlog delivery + its recovery sweep. Same
    // self-healing shape: registering from plugins_loaded means a hook
    // added by an update schedules itself without a reactivation.
    \BCC\Trust\Onchain\Workers\ValidatorMsgQueueWorker::register();

    // ⚠ S6: DiscoveryRunMaintenance::register() WAS CALLED HERE AND MUST NOT
    // COME BACK. Self-healing a retired hook would reschedule the five-minute
    // sweep on the very next request — the same failure shape the
    // NftEnrichmentService note above warns about. The hook is now in
    // `cleanup_only` and is cleared by
    // includes/database/unschedule-discovery-maintenance.php.
    //
    // The reasons it originally lived here are recorded because they are what
    // a future reader will weigh before re-adding it: the reaper was the only
    // thing that returned an expired lease, so an unscheduled sweep could let
    // one crashed run hold `uq_active` and block that (job_kind, chain)
    // indefinitely. That risk is accepted and is now moot — the surface that
    // created runs went in S4, and S8 deleted DiscoveryRunMaintenance itself
    // along with the ledger repository, so there is no sweep to schedule and
    // nothing left that could take a lease to strand.

    // Helius dedupe sweep has no host service class (its handler is the
    // inline closure above) so its schedule is inlined here. Same shape
    // as the two register() calls — guarded, additive, no clearing.
    if (!wp_next_scheduled('bcc_helius_dedupe_sweep')) {
        wp_schedule_event(time() + 60, 'bcc_five_minutes', 'bcc_helius_dedupe_sweep');
    }

    if (!wp_next_scheduled('bcc_helius_subscription_reconcile')) {
        wp_schedule_event(time() + 90 * MINUTE_IN_SECONDS, 'twicedaily', 'bcc_helius_subscription_reconcile');
    }

    // PR-8b — divergence-state sweep self-heal. Mirrors activation-time
    // schedule so installs that updated without reactivation pick up
    // the cron. Hot path: one autoloaded-option lookup per request.
    if (!wp_next_scheduled('bcc_trust_divergence_state_sweep')) {
        wp_schedule_event(time() + 2 * HOUR_IN_SECONDS, 'daily', 'bcc_trust_divergence_state_sweep');
    }

    // Slice E — daily attestation decay recompute self-heal. Decay is
    // time-dependent, so a target's attestation_bonus drifts even with no new
    // events; this re-synthesizes every active target. Offset 3h so it trails
    // the divergence sweep. Same anti-drift triple-redundancy idiom.
    if (!wp_next_scheduled('bcc_trust_daily_attestation_decay')) {
        wp_schedule_event(time() + 3 * HOUR_IN_SECONDS, 'daily', 'bcc_trust_daily_attestation_decay');
    }

    // §F2 hot-feed warm self-heal. NEW hook shipped WITHOUT a plugin
    // version bump (batch-release discipline), so CronService::
    // maybeReschedule() — gated on bcc_trust_cron_version vs
    // BCC_TRUST_VERSION — will NOT fire on an update-without-
    // reactivation. This guarded, additive schedule is what actually
    // lands the hook on such installs (the documented silent-drift
    // failure mode). Mirrors the scheduleAll() entry.
    if (!wp_next_scheduled('bcc_trust_feed_hot_warm')) {
        wp_schedule_event(time() + 60, 'bcc_one_minute', 'bcc_trust_feed_hot_warm');
    }

    // Slice 3 — nightly operator-reliability recompute self-heal. NEW hook;
    // a site updated without a reactivation would otherwise never schedule it
    // (the silent-drift failure mode documented above). Offset 4h so it trails
    // the attestation-decay sweep. Guarded + additive; mirrors scheduleAll().
    if (!wp_next_scheduled('bcc_attestor_reliability_sweep')) {
        wp_schedule_event(time() + 4 * HOUR_IN_SECONDS, 'daily', 'bcc_attestor_reliability_sweep');
    }

    // §J.12 — nightly elite-eligibility recompute self-heal. NEW hook; same
    // silent-drift class as the two above. Offset 5h so it trails the
    // reliability sweep (4h) and the attestation decay sweep (3h): the gate
    // reads attestation state, so evaluating before decay has settled would
    // just be re-run tomorrow. Guarded + additive; mirrors scheduleAll().
    if (!wp_next_scheduled('bcc_trust_elite_eligibility_sweep')) {
        wp_schedule_event(time() + 5 * HOUR_IN_SECONDS, 'daily', 'bcc_trust_elite_eligibility_sweep');
    }

    // Holder-group revoke (re-verification) sweep self-heal. This hook is
    // NEW — sites updated without a reactivation would otherwise never
    // schedule it (the exact silent-drift failure mode documented above
    // and in the V2 NFT cron-drift incident memory). Guarded + additive.
    if (!wp_next_scheduled(\BCC\Trust\Onchain\Services\NftGroupRevokeService::CRON_HOOK)) {
        wp_schedule_event(time() + 120 * MINUTE_IN_SECONDS, 'twicedaily', \BCC\Trust\Onchain\Services\NftGroupRevokeService::CRON_HOOK);
    }
    // F-14: weekly claim re-verify (report mode unless bcc_claim_reverify_mode = 'enforce').
    if (!wp_next_scheduled(\BCC\Trust\Onchain\Services\ClaimReverifySweepService::CRON_HOOK)) {
        wp_schedule_event(time() + 180 * MINUTE_IN_SECONDS, 'bcc_weekly', \BCC\Trust\Onchain\Services\ClaimReverifySweepService::CRON_HOOK);
    }
    // Validator relationships: page ownership align retries.
    if (!wp_next_scheduled(\BCC\Trust\Onchain\Services\PageOwnershipAligner::SWEEP_HOOK)) {
        wp_schedule_event(time() + 5 * MINUTE_IN_SECONDS, 'bcc_five_minutes', \BCC\Trust\Onchain\Services\PageOwnershipAligner::SWEEP_HOOK);
    }
    // Validator staff step-ups: daily bounded purge of expired rows.
    if (!wp_next_scheduled('bcc_validator_step_up_purge')) {
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'bcc_validator_step_up_purge');
    }
    if (!wp_next_scheduled(\BCC\Trust\Onchain\Services\RelationshipLogHealthCheck::HOOK)) {
        wp_schedule_event(time() + 2 * HOUR_IN_SECONDS, 'daily', \BCC\Trust\Onchain\Services\RelationshipLogHealthCheck::HOOK);
    }

    // Holder-group provision + reconcile self-heal. Same silent-drift class
    // as the revoke sweep above: these two were scheduled only in
    // bcc_trust_activate(), so a site updated via composer/git/SFTP (no
    // deactivate→reactivate) would never schedule them and holder-group
    // provisioning/reconciliation would silently never run. Guarded +
    // additive; mirrors the activation-side schedule exactly.
    if (!wp_next_scheduled('bcc_gated_group_provision')) {
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'bcc_gated_group_provision');
    }
    if (!wp_next_scheduled('bcc_gated_group_reconcile_sweep')) {
        wp_schedule_event(time() + 90 * MINUTE_IN_SECONDS, 'twicedaily', 'bcc_gated_group_reconcile_sweep');
    }

    // F-116 — on-chain signal refresh (daily) + bonus-application retry
    // (hourly) self-heal. Same silent-drift class: both were scheduled only
    // in bcc_trust_activate(), so a site whose cron entries were lost (a
    // cron-array reset, a migration, an update without reactivation) never
    // refreshed wallet signals or retried a failed bonus again, with nothing
    // reporting it. Guarded + additive; mirrors the activation-side schedule.
    if (!wp_next_scheduled('bcc_onchain_daily_refresh')) {
        wp_schedule_event(time(), 'daily', 'bcc_onchain_daily_refresh');
    }
    if (!wp_next_scheduled('bcc_onchain_retry_bonus')) {
        wp_schedule_event(time(), 'hourly', 'bcc_onchain_retry_bonus');
    }
}, 5);

// PR-8b — daily divergence-state sweep callback. Runs the worker;
// any per-target failure is contained inside `sweep()` (per the
// fire-and-forget posture documented in the service class). The
// summary is logged for cron-observability use.
add_action('bcc_trust_divergence_state_sweep', static function (): void {
    try {
        $summary = \BCC\Trust\Core\Plugin::instance()
            ->polarizationTransitionNotifier()
            ->sweep();
        \BCC\Core\Log\Logger::info('[bcc-trust] Divergence-state sweep complete', $summary);
    } catch (\Throwable $e) {
        // Belt-and-suspenders — sweep() itself swallows errors, but
        // a constructor/DI failure could escape. Log + drop.
        \BCC\Core\Log\Logger::warning('[bcc-trust] Divergence-state sweep callback failed', [
            'error' => $e->getMessage(),
        ]);
    }
});

// Slice E — daily attestation_bonus decay recompute. Decay is time-dependent,
// so a target's score drifts even with no new attestation events; this sweep
// re-synthesizes every target that holds an active attestation. Paginated +
// per-target isolated (a single failure → an `attestation_synthesis`
// DegradationMetric, never aborts the sweep). Keyset-paged and run under an
// advisory lock (F-93) — see AttestationScoreSynthesis::runDecaySweep().
add_action('bcc_trust_daily_attestation_decay', static function (): void {
    $run = (string) current_action(); // before the work: see CronHealthSnapshot::withhold()
    try {
        $summary = \BCC\Trust\Core\Plugin::instance()->attestationScoreSynthesis()->runDecaySweep();
        if ($summary['status'] === 'locked') {
            \BCC\Trust\Core\Services\CronHealthSnapshot::withhold($run);
        } elseif ($summary['status'] === 'read_failed') {
            \BCC\Trust\Core\Services\CronHealthSnapshot::recordFailure('bcc_trust_daily_attestation_decay', $run);
        }

        \BCC\Core\Log\Logger::info('[bcc-trust] Attestation decay sweep complete', $summary);
    } catch (\Throwable $e) {
        \BCC\Trust\Core\Services\CronHealthSnapshot::recordFailure('bcc_trust_daily_attestation_decay', $run);
        \BCC\Core\Log\Logger::warning('[bcc-trust] Attestation decay sweep callback failed', [
            'error' => $e->getMessage(),
        ]);
    }
});

add_action('bcc_gated_group_reconcile_sweep', function () {
    // F-93: bounded, rotated auto-join walk over opted-in holders, under a
    // single-runner lock, with the cursor saved AFTER each user and one
    // user's failure isolated. See NftGroupReconcileSweepService.
    try {
        $stats = \BCC\Trust\Onchain\OnchainPlugin::instance()
            ->nftGroupReconcileSweepService()
            ->sweep();
        if ($stats['users_touched'] > 0 || $stats['errored'] > 0) {
            \BCC\Core\Log\Logger::info('[bcc-trust] Holder-group reconcile sweep', $stats);
        }
    } catch (\Throwable $e) {
        \BCC\Core\Log\Logger::warning('[bcc-trust] Holder-group reconcile sweep failed', [
            'error' => $e->getMessage(),
        ]);
    }
});

// V2 (PR revoke): NFT-gated holder-group RE-VERIFICATION revoke sweep.
// Twicedaily. Re-derives eligibility for current members of every gated
// group and removes the ones we are CERTAIN no longer qualify
// (INELIGIBLE = real-zero across all wallets). UNKNOWN (provider outage /
// breaker-open) members are SKIPPED — never revoked on a hiccup. Bounded
// + rotated (see NftGroupRevokeService) so a single tick never does
// unbounded RPC and every member is eventually covered.
// F-278: a gated-group member who sells is re-checked within a minute.
// The indexer announces each lost holding; the listener schedules one
// re-check per affected (member, holder group). Zero-arg-safe closures:
// do_action can hand '' to a typed [class, method] callback.
add_action('bcc_nft_holding_lost', static function ($walletLinkId = 0, $chainId = 0, $contract = ''): void {
    \BCC\Trust\Onchain\Services\NftHoldingLostListener::onHoldingLost((int) $walletLinkId, (int) $chainId, (string) $contract);
}, 10, 3);
add_action(\BCC\Trust\Onchain\Services\NftGroupRevokeService::RECHECK_HOOK, static function ($userId = 0, $groupId = 0, $attempt = 0): void {
    \BCC\Trust\Onchain\Services\NftHoldingLostListener::runRecheck((int) $userId, (int) $groupId, (int) $attempt);
}, 10, 3);

// Communities that check has stopped, because unusually many members have no
// wallet: where staff see them.
add_filter('bcc_system_health', [\BCC\Trust\Onchain\Services\MissingWalletStop::class, 'addHealth']);
add_filter('bcc_admin_notifications', [\BCC\Trust\Onchain\Services\MissingWalletStop::class, 'addNotification']);

add_action(\BCC\Trust\Onchain\Services\NftGroupRevokeService::CRON_HOOK, function () {
    try {
        $stats = \BCC\Trust\Onchain\OnchainPlugin::instance()
            ->nftGroupRevokeService()
            ->sweep();
        // Always, also with nothing to report: without a line per run nobody
        // can tell a quiet run from one that never happened. Counts only.
        \BCC\Core\Log\Logger::info('[bcc-trust] Holder-group revoke sweep', $stats);
    } catch (\Throwable $e) {
        \BCC\Core\Log\Logger::warning('[bcc-trust] Holder-group revoke sweep failed', [
            'error' => $e->getMessage(),
        ]);
    }

    // Validator/delegator communities ride the SAME twicedaily hook with
    // their OWN rotation cursor (no new cron registration — deliberate).
    // Same three-outcome discipline: INELIGIBLE → leave + audit, UNKNOWN
    // → skip (never revoke on an LCD hiccup), owners never revoked, and
    // NO opt-out is written (re-delegate = instant re-qualify).
    // Separate try so one sweep's failure can't suppress the other.
    try {
        $validatorStats = \BCC\Trust\Onchain\OnchainPlugin::instance()
            ->validatorGroupRevokeService()
            ->sweep();
        // Always, also with nothing to report: without a line per run nobody
        // can tell a quiet run from one that never happened. Counts only.
        \BCC\Core\Log\Logger::info('[bcc-trust] Delegator-community revoke sweep', $validatorStats);
    } catch (\Throwable $e) {
        \BCC\Core\Log\Logger::warning('[bcc-trust] Delegator-community revoke sweep failed', [
            'error' => $e->getMessage(),
        ]);
    }
});

// F-14: weekly re-verify of verified claims. Report mode by default: it only
// audits what it WOULD revoke (claim_revoke_would_apply) until an admin sets
// bcc_claim_reverify_mode = 'enforce'. The continuation event finishes a
// budget-cut tick; both run the same sweep, which holds its own lock.
$bccClaimReverify = static function (): void {
    try {
        \BCC\Trust\Onchain\OnchainPlugin::instance()->claimReverifySweepService()->sweep();
    } catch (\Throwable $e) {
        \BCC\Core\Log\Logger::warning('[bcc-trust] Claim re-verify sweep failed', [
            'error' => $e->getMessage(),
        ]);
    }
};
add_action(\BCC\Trust\Onchain\Services\ClaimReverifySweepService::CRON_HOOK, $bccClaimReverify);
add_action(\BCC\Trust\Onchain\Services\ClaimReverifySweepService::CONTINUE_HOOK, $bccClaimReverify);

// Validator relationships: align a page's PeepSo ownership to its claims
// (one-off after a change, plus the bounded retry sweep). Cron only: no
// current user.
add_action(\BCC\Trust\Onchain\Services\PageOwnershipAligner::HOOK, static function ($pageId): void {
    \BCC\Trust\Onchain\Services\PageOwnershipAligner::align((int) $pageId);
});
add_action(\BCC\Trust\Onchain\Services\PageOwnershipAligner::SWEEP_HOOK, [\BCC\Trust\Onchain\Services\PageOwnershipAligner::class, 'sweep']);
// The bells for a committed validator relationship change. The listener
// and its accepted-args count live in the dispatcher so a test can run the
// registration itself: at six args the actor kind never arrives.
\BCC\Trust\Core\Services\NotificationDispatcher::registerRelationshipListener();
// A Solana node-key owner replaced by the owner key is also told by email
// (rev 3.13 §3). The mailer never throws.
add_action('bcc_validator_relationship_changed', static function (string $action, int $pageId, int $subjectUserId): void {
    if ($action === 'owner_superseded_by_owner_key') {
        \BCC\Trust\Core\Services\AccountSecurityMailer::validatorOwnerReplaced($subjectUserId, $pageId);
    }
}, 20, 3);
add_action(\BCC\Trust\Onchain\Services\RelationshipLogHealthCheck::HOOK, static function (): void {
    $run = (string) current_action(); // before the work: see CronHealthSnapshot::withhold()
    try {
        $result = \BCC\Trust\Onchain\Services\RelationshipLogHealthCheck::run();
        if ($result['status'] === 'incomplete') { // logged there; a broken chain is a check that worked
            \BCC\Trust\Core\Services\CronHealthSnapshot::recordFailure(\BCC\Trust\Onchain\Services\RelationshipLogHealthCheck::HOOK, $run);
        }
    } catch (\Throwable $e) {
        \BCC\Trust\Core\Services\CronHealthSnapshot::recordFailure(\BCC\Trust\Onchain\Services\RelationshipLogHealthCheck::HOOK, $run);
        \BCC\Core\Log\Logger::error('[bcc-trust] relationship log health check failed', ['error' => $e->getMessage()]);
    }
});

// Validator staff step-ups: purge rows that expired more than a day ago.
add_action('bcc_validator_step_up_purge', static function (): void {
    $run = (string) current_action(); // before the work: see CronHealthSnapshot::withhold()
    try {
        \BCC\Trust\Onchain\Services\ValidatorStepUpService::purgeExpired();
    } catch (\Throwable $e) {
        \BCC\Trust\Core\Services\CronHealthSnapshot::recordFailure('bcc_validator_step_up_purge', $run);
        \BCC\Core\Log\Logger::error('[bcc-trust] step-up purge failed', ['error' => $e->getMessage()]);
    }
});

// V2: when PeepSo evicts a user from a group via mod action, record a
// permanent opt-out so our reconcile sweep won't re-add a banned user.
// Only writes opt-out for our holder groups; ignores others.
//
// ┌─ Permanent-opt-out trap (DO NOT "simplify" away the guard) ─────────┐
// │ This listener fires on EVERY peepso_action_group_user_delete,       │
// │ including the leave() calls our own NftGroupRevokeService makes in  │
// │ cron. In cron there is no current user, so the                      │
// │ `$userId === get_current_user_id()` self-leave check below does NOT │
// │ match — without the system-revoke guard, our automated              │
// │ re-verification revoke would be mis-classified as a mod eviction    │
// │ and write a PERMANENT opt-out, locking the user out FOREVER even    │
// │ after they re-acquire the NFT. The guard flag lets us skip the      │
// │ permanent opt-out for OUR leaves while still writing it for genuine │
// │ PeepSo-UI mod removals.                                             │
// │                                                                     │
// │ Distinction test (the three paths through this listener):           │
// │   1. User leaves via the app  → $userId === current user → return   │
// │      early (REST endpoint already wrote a TTL'd opt-out).            │
// │   2. System revoke sweep      → $systemRevokeInProgress === true →   │
// │      return early, NO opt-out (user re-qualifies on re-acquire).     │
// │   3. Mod evicts via PeepSo UI → neither of the above → PERMANENT     │
// │      opt-out written (the intended behaviour — a banned user must    │
// │      not be auto-re-added).                                          │
// └─────────────────────────────────────────────────────────────────────┘
// F-261 / F-29: a block removes the member-to-member follows between the
// two members in BOTH directions, whichever door created it (BCC's
// MyBlocksEndpoint, or PeepSo's own UI). PeepSoBlockWriter and PeepSo both
// fire this on a NEW block. Idempotent: MyBlocksEndpoint also severs (to
// clean up a block that predates F-29 on a repeat attempt), and the second
// pass finds nothing left. A failure is logged, never thrown — the block is
// already recorded.
add_action('peepso_user_blocked', static function ($args): void {
    $from = is_array($args) ? (int) ($args['from'] ?? 0) : 0;
    $to   = is_array($args) ? (int) ($args['to'] ?? 0) : 0;
    if ($from <= 0 || $to <= 0 || $from === $to) {
        return;
    }
    try {
        \BCC\Trust\Core\Plugin::instance()->watchingService()->severFollowsBetween($from, $to);
    } catch (\Throwable $e) {
        \BCC\Core\Log\Logger::error('[bcc-trust] peepso_user_blocked: removing follows failed', [
            'from'  => $from,
            'to'    => $to,
            'error' => $e->getMessage(),
        ]);
    }
}, 10, 1);

add_action('peepso_action_group_user_delete', function ($groupId, $userId) {
    $groupId = (int) $groupId;
    $userId  = (int) $userId;
    if ($groupId <= 0 || $userId <= 0) {
        return;
    }
    if (\BCC\Trust\Onchain\Services\NftGroupRevokeService::$systemRevokeInProgress) {
        // Path 2: our automated re-verification revoke. NOT a mod
        // eviction — skip the permanent opt-out so the user can rejoin
        // the instant they re-acquire the gating NFT (or re-delegate).
        // ValidatorGroupRevokeService sets this SAME flag around its own
        // leave() calls, so delegator communities get identical
        // protection from the permanent-opt-out trap.
        return;
    }
    if ($userId === get_current_user_id()) {
        // Path 1: voluntary leave (user removed self via UI) — TTL'd
        // opt-out is recorded by the REST endpoint or the gate service.
        // Skip here to avoid double-writing the opt-out timestamp.
        return;
    }
    // Path 3: mod-initiated eviction via the PeepSo UI. Applies to BOTH
    // gated kinds — the opt-out map is group-id-keyed and kind-agnostic,
    // so a delegator community evicting a member must stick exactly like
    // a holder group does (otherwise the next join re-admits a banned
    // user the moment they still delegate).
    //
    // F-487: the kind is a TRI-STATE read. Only a trusted "neither" skips
    // the block; an unreadable kind records it anyway. The opt-out map is
    // group-id-keyed and consulted by the gated join doors alone, so for a
    // plain group the entry is inert, while skipping it for a gated group
    // would re-admit the evicted member the moment they still qualify.
    $holders    = \BCC\Trust\Onchain\Repositories\GatedGroupRepository::isHoldersGroupOrUnknown($groupId);
    $delegators = \BCC\Trust\Onchain\Repositories\ValidatorGroupRepository::isDelegatorCommunityOrUnknown($groupId);
    if ($holders === false && $delegators === false) {
        return; // Neither a holder group nor a delegator community.
    }
    if ($holders === null || $delegators === null) {
        \BCC\Core\Log\Logger::warning('[bcc-trust] group kind unreadable on eviction; recording the rejoin block regardless', [
            'group_id' => $groupId,
            'user_id'  => $userId,
        ]);
    }
    // A rejoin block that cannot be recorded now is audited and retried
    // (NftGroupGateService::recordEvictionRejoinBlock).
    \BCC\Trust\Onchain\OnchainPlugin::instance()
        ->nftGroupGateService()
        ->recordEvictionRejoinBlock($userId, $groupId);
}, 10, 2);

// The rejoin block's retry: one single event per attempt, scheduled by
// recordEvictionRejoinBlock() itself, which also decides when to stop.
add_action(
    \BCC\Trust\Onchain\Services\NftGroupGateService::REJOIN_BLOCK_RETRY_HOOK,
    static function ($userId, $groupId, $attempt): void {
        \BCC\Trust\Onchain\OnchainPlugin::instance()
            ->nftGroupGateService()
            ->recordEvictionRejoinBlock((int) $userId, (int) $groupId, (int) $attempt);
    },
    10,
    3
);

function bcc_trust_schedule_cron_jobs() {
    \BCC\Trust\Core\Services\CronService::scheduleAll();
}

// Schedule health, on ordinary requests rather than on cron.
//
// This used to be admin_init only, which meant the schedule was only ever
// repaired if a human opened wp-admin. On a headless install that can be days.
// It must not hang off WP-Cron either — missing cron state is precisely what
// it repairs, so a cron-driven healer cannot fix the case that matters.
//
// `init` fires for front-end, REST and admin requests alike. The work behind
// it is a single autoloaded option read unless the version changed or the
// hourly drift check is due, so the added cost on a normal request is
// negligible. admin_init stays as well: it runs after init, and keeping it
// means an operator loading wp-admin still gets the immediate version-change
// path even if something short-circuits init.
add_action('init', function () {
    \BCC\Trust\Core\Services\CronService::maybeReschedule();
}, 99);

add_action('admin_init', function () {
    \BCC\Trust\Core\Services\CronService::maybeReschedule();
});

if (is_admin()) {
    add_action('admin_notices', [\BCC\Trust\Core\Services\CronService::class, 'systemRequirementsNotice']);
}

\BCC\Trust\Core\Services\CronService::registerCacheInvalidation();

/*
|--------------------------------------------------------------------------
| SERVICELOCATOR FILTERS (bcc-core cross-plugin contracts)
|--------------------------------------------------------------------------
*/

add_filter('bcc.resolve.dispute_adjudication', function ($service = null) {
    if ($service instanceof \BCC\Core\Contracts\DisputeAdjudicationInterface) {
        return $service;
    }
    return \BCC\Trust\Core\Plugin::instance()->disputeAdjudicator();
});

add_filter('bcc.resolve.trust_read_service', function ($service = null) {
    if ($service instanceof \BCC\Core\Contracts\TrustReadServiceInterface) {
        return $service;
    }
    return \BCC\Trust\Core\Plugin::instance()->trustReadService();
});

add_filter('bcc.resolve.score_contributor', function ($service = null) {
    if ($service instanceof \BCC\Core\Contracts\ScoreContributorInterface) {
        return $service;
    }
    return \BCC\Trust\Core\Plugin::instance()->scoreContributorService();
});

add_filter('bcc.resolve.score_read_service', function ($service = null) {
    if ($service instanceof \BCC\Core\Contracts\ScoreReadServiceInterface) {
        return $service;
    }
    return \BCC\Trust\Core\Plugin::instance()->scoreReadService();
});

add_filter('bcc.resolve.page_owner_resolver', function ($service = null) {
    if ($service instanceof \BCC\Core\Contracts\PageOwnerResolverInterface) {
        return $service;
    }
    return \BCC\Trust\Core\Plugin::instance()->pageOwnerResolver();
});

add_filter('bcc.resolve.trending_data', function ($service = null) {
    if ($service instanceof \BCC\Core\Contracts\TrendingDataInterface) {
        return $service;
    }
    return new \BCC\Trust\Core\Application\TrendingDataService();
});

add_filter('bcc.resolve.recalc_queue_read', function ($service = null) {
    if ($service instanceof \BCC\Core\Contracts\RecalcQueueReadInterface) {
        return $service;
    }
    return new \BCC\Trust\Core\Application\RecalcQueueReadService(
        \BCC\Trust\Core\Plugin::instance()->scoreRepository()
    );
});

// Onchain service providers — registered at top level so the
// ServiceLocator pre-warm below picks them up before freeze.
add_filter('bcc.resolve.wallet_link_read', function ($service = null) {
    if ($service instanceof \BCC\Core\Contracts\WalletLinkReadInterface) {
        return $service;
    }
    return new \BCC\Trust\Onchain\Services\WalletLinkReadService();
});

add_filter('bcc.resolve.wallet_link_write', function ($service = null) {
    if ($service instanceof \BCC\Core\Contracts\WalletLinkWriteInterface) {
        return $service;
    }
    return new \BCC\Trust\Onchain\Services\WalletLinkWriteService();
});

add_filter('bcc.resolve.wallet_signal_write', function ($service = null) {
    if ($service instanceof \BCC\Core\Contracts\WalletSignalWriteInterface) {
        return $service;
    }
    return new \BCC\Trust\Onchain\Services\WalletSignalWriteService();
});

add_filter('bcc.resolve.onchain_data_read', function ($service = null) {
    if ($service instanceof \BCC\Core\Contracts\OnchainDataReadInterface) {
        return $service;
    }
    return new \BCC\Trust\Onchain\Services\OnchainDataReadService();
});

add_filter('bcc.resolve.chain_read', function ($service = null) {
    if ($service instanceof \BCC\Core\Contracts\ChainReadInterface) {
        return $service;
    }
    return new \BCC\Trust\Onchain\Services\ChainReadService();
});

add_filter('bcc.resolve.validator_chain_read', function ($service = null) {
    if ($service instanceof \BCC\Core\Contracts\ValidatorChainReadInterface) {
        return $service;
    }
    return new \BCC\Trust\Onchain\Services\ValidatorChainReadService();
});

/*
|--------------------------------------------------------------------------
| PRE-WARM SERVICELOCATOR CACHE (before ServiceLocator::freeze)
|--------------------------------------------------------------------------
*/

\BCC\Core\ServiceLocator::resolveDisputeAdjudication();
\BCC\Core\ServiceLocator::resolveTrustReadService();
\BCC\Core\ServiceLocator::resolveScoreContributor();
\BCC\Core\ServiceLocator::resolveScoreReadService();
\BCC\Core\ServiceLocator::resolvePageOwnerResolver();
\BCC\Core\ServiceLocator::resolveTrendingData();
\BCC\Core\ServiceLocator::resolveWalletLinkRead();
\BCC\Core\ServiceLocator::resolveWalletLinkWrite();
\BCC\Core\ServiceLocator::resolveWalletSignalWrite();
\BCC\Core\ServiceLocator::resolveOnchainDataRead();
\BCC\Core\ServiceLocator::resolveChainRead();
\BCC\Core\ServiceLocator::resolveRecalcQueueRead();
// An older bcc-core has neither the contract nor its resolver: search results
// then carry no chain name.
if (interface_exists(\BCC\Core\Contracts\ValidatorChainReadInterface::class)) {
    \BCC\Core\ServiceLocator::resolveValidatorChainRead();
}

/*
|--------------------------------------------------------------------------
| QUEST SYSTEM HOOKS
|--------------------------------------------------------------------------
*/

add_action('init', function () {
    $questService = \BCC\Trust\Core\Plugin::instance()->questProgressService();

    add_action('bcc_trust_quest_signal', [$questService, 'onQuestSignal'], 10, 2);

    add_action('bcc_trust_quest_signal_revoke', function (int $userId, string $slug) use ($questService) {
        if ($userId > 0) {
            $questService->revoke($userId, $slug);
        }
    }, 10, 2);

    add_action('bcc_trust_vote_cast', [$questService, 'onVoteCast'], 20, 3);

    // Bridge wallet verification → connect_wallet quest. Hooks the domain
    // event (not a single controller) so BOTH the Core REST wallet-link path
    // and the Onchain AJAX path award the quest. onQuestSignal re-validates via
    // QuestValidator::validateWalletConnected (checks for a verified wallet
    // link) before awarding, so a spurious or duplicate signal is a safe no-op.
    add_action('bcc_wallet_verified', function ($userId) {
        $userId = (int) $userId;
        if ($userId > 0) {
            do_action('bcc_trust_quest_signal', $userId, 'connect_wallet');
        }
    }, 10, 1);

    // Symmetric revoke: when a wallet is disconnected AND the user has no
    // verified wallets left, revoke the quest (mirrors GitHub/X unlink).
    // bcc_wallet_disconnected fires AFTER the row is deleted, so the wallet list
    // is read in its post-removal state. A user with other linked wallets
    // keeps the quest, and so does one whose wallets can't be read now: the
    // clean-up job (WalletRemovalCleanup) checks again.
    add_action('bcc_wallet_disconnected', function ($userId) {
        $userId = (int) $userId;
        if ($userId <= 0) {
            return;
        }
        try {
            \BCC\Trust\Onchain\Services\WalletRemovalCleanup::settleQuest($userId);
        } catch (\Throwable $e) {
            // Could not tell: leave the quest state untouched.
        }
    }, 10, 1);
}, 20);

/*
|--------------------------------------------------------------------------
| DOMAIN EVENTS (cross-plugin write operations via actions)
|--------------------------------------------------------------------------
*/

add_action('bcc.trust.recalculate_score', function (int $pageId): void {
    // Never throws: VoteService::recalculateScoreOrRequeue() catches
    // \Throwable, logs at error and re-flags the page for the cron (F-110).
    \BCC\Trust\Core\Plugin::instance()->voteService()->recalculateScoreOrRequeue($pageId);
});

// Admin report penalty — asked for by the disputes admin panel.
//
// F-310 (M1): a FILTER that answers whether the penalty landed. It was an
// action that caught and logged every failure, so the panel reported
// "Report marked as penalized" while the score was unchanged. With no
// listener the filter's default (false) is returned, so Penalize fails
// closed.
add_filter('bcc.trust.admin_report_penalty_applied', function (bool $applied, int $userId, int $points, string $reason): bool {
    try {
        // Architecture A: the penalty lands on the member's self-page.
        // applyPenalty accumulates penalty_adjustment (a negative delta) and
        // recomputes total_score + reputation_tier inline. Magnitude semantics
        // preserved: always a negative score change of abs($points).
        $pageId = \BCC\Trust\Core\Plugin::instance()
            ->memberSelfPageService()
            ->ensureSelfPage($userId);
        if ($pageId <= 0) {
            \BCC\Core\Log\Logger::error('[bcc-trust] admin_report_penalty_failed', [
                'user_id' => $userId,
                'points'  => $points,
                'error'   => 'no self-page for the reported member',
            ]);
            return false;
        }
        $updated = \BCC\Trust\Core\Plugin::instance()
            ->scoreRepository()
            ->applyPenalty($pageId, (float) (-1 * abs($points)));
        if ($updated <= 0) {
            // No score row: nothing landed. Say so instead of "penalized".
            \BCC\Core\Log\Logger::error('[bcc-trust] admin_report_penalty_failed', [
                'user_id' => $userId,
                'points'  => $points,
                'page_id' => $pageId,
                'error'   => 'no score row was updated',
            ]);
            return false;
        }
        return true;
    } catch (\Throwable $e) {
        \BCC\Core\Log\Logger::error('[bcc-trust] admin_report_penalty_failed', [
            'user_id' => $userId,
            'points'  => $points,
            'reason'  => $reason,
            'error'   => $e->getMessage(),
        ]);
        return false;
    }
}, 10, 4);

/*
|--------------------------------------------------------------------------
| HEADLESS-FRONTEND BRIDGES (CORS + Bearer-JWT auth)
|--------------------------------------------------------------------------
| BearerAuth → reads `Authorization: Bearer <jwt>`, verifies via
|              JwtToken (HS256 + wp_salt('auth')), and authenticates
|              the request as the JWT's user_id claim. WP cookie auth
|              wins when both are present (same-origin admin tooling;
|              on a bcc route only an admin may be signed in that way,
|              see WordPressSignInGate).
|
| CorsHandler → the SINGLE CORS authority for every WordPress REST
|               route, gated by BCC_FRONTEND_ORIGIN (parsed by
|               FrontendOrigin). It removes core's `rest_send_cors_headers`
|               — which reflected any Origin with credentials on every
|               route — and never emits Allow-Credentials itself. Same-origin
|               only when the constant is undefined.
|
| EdgeCache   → excludes every BCC REST response from the LiteSpeed
|               edge cache (Origin-variant CORS hazard — see the class
|               docblock; owner-directed 2026-08-06).
*/

\BCC\Trust\Core\Support\BearerAuth::register();
\BCC\Trust\Core\Support\CorsHandler::register();
\BCC\Trust\Infrastructure\EdgeCache::init();

// Security review 2026-11-18 (H2): members sign in at the app only.
// wp-login.php / XML-RPC refuse member accounts, wp-admin sends members
// away, admin-ajax and PeepSo's /peepsoajax/ refuse them (2026-11-19),
// and a member on a bcc route must be authenticated by the bearer token
// (never a WordPress cookie or application password); see
// WordPressSignInGate.
\BCC\Trust\Core\Security\WordPressSignInGate::register();

// Deleting an account never hands a member's content, or a claimed page, to
// another account: wp-admin, WP-CLI and WordPress's own REST route.
\BCC\Trust\Core\Security\ContentHandoverGate::register();

// Security review 2026-11-19: WordPress's own front end on the cms host
// serves no feeds (they 301 to the app), names no WordPress version and
// links no feeds from its head; see WordPressFrontEndGate.
\BCC\Trust\Core\Security\WordPressFrontEndGate::register();

// F-581: PeepSo's data-export queue stays closed; BCC handles data requests.
// See PeepSoDataExportQueue.
\BCC\Trust\Core\Security\PeepSoDataExportQueue::register();

// F-305: suspended members are signed in READ-ONLY. One gate refuses every
// BCC write from a known-suspended member, except an explicit allow-list
// (auth, appeal, prefs, push unsubscribe, blocks, password change); see
// SuspendedWriteGate.
\BCC\Trust\Core\Security\SuspendedWriteGate::register();
\BCC\Trust\Core\Integration\PeepSoBanListener::register(); // a ban in PeepSo counts as a suspension

// Security review 2026-11-18: non-admins may call BCC's own REST namespaces
// only, reads included (signed out: also RestRouteAllowlist::EXEMPT_ROUTES,
// none today), and only admins get application passwords. A member's bearer
// token reaches every REST route, and core's let it change the account's
// password or email around every BCC step-up; see RestRouteAllowlist.
\BCC\Trust\Core\Security\RestRouteAllowlist::register();

// One press of "send" stores one text, also when the request arrives twice; see SendOnce.
\BCC\Trust\Core\Support\SendOnce::register();

// Validator announcements, unit A1 (api-contract-v1.md §4.32): the private
// `bcc_announcement` post type plus the four guards that stop WordPress's
// own comment surfaces serving announcement comments.
//
// ⚠ Registered at file load and UNCONDITIONALLY — deliberately NOT behind
// `bcc_announcements_enabled`. §4.32.10: turning the feature off must never
// *open* the bypass surface, so the switch gates routes and surfaces and
// never gates a guard. A filter added later than its consumer runs is a
// filter that did not apply.
//
// Inert by construction: there are no routes, no service and no writer, so
// nothing can create an announcement. The type exists and the guards are
// live; that is the whole of A1.
\BCC\Trust\Core\Announcements\AnnouncementPostType::register();
// §4.32.17 reconciler arm C — the publication-time authority re-check.
// ⚠⚠ REGISTERED AT BOOT, NOT IN registerRoutes(). Its first placement was
// inside the REST route registration, which meant it only ever hooked during
// a REST request — and wp-cron is NOT a REST request, so on the real
// scheduled path the guard would never have fired at all. The cron probe
// caught it with has_action() returning false.
// ⚠ Registered UNCONDITIONALLY, outside the feature switch: it must close a
// scheduled row whose claim lapsed even if the feature is turned off between
// scheduling and the due instant. Turning the feature off must never OPEN a
// publication path.
\BCC\Trust\Core\Announcements\AnnouncementPublicationGuard::register();

// Security review 2026-11-18: BCC's password rules (the 8-character minimum
// and the breach check) on WordPress's own password paths too: the core
// reset form, wp-admin profile / user-edit / user-new, and core REST user
// writes. See CorePasswordPolicy.
\BCC\Trust\Core\Security\CorePasswordPolicy::register();

// §K2 / §G1: hook PeepSo's user-search filter so users hidden from search
// (hide_from_search, which /me/privacy's discovery_optout aliases since
// F-257) are excluded from search results.
// Registered at file load (top-level) so the filter is in place by the
// time PeepSo's UserSearch fires — before any REST or AJAX request.
\BCC\Trust\Core\Support\PrivacySettings::registerSearchFilter();

// D1: PeepSo's computed member name never contains the login, so its
// "use name everywhere" aggressive mode can't write the login back into
// wp_users.display_name. See PeepSoNameParts.
\BCC\Trust\Core\Support\PeepSoNameParts::register();

// §F-182: drop suspended members out of PeepSo-driven user listings, so
// the member directory cannot list someone whose profile answers 403.
// ⚠ Top-level for the same reason as the line above and the publication
// guard further up: inside registerRoutes() this would hook only during a
// REST request, and any non-REST listing would keep showing them.
\BCC\Trust\Core\Support\ProfileAccess::registerListingFilter();

/*
|--------------------------------------------------------------------------
| ROUTE REGISTRATION (consolidated via Plugin container)
|--------------------------------------------------------------------------
*/

add_action('rest_api_init', function () {
    \BCC\Trust\Core\Plugin::instance()->registerRoutes();
});

/*
|--------------------------------------------------------------------------
| ONCHAIN DOMAIN BOOT (plugins_loaded — bcc-core deps guaranteed)
|--------------------------------------------------------------------------
| Mirrors the original bcc-onchain-signals.php plugins_loaded hook: runs
| at priority 20 so bcc-core and Trust Core services (priority 5) have
| already registered. Wires chain-refresh + wallet controller init,
| cron handlers, domain events, REST routes, and admin triggers/settings.
*/

add_action('plugins_loaded', function (): void {
    if (!class_exists('BCC\\Core\\PeepSo\\PeepSo') || !class_exists('BCC\\Core\\DB\\DB')) {
        add_action('admin_notices', function () {
            printf(
                '<div class="notice notice-error"><p><strong>%s</strong> %s</p></div>',
                esc_html('BCC Trust (Onchain)'),
                esc_html('requires the BCC Core plugin to be installed and active.')
            );
        });
        return;
    }

    \BCC\Trust\Onchain\Services\ChainRefreshService::init();
    \BCC\Trust\Onchain\Controllers\WalletController::init();

    // Cron hooks.
    add_action('bcc_onchain_daily_refresh', [\BCC\Trust\Onchain\Services\SignalRefreshService::class, 'dailyRefresh']);
    add_action('bcc_onchain_refresh_batch', [\BCC\Trust\Onchain\Services\SignalRefreshService::class, 'processBatch']);
    add_action('bcc_onchain_refresh_page',  [\BCC\Trust\Onchain\Services\SignalRefreshService::class, 'refreshPage']);
    add_action('bcc_onchain_retry_bonus',   [\BCC\Trust\Onchain\Services\BonusRetryService::class,    'processAll']);

    // Look for what removed wallets left behind (counts only). BEFORE the
    // refresh: that one can use up the request's time, this one stops itself
    // after a few seconds.
    add_action('bcc_onchain_daily_refresh', [\BCC\Trust\Onchain\Services\WalletLeftoverCheck::class, 'run'], 5);

    // Prune quarantined bonus entries (>14 days or >100 rows) on daily refresh.
    add_action('bcc_onchain_daily_refresh', [\BCC\Trust\Onchain\Services\BonusRetryService::class, 'pruneQuarantine'], 20);

    // F-65 part B: prune old balance-0 holdings tombstones (bounded; see
    // NftHoldingsRepository::pruneTombstones() for the lateness bound).
    //
    // ⚠ A CLOSURE, NOT [class, 'pruneTombstones']. do_action() with no
    // arguments still passes ONE argument, '', to a callback registered with
    // the default accepted_args = 1 — and '' into `int $limit` is a TypeError
    // that would take down every later bcc_onchain_daily_refresh callback.
    // The closure takes nothing and calls with the default limit; the catch
    // keeps a prune failure from reaching its siblings either.
    add_action('bcc_onchain_daily_refresh', static function (): void {
        try {
            $limit   = \BCC\Trust\Onchain\Repositories\NftHoldingsRepository::TOMBSTONE_PRUNE_LIMIT;
            $removed = \BCC\Trust\Onchain\Repositories\NftHoldingsRepository::pruneTombstones($limit);
            if (class_exists('BCC\\Core\\Log\\Logger')) {
                \BCC\Core\Log\Logger::info('[bcc-trust] holdings tombstones pruned', ['removed' => $removed, 'limit' => $limit]);
                if ($removed >= $limit) {
                    // More old tombstones than one run removes: a build-up.
                    \BCC\Core\Log\Logger::warning('[bcc-trust] holdings tombstone prune hit its cap; more remain', ['limit' => $limit]);
                }
            }
        } catch (\Throwable $e) {
            if (class_exists('BCC\\Core\\Log\\Logger')) {
                \BCC\Core\Log\Logger::warning('[bcc-trust] holdings tombstone prune failed', ['error' => $e->getMessage()]);
            }
        }
    }, 30);

    // Domain event hooks.
    add_action('bcc_onchain_claim_verified', [\BCC\Trust\Onchain\Services\BonusService::class, 'applyClaimBonus'], 10, 4);

    // Schedule wallet seed as async cron event — external API calls must
    // not block the wallet-verify AJAX response (10s+ timeout per chain).
    add_action('bcc_wallet_verified', function (int $userId, string $chain, string $address): void {
        \BCC\Core\Cron\AsyncDispatcher::enqueueAsync(
            'bcc_onchain_seed_wallet',
            [$userId, $chain, $address],
            'bcc-onchain'
        );
    }, 10, 3);

    add_action('bcc_onchain_seed_wallet', function (int $userId, string $chain, string $address): void {
        try {
            \BCC\Trust\Onchain\Services\WalletSeedService::onWalletVerified($userId, $chain, $address);
        } catch (\Throwable $e) {
            if (class_exists('BCC\\Core\\Log\\Logger')) {
                \BCC\Core\Log\Logger::warning('[bcc-trust] wallet seed failed, will retry on cron', [
                    'user_id' => $userId, 'chain' => $chain, 'error' => $e->getMessage(),
                ]);
            }
        }
    }, 10, 3);

    // Wallet disconnect: revoke claims + recalc bonus.
    add_action('bcc_wallet_disconnected', function (int $userId, string $chainSlug, string $walletAddress): void {
        try {
            \BCC\Trust\Onchain\Services\BonusService::handleWalletDisconnect($userId, $chainSlug, $walletAddress);
        } catch (\Throwable $e) {
            if (class_exists('BCC\\Core\\Log\\Logger')) {
                \BCC\Core\Log\Logger::warning('[bcc-trust] claim revocation failed on disconnect', [
                    'user_id' => $userId, 'error' => $e->getMessage(),
                ]);
            }
        }
    }, 10, 3);

    // Stored by the removal itself; finishes whatever the listeners left.
    add_action(
        \BCC\Trust\Onchain\Services\WalletRemovalCleanup::HOOK,
        [\BCC\Trust\Onchain\Services\WalletRemovalCleanup::class, 'run'],
        10,
        5
    );
    add_action(
        \BCC\Trust\Onchain\Services\WalletRemovalCommunityCheck::HOOK,
        [\BCC\Trust\Onchain\Services\WalletRemovalCommunityCheck::class, 'run'],
        10,
        3
    );

    // Bounded backoff for the Helius subscribe/unsubscribe async jobs.
    // Overridable via wp-config for ops tuning.
    if (!defined('BCC_HELIUS_SUBSCRIBE_MAX_RETRIES')) {
        define('BCC_HELIUS_SUBSCRIBE_MAX_RETRIES', 3);
    }

    // V2 Phase 1b: Solana wallet → Helius shared-webhook subscription
    // membership. Per spike 2: one shared webhook handles up to 100k
    // addresses; we just PATCH the address list on link/unlink.
    // Done in a fire-and-forget async dispatch so wallet-verify AJAX
    // never blocks on a Helius API call.
    add_action('bcc_wallet_verified', function (int $userId, string $chainSlug, string $walletAddress): void {
        if ($chainSlug !== 'solana') {
            return;
        }
        \BCC\Core\Cron\AsyncDispatcher::enqueueAsync(
            'bcc_helius_subscribe_wallet',
            [$userId, $walletAddress],
            'bcc-onchain'
        );
    }, 10, 3);

    add_action('bcc_helius_subscribe_wallet', function (int $userId, string $walletAddress, int $attempt = 0): void {
        $chain = \BCC\Trust\Onchain\Repositories\ChainRepository::getBySlug('solana');
        if ($chain === null) {
            return;
        }
        $walletLinkId = \BCC\Trust\Onchain\Repositories\WalletRepository::findIdByUserChainAddress(
            $userId,
            (int) $chain->id,
            $walletAddress
        );
        if ($walletLinkId <= 0) {
            return;
        }
        if (\BCC\Trust\Onchain\Services\HeliusSubscriptionManager::addAddress($walletLinkId, $walletAddress)) {
            return;
        }
        // addAddress returns false (not throws) on a transient Helius
        // fetch/patch error, so Action Scheduler won't retry on its own and
        // the subscription would be silently lost. Re-enqueue with linear
        // backoff, bounded; the twice-daily reconcile cron
        // (bcc_helius_subscription_reconcile) is the ultimate backstop if
        // every retry fails.
        if ($attempt < BCC_HELIUS_SUBSCRIBE_MAX_RETRIES) {
            \BCC\Core\Cron\AsyncDispatcher::scheduleSingle(
                time() + (($attempt + 1) * 120),
                'bcc_helius_subscribe_wallet',
                [$userId, $walletAddress, $attempt + 1],
                'bcc-onchain'
            );
            return;
        }
        if (class_exists('BCC\\Core\\Log\\Logger')) {
            \BCC\Core\Log\Logger::warning('[bcc-trust] Helius subscribe failed after retries; reconcile cron will backstop', [
                'user_id'        => $userId,
                'wallet_link_id' => $walletLinkId,
                'attempts'       => $attempt + 1,
            ]);
        }
    }, 10, 3);

    // $_userId is unused by this handler — the do_action signature is
    // (userId, chainSlug, walletAddress) and PHP positional binding
    // requires the slot stay in place. The leading underscore signals
    // "intentionally unused" to linters.
    add_action('bcc_wallet_disconnected', function (int $_userId, string $chainSlug, string $walletAddress): void {
        if ($chainSlug !== 'solana') {
            return;
        }
        // bcc_wallet_disconnected fires AFTER WalletRepository::delete()
        // (see WalletIdentityService::unlinkWallet at bcc-core), so the
        // wallet_links row is already gone by the time we get here.
        // Pass walletLinkId = 0 — removeAddress recognises the
        // already-deleted-row case and only does remote PATCH cleanup.
        \BCC\Core\Cron\AsyncDispatcher::enqueueAsync(
            'bcc_helius_unsubscribe_wallet',
            [0, $walletAddress],
            'bcc-onchain'
        );
    }, 10, 3);

    add_action('bcc_helius_unsubscribe_wallet', function (int $walletLinkId, string $walletAddress, int $attempt = 0): void {
        if (\BCC\Trust\Onchain\Services\HeliusSubscriptionManager::removeAddress($walletLinkId, $walletAddress)) {
            return;
        }
        // Same transient-failure handling as subscribe: a dropped unsubscribe
        // leaves a stale address on the shared webhook. Bounded backoff retry,
        // with the reconcile cron as the backstop.
        if ($attempt < BCC_HELIUS_SUBSCRIBE_MAX_RETRIES) {
            \BCC\Core\Cron\AsyncDispatcher::scheduleSingle(
                time() + (($attempt + 1) * 120),
                'bcc_helius_unsubscribe_wallet',
                [$walletLinkId, $walletAddress, $attempt + 1],
                'bcc-onchain'
            );
            return;
        }
        if (class_exists('BCC\\Core\\Log\\Logger')) {
            \BCC\Core\Log\Logger::warning('[bcc-trust] Helius unsubscribe failed after retries; reconcile cron will backstop', [
                'wallet_link_id' => $walletLinkId,
                'attempts'       => $attempt + 1,
            ]);
        }
    }, 10, 3);

    // User deletion: the on-chain signals. NFT holdings, NFT selections,
    // claims and wallet links are cleaned up by
    // UserLifecycleService::onUserDelete(), in the order they need: holdings
    // before the wallet links they join through, and each verified claim
    // revoked through the audited path (its page released) before the claim
    // rows are purged (F-521). They are not repeated here: a second, bare
    // claim delete would depend on hook order to keep that guarantee.
    add_action('delete_user', function (int $userId): void {
        \BCC\Trust\Onchain\Repositories\SignalRepository::deleteForUser($userId);
    }, 10, 1);

    // REST API.
    add_action('rest_api_init', [\BCC\Trust\Onchain\Controllers\SignalController::class, 'registerRoutes']);
    add_action('rest_api_init', [\BCC\Trust\Onchain\Controllers\NftSelectionController::class, 'register_rest_routes']);
    // V2 Phase 1b: Helius webhook receiver. Always-200 + tx_signature
    // dedupe — see HeliusWebhookEndpoint for the auth + replay model.
    add_action('rest_api_init', [\BCC\Trust\Onchain\REST\HeliusWebhookEndpoint::class, 'register']);

    // Hostinger-shared cron compat: signed POST relay invoked by
    // Vercel Cron at the 1-min cadence the WP-Cron registration
    // assumes. Auth via X-Bcc-Internal header against
    // BCC_INTERNAL_CRON_SECRET. WP-Cron remains registered as a
    // fallback — per-chain AdvisoryLock makes duplicate ticks a
    // no-op. See IndexerTickEndpoint for the auth + idempotency
    // rationale.
    add_action('rest_api_init', [\BCC\Trust\Onchain\REST\IndexerTickEndpoint::class, 'register']);

    // Manual cron triggers (admin only, CSRF-protected).
    //
    // Batch 1 (safety hardening): these were four GET query-param triggers
    // handled by an anonymous admin_init closure. A refresh, a link prefetch
    // or a restored tab replayed a synchronous all-chains sweep, and three of
    // the four had no confirmation. They are now POST-only, operation-scoped-
    // nonce, audited, PRG handlers in a named, testable class. The result
    // notice moved onto ChainsPage, which reads it from the redirect args.
    \BCC\Trust\Onchain\Admin\ChainSweepActions::register();

    // Admin settings pages.
    add_action('admin_menu', function () {
        \BCC\Trust\Onchain\Admin\SettingsPage::register_page();
        \BCC\Trust\Onchain\Admin\ChainsPage::register_page();
        \BCC\Trust\Onchain\Admin\NftDiscoveryPage::register_page();
        \BCC\Trust\Onchain\Admin\VerifyCollectionsPage::register_page();
        \BCC\Trust\Onchain\Admin\WebhooksPage::register_page();
        \BCC\Trust\Onchain\Admin\HolderGroupsPage::register_page();
    }, 20);
    \BCC\Trust\Onchain\Admin\ChainsPage::register_ajax();
    \BCC\Trust\Onchain\Admin\ChainsPage::register_actions();

    // The per-chain NFT capability control plane. It absorbed the Chains
    // page's NFT Discovery sub-tab and all six of its CosmWasm discovery
    // routes, with every route STRING unchanged — so this call is what now
    // answers the admin-post actions ChainsPage::register_actions() used to.
    //
    // It registers NO cron hook, NO REST route and NO AJAX action. The only
    // way to reach a discovery entry point through it is admin-post, behind
    // a capability check, POST-only, with a route-and-chain-scoped nonce.
    \BCC\Trust\Onchain\Admin\NftDiscoveryPage::register_actions();
    \BCC\Trust\Onchain\Admin\VerifyCollectionsPage::register_ajax();
    // ── S4: THE SCAN SURFACE IS GONE, NOT FROZEN ────────────────────────
    //
    // `DiscoveryRunStatusEndpoint::register()` (the run-status AJAX read) and
    // `DiscoveryScanActions::register()` (the three admin-post scan routes)
    // used to be called here. Both classes went in S4: the routes they
    // registered were already unreachable, so that removed dead registration
    // code rather than changing what a request can reach. S8 has since
    // deleted the run ledger repository and its service too; the TABLES are
    // still declared and are dropped in S9.
    \BCC\Trust\Onchain\Admin\VerifyCollectionsPage::register_actions();
    \BCC\Trust\Onchain\Admin\WebhooksPage::register_actions();
    \BCC\Trust\Onchain\Admin\HolderGroupsPage::register_actions();

    // Batch 1: the NFT-indexer and spam-rule controls were handled inline
    // during render (GET for the indexer, POST-to-self for spam rules). Both
    // now dispatch through admin-post.php so a reload cannot replay them.
    \BCC\Trust\Onchain\Admin\Views\NftIndexerStatusView::register_actions();
    \BCC\Trust\Onchain\Admin\Views\NftSpamContractsView::register_actions();

    add_action('admin_enqueue_scripts', function ($hook) {
        if (strpos($hook, 'bcc-onchain') !== false) {
            wp_enqueue_script('bcc-onchain-admin', BCC_TRUST_URL . 'assets/js/bcc-onchain-admin.js', [], BCC_TRUST_VERSION, true);
            wp_localize_script('bcc-onchain-admin', 'bccOnchain', [
                'restUrl' => esc_url_raw(rest_url('bcc/v1/onchain')),
                'nonce'   => wp_create_nonce('wp_rest'),
            ]);
        }
        // Chains ▸ Identity: the Media Library picker for the Icon URL field.
        \BCC\Trust\Onchain\Admin\ChainsPage::enqueue_assets(is_string($hook) ? $hook : '');
    });

}, 20);

/*
|--------------------------------------------------------------------------
| DISPUTES DOMAIN BOOT
|--------------------------------------------------------------------------
| Scheduler, admin, REST, and the PeepSo profile report-button injection
| live here. Mirrors the original bcc-disputes.php hook layout,
| namespace-rewritten for BCC\Trust\Disputes.
*/

add_action('plugins_loaded', function () {
    if (is_admin()) {
        \BCC\Trust\Disputes\Admin\DisputeAdmin::boot();
        // Rank Phase 8 — misconduct findings issuance/reconsideration
        // (§15; the ONLY issuance path per §15.1).
        \BCC\Trust\Rank\Admin\FindingsAdmin::boot();
    }
}, 15);

add_action('init', function () {
    \BCC\Trust\Disputes\Services\DisputeScheduler::boot();
    \BCC\Trust\Disputes\Services\DisputeNotificationService::registerAsyncHandlers();
    // Rank Phase 1 — daily tier-day snapshot (self-healing schedule).
    \BCC\Trust\Rank\Services\RankScheduler::boot();

    // Rank Phase 6 Wave 3 — dispute votes ride the poll engine. The
    // engine fires `bcc_trust_poll_closed` (positional args) after its
    // close transaction commits; the dispute layer maps decisive
    // outcomes onto the existing async-resolve machinery.
    add_action(
        'bcc_trust_poll_closed',
        function (int $pollId, string $outcome, string $pollType, string $subjectType, int $subjectId): void {
            \BCC\Trust\Disputes\DisputesPlugin::instance()->disputeVoteService()
                ->onPollClosed($pollId, $outcome, $pollType, $subjectType, $subjectId);
        },
        10,
        5
    );
});

/*
|--------------------------------------------------------------------------
| PeepSo email pipeline — silenced (headless interop)
|--------------------------------------------------------------------------
|
| PeepSo schedules `peepso_mailqueue_send_event` every 5 minutes. The
| handler reads `peepso_email_intensity` + `peepso_notifications` per
| user and dispatches PeepSo's own activity emails (reactions, replies,
| friend requests, etc.).
|
| Our headless transition made BCC the canonical user-facing email
| surface (DigestService + NotificationDispatcher). PeepSo's email
| pipeline is parallel and reads keys (`peepso_*`) that our settings
| page does NOT write — so a user who opts out of email in our UI
| still gets PeepSo's emails, and a user who enables our digest may
| get duplicates.
|
| Fix (PeepSoMailSilence): unschedule PeepSo's mail queue cron, AND veto
| PeepSo's queue at the source (`peepso_mailqueue_allowed` → false), so
| nothing is queued: the queue no longer grows with mail that is never
| sent, and PeepSo's send-immediately path sends nothing either. Only
| PeepSo's queue is touched; BCC's own mail goes through wp_mail() and
| is unaffected. Other PeepSo crons are not touched here.
|
| If a future requirement reinstates PeepSo emails (e.g., a feature
| we don't want to reimplement), remove this registration AND wire our
| /settings/notifications page to also write `peepso_email_intensity`
| / `peepso_notifications` so the two surfaces stay in sync.
*/
\BCC\Trust\Core\Integration\PeepSoMailSilence::register();


/*
|--------------------------------------------------------------------------
| V2 Phase 1 — Web push subscribers + flush worker
|--------------------------------------------------------------------------
|
| Two things wired here:
|   1. The Action-Scheduler worker that drains the per-(recipient, type)
|      queue 5 minutes after the first event lands in the window.
|   2. A push subscriber on `bcc_disputes_email_reporter_result` —
|      fires alongside the existing email handler. When the dispute
|      reporter has push enabled, they get a real-time ping in addition
|      to the email; both surfaces stay independent.
|
| (The `bcc_disputes_notify_panelist` subscriber was retired with the
| five-member panel — Rank Phase 6 Wave 3.)
|
| Review + endorse pushes are wired inside NotificationDispatcher itself
| (alongside the bell write), not here.
*/
add_action('init', function () {
    add_action(
        \BCC\Trust\Core\Services\PushDispatcher::FLUSH_HOOK,
        function (int $recipientId, string $eventType): void {
            \BCC\Trust\Core\Plugin::instance()->pushDispatcher()->flush($recipientId, $eventType);
        },
        10,
        2
    );

    add_action(
        'bcc_disputes_email_reporter_result',
        function (int $disputeId, int $reporterId, string $outcome): void {
            \BCC\Trust\Core\Plugin::instance()->pushDispatcher()->enqueue(
                $reporterId,
                'dispute_outcome',
                [
                    'dispute_id' => $disputeId,
                    'outcome'    => $outcome,
                ]
            );
        },
        10,
        3
    );

});

// User deletion: clean up disputes, panel assignments, and reports.
add_action('delete_user', function (int $userId): void {
    $result = \BCC\Trust\Disputes\Repositories\DisputeRepository::cleanupForDeletedUser($userId);

    if (!$result['committed']) {
        return;
    }

    foreach ($result['affected_dispute_ids'] as $disputeId) {
        \BCC\Trust\Disputes\Repositories\DisputeRepository::invalidateDispute((int) $disputeId);
    }
    wp_cache_delete('report_status_counts', 'bcc_disputes');
}, 10, 1);

// Device-fingerprint consent: granted when a user completes signup. All
// three BCC signup paths (password, wallet, OAuth) fire bcc_user_signup
// only after the account is created through the disclosure-bearing signup
// UI, so completion is the consent event. Admin-created users never fire
// it, so they are not fingerprinted. See DeviceFingerprinter::hasConsent.
add_action(
    'bcc_user_signup',
    ['\\BCC\\Trust\\Core\\Security\\DeviceFingerprinter', 'grantSignupConsent'],
    10,
    1
);

// REST routes.
add_action('rest_api_init', function () {
    (new \BCC\Trust\Disputes\Controllers\DisputeController())->register_routes();
});


// PeepSo profile: inject the Report User button.
add_action('peepso_user_profile_after_buttons', function ($user) {
    if (!is_user_logged_in()) return;
    $profile_uid  = isset($user->id) ? (int) $user->id : (int) ($user->ID ?? 0);
    $current_uid  = get_current_user_id();
    if (!$profile_uid || $profile_uid === $current_uid) return;
    $ud = isset($user->display_name) ? $user : get_userdata($profile_uid);
    $display_name = $ud ? ($ud->display_name ?? '') : '';
    if (!$display_name) return;
    printf(
        '<button class="bcc-report-user-btn" data-user-id="%d" data-user-name="%s">&#9873; %s</button>',
        $profile_uid,
        esc_attr($display_name),
        esc_html__('Report User', 'bcc-disputes')
    );
});

// Disputes admin notices: schema-migration failures.
add_action('admin_notices', function (): void {
    if (!current_user_can('manage_options')) {
        return;
    }

    $constraintErr = get_option('bcc_disputes_constraint_missing');
    if (!empty($constraintErr)) {
        printf(
            '<div class="notice notice-error"><p><strong>BCC Trust (Disputes):</strong> '
            . 'The DB-level unique constraint on active disputes (<code>uq_active_vote</code>) '
            . 'could not be installed. Concurrent-dispute-per-vote protection relies on the '
            . 'app-layer FOR UPDATE check only. Resolve duplicate reviewing rows, then run '
            . '<code>update_option(\'bcc_trust_schema_version\', \'\')</code> to retry. '
            . 'Error: <code>%s</code></p></div>',
            esc_html((string) $constraintErr)
        );
    }

    $adminNotifiedErr = get_option('bcc_disputes_admin_notified_missing');
    if (!empty($adminNotifiedErr)) {
        printf(
            '<div class="notice notice-error"><p><strong>BCC Trust (Disputes):</strong> '
            . 'The <code>admin_notified_at</code> column is missing on <code>bcc_user_reports</code>. '
            . 'Admin-report email idempotency is broken — duplicates may send on every retry. '
            . 'Error: <code>%s</code></p></div>',
            esc_html((string) $adminNotifiedErr)
        );
    }
});

/*
|--------------------------------------------------------------------------
| ASYNC JOB WIRING (vote fraud, trust graph, reputation, stats, edges,
| endorsement fraud, wallet verification)
|--------------------------------------------------------------------------
*/

add_action('plugins_loaded', function () {
    \BCC\Trust\Core\Plugin::instance()->registerAsyncJobs();
}, 5);

// PeepSo media (avatar/cover) cache invalidation is wired in bcc-core.php
// alongside PeepSoMediaCache (relocated there so the bcc-core activity feed
// shares the same cache — bcc-trust depends on bcc-core, not vice versa).

/*
|--------------------------------------------------------------------------
| WP-CLI commands (V2 Phase 1 onwards)
|--------------------------------------------------------------------------
| Registered only when WP-CLI is loaded. Each sub-namespace lives in its
| own command class under app/Domain/Core/CLI/.
*/

if (defined('WP_CLI') && WP_CLI) {
    \WP_CLI::add_command(
        'bcc-trust push',
        \BCC\Trust\Core\CLI\PushCommand::class
    );
    \WP_CLI::add_command(
        'bcc-trust validators',
        \BCC\Trust\Onchain\CLI\BackfillValidatorPagesCommand::class
    );
    // 2026-05-16 SMALLINT-coercion recovery — repairs legacy
    // peepso_activities rows where the pre-fix writer wrote module
    // names as strings (coerced to 0 by MySQL). One-shot, idempotent.
    \WP_CLI::add_command(
        'bcc-trust activity',
        \BCC\Trust\Core\CLI\BackfillActivityModuleIdsCommand::class
    );
    // F-299 one-off: record each claimed page's claimer as its PeepSo
    // `member_owner` (claims before F-299 never wrote it). Dry run unless
    // --apply; idempotent.
    \WP_CLI::add_command(
        'bcc-trust pages',
        \BCC\Trust\Core\CLI\BackfillPageOwnersCommand::class
    );
    // Validator message queue: inspect + recover the pre-claim backlog
    // (status / drain / retry / suppress). `retry` proves via the row's
    // idempotency key that no message landed before re-sending.
    \WP_CLI::add_command(
        'bcc-trust vmq',
        \BCC\Trust\Onchain\CLI\ValidatorMsgQueueCommand::class
    );
    \WP_CLI::add_command(
        'bcc-trust claims-revoke-user',
        \BCC\Trust\Onchain\CLI\ClaimRevokeUserCommand::class
    );
    \WP_CLI::add_command(
        'bcc-trust community-wallet-stop',
        \BCC\Trust\Onchain\CLI\CommunityWalletStopCommand::class
    );
    // ── `bcc-trust cosmwasm` IS GONE ────────────────────────────────────
    //
    // The one-shot supervised pass was the last way to START a full-chain
    // CosmWasm discovery run. S4 withdrew its registration; S8 deleted
    // `CosmwasmOneShotDiscoveryCommand` and the whole scanner implementation
    // behind it. There is no command, no class and no code path left.
    // PR 5b — the eight-row Solana gate-identity repair. THIS IS ITS ONLY
    // ENTRY POINT: there is deliberately no REST route, no admin-post
    // handler, no AJAX action and no cron hook that reaches it. It writes
    // the identity column community gating is built on, so it runs when a
    // named administrator runs it and watches the output. Dry run by
    // default; mutation needs --apply + the exact --confirm token + an
    // explicit --user-id holding manage_options.
    \WP_CLI::add_command(
        'bcc-trust gate-identity',
        \BCC\Trust\Onchain\CLI\SolanaGateIdentityRepairCommand::class
    );
    // The orphaned Hall `member_owner` rows left by the retired
    // `bcc_hall_provision` cron: PeepSo's create() owns
    // get_current_user_id(), which is 0 under cron. THIS IS ITS ONLY ENTRY
    // POINT — no migration entry, no activation hook, no cron hook, no REST
    // route, no admin-post handler and no AJAX action reaches it. It writes
    // PeepSo's membership graph, so it runs when a named administrator runs
    // it and watches the output. Dry run by default; mutation needs --apply
    // + the exact --confirm token (bound to BCC_ENV and the planned rows)
    // + an explicit --user-id holding manage_options.
    \WP_CLI::add_command(
        'bcc-trust hall-ownership',
        \BCC\Trust\Onchain\CLI\HallOwnershipRepairCommand::class
    );
    // F-261 — remove the follows that blocks made before F-29 left behind.
    // THIS IS ITS ONLY ENTRY POINT. Dry run by default; --apply needs the
    // exact --confirm token (bound to BCC_ENV and the planned pairs) and an
    // explicit --user-id holding manage_options. Idempotent.
    \WP_CLI::add_command(
        'bcc-trust block-follows',
        \BCC\Trust\Core\CLI\BlockFollowsBackfillCommand::class
    );

    // Attestation rows of accounts that no longer exist (the cleanup account
    // deletion runs, for rows that survived it). Dry run by default, counts
    // only; --apply needs the --confirm token and a --user-id holding
    // manage_options (ApplyGuard). Nothing runs it on deploy.
    \WP_CLI::add_command(
        'bcc-trust attestations',
        \BCC\Trust\Core\CLI\AttestationOrphansCommand::class
    );

    // S2, the breach switch: refuse every session issued up to now, for
    // every member, and remove every WordPress session, application password
    // and push subscription. THIS IS ITS ONLY ENTRY POINT: no REST route,
    // cron hook, migration or admin handler reaches it. Dry run by default
    // (counts only); --apply needs the --confirm token and a --user-id
    // holding manage_options (ApplyGuard). Who may run it, on whose yes:
    // docs/operator-runbook.md §9.
    \WP_CLI::add_command(
        'bcc-trust sessions',
        \BCC\Trust\Core\CLI\SessionsCommand::class
    );

    // Takes the "Holders: " off the stored names of NFT communities, or puts
    // it back (`rename`, `undo`). THIS IS ITS ONLY ENTRY POINT. Dry run by
    // default, printing every old and new name; --apply needs the --confirm
    // token and a --user-id holding manage_options (ApplyGuard).
    \WP_CLI::add_command(
        'bcc-trust nft-community-names',
        \BCC\Trust\Onchain\CLI\NftCommunityNamesCommand::class
    );
}

/*
|--------------------------------------------------------------------------
| FRONTEND
|--------------------------------------------------------------------------
*/

require_once BCC_TRUST_PATH . 'includes/enqueue.php';

\BCC\Trust\Core\Plugin::instance()->peepSoIntegration()->register();

/*
|--------------------------------------------------------------------------
| ACTIVATION / DEACTIVATION
|--------------------------------------------------------------------------
*/

register_activation_hook(__FILE__, 'bcc_trust_activate');

function bcc_trust_activate() {
    if (!defined('BCC_ENCRYPTION_KEY') || !BCC_ENCRYPTION_KEY) {
        wp_die(
            '<h1>BCC Trust — activation blocked</h1>'
            . '<p><strong>BCC_ENCRYPTION_KEY is not defined in wp-config.php.</strong></p>'
            . '<p>This plugin will not activate without an encryption key. Without it, the trust engine boots in a disabled state and every non-admin user receives 403 on vote, endorse, dispute, and onchain API calls — with no user-facing error.</p>'
            . '<p>Add this line to <code>wp-config.php</code> above the <code>/* That\'s all, stop editing! */</code> comment, then re-activate:</p>'
            . '<pre style="background:#f5f5f5;padding:12px;border-left:4px solid #dc3232;">define(\'BCC_ENCRYPTION_KEY\', \'' . wp_generate_password(64, true, true) . '\');</pre>'
            . '<p><a href="' . esc_url(admin_url('plugins.php')) . '">&larr; Back to plugins</a></p>',
            'BCC Trust — BCC_ENCRYPTION_KEY required',
            ['response' => 500, 'back_link' => false]
        );
    }

    if (function_exists('bcc_trust_create_tables')) {
        bcc_trust_create_tables();

        if (function_exists('bcc_trust_verify_all_tables')) {
            $missing = bcc_trust_verify_all_tables();
            update_option('bcc_trust_activation_issues', $missing, false);
        }
    }

    // Onchain schema — signals + chains/wallets/validators/collections/claims.
    if (class_exists('\\BCC\\Trust\\Onchain\\Repositories\\SignalRepository')) {
        \BCC\Trust\Onchain\Repositories\SignalRepository::install_own_table();
    }
    bcc_onchain_ensure_schema();

    if (function_exists('bcc_trust_schedule_cron_jobs')) {
        bcc_trust_schedule_cron_jobs();
    }

    if (!wp_next_scheduled('bcc_trust_initial_user_sync')) {
        wp_schedule_single_event(time() + 60, 'bcc_trust_initial_user_sync');
    }

    if (!wp_next_scheduled('bcc_trust_initial_read_model_sync')) {
        wp_schedule_single_event(time() + 120, 'bcc_trust_initial_read_model_sync');
    }

    // Onchain cron events.
    if (!wp_next_scheduled('bcc_onchain_daily_refresh')) {
        wp_schedule_event(time(), 'daily', 'bcc_onchain_daily_refresh');
    }
    if (!wp_next_scheduled('bcc_onchain_retry_bonus')) {
        wp_schedule_event(time(), 'hourly', 'bcc_onchain_retry_bonus');
    }
    if (!wp_next_scheduled('bcc_gated_group_provision')) {
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'bcc_gated_group_provision');
    }
    if (!wp_next_scheduled('bcc_gated_group_reconcile_sweep')) {
        // Twicedaily × 20 users per tick = 40 users/day capacity, well
        // within cron worker timeout even on cold-start. Offset 90m past
        // provision so any newly-provisioned groups exist before the
        // sweep tries to auto-join opted-in users.
        wp_schedule_event(time() + 90 * MINUTE_IN_SECONDS, 'twicedaily', 'bcc_gated_group_reconcile_sweep');
    }
    // Holder-group revoke (re-verification) sweep — twicedaily, bounded +
    // rotated. Offset 120m so it trails provision + reconcile; a member
    // mid-acquire isn't revoked before the add side has had its window.
    // Self-heal mirror lives in Plugin::registerAsyncJobs (plugins_loaded)
    // per the V2 cron-drift memory — sites updated WITHOUT a reactivation
    // still get this scheduled. DO NOT remove either as "redundant."
    if (!wp_next_scheduled(\BCC\Trust\Onchain\Services\NftGroupRevokeService::CRON_HOOK)) {
        wp_schedule_event(time() + 120 * MINUTE_IN_SECONDS, 'twicedaily', \BCC\Trust\Onchain\Services\NftGroupRevokeService::CRON_HOOK);
    }
    // F-14: weekly claim re-verify (report mode unless bcc_claim_reverify_mode = 'enforce').
    if (!wp_next_scheduled(\BCC\Trust\Onchain\Services\ClaimReverifySweepService::CRON_HOOK)) {
        wp_schedule_event(time() + 180 * MINUTE_IN_SECONDS, 'bcc_weekly', \BCC\Trust\Onchain\Services\ClaimReverifySweepService::CRON_HOOK);
    }
    // Validator relationships: page ownership align retries.
    if (!wp_next_scheduled(\BCC\Trust\Onchain\Services\PageOwnershipAligner::SWEEP_HOOK)) {
        wp_schedule_event(time() + 5 * MINUTE_IN_SECONDS, 'bcc_five_minutes', \BCC\Trust\Onchain\Services\PageOwnershipAligner::SWEEP_HOOK);
    }
    // Validator staff step-ups: daily bounded purge of expired rows.
    if (!wp_next_scheduled('bcc_validator_step_up_purge')) {
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'bcc_validator_step_up_purge');
    }
    if (!wp_next_scheduled(\BCC\Trust\Onchain\Services\RelationshipLogHealthCheck::HOOK)) {
        wp_schedule_event(time() + 2 * HOUR_IN_SECONDS, 'daily', \BCC\Trust\Onchain\Services\RelationshipLogHealthCheck::HOOK);
    }

    // PR-8b — daily divergence-state sweep. Detects targets that
    // transitioned into polarizing/disputed and fires the §J.7
    // `divergence_state_warning` heads-up. Self-heal at plugins_loaded
    // below — DO NOT REMOVE the activation-side schedule as "redundant."
    if (!wp_next_scheduled('bcc_trust_divergence_state_sweep')) {
        wp_schedule_event(time() + 2 * HOUR_IN_SECONDS, 'daily', 'bcc_trust_divergence_state_sweep');
    }

    // Slice E — daily attestation_bonus decay recompute. Self-heal mirror at
    // plugins_loaded; DO NOT remove the activation-side schedule as "redundant."
    if (!wp_next_scheduled('bcc_trust_daily_attestation_decay')) {
        wp_schedule_event(time() + 3 * HOUR_IN_SECONDS, 'daily', 'bcc_trust_daily_attestation_decay');
    }

    // §J.12 — daily elite-eligibility gate recompute (activation fast path).
    // Self-heal mirror at plugins_loaded; DO NOT remove either as "redundant."
    if (!wp_next_scheduled('bcc_trust_elite_eligibility_sweep')) {
        wp_schedule_event(time() + 5 * HOUR_IN_SECONDS, 'daily', 'bcc_trust_elite_eligibility_sweep');
    }

    // V2 Phase 1 NFT cron schedules (activation fast path).
    //
    // ┌─ DO NOT REMOVE AS "REDUNDANT" ────────────────────────────────┐
    // │ These three schedule calls duplicate the `plugins_loaded`     │
    // │ self-heal at the top of this file. Both are intentional.      │
    // │                                                               │
    // │ Activation here = fast path on first activate (saves the      │
    // │ ~1-request lag until plugins_loaded fires).                   │
    // │                                                               │
    // │ plugins_loaded self-heal = drift insurance. The V2 Phase 1a / │
    // │ 1c cron hooks were originally activation-only. Any plugin     │
    // │ update that ADDED a new cron hook without triggering a        │
    // │ reactivation left the hook permanently absent from            │
    // │ `wp_options.cron` — empty `wp_bcc_chain_checkpoints` was the  │
    // │ only outward sign. Self-heal closes that gap.                 │
    // │                                                               │
    // │ Removing this activation block would not break things on the  │
    // │ first install (self-heal catches up on the next request) but  │
    // │ would re-introduce a small startup window where the worker    │
    // │ isn't scheduled yet. Removing the self-heal would re-open the │
    // │ silent-drift outage. Keep both.                               │
    // │                                                               │
    // │ See: NftEthIndexerWorker::register() and                      │
    // │      NftEnrichmentService::register().                        │
    // └───────────────────────────────────────────────────────────────┘

    // V2 Phase 1a: NFT ETH indexer worker — confirmation-gated polling.
    // Every minute via 'bcc_one_minute' interval registered in CronService.
    if (!wp_next_scheduled(\BCC\Trust\Onchain\Workers\NftEthIndexerWorker::CRON_HOOK)) {
        wp_schedule_event(time() + 30, 'bcc_one_minute', \BCC\Trust\Onchain\Workers\NftEthIndexerWorker::CRON_HOOK);
    }

    // V2 Phase 1b: Helius dedupe-sweep cron. Every 5 minutes deletes
    // signatures older than 1 hour AND trims oldest-first to keep the
    // table at ≤ 10 000 rows. Replay-protection tables turning into
    // infinite append-only junk drawers is a known footgun — this is
    // the bound.
    if (!wp_next_scheduled('bcc_helius_dedupe_sweep')) {
        wp_schedule_event(time() + 60, 'bcc_five_minutes', 'bcc_helius_dedupe_sweep');
    }

    if (!wp_next_scheduled('bcc_helius_subscription_reconcile')) {
        wp_schedule_event(time() + 90 * MINUTE_IN_SECONDS, 'twicedaily', 'bcc_helius_subscription_reconcile');
    }

    // ⚠ PR 7.1: the V2 Phase 1c NFT enrichment scheduler is RETIRED and
    // is deliberately NOT scheduled here. It selected every active chain
    // and called providers without an administrator-created run. Do not
    // restore this block; activation is the other half of the self-heal
    // pair, so re-adding either one alone still resurrects the loop.

    // §C3 watch-batch sweep — activation fast path + legacy hook drain.
    // Mirrors the plugins_loaded self-heal in Plugin::registerAsyncJobs:
    // unschedule the legacy `bcc_pull_batch_sweep` hook (release N) and
    // schedule the canonical `bcc_watch_batch_sweep` hook. Defense in
    // depth — see the V2 NFT cron-drift incident memory.
    if (class_exists('\\BCC\\Trust\\Core\\Services\\WatchBatchAggregator')) {
        wp_clear_scheduled_hook('bcc_pull_batch_sweep');
        if (!wp_next_scheduled(\BCC\Trust\Core\Services\WatchBatchAggregator::SWEEP_HOOK)) {
            wp_schedule_event(
                time(),
                \BCC\Trust\Core\Services\WatchBatchAggregator::SWEEP_INTERVAL,
                \BCC\Trust\Core\Services\WatchBatchAggregator::SWEEP_HOOK
            );
        }
    }

    // Defensive: re-register custom intervals (top-level add_filter above
    // should already have done this; WP dedupes by callable signature).
    add_filter('cron_schedules', [\BCC\Trust\Onchain\Services\ChainRefreshService::class, 'add_cron_intervals']);
    \BCC\Trust\Onchain\Services\ChainRefreshService::schedule_crons();

    // Disputes: install schema + schedule reconcile cron.
    add_filter('cron_schedules', [\BCC\Trust\Disputes\Services\DisputeScheduler::class, 'registerIntervals']);
    \BCC\Trust\Disputes\Repositories\DisputeRepository::install();
    \BCC\Trust\Disputes\Services\DisputeScheduler::schedule();

    flush_rewrite_rules();

    update_option('bcc_trust_activated', time(), false);
}

register_deactivation_hook(__FILE__, 'bcc_trust_deactivate');

function bcc_trust_deactivate() {
    // Single source of truth — clears every drift-tracked recurring hook
    // plus the fire-once/retired cleanup_only set (includes/cron-hooks.php).
    // Previously this literal list drifted from the drift-detector
    // registry (missing divergence_state_sweep / contribution_recovery /
    // weekly_digest).
    $cron_lists = require __DIR__ . '/includes/cron-hooks.php';
    $cron_hooks = array_merge(
        array_keys($cron_lists['recurring']),
        $cron_lists['cleanup_only']
    );

    // wp_unschedule_hook(), not wp_clear_scheduled_hook(): the latter, called
    // without args, only clears events scheduled WITHOUT args, and some
    // fire-once hooks carry them (F-307's per-notice moderation bell).
    foreach ($cron_hooks as $hook) {
        wp_unschedule_hook($hook);
    }
    // F-278: the member re-check carries [user_id, group_id] args;
    // wp_clear_scheduled_hook() above only clears arg-less events.
    if (function_exists('wp_unschedule_hook')) {
        wp_unschedule_hook('bcc_gated_group_member_recheck');
    }

    // Clear chain-refresh + enrichment crons owned by ChainRefreshService.
    if (class_exists('\\BCC\\Trust\\Onchain\\Services\\ChainRefreshService')) {
        \BCC\Trust\Onchain\Services\ChainRefreshService::deactivate();
    }

    // Clear disputes scheduler cron (auto-resolve + reconcile-orphans).
    if (class_exists('\\BCC\\Trust\\Disputes\\Services\\DisputeScheduler')) {
        \BCC\Trust\Disputes\Services\DisputeScheduler::unschedule();
    }

    flush_rewrite_rules();
}

add_action('bcc_trust_initial_user_sync', function (): void {
    \BCC\Trust\Core\Plugin::instance()->userSyncService()->sync();
});

/*
|--------------------------------------------------------------------------
| INITIALIZATION / ADMIN NOTICES / PLUGIN ACTION LINKS
|--------------------------------------------------------------------------
*/

add_action('init', function () {
    load_plugin_textdomain(
        'bcc-trust',
        false,
        dirname(plugin_basename(BCC_TRUST_FILE)) . '/languages'
    );
}, 1);

add_action('admin_notices', 'bcc_trust_admin_notices');

function bcc_trust_admin_notices() {
    if (!current_user_can('manage_options')) {
        return;
    }

    if (!class_exists('PeepSo')) {
        echo '<div class="notice notice-warning is-dismissible">
        <p><strong>⚠️ BCC Trust:</strong> PeepSo is not active. Some features will be limited.</p>
        </div>';
    }

    $missing_tables = get_option('bcc_trust_activation_issues', []);

    if (!empty($missing_tables)) {
        echo '<div class="notice notice-error">
        <p><strong>⚠️ BCC Trust: Missing database tables</strong></p>
        <p>' . esc_html(implode(', ', $missing_tables)) . '</p>
        </div>';
    }
}

// Onchain stale-chains check — moved to NotificationCenter as the
// `onchain.stale_chains` item. See
// \BCC\Trust\Core\Admin\NotificationCenter::checkStaleChains().
//
// The DISABLE_WP_CRON warning that previously co-lived in this handler
// is kept inline below as a direct banner because it's a setup/config
// failure (external cron not wired up) rather than a recurring health
// signal — it requires operator config action, not just awareness.
add_action('admin_notices', function () {
    if (!current_user_can('manage_options')) {
        return;
    }

    if (!defined('DISABLE_WP_CRON') || !DISABLE_WP_CRON) {
        return;
    }

    $nextRefresh = wp_next_scheduled('bcc_onchain_daily_refresh');
    if (!$nextRefresh || $nextRefresh >= (time() - DAY_IN_SECONDS)) {
        return;
    }

    printf(
        '<div class="notice notice-warning"><p><strong>BCC Trust (Onchain):</strong> '
        . 'DISABLE_WP_CRON is enabled but the daily signal refresh has not fired in over 24 hours. '
        . 'Configure a system cron: <code>*/5 * * * * curl -s %s >/dev/null 2>&1</code></p></div>',
        esc_html(site_url('/wp-cron.php?doing_wp_cron'))
    );
});

// Missing onchain API key warnings — without these, signals silently
// return empty data and trust scores are systematically understated.
add_action('admin_notices', function () {
    // F-117: names wp-config constants — admins only, not every wp-admin user.
    if (!current_user_can('manage_options')) {
        return;
    }
    $missing = [];
    if (!defined('BCC_ETHERSCAN_API_KEY') || BCC_ETHERSCAN_API_KEY === '') {
        $missing[] = 'BCC_ETHERSCAN_API_KEY';
    }
    if (!defined('BCC_ALCHEMY_API_KEY') || BCC_ALCHEMY_API_KEY === '') {
        $missing[] = 'BCC_ALCHEMY_API_KEY';
    }
    if (!empty($missing)) {
        printf(
            '<div class="notice notice-error"><p><strong>BCC Trust (Onchain):</strong> Missing API keys in wp-config.php: <code>%s</code>. On-chain trust signals are disabled until these are configured.</p></div>',
            implode('</code>, <code>', array_map('esc_html', $missing))
        );
    }
});

add_filter('plugin_action_links_' . plugin_basename(__FILE__), 'bcc_trust_action_links');

/**
 * WordPress plugin_action_links_* filter callback.
 *
 * @param array<int, string> $links Existing action links (Activate / Deactivate / Delete).
 * @return array<int, string>
 */
function bcc_trust_action_links(array $links): array {
    $plugin_links = [
        '<a href="' . admin_url('admin.php?page=bcc-trust-dashboard') . '">Dashboard</a>',
        '<a href="' . admin_url('admin.php?page=bcc-trust-moderation') . '">Moderation</a>',
    ];

    return array_merge($plugin_links, $links);
}

/*
|--------------------------------------------------------------------------
| ADMIN — only load in admin context
|--------------------------------------------------------------------------
*/

if (is_admin()) {
    $admin_files = [
        'dashboard.php',
        'dashboard-action.php',
        'moderation.php',
        'debug.php',
    ];

    foreach ($admin_files as $file) {
        $path = BCC_TRUST_PATH . 'includes/admin/' . $file;
        if (file_exists($path)) {
            require_once $path;
        }
    }

    // Audit follow-up (HIGH item #1): Repair was moved out of the
    // Dashboard tab nav to its own submenu under bcc-core's BCC
    // System menu. The render function still lives in tabs/tab-repair.php
    // (renaming would just churn references); load it eagerly here
    // so the new admin page can call it even when the Dashboard
    // isn't visited.
    require_once BCC_TRUST_PATH . 'includes/admin/tabs/tab-repair.php';
    add_action('admin_menu', function () {
        // Developer group under BCC System — listed only when
        // BCC_DEV_TOOLS === true; the page itself stays gated by
        // BCC_REPAIR_ENABLED.
        add_submenu_page(
            \BCC\Trust\Core\Admin\AdminMenus::parentFor(\BCC\Trust\Core\Admin\AdminMenus::REPAIR_SLUG),
            'Repair (dangerous)',
            'Repair',
            'manage_options',
            \BCC\Trust\Core\Admin\AdminMenus::REPAIR_SLUG,
            'bcc_trust_render_repair_tab'
        );
    }, 25);

    // Notification Center — single admin surface for operational
    // health signals (stale chains, dispute
    // adjudication delays, permanent orphans). Replaces N separate
    // banners with one summary banner + a dedicated page.
    \BCC\Trust\Core\Admin\AdminMenus::register();
    \BCC\Trust\Core\Admin\NotificationCenter::register();
    // What members send from the feedback form.
    \BCC\Trust\Core\Admin\FeedbackPage::register();

    // Phase 3 deferred items — Wallet audit + Sessions surfaces.
    // Both diagnostic-grade (read-only); destructive wallet actions
    // remain on the per-user Moderation page.
    \BCC\Trust\Core\Admin\WalletAuditPage::register();
    \BCC\Trust\Core\Admin\SessionsPage::register();
    \BCC\Trust\Core\Admin\EmailDigestPage::register();
    // One-off cleanup of removed add-ons' data (hidden page, dry run first).
    \BCC\Trust\Core\Admin\PeepSoLeftoversPage::register();

    // The per-account "keep off public surfaces" flag, on the wp-admin user
    // screen. Staff-only and never on your own account — the class docblock
    // carries the three gates.
    \BCC\Trust\Core\Admin\PublicExclusionUserField::register();

    // wp-admin › Users: one word per account, the handle, two roles.
    \BCC\Trust\Core\Admin\UsersScreen::register();
}
