<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Exceptions\VoteEligibilityException;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Repositories\ScoreRepository;
use BCC\Trust\Core\Repositories\UserInfoRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Core\Services\TrustScoreService;
use BCC\Trust\Core\Services\Vote\VoteEligibilityChecker;
use BCC\Trust\Core\Services\VotingPoints;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Rank\Repositories\PollRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The points a downvote needs, on the real tables: what is read, that a
 * refusal uses nothing up, and that the button and the click agree.
 */
#[Group('integration')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(VotingPoints::class)]
#[CoversClass(VoteEligibilityChecker::class)]
#[CoversClass(ScoreRepository::class)]
#[CoversClass(PollRepository::class)]
final class VotingPointsIntegrationTest extends TestCase
{
    private const VOTER = 7401;
    private const OTHER = 7402;
    private const PAGE  = 990001;

    protected function setUp(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        eval('namespace BCC\\Trust\\Core\\Security; function get_current_user_id(): int { return ' . self::VOTER . '; }');
        $GLOBALS['bcc_itest_current_user']  = self::VOTER;
        $GLOBALS['__bcc_test_object_cache'] = [];
        $_SERVER['REMOTE_ADDR']             = '203.0.113.7';
        if (!defined('DB_NAME')) {
            define('DB_NAME', (string) $wpdb->get_var('SELECT DATABASE()'));
        }

        DisputeRepository::install();
        foreach (['polls', 'user-verifications'] as $schema) {
            require_once dirname(__DIR__, 2) . "/includes/database/schema-{$schema}.php";
        }
        \bcc_trust_create_polls_table();
        \bcc_trust_create_user_verifications_table();
        self::assertSame('', $wpdb->last_error);
        $wpdb->query("DELETE FROM `{$wpdb->options}` WHERE option_name LIKE '\\_transient\\_bcc\\_rl\\_%' OR option_name LIKE '\\_transient\\_timeout\\_bcc\\_rl\\_%'");
        foreach ([TableRegistry::votes(), TableRegistry::scores(), TableRegistry::userInfo(), TableRegistry::polls(), TableRegistry::userVerifications(), DisputeRepository::disputes_table()] as $table) {
            self::assertNotFalse($wpdb->query("TRUNCATE TABLE `{$table}`"), $wpdb->last_error);
        }
        self::assertNotFalse($wpdb->insert(TableRegistry::userInfo(), [
            'user_id' => self::VOTER, 'user_login' => 'voter', 'user_email' => 'voter@example.test', 'display_name' => 'Voter', 'is_verified' => 1,
        ]), $wpdb->last_error);
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        unset($GLOBALS['bcc_itest_current_user'], $_SERVER['REMOTE_ADDR']);
    }

    /** One member through the cached row, several in one query: the same points. */
    public function testBothReadsGiveTheSamePoints(): void
    {
        $this->score(self::VOTER, ['positive_score' => 6.0, 'negative_score' => 1.0, 'attestation_bonus' => 0.5, 'penalty_adjustment' => -0.25]);
        $this->score(self::OTHER, ['positive_score' => 20.0], 5); // another category is not the member's score
        $points = new VotingPoints(new ScoreRepository());

        $several = $points->forMembers([self::VOTER, self::OTHER]);

        self::assertEqualsWithDelta(3.25, $points->forMember(self::VOTER)->points, 0.0001);
        self::assertEqualsWithDelta(3.25, $several[self::VOTER]->points, 0.0001);
        self::assertTrue($several[self::VOTER]->enough);
        self::assertSame(0.0, $points->forMember(self::OTHER)->points);
        self::assertSame(0.0, $several[self::OTHER]->points);
        self::assertFalse($several[self::OTHER]->enough);
    }

    public function testSeveralMembersAreOneQueryAndAFailedOneIsNotZeroPoints(): void
    {
        $wpdb   = $GLOBALS['wpdb'];
        $points = new VotingPoints(new ScoreRepository());
        $wpdb->resetQueryCount();
        $points->forMembers(range(1, 40));
        self::assertSame(1, $wpdb->queryCount);

        $wpdb->failQueriesMatching = '/' . preg_quote(TableRegistry::scores(), '/') . '/';
        foreach ([fn () => $points->forMembers([self::VOTER]), fn () => $points->forMember(self::VOTER)] as $read) {
            try {
                $read();
                self::fail('a read that did not run is not 0 points');
            } catch (RepositoryReadFailure) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testOnlyOpenPollsOfTheTypeAreCounted(): void
    {
        $wpdb  = $GLOBALS['wpdb'];
        $polls = new PollRepository();
        self::assertSame(0, $polls->countOpenOrFail('dispute'));

        foreach ([['dispute', 'open'], ['dispute', 'open'], ['dispute', 'closed'], ['other', 'open']] as $i => [$type, $status]) {
            self::assertNotFalse($wpdb->insert(TableRegistry::polls(), [
                'poll_type' => $type, 'subject_type' => $type, 'subject_id' => $i + 1, 'status' => $status,
                'opened_at' => '2026-01-01 00:00:00', 'binding_earliest_at' => '2026-01-08 00:00:00', 'expires_at' => '2026-01-15 00:00:00',
            ]), $wpdb->last_error);
        }
        self::assertSame(2, $polls->countOpenOrFail('dispute'));

        $wpdb->failQueriesMatching = '/open_polls/';
        $this->expectException(RepositoryReadFailure::class);
        $polls->countOpenOrFail('dispute');
    }

    /** Refused again and again, with the numbers each time, and no downvote of the day is used up. */
    public function testARefusalKeepsItsNumbersAndUsesNothingUp(): void
    {
        $this->mayDownvoteWith(2.96);

        for ($i = 0; $i < 5; $i++) {
            $refusal = $this->refusal(-1, self::PAGE);
            self::assertSame('points_required', $refusal->reason());
            self::assertSame(['points' => 2.9, 'minimum' => 3.0], $refusal->points?->toArray());
        }
        self::assertNull($this->refusal(1, self::PAGE), 'an upvote never asks');

        $GLOBALS['__bcc_test_object_cache'] = [];
        $GLOBALS['wpdb']->query('UPDATE `' . TableRegistry::scores() . '` SET attestation_bonus = 3, total_score = 53');
        for ($i = 0; $i < VoteEligibilityChecker::DOWNVOTE_DAILY_CAP; $i++) {
            self::assertNull($this->refusal(-1, self::PAGE + $i), 'all downvotes of the day are still there');
        }
        self::assertSame(VoteEligibilityException::RATE_LIMITED, $this->refusal(-1, self::PAGE + 9)?->getCode());
    }

    public function testAFailedReadIsNeverARefusalForPoints(): void
    {
        $this->mayDownvoteWith(3.0);
        self::assertNull($this->refusal(-1, self::PAGE), 'precondition; it also fills the 120 s cache');
        unset($GLOBALS['__bcc_test_object_cache']['bcc_trust_scores']); // the points are read again
        $GLOBALS['wpdb']->failQueriesMatching = '/' . preg_quote(TableRegistry::scores(), '/') . '/';

        try {
            $this->gates(-1, self::PAGE + 1);
            self::fail('the downvote must not go on');
        } catch (RepositoryReadFailure) {
            $GLOBALS['wpdb']->clearFaultInjection();
        }
        self::assertNull($this->refusal(-1, self::PAGE + 2));
        self::assertNull($this->refusal(-1, self::PAGE + 3), 'the failed try used nothing up');
    }

    /** @return array<string, array{string, ?string}> what stands in the way, and its reason */
    public static function obstacles(): array
    {
        return [
            'nothing'          => ['', null],
            'the tier'         => ['tier', 'tier_required'],
            'no verification'  => ['verification', 'verification_required'],
            'a dispute'        => ['dispute', 'downvote_after_dispute'],
            'too few points'   => ['points', 'points_required'],
        ];
    }

    /** Asking for the permission says what the click says, and uses no limit. */
    #[DataProvider('obstacles')]
    public function testThePermissionSaysWhatTheClickSays(string $missing, ?string $reason): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $this->mayDownvoteWith($missing === 'points' ? 1.25 : 4.0, $missing === 'tier' ? 'neutral' : 'trusted', $missing !== 'verification');
        if ($missing === 'dispute') {
            self::assertNotFalse($wpdb->insert(DisputeRepository::disputes_table(), [
                'vote_id' => 1, 'page_id' => self::PAGE, 'reporter_id' => self::OTHER, 'voter_id' => self::VOTER,
                'reason' => 'fixture', 'status' => 'accepted', 'created_at' => '2026-01-01 00:00:00',
            ]), $wpdb->last_error);
        }

        for ($i = 0; $i < VoteEligibilityChecker::DOWNVOTE_DAILY_CAP + 2; $i++) {
            $permission = $this->checker()->downvotePermission(self::VOTER, self::PAGE);
        }

        self::assertSame($reason, $permission['reason_code']);
        self::assertSame($reason === null, $permission['allowed']);
        self::assertSame(
            match ($missing) {
                'points' => ['points' => 1.2, 'minimum' => 3.0],
                ''       => ['points' => 4.0, 'minimum' => 3.0],
                default  => ['points' => null, 'minimum' => null],
            },
            ['points' => $permission['points'], 'minimum' => $permission['minimum']]
        );
        self::assertNull(wp_cache_get('eligibility_' . self::VOTER . '_-1', 'bcc_trust') ?: null, 'nothing is cached');

        $click = $this->refusal(-1, self::PAGE);
        self::assertSame($permission['unlock_hint'], $click?->getMessage());
        // The 120 s cache keeps the text of the first two only, so the click
        // has no reason for them, the first time and every time.
        $clicked = in_array($missing, ['dispute', 'points'], true) ? $reason : null;
        self::assertSame($clicked, $click?->reason());
        self::assertSame($clicked, $this->refusal(-1, self::PAGE)?->reason());
    }

    public function testThePermissionSaysTryAgainWhenAReadFails(): void
    {
        $this->mayDownvoteWith(4.0);
        $GLOBALS['wpdb']->failQueriesMatching = '/' . preg_quote(TableRegistry::scores(), '/') . '/';

        $permission = $this->checker()->downvotePermission(self::VOTER, self::PAGE);

        self::assertFalse($permission['allowed']);
        self::assertSame('unavailable', $permission['reason_code']);
        self::assertNull($permission['points']);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function mayDownvoteWith(float $points, string $tier = 'trusted', bool $verified = true): void
    {
        $this->score(self::VOTER, ['attestation_bonus' => $points, 'reputation_tier' => $tier]);
        if ($verified) {
            self::assertNotFalse($GLOBALS['wpdb']->insert(TableRegistry::userVerifications(), [
                'user_id' => self::VOTER, 'type' => 'github', 'provider_id' => 'fixture', 'status' => 'active',
            ]), $GLOBALS['wpdb']->last_error);
        }
    }

    /** @param array<string, float|string> $parts */
    private function score(int $userId, array $parts, int $category = 0): void
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertNotFalse($wpdb->insert(TableRegistry::scores(), $parts + [
            'page_id' => MemberSelfPageService::selfPageId($userId), 'category_id' => $category, 'page_owner_id' => $userId,
        ]), $wpdb->last_error);
        self::assertNotFalse($wpdb->query('UPDATE `' . TableRegistry::scores() . '` SET total_score = ' . TrustScoreService::formulaSql()), $wpdb->last_error);
    }

    private function checker(): VoteEligibilityChecker
    {
        // Only the general per-minute limit is left out: it is another counter.
        return new class (new VoteRepository(), new ReputationRepository(), new UserInfoRepository(), new VotingPoints(new ScoreRepository())) extends VoteEligibilityChecker {
            protected function enforceRateLimit(): void {}
        };
    }

    private function gates(int $voteType, int $pageId): void
    {
        (new \ReflectionMethod(VoteEligibilityChecker::class, 'assertVoterGates'))->invoke($this->checker(), self::VOTER, $pageId, $voteType);
    }

    private function refusal(int $voteType, int $pageId): ?VoteEligibilityException
    {
        try {
            $this->gates($voteType, $pageId);
        } catch (VoteEligibilityException $refusal) {
            return $refusal;
        }
        return null;
    }
}
