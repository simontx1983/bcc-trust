<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\AuditLogRepository;
use BCC\Trust\Core\Repositories\PatternRepository;
use BCC\Trust\Core\Repositories\UserInfoRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Security\BehavioralAnalyzer;
use BCC\Trust\Core\Support\ReciprocityObservation;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Only positive reviews, reviewing each other and a steady weekly rhythm are
 * what honest, loyal members do. Staff see these signs; they weigh nothing.
 */
#[Group('unit')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class LoyalMembersGetNoFraudPointsTest extends TestCase
{
    private const LOYAL = ['extreme_upvoting', 'reciprocal_voting', 'perfect_weekly_consistency', 'minimal_weekly_variance'];

    public static int $storedBehaviour = -1;

    protected function setUp(): void
    {
        foreach ([
            'wp_cache_get' => 'function wp_cache_get($k, string $g = "", bool $f = false, &$found = null) { return false; }',
            'wp_cache_add' => 'function wp_cache_add($k, $v, string $g = "", int $e = 0): bool { return true; }',
            'wp_cache_set' => 'function wp_cache_set($k, $v, string $g = "", int $e = 0): bool { return true; }',
        ] as $name => $code) {
            if (!function_exists('BCC\\Trust\\Core\\Security\\' . $name)) {
                eval('namespace BCC\\Trust\\Core\\Security; ' . $code);
            }
        }
    }

    /**
     * @param list<int> $directions one review each, newest first
     * @param list<int> $weeks      actions per week
     * @return array{behavior_score: int, flags: array<int, string>}
     */
    private function analyse(array $directions, int $mutual, array $weeks): array
    {
        $votes = new class($directions, $mutual) extends VoteRepository {
            /** @param list<int> $directions */
            public function __construct(private array $directions, private int $mutual) {}
            public function getRecentVotesForUser(int $userId, int $limit = 100): array
            {
                $rows = [];
                foreach ($this->directions as $i => $direction) {
                    // Some days apart, never the same distance or weight.
                    $rows[] = (object) ['vote_type' => $direction, 'weight' => 1 + $i / 100, 'created_at' => gmdate('Y-m-d H:i:s', 1790000000 - $i * 86400 * 3 - $i * $i * 977)];
                }
                return $rows;
            }
            public function getVotedPagesWithOwners(int $userId, int $limit = 500): array
            {
                return array_map(static fn (int $i): object => (object) ['page_id' => 100 + $i, 'page_owner_id' => 200 + $i], array_keys($this->directions));
            }
            public function countReciprocalVotes(int $userId): int { return $this->mutual; }
            public function getPageScoresForPageIds(array $pageIds): array { return array_fill(0, count($pageIds), 55.0); }
        };
        $audit = new class($weeks) extends AuditLogRepository {
            /** @param list<int> $weeks */
            public function __construct(private array $weeks) {}
            public function getActivityBreakdown(int $userId, int $days = 30): array { return []; }
            public function getRecentActions(int $userId, int $days = 30): array { return []; }
            public function getWeeklyActivitySummary(int $userId, int $days = 90): array
            {
                return array_map(static fn (int $n): object => (object) ['action_count' => $n], $this->weeks);
            }
        };
        $info = new class extends UserInfoRepository {
            public function __construct() {}
            public function updateBehaviorScore(int $userId, int $score): void { LoyalMembersGetNoFraudPointsTest::$storedBehaviour = $score; }
        };
        $patterns = new class extends PatternRepository {
            public function __construct() {}
        };

        $class    = new \ReflectionClass(BehavioralAnalyzer::class);
        $analyzer = $class->newInstanceWithoutConstructor();
        foreach ([
            'voteRepo' => $votes, 'auditLogRepo' => $audit, 'userInfoRepo' => $info, 'patternRepo' => $patterns,
            'fraudMedium' => BCC_TRUST_FRAUD_MEDIUM, 'automationMedium' => BCC_TRUST_AUTOMATION_MEDIUM,
            'minVotesReliable' => BCC_TRUST_MIN_VOTES_RELIABLE, 'ringMinMutual' => BCC_TRUST_RING_MIN_MUTUAL,
        ] as $property => $value) {
            $class->getProperty($property)->setValue($analyzer, $value);
        }

        /** @var array{behavior_score: int, flags: array<int, string>} $result */
        $result = $analyzer->analyzeUserBehavior(7);

        return $result;
    }

    public function testALoyalMemberShowsEverySignAndGetsNoPoints(): void
    {
        $result = $this->analyse(array_fill(0, 12, 1), 4, [3, 3, 3, 3, 3, 3]);

        self::assertSame(0, $result['behavior_score']);
        self::assertSame(0, self::$storedBehaviour, 'the stored behaviour score follows');
        self::assertEqualsCanonicalizing(self::LOYAL, $result['flags'], 'staff still see all four');
    }

    /** The other checks keep their weight, also next to the four signs. */
    public function testTheOtherChecksKeepTheirWeight(): void
    {
        $onlyNegative = $this->analyse(array_fill(0, 12, -1), 4, [3, 3, 3, 3, 3, 3]);
        self::assertSame(25, $onlyNegative['behavior_score']);
        self::assertContains('extreme_downvoting', $onlyNegative['flags']);

        $switching = $this->analyse([1, -1, 1, -1, 1, -1, 1, -1, 1, -1, 1, -1], 0, [1, 9, 40]);
        self::assertSame(15, $switching['behavior_score']);
        self::assertSame(['frequent_vote_changes'], array_values($switching['flags']));
    }

    public function testStaffScreensMarkExactlyTheseSignsAsObservations(): void
    {
        self::assertSame(
            ['very_low_trust', 'low_trust', ...array_map(static fn (string $flag): string => 'behavior_' . $flag, self::LOYAL)],
            array_keys(ReciprocityObservation::POINTS_IN_CONFIG)
        );
        foreach (ReciprocityObservation::POINTS_IN_CONFIG as $trigger => $points) {
            self::assertSame(0, constant($points), $points);
            self::assertTrue(ReciprocityObservation::isNonPunitive($trigger), $trigger);
        }
        foreach (['behavior_extreme_downvoting', 'behavior_regular_timing', 'behavior_rapid_fire_voting', 'behavior_voting_bursts', 'behavior_single_owner_focus'] as $trigger) {
            self::assertFalse(ReciprocityObservation::isNonPunitive($trigger), $trigger);
        }
    }

    /** The config file is the one place: a sign that gets points there is no observation any more. */
    public function testASignWithPointsInTheConfigIsNoObservation(): void
    {
        $root = dirname(__DIR__, 2);
        $code = 'define("ABSPATH", "x"); define("BCC_TRUST_FRAUD_POINTS_LOW_RANK", 5);'
            . ' @require ' . var_export($root . '/includes/config/fraud-detection.php', true) . ';'
            . ' require ' . var_export($root . '/app/Domain/Core/Support/ReciprocityObservation.php', true) . ';'
            . ' echo json_encode(array_map([\BCC\Trust\Core\Support\ReciprocityObservation::class, "isNonPunitive"], ["low_trust", "very_low_trust"]));';
        $process = proc_open([PHP_BINARY, '-n', '-r', $code], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $answer = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        self::assertSame(0, proc_close($process), (string) $answer);
        self::assertStringEndsWith('[false,true]', (string) $answer);
    }

    /** In the history the entry's own record decides about these signs, not today's config. */
    public function testAnEntryOfTheHistoryIsReadByItsOwnRecord(): void
    {
        foreach (array_keys(ReciprocityObservation::POINTS_IN_CONFIG) as $trigger) {
            self::assertTrue(ReciprocityObservation::wasNonPunitive($trigger, ['observations' => ['other', $trigger]]), $trigger);
            foreach ([null, [], ['observations' => []], ['observations' => 'x'], ['observations' => ['other']]] as $details) {
                self::assertFalse(ReciprocityObservation::wasNonPunitive($trigger, $details), $trigger);
            }
        }
        // The other observations never had points: marked with or without a record.
        foreach ([...ReciprocityObservation::TRIGGERS, ...ReciprocityObservation::CONSISTENCY_TRIGGERS] as $trigger) {
            self::assertTrue(ReciprocityObservation::wasNonPunitive($trigger, null), $trigger);
        }
        // A finding stays one, whatever the record says.
        self::assertFalse(ReciprocityObservation::wasNonPunitive('multi_account', ['observations' => ['multi_account']]));
    }
}
