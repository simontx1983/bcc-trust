<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\DTO\VotingPointsDTO;
use BCC\Trust\Core\Exceptions\VoteEligibilityException;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Services\PostsService;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * F-391: what a review refused by the vote gates answers.
 *
 * The daily downvote cap and the general vote limit are RATE limits. They
 * used to answer bcc_forbidden 403 like an eligibility rule, and the general
 * limit escaped as a plain \Exception that the route logged as an ERROR and
 * reported as "Review could not be cast." A rate-limit refusal now carries
 * VoteEligibilityException::RATE_LIMITED and answers bcc_rate_limited, which
 * POST /posts turns into a 429 (the Envelope then adds the time left). Every
 * other refusal is unchanged.
 *
 * DownvoteDailyCapIntegrationTest proves the gates throw that code against
 * the real limiter. createReview() itself is not driven here: it resolves the
 * author's write_review capability through the Plugin first, which needs a
 * full rank fixture. Its catch is a one-line hand-off to this mapping.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ReviewVoteRefusalTest extends TestCase
{
    /** @return array{error: string, message: string, data?: array{reason: string, points?: float, minimum?: float}} */
    private static function refusal(VoteEligibilityException $e): array
    {
        $result = (new \ReflectionMethod(PostsService::class, 'reviewVoteRefusal'))->invoke(null, $e);
        self::assertIsArray($result);
        return $result;
    }

    public function testARateLimitRefusalIsRateLimitedWithItsMessage(): void
    {
        self::assertSame(
            ['error' => 'bcc_rate_limited', 'message' => 'Daily downvote limit reached.'],
            self::refusal(new VoteEligibilityException('Daily downvote limit reached.', VoteEligibilityException::RATE_LIMITED))
        );
    }

    public function testAnEligibilityRefusalStaysForbidden(): void
    {
        self::assertSame(
            ['error' => 'bcc_forbidden', 'message' => 'Account must be at least 24 hours old before voting.'],
            self::refusal(new VoteEligibilityException('Account must be at least 24 hours old before voting.'))
        );
    }

    /**
     * A refusal with a reason, up to the body the client gets. The
     * database suite (DownvoteAfterDisputeIntegrationTest) proves that both
     * places that refuse such a downvote answer with this sentence; the last
     * test below keeps them on the named refusal that carries the code.
     */
    public function testADownvoteAfterAnAcceptedDisputeSendsItsReason(): void
    {
        require_once __DIR__ . '/../Stubs/service-error-status-stubs.php';

        $response = ApiResponse::fromServiceError(self::refusal(VoteEligibilityException::downvoteAfterDispute()));

        self::assertSame(403, $response->get_status());
        self::assertSame([
            'code'    => 'bcc_forbidden',
            'message' => "You can't downvote this page again. BCC staff decided your earlier downvote was unfair.",
            'status'  => 403,
            'data'    => ['reason' => 'downvote_after_dispute'],
        ], $response->get_data()['error']);
    }

    /** The reason and the member's own numbers, up to the body the client gets. */
    public function testADownvoteWithoutEnoughPointsSendsTheNumbers(): void
    {
        require_once __DIR__ . '/../Stubs/service-error-status-stubs.php';

        $response = ApiResponse::fromServiceError(self::refusal(
            VoteEligibilityException::pointsRequired(new VotingPointsDTO(2.96, 3.5))
        ));

        self::assertSame(403, $response->get_status());
        self::assertSame('bcc_forbidden', $response->get_data()['error']['code']);
        self::assertSame(
            ['reason' => 'points_required', 'points' => 2.9, 'minimum' => 3.5],
            $response->get_data()['error']['data']
        );
    }

    /** The two refusals a dispute about the member's own review gives, whatever the grade. */
    public function testADisputedReviewSaysSoAndAWaitSaysUntilWhen(): void
    {
        require_once __DIR__ . '/../Stubs/service-error-status-stubs.php';

        $locked = ApiResponse::fromServiceError(self::refusal(VoteEligibilityException::reviewDisputed()));
        self::assertSame(403, $locked->get_status());
        self::assertSame("This review is disputed, so it can't be changed until the dispute ends.", $locked->get_data()['error']['message']);
        self::assertSame(['reason' => 'review_disputed'], $locked->get_data()['error']['data']);

        $wait = ApiResponse::fromServiceError(self::refusal(VoteEligibilityException::reviewWait((int) strtotime('2027-01-28 14:05:06 UTC'))));
        self::assertSame(403, $wait->get_status());
        self::assertSame(
            'You deleted a disputed review here. You can write a new one from January 28, 2027, 14:05 UTC.',
            $wait->get_data()['error']['message']
        );
        self::assertSame(['reason' => 'review_wait', 'next_action_at' => '2027-01-28T14:05:06Z'], $wait->get_data()['error']['data']);
    }

    /** Deleting a disputed review asks first: a 409 with its own reason, not "try again". */
    public function testDeletingADisputedReviewAsksFirst(): void
    {
        require_once __DIR__ . '/../Stubs/service-error-status-stubs.php';
        $votes = new class extends \BCC\Trust\Core\Services\VoteService {
            /** @var list<array{int, bool}> */
            public array $asked = [];

            public function __construct()
            {
            }

            public function removePageVote(int $pageId, bool $endDispute = false): array
            {
                $this->asked[] = [$pageId, $endDispute];
                return $endDispute ? ['removed' => true] : throw VoteEligibilityException::deletionEndsDispute();
            }
        };
        $class   = new \ReflectionClass(PostsService::class);
        $service = $class->newInstanceWithoutConstructor();
        $class->getProperty('voteService')->setValue($service, $votes);

        $question = ApiResponse::fromServiceError($service->removeReview(5, 77));
        self::assertSame(409, $question->get_status());
        self::assertSame([
            'code'    => 'bcc_conflict',
            'message' => 'This review is disputed. If you delete it, the dispute ends, and you can write a new review here after 30 days.',
            'status'  => 409,
            'data'    => ['reason' => 'review_disputed'],
        ], $question->get_data()['error']);

        self::assertSame(['ok' => true, 'page_id' => 77], $service->removeReview(5, 77, true));
        self::assertSame([[77, false], [77, true]], $votes->asked);
    }

    /** Control: other refusals share the code, and none of them sends a reason. */
    public function testNoOtherRefusalSendsAReason(): void
    {
        require_once __DIR__ . '/../Stubs/service-error-status-stubs.php';

        foreach ([
            new VoteEligibilityException('Account must be at least 24 hours old before voting.'),
            new VoteEligibilityException('Your previous vote on this page was removed by moderation and cannot be recast.'),
            new VoteEligibilityException('Vote blocked.', 403),
            new VoteEligibilityException('Daily downvote limit reached.', VoteEligibilityException::RATE_LIMITED),
        ] as $other) {
            $error = ApiResponse::fromServiceError(self::refusal($other))->get_data()['error'];
            self::assertArrayNotHasKey('data', $error, $other->getMessage());
        }
    }

    /** So the sentence and the reason can't part. */
    public function testBothPlacesUseTheNamedRefusal(): void
    {
        $app = dirname(__DIR__, 2) . '/app/';
        foreach (['Domain/Core/Repositories/VoteRepository.php', 'Domain/Core/Services/Vote/VoteEligibilityChecker.php'] as $file) {
            $code = (string) file_get_contents($app . $file);
            self::assertSame(1, substr_count($code, 'VoteEligibilityException::downvoteAfterDispute()'), $file);
            self::assertStringNotContainsString('downvote this page again', $code, $file);
        }
    }

    /** Only the RATE_LIMITED code is a rate limit; any other code is still eligibility. */
    public function testOtherCodesStayForbidden(): void
    {
        foreach ([403, 500, 428, 430] as $code) {
            self::assertSame('bcc_forbidden', self::refusal(new VoteEligibilityException('Vote blocked.', $code))['error'], (string) $code);
        }
    }

    public function testAnEmptyMessageGetsTheGenericOne(): void
    {
        self::assertSame(
            ['error' => 'bcc_forbidden', 'message' => 'Review could not be cast.'],
            self::refusal(new VoteEligibilityException(''))
        );
    }

    public function testTheRateLimitCodeIs429(): void
    {
        self::assertSame(429, VoteEligibilityException::RATE_LIMITED);
    }

    /**
     * The endpoint turns the error code into the status: bcc_rate_limited is a 429.
     *
     * PostsEndpoint forwards service errors through
     * ApiResponse::fromServiceError(), so the status comes from the shared
     * map (every arm pinned in ServiceErrorStatusTest).
     */
    public function testThePostsRouteAnswersBccRateLimitedWith429(): void
    {
        self::assertSame(429, ApiResponse::statusForServiceCode('bcc_rate_limited'));
        self::assertSame(403, ApiResponse::statusForServiceCode('bcc_forbidden'));
        self::assertStringContainsString(
            'ApiResponse::fromServiceError(',
            (string) file_get_contents(dirname(__DIR__, 2) . '/app/Domain/Core/REST/PostsEndpoint.php'),
            'the posts route forwards through the shared map'
        );
    }
}
