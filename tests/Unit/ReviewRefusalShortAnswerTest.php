<?php

declare(strict_types=1);

namespace {
    defined('DAY_IN_SECONDS') || define('DAY_IN_SECONDS', 86400);

    if (!function_exists('wp_cache_get')) {
        function wp_cache_get(string $key, string $group = ''): mixed
        {
            return $GLOBALS['__bcc_rrs'][$key] ?? false;
        }
    }
}

namespace BCC\Trust\Disputes\Repositories {
    if (!class_exists(UserReportRepository::class, false)) {
        final class UserReportRepository
        {
            /** @var list<array{int, int}> */
            public static array $pairs = [];

            public static function existsRecentReportBetween(int $reporterId, int $reportedId, string $sinceMysql): bool
            {
                return in_array([$reporterId, $reportedId], self::$pairs, true);
            }
        }
    }
    if (!class_exists(DisputeRepository::class, false)) {
        /** No disputes here. */
        final class DisputeRepository
        {
            /** @return array{accepted: bool, members_only: bool, open: bool, next_review_at: string|null} */
            public static function aboutReviewOf(int $voterId, int $pageId, bool $lock): array
            {
                return ['accepted' => false, 'members_only' => false, 'open' => false, 'next_review_at' => null];
            }
        }
    }
}

namespace BCC\Trust\Core\Security {
    if (!class_exists(RateLimiter::class, false)) {
        /** Writes down which limits were counted. */
        class RateLimiter
        {
            /** @var list<string> */
            public static array $counted = [];

            public static function enforce(string $action, ?int $limit = null, ?int $window = null): void
            {
                self::$counted[] = $action;
            }
        }
    }
}

namespace BCC\Trust\Core\Services\Vote {
    if (!function_exists(__NAMESPACE__ . '\\current_time')) {
        function current_time(string $type): int
        {
            return time();
        }
    }
}

namespace BCC\Trust\Tests\Unit {

    use BCC\Trust\Core\DTO\VoteEligibilityCacheEntry;
    use BCC\Trust\Core\Exceptions\VoteEligibilityException;
    use BCC\Trust\Core\Repositories\ReputationRepository;
    use BCC\Trust\Core\Repositories\UserInfoRepository;
    use BCC\Trust\Core\Repositories\VoteRepository;
    use BCC\Trust\Core\Security\RateLimiter;
    use BCC\Trust\Core\Services\MemberSelfPageService;
    use BCC\Trust\Core\Services\Vote\VoteEligibilityChecker;
    use BCC\Trust\Disputes\Repositories\UserReportRepository;
    use BCC\Trust\Tests\Stubs\StoredPointsRepository;
    use PHPUnit\Framework\Attributes\CoversClass;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;

    /** A refused review gives one short answer, and each rule answers in its place. */
    #[CoversClass(VoteEligibilityChecker::class)]
    #[RunTestsInSeparateProcesses]
    #[PreserveGlobalState(false)]
    final class ReviewRefusalShortAnswerTest extends TestCase
    {
        private const VOTER  = 7;
        private const MEMBER = 8;
        private const OTHER  = 9;
        private const TIER   = 'Only trusted or elite members can downvote.';

        protected function setUp(): void
        {
            parent::setUp();
            require_once dirname(__DIR__) . '/Stubs/voting-points-stubs.php';
            UserReportRepository::$pairs = [[self::MEMBER, self::VOTER]];
            RateLimiter::$counted        = [];
            $this->standing(null);
        }

        /** The voter's own standing, as the checker keeps it for two minutes. */
        private function standing(?string $refusal): void
        {
            foreach ([1, -1] as $voteType) {
                $GLOBALS['__bcc_rrs']['eligibility_' . self::VOTER . "_{$voteType}"] = new VoteEligibilityCacheEntry($refusal === null, $refusal);
            }
        }

        /** What the voter is told, or null when the review may go on. */
        private function answer(int $memberId, int $voteType, float $points = 50.0, ?int $before = null): ?string
        {
            $votes = $this->createStub(VoteRepository::class);
            $votes->method('get')->willReturn($before === null ? null : (object) ['vote_type' => $before]);
            $scores               = new StoredPointsRepository();
            $scores->everyoneElse = $points;
            $checker = new VoteEligibilityChecker(
                $votes,
                $this->createStub(ReputationRepository::class),
                $this->createStub(UserInfoRepository::class),
                $scores->points()
            );
            try {
                (new \ReflectionMethod($checker, 'assertVoterGates'))->invoke($checker, self::VOTER, MemberSelfPageService::selfPageId($memberId), $voteType);
            } catch (VoteEligibilityException $e) {
                self::assertSame([], RateLimiter::$counted, 'a refusal uses nothing up');
                self::$code = $e->getCode();

                return $e->getMessage();
            }

            return null;
        }

        private static int $code = -1;

        public function testTheAnswerIsShort(): void
        {
            self::assertSame("You can't review this member right now.", $this->answer(self::MEMBER, -1));
            self::assertSame(0, self::$code, 'an ordinary refusal, with no code of its own');
        }

        public function testOnlyThatReviewIsRefused(): void
        {
            self::assertNull($this->answer(self::MEMBER, 1));
            self::assertSame(['vote'], RateLimiter::$counted);
            RateLimiter::$counted = [];
            self::assertNull($this->answer(self::OTHER, -1));
            self::assertSame(['downvote_daily', 'vote'], RateLimiter::$counted);
        }

        /** The same words about every member, so the voter's own rules come first. */
        public function testTheVotersOwnRulesAnswerFirst(): void
        {
            foreach ([self::MEMBER, self::OTHER] as $member) {
                $this->standing(self::TIER);
                self::assertSame(self::TIER, $this->answer($member, -1));
                $this->standing(null);
                self::assertSame('You have already voted on this page.', $this->answer($member, -1, 50.0, -1));
                self::assertSame(
                    VoteEligibilityException::pointsRequired(new \BCC\Trust\Core\DTO\VotingPointsDTO(0.0, BCC_TRUST_MIN_POINTS_TO_VOTE))->getMessage(),
                    $this->answer($member, -1, 0.0)
                );
            }
        }
    }
}
