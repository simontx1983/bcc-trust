<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Services\AttestationService;
use BCC\Trust\Core\Services\CardViewService;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * `can_open_dispute` on one card: only the owner's is looked up, about their
 * own page, and it says why not and until when. The limits themselves run on a
 * real database in DisputeRoomIntegrationTest.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MemberOpenDisputePermissionTest extends TestCase
{
    private const VIEWER = 7;
    private const PAGE   = 1000000007;
    private const YES    = ['allowed' => true, 'unlock_hint' => null, 'reason_code' => null];

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__) . '/Stubs/open-dispute-permission-stubs.php';
        define('BCC_DISPUTES_MAX_PER_PAGE', 3);
        define('BCC_DISPUTES_REPORTER_MAX_ACTIVE', 5);
    }

    /**
     * @param array{allowed: bool, unlock_hint: string|null, reason_code: string|null} $inList
     * @return array<string, mixed>
     */
    private function onCard(array $inList): array
    {
        $no   = ['allowed' => false, 'unlock_hint' => null, 'reason_code' => 'self_action_blocked'];
        $card = ['id' => self::VIEWER, 'review_target_id' => self::PAGE, 'viewer_has_reviewed' => false, 'permissions' => ['can_review' => $no, 'can_open_dispute' => $inList]];

        return (new \ReflectionMethod(CardViewService::class, 'withOneCardPermissions'))
            ->invoke((new \ReflectionClass(CardViewService::class))->newInstanceWithoutConstructor(), $card, self::VIEWER)['permissions']['can_open_dispute'];
    }

    /** @return array<string, array{int, bool, string|null}> viewer, allowed, reason */
    public static function viewersOfAMembersCard(): array
    {
        return [
            'the member'    => [self::VIEWER, true, null],
            'somebody else' => [8, false, 'not_applicable'],
            'signed out'    => [0, false, 'not_applicable'],
        ];
    }

    /** Only the member owns their profile, so only they can dispute there. */
    #[DataProvider('viewersOfAMembersCard')]
    public function testOnAMembersCardOnlyTheMemberMayDispute(int $viewer, bool $allowed, ?string $reason): void
    {
        $member = self::VIEWER;
        $no     = ['allowed' => false, 'unlock_hint' => null];
        // What this rule doesn't look at is handed in: the attestation answers and the list's bundle.
        $attestations = (new \ReflectionClass(AttestationService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(AttestationService::class, 'viewerActionPermsCache'))
            ->setValue($attestations, [$viewer . ':' . $member => ['can_vouch' => $no, 'can_stand_behind' => $no, 'can_report' => $no]]);
        $cards = (new \ReflectionClass(CardViewService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(CardViewService::class, 'attestationService'))->setValue($cards, $attestations);
        $bundle = [
            'review_access'       => ['viewer_id' => $viewer, 'verdicts' => [$member => 'closed']],
            'message_eligibility' => [$member => $no + ['reason_code' => 'closed']],
        ];

        $permissions = (new \ReflectionMethod(CardViewService::class, 'resolveMemberPermissions'))->invoke($cards, $member, $viewer, $bundle);

        self::assertSame(['allowed' => $allowed, 'unlock_hint' => null, 'reason_code' => $reason], $permissions['can_open_dispute']);
        self::assertSame([], DisputeRepository::$asked, 'the limits are asked on one card only');
    }

    public function testNobodyButTheOwnerIsLookedUp(): void
    {
        foreach (['not_page_owner', 'not_applicable', 'unavailable'] as $reason) {
            $answer = ['allowed' => false, 'unlock_hint' => null, 'reason_code' => $reason];
            self::assertSame($answer, $this->onCard($answer));
        }
        self::assertSame([], DisputeRepository::$asked);
    }

    public function testTheOwnerMayWhenNothingIsInTheWay(): void
    {
        self::assertSame(self::YES + ['next_action_at' => null], $this->onCard(self::YES));
        self::assertSame([[self::PAGE, self::VIEWER]], DisputeRepository::$asked);
    }

    /** @return array<string, array{string, string|null, string|null, string|null}> reason, time read, hint, time answered */
    public static function refusals(): array
    {
        return [
            'nothing to dispute' => ['no_contestable_downvote', null, null, null],
            'all disputed'       => ['already_disputed', null, 'Every downvote here already has a dispute.', null],
            'three in 30 days'   => ['dispute_limit_reached', '2026-12-30 08:15:01', 'Only 3 disputes can be opened here in 30 days, and that limit is reached.', '2026-12-30T08:15:01Z'],
            'five open'          => ['reporter_limit_reached', null, 'You have 5 open disputes. You can open another one when one of them has ended.', null],
        ];
    }

    #[DataProvider('refusals')]
    public function testWhatIsInTheWayIsSaid(string $reason, ?string $read, ?string $hint, ?string $at): void
    {
        DisputeRepository::$refusal = ['reason_code' => $reason, 'next_action_at' => $read];

        self::assertSame(['allowed' => false, 'unlock_hint' => $hint, 'reason_code' => $reason, 'next_action_at' => $at], $this->onCard(self::YES));
    }

    public function testAReadThatFailedIsNeitherYesNorALimit(): void
    {
        DisputeRepository::$fails = true;

        self::assertSame(
            ['allowed' => false, 'unlock_hint' => 'We could not complete this right now. Please try again.', 'reason_code' => 'unavailable', 'next_action_at' => null],
            $this->onCard(self::YES)
        );
    }
}
