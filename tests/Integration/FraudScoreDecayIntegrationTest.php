<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Security {
    // The account-age step reads WordPress users.
    if (!function_exists(__NAMESPACE__ . '\\get_userdata')) {
        function get_userdata(int $id): object|false
        {
            return (object) ['ID' => $id, 'user_registered' => $GLOBALS['__decay_registered'][$id] ?? '2020-01-01 00:00:00'];
        }
    }
    // The log of the staff buttons.
    if (!function_exists(__NAMESPACE__ . '\\get_current_user_id')) {
        function get_current_user_id(): int
        {
            return 99;
        }
    }
}

namespace BCC\Trust\Core\Services {
    // The daily run records its day with this. A test can let it fail.
    if (!function_exists(__NAMESPACE__ . '\\update_option')) {
        function update_option(string $key, mixed $value, mixed $autoload = null): bool
        {
            return empty($GLOBALS['__decay_no_options']) && \update_option($key, $value, $autoload);
        }
    }
}

namespace BCC\Trust\Core\Services\Admin {
    // The two staff buttons write who pressed them, and answer on the page.
    foreach ([
        'get_current_user_id' => 'function get_current_user_id(): int { return 99; }',
        'wp_get_current_user' => 'function wp_get_current_user(): object { return (object) ["display_name" => "A Staff Member"]; }',
        'esc_html'            => 'function esc_html(string $text): string { return htmlspecialchars($text, ENT_QUOTES, "UTF-8"); }',
    ] as $name => $code) {
        if (!function_exists(__NAMESPACE__ . '\\' . $name)) {
            eval('namespace ' . __NAMESPACE__ . '; ' . $code);
        }
    }
}

namespace BCC\Trust\Tests\Integration {

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\UserInfoRepository;
use BCC\Trust\Core\Security\FraudDetector;
use BCC\Trust\Core\Services\FraudScoreDecay;
use BCC\Trust\Core\Support\ReciprocityObservation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoUsersTableFixture.php';

/**
 * Below BCC_TRUST_FRAUD_HIGH a fraud score comes down by one point a day once
 * its reason is gone. From there on only staff can lower it.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(FraudScoreDecay::class)]
#[CoversClass(UserInfoRepository::class)]
#[CoversClass(FraudDetector::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FraudScoreDecayIntegrationTest extends TestCase
{
    use PeepSoUsersTableFixture;

    private const FIRST  = 970701;
    private const SECOND = 970702;
    private const CLOSED = 970703; // a record without an account
    private const PAGE   = 970750;
    private const RANGE  = 'BETWEEN 970700 AND 970799';
    private const CURSOR = 'bcc_trust_fraud_refresh_cursor';

    protected function setUp(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $GLOBALS['__bcc_test_object_cache'] = [];
        $GLOBALS['__decay_registered']      = [];
        $GLOBALS['__decay_no_options']      = false;
        $this->ensurePeepSoUsersTable();
        $this->purge();
        // Rows of other files must not take part.
        $GLOBALS['wpdb']->query('UPDATE `' . TableRegistry::userInfo() . '` SET fraud_score = 0 WHERE NOT user_id ' . self::RANGE);
        foreach ([self::FIRST, self::SECOND] as $id) {
            self::assertNotFalse($GLOBALS['wpdb']->query(
                "INSERT INTO {$GLOBALS['wpdb']->users} (ID, user_login, user_email) VALUES ({$id}, 'fixture{$id}', 'fixture{$id}@example.test')"
            ), $GLOBALS['wpdb']->last_error);
        }
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
        $this->dropPeepSoUsersTable();
        delete_option(self::CURSOR);
    }

    private function purge(): void
    {
        global $wpdb;
        delete_option(FraudScoreDecay::OPTION);
        $wpdb->query("DELETE FROM {$wpdb->users} WHERE ID " . self::RANGE);
        $wpdb->query("DELETE FROM {$wpdb->prefix}peepso_users WHERE usr_id " . self::RANGE);
        foreach ([TableRegistry::activity(), TableRegistry::fraudAnalysis(), TableRegistry::userInfo(), TableRegistry::patterns()] as $table) {
            $wpdb->query("DELETE FROM `{$table}` WHERE user_id " . self::RANGE);
        }
        $wpdb->query('DELETE FROM `' . TableRegistry::votes() . '` WHERE voter_user_id ' . self::RANGE);
        $wpdb->query('DELETE FROM `' . TableRegistry::scores() . '` WHERE page_id ' . self::RANGE);
    }

    /** @param array<string, mixed> $more */
    private function member(int $userId, int $score, array $more = []): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert(TableRegistry::userInfo(), $more + [
            'user_id' => $userId, 'user_login' => 'fixture' . $userId, 'user_email' => 'fixture' . $userId . '@example.test',
            'display_name' => 'Fixture', 'trust_rank' => 0.5, 'is_verified' => 1,
            'fraud_score' => $score, 'peak_fraud_score' => $score, 'risk_level' => FraudDetector::getRiskLevel($score),
        ]), $wpdb->last_error);
    }

    private function stored(int $userId): object
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT fraud_score, peak_fraud_score, risk_level, risk_label, risk_color FROM `' . TableRegistry::userInfo() . '` WHERE user_id = %d',
            $userId
        ));
        self::assertIsObject($row);

        return $row;
    }

    private function score(int $userId): int
    {
        return (int) $this->stored($userId)->fraud_score;
    }

    /** One run on a new day. */
    private function nextDay(?UserInfoRepository $repo = null): int
    {
        $GLOBALS['__bcc_test_object_cache'] = [];
        $state = get_option(FraudScoreDecay::OPTION, []);
        if (is_array($state) && isset($state['day'])) {
            update_option(FraudScoreDecay::OPTION, ['day' => gmdate('Y-m-d', time() - 86400)] + $state, false);
        }

        return (new FraudScoreDecay($repo ?? new UserInfoRepository()))->runDaily();
    }

    public function testOnePointADayDownToNothing(): void
    {
        $this->member(self::FIRST, 3);

        $seen = [];
        for ($day = 0; $day < 5; $day++) {
            $this->nextDay();
            $seen[] = $this->score(self::FIRST);
        }

        self::assertSame([2, 1, 0, 0, 0], $seen);
    }

    public function testASecondRunOnTheSameDayLowersNobodyAgain(): void
    {
        $this->member(self::FIRST, 30);
        $decay = new FraudScoreDecay(new UserInfoRepository());

        self::assertSame(1, $decay->runDaily());
        self::assertSame(0, $decay->runDaily());
        self::assertSame(29, $this->score(self::FIRST));
    }

    public function testFromTheHighThresholdOnNothingAutomaticLowersIt(): void
    {
        $this->member(self::FIRST, BCC_TRUST_FRAUD_HIGH);
        $this->member(self::SECOND, 85);
        foreach ([self::FIRST, self::SECOND] as $id) {
            self::assertNotFalse($GLOBALS['wpdb']->insert(TableRegistry::activity(), [
                'user_id' => $id, 'action' => 'fixture', 'target_type' => 'user', 'target_id' => $id, 'created_at' => gmdate('Y-m-d H:i:s', time() - 86400),
            ]), $GLOBALS['wpdb']->last_error);
        }
        self::assertSame(0, FraudDetector::analyzeFraud(self::FIRST)['score'], 'control: no reason is left');

        for ($day = 0; $day < 4; $day++) {
            self::assertSame(0, $this->nextDay());
            update_option(self::CURSOR, 970700, false);
            Plugin::instance()->cronService()->dailyFraudRefresh();
        }

        self::assertSame([BCC_TRUST_FRAUD_HIGH, 85], [$this->score(self::FIRST), $this->score(self::SECOND)]);
        self::assertGreaterThan(0, (int) $GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM `' . TableRegistry::fraudAnalysis() . '` WHERE user_id = ' . self::SECOND), 'control: the refresh did look at them');
    }

    public function testOneBelowTheThresholdComesDown(): void
    {
        $this->member(self::FIRST, BCC_TRUST_FRAUD_HIGH - 1);

        self::assertSame(1, $this->nextDay());
        self::assertSame(BCC_TRUST_FRAUD_HIGH - 2, $this->score(self::FIRST));
    }

    public function testTheScoreStopsWhereAReasonStillStands(): void
    {
        $GLOBALS['__decay_registered'][self::FIRST] = gmdate('Y-m-d H:i:s', time() - 5 * 86400);
        $this->member(self::FIRST, 12);

        $seen = [];
        for ($day = 0; $day < 4; $day++) {
            $this->nextDay();
            $seen[] = $this->score(self::FIRST);
        }
        self::assertSame([11, 10, 10, 10], $seen, 'a new account keeps its 10');

        $GLOBALS['__decay_registered'][self::FIRST] = '2020-01-01 00:00:00';
        $this->nextDay();
        self::assertSame(9, $this->score(self::FIRST), 'the account has grown up');
    }

    /** A review at the same moment raises the score after it was judged. */
    public function testAScoreThatMovedInBetweenIsLeftAlone(): void
    {
        $this->member(self::FIRST, BCC_TRUST_FRAUD_HIGH - 1);
        $this->member(self::SECOND, 30);
        $racing = new class extends UserInfoRepository {
            public function lowerFraudScore(int $userId, int $judgedScore, int $newScore): bool
            {
                $GLOBALS['wpdb']->query($GLOBALS['wpdb']->prepare('UPDATE `' . TableRegistry::userInfo() . '` SET fraud_score = fraud_score + 1 WHERE user_id = %d', $userId));
                return parent::lowerFraudScore($userId, $judgedScore, $newScore);
            }
        };

        self::assertSame(0, $this->nextDay($racing));
        self::assertSame(BCC_TRUST_FRAUD_HIGH, $this->score(self::FIRST));
        self::assertSame(31, $this->score(self::SECOND), 'also far below the threshold');
    }

    public function testTheWriteItselfRefusesAScoreFromTheThresholdOn(): void
    {
        $this->member(self::FIRST, BCC_TRUST_FRAUD_HIGH);
        $this->member(self::SECOND, 0);
        $repo = new UserInfoRepository();

        self::assertFalse($repo->lowerFraudScore(self::FIRST, BCC_TRUST_FRAUD_HIGH, BCC_TRUST_FRAUD_HIGH - 1));
        self::assertFalse($repo->lowerFraudScore(self::SECOND, 0, -1));
        self::assertSame([BCC_TRUST_FRAUD_HIGH, 0], [$this->score(self::FIRST), $this->score(self::SECOND)]);
    }

    public function testASuspendedMemberAndAClosedAccountStayAsTheyAre(): void
    {
        $this->member(self::FIRST, 30, ['is_suspended' => 1]);
        $this->member(self::CLOSED, 30);

        self::assertSame(0, $this->nextDay());
        self::assertSame([30, 30], [$this->score(self::FIRST), $this->score(self::CLOSED)]);
        self::assertFalse((new UserInfoRepository())->lowerFraudScore(self::FIRST, 30, 29), 'suspended after being listed');
    }

    /** A ban in PeepSo counts as a suspension. */
    public function testABannedMemberStaysAndTheOthersComeDown(): void
    {
        global $wpdb;
        $this->member(self::FIRST, 30);
        $this->member(self::SECOND, 30);
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_users', ['usr_id' => self::FIRST, 'usr_role' => 'ban']), $wpdb->last_error);

        self::assertSame(1, $this->nextDay());
        self::assertSame([30, 29], [$this->score(self::FIRST), $this->score(self::SECOND)]);

        $wpdb->update($wpdb->prefix . 'peepso_users', ['usr_role' => 'member'], ['usr_id' => self::FIRST]);
        self::assertSame(2, $this->nextDay(), 'control: the ban was the reason');
    }

    public function testNobodyComesDownWhileTheBansCannotBeRead(): void
    {
        $this->member(self::FIRST, 30);
        $this->member(self::SECOND, 30);
        update_option(FraudScoreDecay::OPTION, ['day' => '2020-01-01', 'after' => self::FIRST], false);

        $GLOBALS['wpdb']->failQueriesMatching = '/peepso_users/';
        self::assertSame(0, $this->nextDay());
        self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures);
        $GLOBALS['wpdb']->clearFaultInjection();

        self::assertSame(30, $this->score(self::SECOND));
        self::assertSame(self::FIRST, get_option(FraudScoreDecay::OPTION)['after'], 'the place is kept');
        self::assertSame(1, $this->nextDay(), 'control: the next day goes on there');
        self::assertSame([30, 29], [$this->score(self::FIRST), $this->score(self::SECOND)]);
    }

    /** The day and the place are on record before a member's turn, so a run that dies there is neither repeated nor stuck. */
    public function testARunThatDiesIsNotRepeatedAndTheNextDayGoesOnBehindTheMember(): void
    {
        $this->member(self::FIRST, 30);
        $this->member(self::SECOND, 30);
        $seen = new class extends UserInfoRepository {
            /** @var array<int, mixed> what is on record at the moment a score moves */
            public array $record = [];
            public function getDecayCandidates(int $afterUserId, int $limit): array
            {
                $this->record[0] = get_option(FraudScoreDecay::OPTION);
                return parent::getDecayCandidates($afterUserId, $limit);
            }
            public function lowerFraudScore(int $userId, int $judgedScore, int $newScore): bool
            {
                $this->record[$userId] = get_option(FraudScoreDecay::OPTION);
                return parent::lowerFraudScore($userId, $judgedScore, $newScore);
            }
        };

        self::assertSame(2, $this->nextDay($seen));
        $today = gmdate('Y-m-d');
        self::assertSame([
            0            => ['day' => $today, 'after' => 0],
            self::FIRST  => ['day' => $today, 'after' => self::FIRST],
            self::SECOND => ['day' => $today, 'after' => self::SECOND],
        ], $seen->record);

        // The run died on the first member: this is what it left behind.
        update_option(FraudScoreDecay::OPTION, $seen->record[self::FIRST], false);
        self::assertSame(0, (new FraudScoreDecay(new UserInfoRepository()))->runDaily(), 'not again on the same day');
        self::assertSame(1, $this->nextDay());
        self::assertSame([29, 28], [$this->score(self::FIRST), $this->score(self::SECOND)]);
    }

    public function testNoScoreMovesWhenTheDayCannotBeRecorded(): void
    {
        $this->member(self::FIRST, 30);

        $GLOBALS['__decay_no_options'] = true;
        self::assertSame(0, (new FraudScoreDecay(new UserInfoRepository()))->runDaily());
        self::assertSame(30, $this->score(self::FIRST));

        $GLOBALS['__decay_no_options'] = false;
        self::assertSame(1, (new FraudScoreDecay(new UserInfoRepository()))->runDaily(), 'control');
    }

    /** A check that is still remembered from earlier does not decide. */
    public function testTheMemberIsCheckedAfresh(): void
    {
        $GLOBALS['__decay_registered'][self::FIRST] = gmdate('Y-m-d H:i:s', time() - 5 * 86400);
        $this->member(self::FIRST, 10);
        self::assertSame(10, FraudDetector::analyzeFraud(self::FIRST)['score']);
        $GLOBALS['__decay_registered'][self::FIRST] = '2020-01-01 00:00:00';
        self::assertSame(10, FraudDetector::analyzeFraud(self::FIRST)['score'], 'control: the old check is remembered');

        self::assertSame(1, (new FraudScoreDecay(new UserInfoRepository()))->runDaily());
        self::assertSame(9, $this->score(self::FIRST));
    }

    public function testAFailedReadLowersNothing(): void
    {
        $this->member(self::FIRST, 30);

        $GLOBALS['wpdb']->failQueriesMatching = '/COUNT\\(\\*\\) AS n FROM ' . preg_quote(TableRegistry::votes(), '/') . '/';
        self::assertSame(0, $this->nextDay(), 'the check of the member');
        self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures);
        $GLOBALS['wpdb']->clearFaultInjection();

        $GLOBALS['wpdb']->failQueriesMatching = '/SELECT ui\\.user_id, ui\\.fraud_score\\s/';
        self::assertSame(0, $this->nextDay(), 'the list of members');
        self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures);
        $GLOBALS['wpdb']->clearFaultInjection();

        self::assertSame(30, $this->score(self::FIRST));
        self::assertSame(1, $this->nextDay(), 'control: the next day works again');
    }

    public function testADayGoesOnWhereTheLastOneEnded(): void
    {
        $this->member(self::FIRST, 30);
        $this->member(self::SECOND, 30);
        update_option(FraudScoreDecay::OPTION, ['day' => '2020-01-01', 'after' => self::FIRST], false);

        self::assertSame(1, $this->nextDay());
        self::assertSame([30, 29], [$this->score(self::FIRST), $this->score(self::SECOND)]);
        self::assertSame(2, $this->nextDay(), 'the end was reached, so the next day starts from the front');
        self::assertSame([29, 28], [$this->score(self::FIRST), $this->score(self::SECOND)]);
    }

    /** A full batch is followed by the members after it, never by the same ones. */
    public function testTheNextBatchStartsAfterTheLastMember(): void
    {
        $asked = new class extends UserInfoRepository {
            /** @var list<int> */
            public array $after = [];
            public function getDecayCandidates(int $afterUserId, int $limit): array
            {
                $this->after[] = $afterUserId;
                $first = 970000 + count($this->after) * $limit;
                return count($this->after) > 2 ? [] : array_fill($first, $limit, 5);
            }
            public function lowerFraudScore(int $userId, int $judgedScore, int $newScore): bool
            {
                return true;
            }
        };

        self::assertSame(400, $this->nextDay($asked));
        self::assertSame([0, 970399, 970599], $asked->after);
    }

    public function testOnlyScoresBelowTheThresholdAreCandidates(): void
    {
        $this->member(self::FIRST, BCC_TRUST_FRAUD_HIGH);
        $this->member(self::SECOND, BCC_TRUST_FRAUD_HIGH - 1);

        self::assertSame([self::SECOND => BCC_TRUST_FRAUD_HIGH - 1], (new UserInfoRepository())->getDecayCandidates(self::FIRST - 1, 10));

        $GLOBALS['wpdb']->update(TableRegistry::userInfo(), ['is_suspended' => 1], ['user_id' => self::SECOND]);
        self::assertSame([], (new UserInfoRepository())->getDecayCandidates(self::FIRST - 1, 10), 'nor a suspended member');
    }

    /** The risk level that staff see belongs to the new score. */
    public function testTheRiskLevelComesDownWithTheScore(): void
    {
        $this->member(self::FIRST, BCC_TRUST_FRAUD_MEDIUM, ['risk_label' => 'Medium', 'risk_color' => '#000000']);

        $this->nextDay();

        $row = $this->stored(self::FIRST);
        self::assertSame(FraudDetector::getRiskLevel(BCC_TRUST_FRAUD_MEDIUM - 1), $row->risk_level);
        self::assertSame(\BCC\Trust\Core\Support\FraudClassification::label(BCC_TRUST_FRAUD_MEDIUM - 1), $row->risk_label);
        self::assertSame(\BCC\Trust\Core\Support\FraudClassification::color(BCC_TRUST_FRAUD_MEDIUM - 1), $row->risk_color);
        self::assertSame(BCC_TRUST_FRAUD_MEDIUM, (int) $row->peak_fraud_score, 'the record of the highest score stays');
    }

    /** Only a score above MEDIUM weighs on earlier reviews. */
    public function testReviewedPagesAreCountedAgainOnlyWhenItMatters(): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert(TableRegistry::scores(), ['page_id' => self::PAGE, 'page_owner_id' => 1, 'recalculate_required' => 0]), $wpdb->last_error);
        self::assertNotFalse($wpdb->insert(TableRegistry::votes(), ['voter_user_id' => self::FIRST, 'page_id' => self::PAGE, 'vote_type' => 1, 'weight' => 1, 'status' => 1]), $wpdb->last_error);
        $flag = static fn (): int => (int) $wpdb->get_var('SELECT recalculate_required FROM `' . TableRegistry::scores() . '` WHERE page_id = ' . self::PAGE);
        $this->member(self::FIRST, BCC_TRUST_FRAUD_MEDIUM);

        $this->nextDay();
        self::assertSame([BCC_TRUST_FRAUD_MEDIUM - 1, 0], [$this->score(self::FIRST), $flag()]);

        $wpdb->update(TableRegistry::userInfo(), ['fraud_score' => BCC_TRUST_FRAUD_MEDIUM + 1], ['user_id' => self::FIRST]);
        $this->nextDay();
        self::assertSame([BCC_TRUST_FRAUD_MEDIUM, 1], [$this->score(self::FIRST), $flag()]);
    }

    /** An old high score is a record. It no longer pulls the score up again. */
    public function testAnOldPeakDoesNotRaiseTheScore(): void
    {
        $this->member(self::FIRST, 10, ['peak_fraud_score' => 90]);

        FraudDetector::getEnhancedFraudScore(self::FIRST);

        $row = $this->stored(self::FIRST);
        self::assertSame([10, 90], [(int) $row->fraud_score, (int) $row->peak_fraud_score]);
    }

    /** Staff can lower a score from the threshold on, with both buttons. */
    public function testStaffCanStillLowerAHighScore(): void
    {
        $this->member(self::FIRST, 85);
        $this->member(self::SECOND, 85);
        $staff = Plugin::instance()->moderationService();

        ob_start();
        try {
            $again = $staff->reanalyzeUser(self::FIRST);
            $reset = $staff->resetFraudScore(self::SECOND);
        } finally {
            ob_end_clean();
        }

        self::assertTrue($again['success']);
        self::assertTrue($reset['success']);
        self::assertSame(26, $this->score(self::FIRST), '70% of a fresh 0, 30% of the old 85, and no floor from the old peak');
        self::assertSame(0, $this->score(self::SECOND));
    }

    /** Each entry of the staff history says itself which of its triggers cost nothing. */
    public function testAnEntryRecordsWhichOfItsTriggersAreObservations(): void
    {
        $this->member(self::FIRST, 0, ['trust_rank' => 0.05, 'is_verified' => 0]);

        FraudDetector::getEnhancedFraudScore(self::FIRST);

        $entries = Plugin::instance()->adminDashboardRepository()->getFraudHistory(self::FIRST);
        self::assertCount(1, $entries);
        $triggers = json_decode((string) $entries[0]->triggers, true);
        $details  = json_decode((string) $entries[0]->details, true);
        self::assertContains('very_low_trust', $triggers);
        self::assertContains('unverified_email', $triggers);
        self::assertTrue(ReciprocityObservation::wasNonPunitive('very_low_trust', $details));
        self::assertFalse(ReciprocityObservation::wasNonPunitive('unverified_email', $details));
        self::assertSame(['very_low_trust'], $details['observations']);
    }

    public function testTheDailyCleanupRunsIt(): void
    {
        $this->member(self::FIRST, 30);

        Plugin::instance()->cronService()->dailyCleanup();

        self::assertSame(29, $this->score(self::FIRST));
    }
}

}
