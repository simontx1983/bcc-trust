<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Exceptions\VoteEligibilityException;
use BCC\Trust\Core\Services\CardViewService;
use BCC\Trust\Core\Services\VoteService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `can_review_caution` on one card: behind `can_review`, asked for the page
 * the review would go to, and never asked for a viewer who may not review.
 * That lists keep it null is in GroupRosterCardsIntegrationTest.
 */
final class CautionPermissionOnCardsTest extends TestCase
{
    private const VIEWER = 7;

    /** @var list<array{int, int}> */
    private array $asked = [];

    /** @var array{disputed: bool, refusal: VoteEligibilityException|null}|null */
    private ?array $own = ['disputed' => false, 'refusal' => null];

    /**
     * @param array<string, mixed> $card
     * @return array<string, mixed>
     */
    private function onCard(array $card): array
    {
        $votes = new class (function (int $viewer, int $page): void { $this->asked[] = [$viewer, $page]; }, $this->own) extends VoteService {
            public function __construct(private readonly \Closure $heard, private readonly ?array $own)
            {
            }

            public function ownReviewState(int $viewerId, int $pageId): ?array
            {
                return $this->own;
            }

            public function downvotePermission(int $viewerId, int $pageId): array
            {
                ($this->heard)($viewerId, $pageId);
                return ['allowed' => false, 'unlock_hint' => 'x', 'reason_code' => 'points_required', 'points' => 1.2, 'minimum' => 3.0];
            }
        };
        $cards = (new \ReflectionClass(CardViewService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(CardViewService::class, 'voteService'))->setValue($cards, $votes);

        return (new \ReflectionMethod(CardViewService::class, 'withOneCardPermissions'))->invoke($cards, $card + ['viewer_has_reviewed' => false], self::VIEWER);
    }

    /** @return array<string, array{array<string, int>, int}> */
    public static function targets(): array
    {
        return [
            'a page'   => [['id' => 88], 88],
            'a member' => [['id' => 9, 'review_target_id' => 1000000009], 1000000009],
        ];
    }

    /** @param array<string, int> $ids */
    #[DataProvider('targets')]
    public function testTheAnswerIsAboutThePageTheReviewGoesTo(array $ids, int $page): void
    {
        $review = ['allowed' => true, 'unlock_hint' => null, 'reason_code' => null];
        $card   = $this->onCard($ids + ['permissions' => ['can_open_dispute' => ['allowed' => false], 'can_review' => $review, 'can_review_caution' => null]]);

        self::assertSame([[self::VIEWER, $page]], $this->asked);
        self::assertSame('points_required', $card['permissions']['can_review_caution']['reason_code']);
        self::assertSame($review, $card['permissions']['can_review'], 'unchanged');
    }

    public function testWhoMayNotReviewReadsThatReasonAndNoPoints(): void
    {
        $review = ['allowed' => false, 'unlock_hint' => 'Sign in to interact', 'reason_code' => 'signin_required'];
        $card   = $this->onCard(['id' => 88, 'permissions' => ['can_open_dispute' => ['allowed' => false], 'can_review' => $review, 'can_review_caution' => null]]);

        self::assertSame([], $this->asked);
        self::assertSame($review + ['points' => null, 'minimum' => null], $card['permissions']['can_review_caution']);
        self::assertArrayNotHasKey('viewer_review_disputed', $card);
    }

    /** @return array<string, mixed> */
    private function ownCard(bool $hasReviewed): array
    {
        return $this->onCard(['id' => 88, 'viewer_has_reviewed' => $hasReviewed, 'permissions' => [
            'can_open_dispute' => ['allowed' => false], 'can_review' => ['allowed' => true, 'unlock_hint' => null, 'reason_code' => null], 'can_review_caution' => null,
        ]]);
    }

    public function testTheWriterReadsThatTheirReviewIsDisputed(): void
    {
        $this->own = ['disputed' => true, 'refusal' => VoteEligibilityException::reviewDisputed()];
        $card      = $this->ownCard(true);

        self::assertTrue($card['viewer_review_disputed']);
        self::assertSame(['allowed' => false, 'unlock_hint' => "This review is disputed, so it can't be changed until the dispute ends.", 'reason_code' => 'review_disputed', 'next_action_at' => null], $card['permissions']['can_review']);
        self::assertSame('review_disputed', $card['permissions']['can_review_caution']['reason_code']);

        // Deleted before the rule existed: there is no review of theirs here
        // that could be disputed, but one can't be written yet either.
        $gone = $this->ownCard(false);
        self::assertArrayNotHasKey('viewer_review_disputed', $gone);
        self::assertSame('review_disputed', $gone['permissions']['can_review']['reason_code']);
    }

    public function testTheWaitIsSaidBeforeTheyWrite(): void
    {
        $this->own = ['disputed' => false, 'refusal' => VoteEligibilityException::reviewWait((int) gmmktime(9, 30, 0, 1, 29, 2027))];
        $card      = $this->ownCard(false);

        self::assertFalse($card['viewer_review_disputed']);
        foreach (['can_review', 'can_review_caution'] as $key) {
            self::assertFalse($card['permissions'][$key]['allowed']);
            self::assertSame(['review_wait', '2027-01-29T09:30:00Z'], [$card['permissions'][$key]['reason_code'], $card['permissions'][$key]['next_action_at']]);
        }
    }

    public function testWhatCouldNotBeReadIsAbsentAndNothingIsLocked(): void
    {
        $this->own = null;
        $card      = $this->ownCard(true);

        self::assertArrayNotHasKey('viewer_review_disputed', $card);
        self::assertTrue($card['permissions']['can_review']['allowed']);
    }
}
