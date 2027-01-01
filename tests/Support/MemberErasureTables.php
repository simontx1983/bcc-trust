<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Support;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Onchain\Repositories\CollectionSignalRepository;
use BCC\Trust\Onchain\Repositories\SignalRepository;
use PHPUnit\Framework\Assert;

/** The tables an account's deletion works on, created where the shared bootstrap has none. */
final class MemberErasureTables
{
    public static function ensure(): void
    {
        global $wpdb;
        require_once __DIR__ . '/WatcherTables.php';
        if (!defined('DB_NAME')) {
            define('DB_NAME', (string) $wpdb->get_var('SELECT DATABASE()'));
        }
        $schema  = static function (string $file, string $function): void {
            require_once dirname(__DIR__, 2) . "/includes/database/schema-{$file}.php";
            $function();
        };
        foreach ([
            [TableRegistry::pageFollows(), static fn () => WatcherTables::ensure()],
            [$wpdb->prefix . 'peepso_user_followers', static fn () => WatcherTables::ensure()],
            [TableRegistry::watchMeta(), static fn () => $schema('watch-meta', 'bcc_trust_create_watch_meta_table')],
            [TableRegistry::watchBatches(), static fn () => $schema('watch-batches', 'bcc_trust_create_watch_batches_table')],
            [TableRegistry::attestorReliabilityCache(), static fn () => $schema('attestor-reliability-cache', 'bcc_trust_create_attestor_reliability_cache_table')],
            [TableRegistry::targetDivergenceState(), static fn () => $schema('target-divergence-state', 'bcc_trust_create_target_divergence_state_table')],
            [TableRegistry::rankEvents(), static fn () => $schema('rank-events', 'bcc_trust_create_rank_events_table')],
            [TableRegistry::tierDays(), static fn () => $schema('tier-days', 'bcc_trust_create_tier_days_table')],
            [TableRegistry::loginDays(), static fn () => $schema('login-days', 'bcc_trust_create_login_days_table')],
            [TableRegistry::helpfulMarks(), static fn () => $schema('helpful-marks', 'bcc_trust_create_helpful_marks_table')],
            [TableRegistry::photoAlts(), static fn () => $schema('photo-alts', 'bcc_trust_create_photo_alts_table')],
            [CollectionSignalRepository::table(), static fn () => $schema('collection-signals', 'bcc_onchain_create_collection_signals_table')],
            [TableRegistry::memberErasures(), static fn () => $schema('member-erasures', 'bcc_trust_create_member_erasures_table')],
            [TableRegistry::userVerifications(), static fn () => $schema('user-verifications', 'bcc_trust_create_user_verifications_table')],
            [TableRegistry::trustAttestations(), static fn () => $schema('trust-attestations', 'bcc_trust_create_trust_attestations_table')],
            [TableRegistry::pushSubscriptions(), static fn () => $schema('push-subscriptions', 'bcc_trust_create_push_subscriptions_table')],
            [TableRegistry::scoreEvents(), static fn () => $schema('score-events', 'bcc_trust_create_score_events_table')],
            [TableRegistry::pageFlags(), static fn () => $schema('page-flags', 'bcc_trust_create_page_flags_table')],
            [TableRegistry::questLog(), static fn () => $schema('quest-log', 'bcc_trust_create_quest_log_table')],
            [DisputeRepository::disputes_table(), static fn () => DisputeRepository::install()],
            [SignalRepository::table(), static fn () => SignalRepository::install_own_table()],
        ] as [$table, $install]) {
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
                $install();
            }
            Assert::assertSame($table, $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)), "{$table} must exist");
        }
    }
}
