<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\DTO\VoteEligibilityCacheEntry;
use BCC\Trust\Core\Exceptions\VoteEligibilityException;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Repositories\ScoreRepository;
use BCC\Trust\Core\Repositories\UserInfoRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\REST\PostsEndpoint;
use BCC\Trust\Core\Services\Capability\CapabilityResolver;
use BCC\Trust\Core\Services\CardViewService;
use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Core\Services\Vote\VoteEligibilityChecker;
use BCC\Trust\Core\Services\VotingPoints;
use BCC\Trust\Core\Support\MemberCardPrefetcher;
use BCC\Trust\Core\Support\MemberTargetAccess;
use BCC\Trust\Core\ValueObjects\CapabilityDecision;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A review of a MEMBER follows the rule a vouch for one does
 * (MemberTargetAccess): the writer may open the member's profile and there is
 * no block in either direction.
 *
 *   - POST /posts (kind=review), however the member is named: refused as a
 *     member who does not exist (404), or a retryable 503 when the blocks
 *     cannot be read, before anything is written;
 *   - every vote, whoever calls it (VoteEligibilityChecker), and never
 *     through the voter's cached verdict;
 *   - the card's `can_review`, with a fixed number of reads for a list.
 *
 * Pages stay open to everyone, and taking a review back is never refused.
 *
 * Real: PostsEndpoint, MemberTargetAccess, VoteEligibilityChecker,
 * CardViewService's permission. Doubled: who exists, whose profile is open
 * and who has a block (tests/Stubs/member-review-access-stubs.php).
 * AttestationTargetValidationTest holds the vouch's side of the same rule.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MemberReviewAccessTest extends TestCase
{
    private const VIEWER  = 40;
    private const MEMBER  = 41;
    private const OTHER   = 43;
    private const NOBODY  = 999;
    private const PAGE    = 900;

    private const PAST_THE_TARGET = 'cached refusal: the voter got past the target checks';

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/member-review-access-stubs.php';

        \AttestTargetWorld::reset();
        \MemberReviewWorld::reset();
        \AttestTargetWorld::$users  = [self::VIEWER => true, self::MEMBER => true, self::OTHER => true];
        \MemberReviewWorld::$viewer = self::VIEWER;
    }

    // ── POST /posts, kind=review ────────────────────────────────────────

    public function testAMemberWhoIsOpenToTheWriterCanBeReviewed(): void
    {
        self::assertSame(200, self::reviewByMember(self::MEMBER)->get_status());
        self::assertSame(200, self::reviewByPage(MemberSelfPageService::selfPageId(self::MEMBER))->get_status());

        $selfPage = MemberSelfPageService::selfPageId(self::MEMBER);
        self::assertSame([[self::VIEWER, $selfPage, 'trust'], [self::VIEWER, $selfPage, 'trust']], \MemberReviewWorld::$created);
        self::assertSame([self::MEMBER], \MemberReviewWorld::$provisioned);
    }

    /** @return iterable<string, array{0: string}> */
    public static function closed(): iterable
    {
        yield 'a block between them'           => ['blocked'];
        yield 'a profile the writer may not open' => ['hidden'];
    }

    #[DataProvider('closed')]
    public function testAMemberWhoIsNotOpenAnswersAsOneWhoDoesNotExist(string $why): void
    {
        self::close($why);

        $nobody = self::reviewByMember(self::NOBODY);
        self::assertSame(404, $nobody->get_status());
        self::assertSame(
            ['code' => 'bcc_not_found', 'message' => 'Target not found.', 'status' => 404],
            $nobody->get_data()['error']
        );

        foreach ([
            'by member id'         => self::reviewByMember(self::MEMBER),
            'by self-page id'      => self::reviewByPage(MemberSelfPageService::selfPageId(self::MEMBER)),
            'nobody, by self-page' => self::reviewByPage(MemberSelfPageService::selfPageId(self::NOBODY)),
        ] as $how => $response) {
            self::assertSame(
                [$nobody->get_status(), $nobody->get_data()],
                [$response->get_status(), $response->get_data()],
                $how
            );
        }
        self::assertSame([], \MemberReviewWorld::$created, 'the review never reaches the service');
        self::assertSame([], \MemberReviewWorld::$provisioned, 'no self-page is provisioned');
    }

    public function testBlocksThatCannotBeReadAnswerARetryable503(): void
    {
        \AttestTargetWorld::$blocked[self::MEMBER] = null;

        foreach ([self::reviewByMember(self::MEMBER), self::reviewByPage(MemberSelfPageService::selfPageId(self::MEMBER))] as $response) {
            self::assertSame(503, $response->get_status());
            self::assertSame('bcc_unavailable', $response->get_data()['error']['code'] ?? null);
        }
        self::assertSame([], \MemberReviewWorld::$created);
        self::assertSame([], \MemberReviewWorld::$provisioned);
    }

    public function testAMissingMemberIdIsStillAnInvalidRequest(): void
    {
        $response = self::reviewByMember(0);

        self::assertSame(400, $response->get_status());
        self::assertSame('bcc_invalid_request', $response->get_data()['error']['code'] ?? null);
        self::assertSame([], \MemberReviewWorld::$created);
    }

    /** The same number as a member with a block, as a page id: the rule is never asked. */
    public function testAReviewOfAPageIsNotAskedAboutMembers(): void
    {
        \AttestTargetWorld::$blocked[self::PAGE]  = true;
        \AttestTargetWorld::$viewable[self::PAGE] = false;

        self::assertSame(200, self::reviewByPage(self::PAGE)->get_status());
        self::assertSame([[self::VIEWER, self::PAGE, 'trust']], \MemberReviewWorld::$created);
        self::assertSame([], \MemberReviewWorld::$blockReads);
        self::assertSame([], \MemberReviewWorld::$profileReads);
    }

    #[DataProvider('closed')]
    public function testTakingYourReviewBackIsNeverRefused(string $why): void
    {
        self::close($why);
        $selfPage = MemberSelfPageService::selfPageId(self::MEMBER);

        $response = self::endpoint()->removeReview(new \WP_REST_Request(['id' => $selfPage]));

        self::assertSame(200, $response->get_status());
        self::assertSame([[self::VIEWER, $selfPage]], \MemberReviewWorld::$removed);
    }

    // ── every vote (VoteEligibilityChecker) ─────────────────────────────

    #[DataProvider('closed')]
    public function testAVoteOnAMemberWhoIsNotOpenIsRefusedAsAMissingPageIs(string $why): void
    {
        self::close($why);
        self::seedVerdict(true);

        $missing = self::voteRefusal(self::NOBODY);
        $refused = self::voteRefusal(self::MEMBER);

        self::assertInstanceOf(VoteEligibilityException::class, $refused);
        self::assertSame(
            [get_class($missing), $missing->getMessage(), $missing->getCode()],
            [get_class($refused), $refused->getMessage(), $refused->getCode()]
        );
    }

    public function testAVoteWithBlocksThatCannotBeReadIsARetryableFailure(): void
    {
        \AttestTargetWorld::$blocked[self::MEMBER] = null;

        self::assertInstanceOf(RepositoryReadFailure::class, self::voteRefusal(self::MEMBER));
    }

    /** The voter's cached verdict is about the voter: it neither admits a closed member nor learns of one. */
    public function testTheAnswerAboutAMemberNeverEntersTheVotersCachedVerdict(): void
    {
        self::seedVerdict(false);
        $cache = \MemberReviewWorld::$cache;

        self::assertSame(self::PAST_THE_TARGET, self::voteRefusal(self::MEMBER)->getMessage(), 'open: on to the cached verdict');

        self::close('blocked');
        self::assertSame('Invalid page', self::voteRefusal(self::MEMBER)->getMessage());
        self::assertSame(self::PAST_THE_TARGET, self::voteRefusal(self::OTHER)->getMessage(), 'another member is unaffected');

        \AttestTargetWorld::$blocked = [];
        self::assertSame(self::PAST_THE_TARGET, self::voteRefusal(self::MEMBER)->getMessage(), 'open again at once');
        self::assertEquals($cache, \MemberReviewWorld::$cache, 'nothing was written to the cache');
    }

    // ── the card's can_review ───────────────────────────────────────────

    public function testTheCardOffersAReviewOfAnOpenMember(): void
    {
        self::assertSame(['allowed' => true, 'unlock_hint' => null, 'reason_code' => null], self::canReview(self::MEMBER, null));
    }

    #[DataProvider('closed')]
    public function testTheCardNeverOffersWhatWouldBeRefused(string $why): void
    {
        self::close($why);
        $closed = ['allowed' => false, 'unlock_hint' => "You can't review this member.", 'reason_code' => 'review_unavailable'];

        self::assertSame($closed, self::canReview(self::MEMBER, null), 'a single card');
        self::assertSame($closed, self::canReview(self::MEMBER, self::bundle([self::MEMBER])), 'a profile');
        self::assertSame($closed, self::canReview(self::MEMBER, self::bundle([self::MEMBER, self::OTHER])), 'a list');
        self::assertTrue(self::canReview(self::OTHER, self::bundle([self::MEMBER, self::OTHER]))['allowed'], 'its neighbour');
    }

    /** Not told to earn something that would not help. */
    public function testAClosedMemberIsSaidBeforeTheViewersOwnRequirement(): void
    {
        $locked = CapabilityDecision::denied('feature_gate', 'feature_access');
        self::assertSame('feature_locked', self::canReview(self::MEMBER, null, $locked)['reason_code']);

        self::close('blocked');
        self::assertSame('review_unavailable', self::canReview(self::MEMBER, null, $locked)['reason_code']);
    }

    public function testACardWhoseBlocksCannotBeReadSaysTryAgain(): void
    {
        \AttestTargetWorld::$blocked[self::MEMBER] = null;
        \MemberReviewWorld::$batchUnreadable       = true;
        $unknown = [
            'allowed'     => false,
            'unlock_hint' => 'We could not complete this right now. Please try again.',
            'reason_code' => 'unavailable',
        ];

        self::assertSame($unknown, self::canReview(self::MEMBER, null));
        self::assertSame($unknown, self::canReview(self::OTHER, self::bundle([self::MEMBER, self::OTHER])));
    }

    public function testAListReadsBlocksAndProfilesOnceHoweverManyCards(): void
    {
        $ids    = range(100, 149);
        $bundle = self::bundle($ids);
        foreach ($ids as $id) {
            self::assertTrue(self::canReview($id, $bundle)['allowed']);
        }

        self::assertSame(['many'], \MemberReviewWorld::$blockReads);
        self::assertSame(['list'], \MemberReviewWorld::$profileBatches, 'a search opt-out does not close a profile');
        self::assertSame([], \MemberReviewWorld::$profileReads);
    }

    /** One viewer's page of answers is never lent to another. */
    public function testABundleAnswersOnlyItsOwnViewerAndMembers(): void
    {
        $bundle = self::bundle([self::MEMBER, self::OTHER]);

        self::assertSame(MemberTargetAccess::OPEN, MemberCardPrefetcher::reviewAccess($bundle, self::VIEWER, self::MEMBER));
        self::assertNull(MemberCardPrefetcher::reviewAccess($bundle, self::OTHER, self::MEMBER));
        self::assertNull(MemberCardPrefetcher::reviewAccess($bundle, self::VIEWER, self::NOBODY));
        self::assertNull(MemberCardPrefetcher::reviewAccess(['review_access' => null], self::VIEWER, self::MEMBER));
        self::assertNull(MemberCardPrefetcher::reviewAccess(null, self::VIEWER, self::MEMBER));
    }

    public function testNoCardsMeansNoReads(): void
    {
        self::assertSame([], MemberTargetAccess::checkMany(self::VIEWER, []));
        self::assertSame([], \MemberReviewWorld::$blockReads);
        self::assertSame([], \MemberReviewWorld::$profileBatches);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private static function close(string $why): void
    {
        if ($why === 'blocked') {
            \AttestTargetWorld::$blocked[self::MEMBER] = true;
        } else {
            \AttestTargetWorld::$viewable[self::MEMBER] = false;
        }
    }

    private static function endpoint(): PostsEndpoint
    {
        return (new \ReflectionClass(PostsEndpoint::class))->newInstanceWithoutConstructor();
    }

    private static function reviewByMember(int $memberId): \WP_REST_Response
    {
        return self::endpoint()->create(new \WP_REST_Request([
            'kind' => 'review', 'target_kind' => 'user_profile', 'target_user_id' => $memberId, 'grade' => 'trust', 'content' => 'Good work.',
        ]));
    }

    private static function reviewByPage(int $pageId): \WP_REST_Response
    {
        return self::endpoint()->create(new \WP_REST_Request([
            'kind' => 'review', 'target_page_id' => $pageId, 'grade' => 'trust', 'content' => 'Good work.',
        ]));
    }

    /** The voter's cached user-level verdict: the first thing check() reads after the target. */
    private static function seedVerdict(bool $eligible): void
    {
        \MemberReviewWorld::$cache['bcc_trust/eligibility_' . self::VIEWER . '_1']
            = new VoteEligibilityCacheEntry($eligible, $eligible ? null : self::PAST_THE_TARGET);
    }

    private static function voteRefusal(int $memberId): \RuntimeException
    {
        $checker = new VoteEligibilityChecker(
            (new \ReflectionClass(VoteRepository::class))->newInstanceWithoutConstructor(),
            (new \ReflectionClass(ReputationRepository::class))->newInstanceWithoutConstructor(),
            (new \ReflectionClass(UserInfoRepository::class))->newInstanceWithoutConstructor(),
            new VotingPoints((new \ReflectionClass(ScoreRepository::class))->newInstanceWithoutConstructor())
        );
        try {
            $checker->check(self::VIEWER, MemberSelfPageService::selfPageId($memberId), 1);
        } catch (VoteEligibilityException | RepositoryReadFailure $e) {
            return $e;
        }
        self::fail('the vote should have been refused');
    }

    /**
     * The part of MemberCardPrefetcher::primeFor()'s bundle can_review reads
     * (GroupRosterCardsIntegrationTest runs primeFor() itself).
     *
     * @param list<int> $ids
     * @return array<string, mixed>
     */
    private static function bundle(array $ids): array
    {
        return ['review_access' => ['viewer_id' => self::VIEWER, 'verdicts' => MemberTargetAccess::checkMany(self::VIEWER, $ids)]];
    }

    /**
     * @param array<string, mixed>|null $prefetched
     * @return array{allowed: bool, unlock_hint: string|null, reason_code: string|null}
     */
    private static function canReview(int $memberId, ?array $prefetched, ?CapabilityDecision $decision = null): array
    {
        $capability = new class ($decision ?? CapabilityDecision::allowed('feature_access')) extends CapabilityResolver {
            public function __construct(private CapabilityDecision $decision)
            {
            }

            public function can(int $userId, string $key, array $context = []): CapabilityDecision
            {
                return $this->decision;
            }
        };
        $card = (new \ReflectionClass(CardViewService::class))->newInstanceWithoutConstructor();
        (new \ReflectionObject($card))->getProperty('capabilityResolver')->setValue($card, $capability);

        /** @var array{allowed: bool, unlock_hint: string|null, reason_code: string|null} $permission */
        $permission = (new \ReflectionMethod(CardViewService::class, 'memberReviewPermission'))->invoke($card, $memberId, self::VIEWER, $prefetched);

        return $permission;
    }
}
