<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Application\TrustReadService;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Rank\Repositories\ClusterFindingsRepository;
use BCC\Trust\Rank\Repositories\FindingsRepository;
use BCC\Trust\Rank\Repositories\LoginDaysRepository;
use BCC\Trust\Rank\Repositories\RankEventsRepository;
use BCC\Trust\Rank\Repositories\RankStateRepository;
use BCC\Trust\Rank\Repositories\TierDaysRepository;
use BCC\Trust\Rank\Services\IndependenceResolver;
use BCC\Trust\Rank\Services\RankPromotionEngine;
use BCC\Trust\Rank\Services\RankScoreCalculator;
use BCC\Trust\Rank\Support\RankScoringConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoUsersTableFixture.php';

/**
 * The rank of a member banned in PeepSo stands still, and a recovery that was
 * running waits: real ban, real rank row, real Permissions. The member has no
 * evidence, so an ordinary run starts a recovery and ends it with a demotion.
 *
 * Days pass by moving the stored times back; each day ends with the daily run.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(RankPromotionEngine::class)]
#[CoversClass(RankStateRepository::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RankDuringABanIntegrationTest extends TestCase
{
    use PeepSoUsersTableFixture;

    private const MEMBER = 938451;
    private const DAY    = 86400;

    protected function setUp(): void
    {
        require_once __DIR__ . '/member-ban-integration-stubs.php';
        $GLOBALS['bcc_itest_admins'] = [];
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->ensurePeepSoUsersTable();
        $this->purge();
        Logger::reset();
        $GLOBALS['bcc_itest_rank_hooks'] = [];
        self::assertNotFalse($GLOBALS['wpdb']->insert($GLOBALS['wpdb']->prefix . 'peepso_users', ['usr_id' => self::MEMBER, 'usr_role' => 'member']));
        (new \ReflectionProperty(\BCC\Core\ServiceLocator::class, 'cache'))
            ->setValue(null, ['bcc.resolve.trust_read_service' => new TrustReadService(new VoteRepository())]);
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
        $this->dropPeepSoUsersTable();
    }

    private function purge(): void
    {
        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->prefix}peepso_users WHERE usr_id = " . self::MEMBER);
        $wpdb->query("DELETE FROM {$wpdb->usermeta} WHERE user_id = " . self::MEMBER);
        $wpdb->query('DELETE FROM ' . TableRegistry::userInfo() . ' WHERE user_id = ' . self::MEMBER);
        $wpdb->query('DELETE FROM ' . TableRegistry::rankState() . ' WHERE user_id = ' . self::MEMBER);
    }

    /** A veteran, last evaluated now, in recovery with this many days left (null = no recovery). */
    private function veteran(?int $daysLeft): void
    {
        global $wpdb;
        $row = [
            'user_id' => self::MEMBER, 'rank_slug' => 'veteran',
            'apprentice_awarded_at' => '2026-01-01 00:00:00', 'updated_at' => gmdate('Y-m-d H:i:s'),
        ];
        if ($daysLeft !== null) {
            $row += ['recovery_status' => 'grace', 'recovery_deadline' => gmdate('Y-m-d H:i:s', time() + $daysLeft * self::DAY)];
        }
        self::assertNotFalse($wpdb->insert(TableRegistry::rankState(), $row), $wpdb->last_error);
    }

    private function ban(?int $days = null): void
    {
        global $wpdb;
        $wpdb->query("UPDATE {$wpdb->prefix}peepso_users SET usr_role = 'ban' WHERE usr_id = " . self::MEMBER);
        $wpdb->query("DELETE FROM {$wpdb->usermeta} WHERE meta_key = 'peepso_ban_user_date' AND user_id = " . self::MEMBER);
        if ($days !== null) {
            $wpdb->insert($wpdb->usermeta, [
                'user_id' => self::MEMBER, 'meta_key' => 'peepso_ban_user_date', 'meta_value' => (string) (time() + $days * self::DAY - 60),
            ]);
        }
    }

    private function lift(): void
    {
        global $wpdb;
        $wpdb->query("UPDATE {$wpdb->prefix}peepso_users SET usr_role = 'member' WHERE usr_id = " . self::MEMBER);
    }

    private function days(int $days, bool $run = true): void
    {
        global $wpdb;
        for ($i = 0; $i < $days; $i++) {
            self::assertNotFalse($wpdb->query('UPDATE ' . TableRegistry::rankState() . '
                SET updated_at = updated_at - INTERVAL 1 DAY, recovery_deadline = recovery_deadline - INTERVAL 1 DAY
              WHERE user_id = ' . self::MEMBER), $wpdb->last_error);
            self::assertNotFalse($wpdb->query("UPDATE {$wpdb->usermeta} SET meta_value = meta_value - " . self::DAY . "
              WHERE meta_key = 'peepso_ban_user_date' AND user_id = " . self::MEMBER), $wpdb->last_error);
            if ($run) {
                $this->daily();
            }
        }
    }

    private function daily(string $method = 'evaluate', ?object $finding = null): void
    {
        $GLOBALS['__bcc_test_object_cache'] = []; // a new request, more than a minute later
        self::engine($finding)->{$method}(self::MEMBER);
    }

    /** @return array{string, string, float|null} rank, recovery status, days left */
    private function state(): array
    {
        global $wpdb;
        $row = $wpdb->get_row('SELECT rank_slug, recovery_status, recovery_deadline FROM ' . TableRegistry::rankState() . ' WHERE user_id = ' . self::MEMBER);
        $left = $row->recovery_deadline === null ? null : round((strtotime($row->recovery_deadline . ' UTC') - time()) / self::DAY, 1);

        return [$row->rank_slug, $row->recovery_status, $left];
    }

    private static function engine(?object $finding): RankPromotionEngine
    {
        $events = new class extends RankEventsRepository {
            public function __construct()
            {
            }
            public function listActiveForSubject(int $subjectUserId): array
            {
                return [];
            }
        };
        $logins = new class extends LoginDaysRepository {
            public function __construct()
            {
            }
            public function distinctMonthCount(int $userId): int
            {
                return 20;
            }
            public function lastLoginDay(int $userId): ?string
            {
                return gmdate('Y-m-d');
            }
        };
        $tiers = new class extends TierDaysRepository {
            public function __construct()
            {
            }
            public function countQualifyingDays(int $userId, string $sinceDay, int $minTierOrd): int
            {
                return 999;
            }
        };
        $findings = new class ($finding) extends FindingsRepository {
            public function __construct(private readonly ?object $finding)
            {
            }
            public function getActiveForUser(int $userId): array
            {
                return $this->finding === null ? [] : [$this->finding];
            }
        };
        $clusters = new class extends ClusterFindingsRepository {
            public function __construct()
            {
            }
            public function listActiveConfirmed(): array
            {
                return [];
            }
        };
        $config = RankScoringConfig::fromDefaultFile();

        return new RankPromotionEngine(new RankStateRepository(), $events, $logins, $tiers, $findings, new IndependenceResolver($clusters), new RankScoreCalculator($config), $config);
    }

    /** What happens without a ban, so that the cases below mean something. */
    public function testWithoutABanTheRecoveryRunsOut(): void
    {
        $this->veteran(5);

        $this->days(4);
        self::assertSame(['veteran', 'grace', 1.0], $this->state());
        $this->days(1);

        self::assertSame(['apprentice', '', null], $this->state());
        self::assertSame(['bcc_rank_demoted'], $GLOBALS['bcc_itest_rank_hooks']);
    }

    public function testADeadlineThatWouldPassDuringTheBanWaits(): void
    {
        $this->veteran(5);
        $this->ban();

        $this->days(12);
        self::assertSame(['veteran', 'grace', 5.0], $this->state());
        $this->lift();

        $this->days(1);
        self::assertSame(['veteran', 'grace', 4.0], $this->state(), 'it goes on with the days that were left');
        self::assertSame([], $GLOBALS['bcc_itest_rank_hooks']);
        $this->days(4);
        self::assertSame(['apprentice', '', null], $this->state(), 'and ends as it would have');
    }

    /** Nobody lifts this one, and PeepSo keeps the role: no event, only the date. */
    public function testTheSameWhenTheBanRunsOut(): void
    {
        $this->veteran(5);
        $this->ban(8);

        $this->days(7);
        self::assertSame(['veteran', 'grace', 5.0], $this->state());
        $this->days(2);

        self::assertSame(['veteran', 'grace', 3.0], $this->state());
        self::assertSame([], $GLOBALS['bcc_itest_rank_hooks']);
    }

    public function testTwoBansOneAfterTheOther(): void
    {
        $this->veteran(5);
        $this->ban();
        $this->days(6);
        $this->lift();
        $this->days(1);
        $this->ban();
        $this->days(6);
        $this->lift();
        self::assertSame(['veteran', 'grace', 4.0], $this->state());

        // Lifted and set again between two runs.
        $this->ban();
        $this->days(6);

        self::assertSame(['veteran', 'grace', 4.0], $this->state());
    }

    /** The first ordinary run comes a day later: it must not find the deadline passed. */
    public function testTheLastDayOfARecoveryIsNotLost(): void
    {
        $this->veteran(1);
        $this->ban();
        $this->days(3);
        $this->lift();

        $this->days(1);

        self::assertSame(['veteran', 'grace', 1.0], $this->state());
    }

    public function testASecondRunOnTheSameDayMovesNothing(): void
    {
        $this->veteran(5);
        $this->ban();
        $this->days(1);

        $this->daily();
        $this->daily();

        self::assertSame(['veteran', 'grace', 5.0], $this->state());
    }

    /** The deadline can't be saved for four days, one of them past it. */
    public function testAFailedWriteDecidesNothingAndTheNextRunCatchesUp(): void
    {
        $this->veteran(3);
        $this->ban();
        $GLOBALS['wpdb']->failQueriesMatching = '/SET recovery_deadline = GREATEST/';
        $this->days(4);
        self::assertSame(['veteran', 'grace', -1.0], $this->state());
        self::assertCount(4, array_filter(Logger::$lines, static fn (array $l): bool => ($l['context']['path'] ?? '') === 'pause_recovery'));
        $GLOBALS['wpdb']->clearFaultInjection();

        $this->days(1);

        self::assertSame(['veteran', 'grace', 3.0], $this->state());
        self::assertSame([], $GLOBALS['bcc_itest_rank_hooks']);
    }

    public function testABanThatCannotBeReadChangesNoRankAndTheNextRunCatchesUp(): void
    {
        global $wpdb;
        $this->veteran(3);
        $this->ban();
        $change = static fn (string $from, string $to): string => "ALTER TABLE {$wpdb->prefix}peepso_users CHANGE {$from} {$to} VARCHAR(32) NOT NULL DEFAULT 'member'";
        self::assertNotFalse($wpdb->query($change('usr_role', 'usr_role_away')), $wpdb->last_error);
        try {
            $this->days(4);
        } finally {
            self::assertNotFalse($wpdb->query($change('usr_role_away', 'usr_role')), $wpdb->last_error);
        }
        self::assertSame(['veteran', 'grace', -1.0], $this->state());

        $this->days(1);

        self::assertSame(['veteran', 'grace', 3.0], $this->state());
        self::assertSame([], $GLOBALS['bcc_itest_rank_hooks']);
    }

    public function testNoRecoveryStartsDuringTheBan(): void
    {
        $this->veteran(null);
        $this->ban();

        $this->days(3);
        self::assertSame(['veteran', '', null], $this->state());
        $this->lift();
        $this->days(1);

        self::assertSame(['veteran', 'grace', 90.0], $this->state(), 'the ordinary rule, once the ban is over');
    }

    /** Staff decide this one; lifting the ban does not undo it. */
    public function testASevereFindingTakesTheRankDuringTheBan(): void
    {
        $this->veteran(5);
        $this->ban();
        $this->days(1);
        $finding = (object) [
            'score_penalty' => '40', 'penalty_expires_at' => gmdate('Y-m-d H:i:s', time() + 300 * self::DAY),
            'ceiling_rank_slug' => 'apprentice', 'ceiling_expires_at' => gmdate('Y-m-d H:i:s', time() + 300 * self::DAY),
        ];

        $this->daily('evaluateImmediate', $finding);

        self::assertSame(['apprentice', '', null], $this->state());
        self::assertSame(['bcc_rank_demoted'], $GLOBALS['bcc_itest_rank_hooks']);
        $this->days(1);
        $this->lift();
        $this->days(1);
        self::assertSame(['apprentice', '', null], $this->state());
    }

    /** Suspended by BCC as well: that rule stays as it is. */
    public function testOurOwnSuspensionStillCounts(): void
    {
        $this->veteran(3);
        $this->ban();
        self::assertNotFalse($GLOBALS['wpdb']->insert(TableRegistry::userInfo(), [
            'user_id' => self::MEMBER, 'user_login' => 'rank_ban', 'user_email' => 'rank_ban@example.test',
            'display_name' => 'R', 'is_suspended' => 1,
        ]));

        $this->days(3);

        self::assertSame(['apprentice', '', null], $this->state());
    }
}
