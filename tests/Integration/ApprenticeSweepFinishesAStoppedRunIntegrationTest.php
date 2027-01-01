<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Application\TrustReadService;
use BCC\Trust\Core\Application\WalletVerificationReadService;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Repositories\ContentReportRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Rank\Repositories\RankPendingRepository;
use BCC\Trust\Rank\Repositories\RankStateRepository;
use BCC\Trust\Rank\Services\ApprenticeReadinessService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoUsersTableFixture.php';

/**
 * The Apprentice sweep writes twice: the rank, then the closing of the
 * waiting row. Whatever happens between the two, a later run closes the row,
 * and the member is told exactly once.
 *
 * Real repositories on real tables. "Told" is the `bcc_rank_awarded` event,
 * which the bell hangs on.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(ApprenticeReadinessService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ApprenticeSweepFinishesAStoppedRunIntegrationTest extends TestCase
{
    use PeepSoUsersTableFixture;

    private const MEMBER = 938792;
    private const SECOND = 938793;
    private const TOLD   = [['bcc_rank_awarded', self::MEMBER, 'apprentice', '']];

    private const RANK_WRITE = '/INSERT IGNORE INTO \S*bcc_trust_rank_state/';
    private const CLOSE      = '/UPDATE \S*bcc_trust_rank_pending/';

    protected function setUp(): void
    {
        require_once __DIR__ . '/apprentice-sweep-stubs.php';
        require_once __DIR__ . '/member-ban-integration-stubs.php';
        $GLOBALS['bcc_itest_admins'] = [];
        $GLOBALS['bcc_itest_author'] = self::MEMBER;
        $GLOBALS['bcc_itest_authors'] = [];
        $GLOBALS['bcc_itest_told']   = [];
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->ensurePeepSoUsersTable();
        $this->purge();
        self::assertNotFalse($GLOBALS['wpdb']->insert($GLOBALS['wpdb']->prefix . 'peepso_users', ['usr_id' => self::MEMBER, 'usr_role' => 'member']));
        // Without the real service every member counts as suspended.
        (new \ReflectionProperty(\BCC\Core\ServiceLocator::class, 'cache'))
            ->setValue(null, ['bcc.resolve.trust_read_service' => new TrustReadService(new VoteRepository())]);
        // A clock that has just run out.
        self::assertTrue((new RankPendingRepository())->start(self::MEMBER, 'post', 101, 0, 0));
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
        $this->dropPeepSoUsersTable();
    }

    public function testAnUndisturbedRunGivesTheRankClosesTheRowAndTells(): void
    {
        self::assertSame(1, $this->sweep());
        self::assertSame(0, $this->sweep());

        self::assertSame(['apprentice', 'confirmed'], $this->rows());
        self::assertSame(self::TOLD, $GLOBALS['bcc_itest_told']);
    }

    public function testARunThatStoppedAfterTheRankIsFinishedByTheNext(): void
    {
        self::assertTrue((new RankStateRepository())->awardApprentice(self::MEMBER)); // and the run ends here

        self::assertSame(0, $this->sweep(), 'the rank is not counted a second time');
        self::assertSame(['apprentice', 'confirmed'], $this->rows());
        self::assertSame(self::TOLD, $GLOBALS['bcc_itest_told']);

        self::assertSame(0, $this->sweep());
        self::assertSame(self::TOLD, $GLOBALS['bcc_itest_told'], 'not told twice');
    }

    /** A rank that could not be written is not a rank that is already there. */
    public function testAFailedRankWriteLeavesTheRowWaiting(): void
    {
        $GLOBALS['wpdb']->failQueriesMatching = self::RANK_WRITE;
        self::assertSame(0, $this->sweep());
        self::assertSame(1, $GLOBALS['wpdb']->injectedFailures);
        self::assertSame([null, 'pending'], $this->rows());
        self::assertSame([], $GLOBALS['bcc_itest_told']);

        $GLOBALS['wpdb']->clearFaultInjection();
        self::assertSame(1, $this->sweep());
        self::assertSame(['apprentice', 'confirmed'], $this->rows());
        self::assertSame(self::TOLD, $GLOBALS['bcc_itest_told']);
    }

    /** One member's failed write doesn't hold up whoever comes after them. */
    public function testAFailedRankWriteDoesNotStopTheMembersAfterIt(): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_users', ['usr_id' => self::SECOND, 'usr_role' => 'member']));
        $GLOBALS['bcc_itest_authors'] = [202 => self::SECOND];
        self::assertTrue((new RankPendingRepository())->start(self::SECOND, 'post', 202, 0, 0));
        // The member whose write fails has waited longer, so they come first.
        self::assertSame(1, $wpdb->query('UPDATE ' . TableRegistry::rankPending() . ' SET due_at = due_at - INTERVAL 1 HOUR WHERE user_id = ' . self::MEMBER));

        $wpdb->failQueriesMatching = '/INSERT IGNORE INTO \S*bcc_trust_rank_state.*' . self::MEMBER . '/s';
        self::assertSame(1, $this->sweep());
        self::assertSame(1, $wpdb->injectedFailures);
        self::assertSame([null, 'pending'], $this->rows());
        self::assertSame(['apprentice', 'confirmed'], $this->rows(self::SECOND));
        self::assertSame([['bcc_rank_awarded', self::SECOND, 'apprentice', '']], $GLOBALS['bcc_itest_told']);
    }

    /** Told only by the run that closed the row, or the next one would tell again. */
    public function testAFailedClosingIsMadeUpForWithoutTellingTwice(): void
    {
        $GLOBALS['wpdb']->failQueriesMatching = self::CLOSE;
        self::assertSame(1, $this->sweep());
        self::assertSame(1, $GLOBALS['wpdb']->injectedFailures);
        self::assertSame(['apprentice', 'pending'], $this->rows());
        self::assertSame([], $GLOBALS['bcc_itest_told']);

        $GLOBALS['wpdb']->clearFaultInjection();
        self::assertSame(0, $this->sweep());
        self::assertSame(['apprentice', 'confirmed'], $this->rows());
        self::assertSame(self::TOLD, $GLOBALS['bcc_itest_told']);
    }

    /** The second run comes between the first one's two writes. */
    public function testTwoRunsAtOnceTellOnce(): void
    {
        $ranks = new class (fn () => $this->sweep()) extends RankStateRepository {
            public function __construct(private readonly \Closure $otherRun)
            {
                parent::__construct();
            }
            public function awardApprentice(int $userId): bool
            {
                $created = parent::awardApprentice($userId);
                ($this->otherRun)();

                return $created;
            }
        };

        self::assertSame(1, $this->sweep($ranks));
        self::assertSame(['apprentice', 'confirmed'], $this->rows());
        self::assertSame(self::TOLD, $GLOBALS['bcc_itest_told']);
    }

    /** Someone who has climbed on since isn't told about the first rank. */
    public function testAHigherRankSinceIsClosedWithoutTelling(): void
    {
        $ranks = new RankStateRepository();
        self::assertTrue($ranks->awardApprentice(self::MEMBER));
        self::assertTrue($ranks->persistEvaluation(self::MEMBER, 'journeyman', 50.0, [], 'none', null));

        self::assertSame(0, $this->sweep());
        self::assertSame(['journeyman', 'confirmed'], $this->rows());
        self::assertSame([], $GLOBALS['bcc_itest_told']);
    }

    private function sweep(?RankStateRepository $ranks = null): int
    {
        $wallets = new class extends WalletVerificationReadService {
            public function __construct()
            {
            }
        };

        return (new ApprenticeReadinessService(
            $ranks ?? new RankStateRepository(),
            new RankPendingRepository(),
            new ContentReportRepository(),
            $wallets
        ))->runConfirmationSweep();
    }

    /** @return array{string|null, string|null} the rank, the waiting row's state */
    private function rows(int $member = self::MEMBER): array
    {
        global $wpdb;

        return [
            $wpdb->get_var('SELECT rank_slug FROM ' . TableRegistry::rankState() . ' WHERE user_id = ' . $member),
            $wpdb->get_var('SELECT status FROM ' . TableRegistry::rankPending() . ' WHERE user_id = ' . $member),
        ];
    }

    private function purge(): void
    {
        global $wpdb;
        $members = self::MEMBER . ', ' . self::SECOND;
        $wpdb->query("DELETE FROM {$wpdb->prefix}peepso_users WHERE usr_id IN ({$members})");
        $wpdb->query('DELETE FROM ' . TableRegistry::rankState() . " WHERE user_id IN ({$members})");
        $wpdb->query('DELETE FROM ' . TableRegistry::rankPending() . " WHERE user_id IN ({$members})");
    }
}
