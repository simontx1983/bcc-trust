<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Services\MemberErasureSteps;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Onchain\Repositories\SignalRepository;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Every table of ours, and every column that names a member, has a rule for
 * the day that member deletes their account. Read from the installed tables,
 * so that a new table or column without a rule fails here.
 *
 * It finds number columns by their name. It can't find a member's number
 * inside JSON or free text: whoever adds such a column adds it below by hand.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MemberDataRulesIntegrationTest extends TestCase
{
    /** Removed when the account goes: a step of MemberErasureSteps does it. */
    private const NOW = 'now';
    /** Removed when the account goes, by a hook in UserLifecycleService. */
    private const OWN_HOOK = 'own hook';
    /** Goes, or stays, with the row; the rule of the row's own member counts. */
    private const WITH_ROW = 'with its row';
    /** Goes later, by a rule of its own. */
    private const PLANNED = 'planned';
    /** Stays: the bare number of who decided something or of what a count needs, or text that explains a decision that stands. */
    private const KEPT = 'kept';
    /** The name looks like a member and isn't one. */
    private const NO_MEMBER = 'no member';

    /** Table (without wp_bcc_) => column => rule, or [] when it holds nothing of a member. */
    private const RULES = [
        'attestor_reliability_cache'    => ['user_id' => self::NOW],
        'feedback'                      => ['user_id' => self::OWN_HOOK, 'done_by' => self::KEPT],
        'no_more_messages'              => [],
        'blog_chain_tags'               => [],
        'chain_checkpoints'             => [],
        'chain_nft_capabilities'        => [],
        'chains'                        => [],
        'collection_signals'            => ['user_id' => self::NOW],
        'content_reports'               => ['reporter_user_id' => self::KEPT, 'comment' => self::PLANNED, 'resolved_by' => self::KEPT, 'target_id' => self::WITH_ROW],
        'dispute_decisions'             => ['decided_by' => self::KEPT, 'reason' => self::KEPT, 'counted_voters' => self::NO_MEMBER],
        'disputes'                      => ['reporter_id' => self::KEPT, 'voter_id' => self::KEPT, 'reason' => self::PLANNED, 'evidence_url' => self::PLANNED],
        'gone_handles'                  => ['fingerprint' => self::KEPT],
        'helius_seen_signatures'        => [],
        'hidden_activities'             => ['hidden_by_user_id' => self::KEPT],
        'member_erasures'               => ['user_id' => self::PLANNED],
        'nft_holdings'                  => ['wallet_link_id' => self::NOW],
        'nft_spam_contracts'            => [],
        'onchain_claim_holds'           => ['set_by' => self::KEPT, 'last_try_by' => self::PLANNED, 'ended_by' => self::KEPT],
        'onchain_claims'                => ['user_id' => self::NOW, 'invited_by' => self::PLANNED, 'verified_by' => self::KEPT],
        'onchain_collection_pieces'     => [],
        'onchain_collections'           => ['wallet_link_id' => self::PLANNED, 'provisioning_requested_by' => self::KEPT],
        'onchain_delegations'           => ['wallet_link_id' => self::PLANNED],
        'onchain_former_addresses'      => [],
        'onchain_signals'               => ['user_id' => self::NOW],
        'onchain_solana_votes'          => [],
        'onchain_validators'            => ['wallet_link_id' => self::PLANNED],
        'operator_profile_overrides'    => ['user_id' => self::NOW],
        'operator_profiles'             => ['user_id' => self::NOW],
        'page_follows'                  => ['user_id' => self::NOW],
        'page_read_model'               => ['owner_id' => self::PLANNED, 'github_username' => self::PLANNED, 'x_username' => self::PLANNED, 'follower_count' => self::NO_MEMBER, 'github_followers' => self::NO_MEMBER, 'x_followers' => self::NO_MEMBER, 'unique_voters' => self::NO_MEMBER],
        'photo_alts'                    => ['owner_id' => self::NOW],
        'post_shortcodes'               => [],
        'push_subscriptions'            => ['user_id' => self::NOW],
        'rm_dirty_queue'                => [],
        'target_divergence_state'       => ['target_id' => self::NOW],
        'trust_activity'                => ['user_id' => self::PLANNED, 'ip_address' => self::PLANNED, 'meta' => self::PLANNED, 'target_id' => self::WITH_ROW],
        'trust_activity_archive'        => ['user_id' => self::PLANNED, 'ip_address' => self::PLANNED, 'meta' => self::PLANNED, 'target_id' => self::WITH_ROW],
        'trust_attestations'            => ['attestor_user_id' => self::NOW, 'target_id' => self::NOW],
        'trust_ballots'                 => ['voter_user_id' => self::KEPT],
        'trust_cluster_findings'        => ['representative_user_id' => self::KEPT, 'decided_by' => self::KEPT, 'member_user_ids' => self::KEPT, 'evidence_refs' => self::KEPT, 'reversal_reason' => self::KEPT],
        'trust_community_ownership_log' => ['user_id' => self::KEPT, 'counterparty_user_id' => self::KEPT],
        'trust_device_fingerprints'     => ['user_id' => self::NOW],
        'trust_digest_sends'            => ['user_id' => self::NOW],
        'trust_edges'                   => ['source_user_id' => self::NOW, 'target_user_id' => self::NOW],
        'trust_finding_decisions'       => ['decided_by' => self::KEPT, 'reason' => self::PLANNED],
        'trust_findings'                => ['subject_user_id' => self::KEPT, 'issued_by' => self::KEPT, 'restriction_note' => self::PLANNED, 'evidence_refs' => self::KEPT, 'reversal_reason' => self::KEPT],
        'trust_fraud_analysis'          => ['user_id' => self::NOW],
        'trust_helpful_marks'           => ['user_id' => self::NOW],
        'trust_login_days'              => ['user_id' => self::NOW],
        'trust_page_flags'              => ['user_id' => self::NOW],
        'trust_page_scores'             => ['page_owner_id' => self::PLANNED, 'unique_voters' => self::NO_MEMBER],
        'trust_page_scores_velocity'    => [],
        'trust_patterns'                => ['user_id' => self::NOW],
        'trust_polls'                   => [],
        'trust_post_reach_daily'        => [],
        'trust_post_view_dedupe'        => [],
        'trust_quest_log'               => ['user_id' => self::NOW],
        'trust_rank_events'             => ['subject_user_id' => self::NOW, 'relationship_user_id' => self::KEPT],
        'trust_rank_pending'            => ['user_id' => self::NOW],
        'trust_rank_state'              => ['user_id' => self::NOW],
        'trust_score_events'            => ['actor_user_id' => self::NOW],
        'trust_stokes'                  => ['user_id' => self::NOW],
        'trust_suspensions'             => ['user_id' => self::NOW, 'suspended_by' => self::KEPT, 'unsuspended_by' => self::KEPT],
        'trust_tier_days'               => ['user_id' => self::NOW],
        'trust_user_info'               => ['user_id' => self::NOW],
        'trust_user_verifications'      => ['user_id' => self::NOW],
        // page_id can be the own score page of a member somebody reviewed: the review ends with the account, and the daily clean-up deletes the row.
        'trust_votes'                   => ['voter_user_id' => self::PLANNED, 'reason' => self::PLANNED, 'explanation' => self::PLANNED, 'ip_address' => self::PLANNED, 'page_id' => self::NOW],
        'user_nft_selections'           => ['user_id' => self::NOW, 'wallet_link_id' => self::WITH_ROW],
        'user_reports'                  => ['reporter_id' => self::NOW, 'reported_id' => self::NOW],
        'validator_msg_activation'      => ['first_operator_user_id' => self::KEPT],
        'validator_msg_queue'           => ['sender_user_id' => self::PLANNED, 'resolved_operator_user_id' => self::PLANNED],
        'validator_relationship_log'    => ['subject_user_id' => self::KEPT, 'actor_user_id' => self::KEPT, 'evidence_note' => self::PLANNED, 'evidence_ref' => self::PLANNED, 'payload' => self::KEPT],
        'validator_step_ups'            => ['user_id' => self::NOW, 'target_user_id' => self::NOW],
        'wallet_links'                  => ['user_id' => self::NOW],
        'watch_batches'                 => ['user_id' => self::NOW],
        // batch_id holds the member's number as text.
        'watch_meta'                    => ['follow_id' => self::OWN_HOOK, 'batch_id' => self::NOW],
    ];

    /** Removed by a step, though no list of columns can say so: found through another table or a kind. */
    private const NOW_WITHOUT_A_PLACE = [
        'nft_holdings.wallet_link_id', 'target_divergence_state.target_id', 'trust_attestations.target_id', 'trust_votes.page_id', 'watch_meta.batch_id',
    ];

    /** Named in a schema file only to be dropped. */
    private const DROPPED = ['trust_reputation', 'trust_verifications', 'trust_endorsements'];

    private const LOOKS_LIKE_A_MEMBER = 'user|member|author|owner|voter|attestor|reporter|reported|actor|sender|recipient|inviter|follower|blocker|blocked|counterparty|operator_id|wallet_link|target_id|_by$';

    /** @var array<string, array<string, string>> table => column => type */
    private static array $installed = [];

    protected function setUp(): void
    {
        self::$installed = self::installEverything();
    }

    public function testEveryTableAndEveryMemberColumnHasARule(): void
    {
        $missing = [];
        foreach (self::$installed as $table => $columns) {
            if (!isset(self::RULES[$table])) {
                $missing[] = "{$table}: the table";
                continue;
            }
            foreach ($columns as $column => $type) {
                if (str_contains($type, 'int') && preg_match('/' . self::LOOKS_LIKE_A_MEMBER . '/', $column) === 1 && !isset(self::RULES[$table][$column])) {
                    $missing[] = "{$table}.{$column}";
                }
            }
        }

        self::assertSame([], $missing, 'What happens to this when the member deletes their account? Add the rule to RULES, and a step to MemberErasureSteps if it goes.');
    }

    public function testNoRuleIsForSomethingThatIsGone(): void
    {
        $gone = [];
        foreach (self::RULES as $table => $columns) {
            foreach (array_keys($columns) as $column) {
                if (!isset(self::$installed[$table][$column])) {
                    $gone[] = "{$table}.{$column}";
                }
            }
        }

        self::assertSame([], $gone);
        self::assertSame([], array_values(array_diff(array_keys(self::RULES), array_keys(self::$installed))));
    }

    /** "Now" is only true if a step does it, and a step has nothing that isn't "now". */
    public function testTheRulesAndTheStepsSayTheSame(): void
    {
        $now = [];
        foreach (self::RULES as $table => $columns) {
            foreach (array_keys($columns, self::NOW, true) as $column) {
                $now[] = "{$table}.{$column}";
            }
        }

        $steps = [];
        foreach (MemberErasureSteps::places(1) as [$table, $column]) {
            if ($column !== 'page_id') { // their own score page, not a member's number
                $steps[] = self::short($table) . '.' . $column;
            }
        }
        $steps = array_unique(array_merge($steps, self::NOW_WITHOUT_A_PLACE));

        sort($now);
        sort($steps);
        self::assertSame($now, $steps);
    }

    /** Tables are created in the schema files and in two repositories; a third place would not be read above. */
    public function testTablesAreCreatedOnlyWhereThisTestLooks(): void
    {
        $found = [];
        $root  = dirname(__DIR__, 2);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/app', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $code = (string) preg_replace('~/\*.*?\*/|^\s*//[^\n]*~ms', '', (string) file_get_contents($file->getPathname()));
            if (preg_match('/CREATE TABLE\s+(IF NOT EXISTS\s+)?[`{$]/', $code) === 1) {
                $found[] = $file->getFilename();
            }
        }
        sort($found);
        self::assertSame(['DisputeRepository.php', 'SignalRepository.php'], $found);
    }

    /** @return array<string, array<string, string>> */
    private static function installEverything(): array
    {
        global $wpdb;
        if (!defined('DB_NAME')) {
            define('DB_NAME', (string) $wpdb->get_var('SELECT DATABASE()'));
        }

        // By name in the registry, and in the schema files below: some tables are only in one of them.
        $names = ['disputes', 'dispute_decisions', 'user_reports', 'onchain_signals'];
        foreach ((new \ReflectionClass(TableRegistry::class))->getMethods(\ReflectionMethod::IS_STATIC) as $method) {
            if ($method->isPublic() && $method->getNumberOfParameters() === 0 && (string) $method->getReturnType() === 'string') {
                $names[] = self::short((string) $method->invoke(null));
            }
        }
        $exists = static fn (string $short): bool => $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->prefix . 'bcc_' . $short)) !== null;
        foreach (glob(dirname(__DIR__, 2) . '/includes/database/schema-*.php') ?: [] as $file) {
            $code  = (string) file_get_contents($file);
            $known = get_defined_functions()['user'];
            require_once $file;

            preg_match_all("/DB::table\\('(\\w+)'\\)|prefix \\. 'bcc_(\\w+)'|TableRegistry::(\\w+)\\(\\)/", $code, $m, PREG_SET_ORDER);
            $here = array_map(static fn (array $hit): string => match (true) {
                ($hit[3] ?? '') !== '' => self::short(TableRegistry::{$hit[3]}()),
                ($hit[2] ?? '') !== '' => $hit[2],
                default                => $hit[1],
            }, $m);
            $here  = array_values(array_diff(array_unique($here), self::DROPPED));
            $names = array_merge($names, $here);

            foreach (array_diff(get_defined_functions()['user'], $known) as $function) {
                if (preg_match('/_create_\w+_tables?$/', $function) === 1 && array_filter($here, static fn (string $name): bool => !$exists($name)) !== []) {
                    $function();
                }
            }
        }
        $exists('disputes') && $exists('dispute_decisions') && $exists('user_reports') || DisputeRepository::install();
        $exists('onchain_signals') || SignalRepository::install_own_table();
        \bcc_onchain_add_collections_provisioning_state();

        $installed = [];
        foreach (array_diff(array_unique($names), self::DROPPED) as $name) {
            foreach ($wpdb->get_results($wpdb->prepare(
                'SELECT COLUMN_NAME AS name, DATA_TYPE AS type FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
                $wpdb->prefix . 'bcc_' . $name
            )) as $column) {
                $installed[$name][(string) $column->name] = (string) $column->type;
            }
            self::assertArrayHasKey($name, $installed, "{$name} was not installed, so its columns were not looked at");
        }

        return $installed;
    }

    private static function short(string $table): string
    {
        global $wpdb;

        return substr($table, strlen($wpdb->prefix . 'bcc_'));
    }
}
