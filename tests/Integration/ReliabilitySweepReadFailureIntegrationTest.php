<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\AttestationRepository;
use BCC\Trust\Core\Repositories\AttestorReliabilityCacheRepository;
use BCC\Trust\Core\Repositories\ScoreRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Services\AttestationOutcomeClassifier;
use BCC\Trust\Core\Services\CronService;
use BCC\Trust\Disputes\Domain\DisputeStatus;
use BCC\Trust\Disputes\Repositories\DisputeDecisionRepository;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The nightly reliability job saves a member's figures only when every read
 * behind them succeeded.
 *
 * Four reads feed one saved row: the member's vouches, the disputes on the
 * pages they vouched for, who vouched after them, and the row saved last
 * time. Each answered "nothing there" when it failed, and the job saved a row
 * from that answer. Now the member is counted as failed, their old row stays,
 * and the job goes on with the next member. A row that can't be saved counts
 * as failed too, and a member who withdrew everything is still visited until
 * their row has settled.
 *
 * Runs the REAL job and the REAL SQL; one read at a time is broken, both with
 * a database error and in wpdb's silent way (false, no error text, the
 * previous rows still readable).
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(CronService::class)]
#[CoversClass(AttestationOutcomeClassifier::class)]
#[CoversClass(AttestationRepository::class)]
#[CoversClass(AttestorReliabilityCacheRepository::class)]
#[CoversClass(DisputeRepository::class)]
final class ReliabilitySweepReadFailureIntegrationTest extends TestCase
{
    private const MEMBER = 971001;
    private const NEXT   = 971002;
    private const PAGE   = 971101;
    private const QUIET  = 971102;

    private const VOUCHES   = '/SELECT id, target_kind, target_id, kind, .+ WHERE attestor_user_id = 971001 /s';
    private const DISPUTES  = '/SELECT (d\.)?page_id, (d\.)?status, (d\.)?resolved_at FROM /';
    private const FOLLOWERS = '/SELECT COUNT\(DISTINCT attestor_user_id\) .+ AND attestor_user_id != 971001 /s';
    private const MEMBERS   = '/SELECT DISTINCT attestor_user_id AS user_id/';
    private const SAVE      = '/INSERT INTO .+attestor_reliability_cache.+VALUES \(971001,/s';
    private const SAVED_ROW = '/SELECT user_id, operator_reliability, .+ WHERE user_id = 971001 /s';

    protected function setUp(): void
    {
        parent::setUp();
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->clearFaultInjection();
        $GLOBALS['__bcc_test_object_cache'] = [];

        // The harness does not install these two; use the plugin's installers.
        $db = dirname(__DIR__, 2) . '/includes/database/';
        foreach ([
            [TableRegistry::trustAttestations(), 'schema-trust-attestations.php', 'bcc_trust_create_trust_attestations_table'],
            [TableRegistry::attestorReliabilityCache(), 'schema-attestor-reliability-cache.php', 'bcc_trust_create_attestor_reliability_cache_table'],
        ] as [$table, $file, $installer]) {
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
                require_once $db . $file;
                $installer();
            }
        }
        // Only the columns the job reads (DisputeBackstopCursor precedent).
        $disputes = DisputeRepository::disputes_table();
        $wpdb->query("DROP TABLE IF EXISTS `{$disputes}`");
        $wpdb->query(
            "CREATE TABLE `{$disputes}` (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                page_id BIGINT UNSIGNED NOT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'reviewing',
                resolved_at DATETIME NULL
             ) ENGINE=InnoDB"
        );
        self::assertSame('', $wpdb->last_error, 'fixture table must be creatable');
        $wpdb->query('CREATE TABLE IF NOT EXISTS `' . DisputeDecisionRepository::decisions_table() . '` (
            dispute_id BIGINT UNSIGNED NOT NULL, downvote_result VARCHAR(10) NULL) ENGINE=InnoDB');
        self::assertSame('', $wpdb->last_error, 'the read leaves out disputes whose downvote was already gone');
        $this->clearTables();
        Logger::reset();
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $GLOBALS['__bcc_test_object_cache'] = [];
        $this->clearTables();
        $GLOBALS['wpdb']->query('DROP TABLE IF EXISTS `' . DisputeRepository::disputes_table() . '`, `' . DisputeDecisionRepository::decisions_table() . '`');
        parent::tearDown();
    }

    private function clearTables(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        foreach ([TableRegistry::trustAttestations(), TableRegistry::attestorReliabilityCache()] as $table) {
            $wpdb->query("DELETE FROM `{$table}`");
            self::assertSame('', $wpdb->last_error, "{$table} must be installed");
        }
        delete_option('bcc_attestor_reliability_cursor');
    }

    /** @param array<string, mixed> $row */
    private function insert(string $table, array $row): void
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertNotFalse($wpdb->insert($table, $row), $wpdb->last_error);
    }

    private function vouch(int $member, int $page, string $at): void
    {
        $this->insert(TableRegistry::trustAttestations(), [
            'attestor_user_id' => $member,
            'target_kind'      => 'validator_card',
            'target_id'        => $page,
            'kind'             => 'vouch',
            'created_at'       => $at,
        ]);
    }

    /**
     * MEMBER vouched for two pages. PAGE got an upheld dispute afterwards
     * (counts 0), QUIET got a vouch from NEXT afterwards (counts 1), so the
     * figure is 0.5. Last night's row says 0.9, with a comparison figure of
     * 0.8 that is one day old.
     */
    private function seed(): void
    {
        $this->vouch(self::MEMBER, self::PAGE, '2026-10-01 00:00:00');
        $this->vouch(self::MEMBER, self::QUIET, '2026-10-01 00:00:00');
        $this->vouch(self::NEXT, self::QUIET, '2026-10-05 00:00:00');
        $this->insert(DisputeRepository::disputes_table(), [
            'page_id'     => self::PAGE,
            'status'      => DisputeStatus::REJECTED,
            'resolved_at' => '2026-10-10 00:00:00',
        ]);
        $this->insert(TableRegistry::attestorReliabilityCache(), [
            'user_id'              => self::MEMBER,
            'operator_reliability' => 0.9,
            'reliability_standing' => 'consistent',
            'attestation_count'    => 7,
            'trend'                => 'improving',
            'reliability_baseline' => 0.8,
            'baseline_at'          => gmdate('Y-m-d H:i:s', time() - 86400),
            'computed_at'          => '2026-10-20 00:00:00',
        ]);
    }

    /** @return array<string, mixed>|null */
    private function savedRow(int $member): ?array
    {
        $wpdb = $GLOBALS['wpdb'];
        $row  = $wpdb->get_row($wpdb->prepare(
            'SELECT user_id, operator_reliability, attestation_count, trend, reliability_baseline, baseline_at, computed_at,'
            . ' targets_disputed_and_upheld, targets_received_further_attestations, targets_clean_and_active FROM `'
            . TableRegistry::attestorReliabilityCache() . '` WHERE user_id = %d',
            $member
        ));
        self::assertSame('', $wpdb->last_error);
        return $row === null ? null : get_object_vars($row);
    }

    /** @return array{processed: int, failed: int} */
    private function runJob(): array
    {
        (new CronService(new VoteRepository(), new ScoreRepository()))->sweepAttestorReliability();

        $summary = array_values(array_filter(
            Logger::$lines,
            static fn (array $line): bool => str_contains($line['message'], 'reliability sweep complete')
        ));
        self::assertCount(1, $summary, 'the job must reach its end');
        return [
            'processed' => (int) $summary[0]['context']['processed'],
            'failed'    => (int) $summary[0]['context']['failed'],
        ];
    }

    public function testWithEveryReadAnsweredTheRowIsRecomputed(): void
    {
        $this->seed();

        self::assertSame(['processed' => 2, 'failed' => 0], $this->runJob());

        $row = $this->savedRow(self::MEMBER);
        self::assertNotNull($row);
        self::assertEqualsWithDelta(0.5, (float) $row['operator_reliability'], 0.0001);
        self::assertSame(2, (int) $row['attestation_count']);
        self::assertSame(1, (int) $row['targets_disputed_and_upheld']);
        self::assertSame(1, (int) $row['targets_received_further_attestations']);
        self::assertEqualsWithDelta(0.8, (float) $row['reliability_baseline'], 0.0001, 'a one-day-old comparison figure stays');
        self::assertSame('softening', $row['trend']);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function failedReads(): iterable
    {
        foreach ([
            'the vouches'     => self::VOUCHES,
            'the disputes'    => self::DISPUTES,
            'later vouches'   => self::FOLLOWERS,
            'last saved row'  => self::SAVED_ROW,
        ] as $name => $sql) {
            yield $name . ', with an error' => [$sql, false];
            yield $name . ', silently'      => [$sql, true];
        }
    }

    #[DataProvider('failedReads')]
    public function testAFailedReadKeepsTheOldRowAndIsCounted(string $sql, bool $silent): void
    {
        $this->seed();
        $before = $this->savedRow(self::MEMBER);
        $wpdb   = $GLOBALS['wpdb'];
        // The disputes are read for each member, so only the read that names
        // PAGE (MEMBER's) may fail; the other reads name the member.
        if ($sql === self::DISPUTES) {
            $sql = substr($sql, 0, -1) . '.+' . self::PAGE . '/s';
        }
        if ($silent) {
            $wpdb->failSilentlyMatching = $sql;
        } else {
            $wpdb->failQueriesMatching = $sql;
            $wpdb->failQueriesLimit    = 1;
        }

        $result = $this->runJob();

        self::assertSame(1, $silent ? $wpdb->silentFailures : $wpdb->injectedFailures, 'exactly this read must have failed');
        $wpdb->clearFaultInjection();
        self::assertSame($before, $this->savedRow(self::MEMBER), 'the old row must stay as it was');
        self::assertSame(['processed' => 1, 'failed' => 1], $result);
        self::assertNotNull($this->savedRow(self::NEXT), 'the next member is still done');
    }

    /**
     * A vouch can be withdrawn between the job's list of members and the
     * member's own read. That is an answer ("none"), not a failure: the row
     * is saved. The per-member step is called directly, because the list no
     * longer contains the member once the vouches are gone.
     */
    public function testAMemberWithNothingLeftStillGetsTheirRow(): void
    {
        $this->seed();
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->query($wpdb->prepare(
            'UPDATE `' . TableRegistry::trustAttestations() . '` SET revoked_at = UTC_TIMESTAMP() WHERE attestor_user_id = %d',
            self::MEMBER
        ));
        self::assertSame('', $wpdb->last_error);

        (new \ReflectionMethod(CronService::class, 'recomputeAttestorReliabilityRow'))->invoke(
            new CronService(new VoteRepository(), new ScoreRepository()),
            self::MEMBER,
            Plugin::instance()->attestationOutcomeClassifier(),
            new AttestorReliabilityCacheRepository(),
            BCC_RELIABILITY_HIGHLY_MIN,
            BCC_RELIABILITY_CONSISTENT_MIN,
            BCC_RELIABILITY_MIN_FOR_STANDING,
            BCC_RELIABILITY_TREND_EPSILON
        );

        $row = $this->savedRow(self::MEMBER);
        self::assertNotNull($row);
        self::assertSame(0, (int) $row['attestation_count']);
        self::assertEqualsWithDelta(0.0, (float) $row['operator_reliability'], 0.0001);
        self::assertSame('softening', $row['trend']);
    }

    private function withdrawEverything(int $member): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->query($wpdb->prepare(
            'UPDATE `' . TableRegistry::trustAttestations() . '` SET revoked_at = UTC_TIMESTAMP() WHERE attestor_user_id = %d',
            $member
        ));
        self::assertSame('', $wpdb->last_error);
    }

    public function testAMemberWhoWithdrewEverythingIsVisitedUntilTheRowHasSettled(): void
    {
        $this->seed();
        $this->withdrawEverything(self::MEMBER);

        self::assertSame(['processed' => 2, 'failed' => 0], $this->runJob());
        $row = $this->savedRow(self::MEMBER);
        self::assertNotNull($row);
        self::assertSame(0, (int) $row['attestation_count']);
        self::assertEqualsWithDelta(0.0, (float) $row['operator_reliability'], 0.0001);
        self::assertSame('softening', $row['trend']);

        // A week later the comparison figure rolls on and the trend is steady.
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->update(TableRegistry::attestorReliabilityCache(), ['baseline_at' => gmdate('Y-m-d H:i:s', time() - 8 * 86400)], ['user_id' => self::MEMBER]);
        $GLOBALS['__bcc_test_object_cache'] = [];
        Logger::reset();
        self::assertSame(['processed' => 2, 'failed' => 0], $this->runJob());
        self::assertSame('steady', $this->savedRow(self::MEMBER)['trend'] ?? null);

        Logger::reset();
        self::assertSame(['processed' => 1, 'failed' => 0], $this->runJob(), 'nothing left to settle');
    }

    /** One list from two sources: in order, nobody twice, page by page. */
    public function testTheListPagesThroughBothSourcesInOrder(): void
    {
        $this->vouch(self::MEMBER, self::PAGE, '2026-10-01 00:00:00');
        $this->vouch(self::MEMBER, self::QUIET, '2026-10-01 00:00:00');
        $this->vouch(971005, self::PAGE, '2026-10-01 00:00:00');
        foreach ([
            [971001, 2, 'steady'],
            [971003, 1, 'steady'],
            [971004, 0, 'softening'],
            [971006, 0, 'steady'],
        ] as [$member, $count, $trend]) {
            $this->insert(TableRegistry::attestorReliabilityCache(), [
                'user_id'           => $member,
                'attestation_count' => $count,
                'trend'             => $trend,
                'computed_at'       => '2026-10-20 00:00:00',
            ]);
        }
        $repo = new AttestationRepository();

        self::assertSame([971001, 971003], $repo->listDistinctAttestorIdsAfter(0, 2));
        self::assertSame([971004, 971005], $repo->listDistinctAttestorIdsAfter(971003, 2));
        self::assertSame([], $repo->listDistinctAttestorIdsAfter(971005, 2));
        self::assertSame([971001, 971003, 971004, 971005], $repo->listDistinctAttestorIdsAfter(0, 200));
    }

    /** An unreadable list is an error, not the end of the list. */
    #[DataProvider('bothWaysToFail')]
    public function testAnUnreadableMemberListIsAnErrorAndNotComplete(bool $silent): void
    {
        $this->seed();
        $before = $this->savedRow(self::MEMBER);
        update_option('bcc_attestor_reliability_cursor', self::MEMBER - 1, false);
        $wpdb = $GLOBALS['wpdb'];
        if ($silent) {
            $wpdb->failSilentlyMatching = self::MEMBERS;
        } else {
            $wpdb->failQueriesMatching = self::MEMBERS;
        }

        (new CronService(new VoteRepository(), new ScoreRepository()))->sweepAttestorReliability();

        self::assertSame(1, $silent ? $wpdb->silentFailures : $wpdb->injectedFailures);
        $wpdb->clearFaultInjection();
        $messages = array_column(Logger::$lines, 'message');
        self::assertCount(1, preg_grep('/reliability sweep stopped/', $messages) ?: []);
        self::assertSame([], preg_grep('/reliability sweep complete/', $messages));
        self::assertSame($before, $this->savedRow(self::MEMBER));
        self::assertSame(0, (int) get_option('bcc_attestor_reliability_cursor'), 'the next run starts at the beginning');

        Logger::reset();
        self::assertSame(['processed' => 2, 'failed' => 0], $this->runJob(), 'and the lock was released');
    }

    #[DataProvider('bothWaysToFail')]
    public function testARowThatIsNotSavedCountsAsFailed(bool $silent): void
    {
        $this->seed();
        $before = $this->savedRow(self::MEMBER);
        $wpdb   = $GLOBALS['wpdb'];
        if ($silent) {
            $wpdb->failSilentlyMatching = self::SAVE;
        } else {
            $wpdb->failQueriesMatching = self::SAVE;
        }

        $result = $this->runJob();

        self::assertSame(1, $silent ? $wpdb->silentFailures : $wpdb->injectedFailures, 'exactly this save must have failed');
        $wpdb->clearFaultInjection();
        self::assertSame(['processed' => 1, 'failed' => 1], $result);
        self::assertSame($before, $this->savedRow(self::MEMBER));
        self::assertNotNull($this->savedRow(self::NEXT), 'the next member is still done');
    }

    /** @return iterable<string, array{bool}> */
    public static function bothWaysToFail(): iterable
    {
        yield 'with an error' => [false];
        yield 'silently'      => [true];
    }

    /** Account deletion: no list of backed pages, so no vouch may go yet. */
    #[DataProvider('bothWaysToFail')]
    public function testAccountDeletionKeepsTheVouchesWhenTheyCannotBeRead(bool $silent): void
    {
        $this->seed();
        $wpdb = $GLOBALS['wpdb'];
        if ($silent) {
            $wpdb->failSilentlyMatching = self::VOUCHES;
        } else {
            $wpdb->failQueriesMatching = self::VOUCHES;
        }

        $purged = Plugin::instance()->userLifecycleService()->purgeAttestationsFor(self::MEMBER);

        self::assertSame(1, $silent ? $wpdb->silentFailures : $wpdb->injectedFailures);
        $wpdb->clearFaultInjection();
        self::assertFalse($purged);
        self::assertCount(2, (new AttestationRepository())->listActiveByAttestor(self::MEMBER));
        self::assertNotNull($this->savedRow(self::MEMBER));
    }

    public function testADeletedAccountsRowGoesAndNobodyElses(): void
    {
        $this->seed();
        $this->runJob();
        $repo = new AttestorReliabilityCacheRepository();

        self::assertTrue($repo->deleteForUser(self::MEMBER));

        self::assertNull($this->savedRow(self::MEMBER));
        self::assertNotNull($this->savedRow(self::NEXT));
        self::assertTrue($repo->deleteForUser(self::MEMBER), 'nothing left to delete is fine');

        $GLOBALS['wpdb']->failQueriesMatching = '/DELETE FROM .+attestor_reliability_cache/s';
        self::assertFalse($repo->deleteForUser(self::NEXT));
    }

    public function testTheNextNightCatchesUp(): void
    {
        $this->seed();
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->failQueriesMatching = self::VOUCHES;
        $this->runJob();
        $wpdb->clearFaultInjection();
        Logger::reset();

        self::assertSame(['processed' => 2, 'failed' => 0], $this->runJob());

        $row = $this->savedRow(self::MEMBER);
        self::assertNotNull($row);
        self::assertEqualsWithDelta(0.5, (float) $row['operator_reliability'], 0.0001);
    }

    /**
     * Everybody else who asks (a member's own page, vouching) keeps the
     * answer they have today: a failed read looks empty.
     */
    #[DataProvider('failedReads')]
    public function testOtherCallersAreNotStopped(string $sql, bool $silent): void
    {
        $this->seed();
        $wpdb = $GLOBALS['wpdb'];
        if ($silent) {
            $wpdb->failSilentlyMatching = $sql;
        } else {
            $wpdb->failQueriesMatching = $sql;
        }

        $counted = Plugin::instance()->attestationOutcomeClassifier()->classifyForAttestor(self::MEMBER)['counted'];
        $saved   = (new AttestorReliabilityCacheRepository())->getByUserId(self::MEMBER);

        self::assertGreaterThan(0, $silent ? $wpdb->silentFailures : $wpdb->injectedFailures, 'the read must have failed');
        self::assertSame($sql === self::VOUCHES ? 0 : 2, $counted);
        self::assertSame($sql === self::SAVED_ROW, $saved === null);
    }
}
