<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Services\AttestationException;
use BCC\Trust\Core\Services\AttestationService;
use BCC\Trust\Core\Services\Capability\CapabilityResolver;
use BCC\Trust\Core\Services\CardViewService;
use BCC\Trust\Core\Services\EndorsementService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Vouch, Back and Review say why before the press what the write says after
 * it, and a rank that could not be read is never taken for "no rank yet".
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(AttestationService::class)]
final class AttestorReasonBeforeThePressTest extends TestCase
{
    private const VIEWER = 40;
    private const MEMBER = 41;

    private const APPRENTICE  = 'Become an Apprentice to do this — post or comment, then keep it up for a day.';
    private const SUSPENDED   = 'Your account is suspended.';
    private const NOT_CHECKED = 'Your standing could not be checked right now. Please try again.';
    private const REVIEW      = 'Become an Apprentice and keep your standing at Neutral or better to write reviews.';

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/attestation-target-stubs.php';
        \AttestTargetWorld::reset();
        \AttestTargetWorld::$users = [self::VIEWER => true, self::MEMBER => true];
    }

    private static function attestations(): AttestationService
    {
        $svc = (new \ReflectionClass(AttestationService::class))->newInstanceWithoutConstructor();
        $rep = new class extends ReputationRepository {
            public function __construct() {}

            public function getTierOrUnknown(int $userId): ?string
            {
                return \AttestTargetWorld::$tierUnreadable ? null : (\AttestTargetWorld::$tier ?? 'neutral');
            }
        };
        (new \ReflectionProperty(AttestationService::class, 'reputationRepo'))->setValue($svc, $rep);

        return $svc;
    }

    private static function cards(): CardViewService
    {
        $card = (new \ReflectionClass(CardViewService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(CardViewService::class, 'capabilityResolver'))->setValue($card, new CapabilityResolver());

        return $card;
    }

    /** @return array{allowed: bool, unlock_hint: string|null, reason_code: string|null} */
    private static function canReview(CardViewService $card, int $viewerId = self::VIEWER): array
    {
        return (new \ReflectionMethod(CardViewService::class, 'writeReviewPermission'))->invoke($card, $viewerId);
    }

    /** @return array{allowed: bool, unlock_hint: string|null, reason_code: string|null}|null */
    private static function endorseGate(AttestationService $attestations): ?array
    {
        $svc = (new \ReflectionClass(EndorsementService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(EndorsementService::class, 'attestationService'))->setValue($svc, $attestations);

        return (new \ReflectionMethod(EndorsementService::class, 'resolveViewerVouchGate'))->invoke($svc, self::VIEWER);
    }

    private static function castRefusal(AttestationService $svc, string $kind): AttestationException
    {
        try {
            $svc->checkCastEligibility(self::VIEWER, 'user_profile', self::MEMBER, $kind);
        } catch (AttestationException $e) {
            return $e;
        }
        self::fail('the cast should have been refused');
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> world, the reason */
    public static function refusedAttestors(): array
    {
        return [
            'a new member'                         => [['newMembers' => [self::VIEWER]], self::APPRENTICE],
            'a new member below Neutral'           => [['newMembers' => [self::VIEWER], 'tier' => 'caution'], self::APPRENTICE],
            'a suspended member'                   => [['suspended' => [self::VIEWER]], self::SUSPENDED],
            'a suspended site admin'               => [['suspended' => [self::VIEWER], 'admin' => true], self::SUSPENDED],
            'a suspended new member'               => [['suspended' => [self::VIEWER], 'newMembers' => [self::VIEWER]], self::SUSPENDED],
        ];
    }

    /** @param array<string, mixed> $world */
    #[DataProvider('refusedAttestors')]
    public function testVouchAndBackNameTheReasonTheWriteGives(array $world, string $reason): void
    {
        foreach ($world as $key => $value) {
            \AttestTargetWorld::${$key} = $value;
        }
        $svc   = self::attestations();
        $perms = $svc->getViewerActionPermissions(self::VIEWER, self::MEMBER);

        foreach (['can_vouch' => 'vouch', 'can_stand_behind' => 'stand_behind'] as $permission => $kind) {
            self::assertSame(['allowed' => false, 'unlock_hint' => $reason], $perms[$permission], $permission);

            $refusal = self::castRefusal($svc, $kind);
            self::assertSame([AttestationException::CODE_INELIGIBLE, 403], [$refusal->errorCode, $refusal->status], $kind);
            self::assertSame($reason, $refusal->getMessage(), $kind);
        }
        self::assertSame(
            ['allowed' => false, 'unlock_hint' => $reason, 'reason_code' => 'feature_locked'],
            self::endorseGate($svc)
        );
    }

    /** @return array<string, array{0: string}> */
    public static function unreadable(): array
    {
        return [
            'the rank'       => ['rankUnreadable'],
            'the suspension' => ['suspensionUnreadable'],
            'the standing'   => ['tierUnreadable'],
        ];
    }

    #[DataProvider('unreadable')]
    public function testAFailedReadSaysSoAndKeepsTheWriteClosedWith503(string $flag): void
    {
        // Were the failure read as "no row", this member would be told to
        // become an Apprentice.
        \AttestTargetWorld::${$flag} = true;
        $svc   = self::attestations();
        $perms = $svc->getViewerActionPermissions(self::VIEWER, self::MEMBER);

        foreach (['can_vouch' => 'vouch', 'can_stand_behind' => 'stand_behind'] as $permission => $kind) {
            self::assertSame(['allowed' => false, 'unlock_hint' => self::NOT_CHECKED], $perms[$permission], $permission);

            $refusal = self::castRefusal($svc, $kind);
            self::assertSame([AttestationException::CODE_UNAVAILABLE, 503], [$refusal->errorCode, $refusal->status], $kind);
            self::assertSame(['unlock_hint' => self::NOT_CHECKED], $refusal->data, $kind);
        }
        self::assertSame(self::NOT_CHECKED, self::endorseGate($svc)['unlock_hint'] ?? null);
    }

    public function testAnApprenticeInGoodStandingMayDoAllThree(): void
    {
        $svc   = self::attestations();
        $perms = $svc->getViewerActionPermissions(self::VIEWER, self::MEMBER);

        self::assertTrue($perms['can_vouch']['allowed']);
        self::assertTrue($perms['can_stand_behind']['allowed']);
        self::assertNull(self::endorseGate($svc));
        self::assertTrue(self::canReview(self::cards())['allowed']);
    }

    public function testAnApprenticeBelowNeutralStillReadsTheStandingReason(): void
    {
        \AttestTargetWorld::$tier = 'caution';
        $svc   = self::attestations();
        $perms = $svc->getViewerActionPermissions(self::VIEWER, self::MEMBER);

        self::assertSame('Reach Neutral standing to vouch.', $perms['can_vouch']['unlock_hint']);
        self::assertSame('Reach Neutral standing to back operators.', $perms['can_stand_behind']['unlock_hint']);
        self::assertSame('Reach Neutral standing to vouch.', self::endorseGate($svc)['unlock_hint'] ?? null);
    }

    /** Reporting is not a peer signal: a New Member may report as before. */
    public function testReportDoesNotAskForARank(): void
    {
        \AttestTargetWorld::$newMembers = [self::VIEWER];

        $perms = self::attestations()->getViewerActionPermissions(self::VIEWER, self::MEMBER);

        self::assertSame(['allowed' => true, 'unlock_hint' => null], $perms['can_report']);
    }

    public function testReviewTellsANewMemberFromAFailedRead(): void
    {
        \AttestTargetWorld::$newMembers = [self::VIEWER];
        self::assertSame(
            ['allowed' => false, 'unlock_hint' => self::REVIEW, 'reason_code' => 'feature_locked'],
            self::canReview(self::cards())
        );

        \AttestTargetWorld::$rankUnreadable = true;
        self::assertSame(
            ['allowed' => false, 'unlock_hint' => self::NOT_CHECKED, 'reason_code' => 'unavailable'],
            self::canReview(self::cards())
        );
        // What POST /posts asks; it answers `unavailable` with 503.
        self::assertSame('unavailable', (new CapabilityResolver())->can(self::VIEWER, 'write_review')->reason);
    }

    public function testAListReadsTheViewersRankOncePerRule(): void
    {
        $svc  = self::attestations();
        $card = self::cards();
        for ($owner = 100; $owner < 150; $owner++) {
            $svc->getViewerActionPermissions(self::VIEWER, $owner);
        }
        self::assertSame(1, \AttestTargetWorld::$rankReads, 'fifty targets, one read for vouch and back');

        for ($i = 0; $i < 50; $i++) {
            self::canReview($card);
        }
        self::assertSame(2, \AttestTargetWorld::$rankReads, 'fifty cards, one more for review');
    }

    public function testOneViewersAnswerIsNotAnothers(): void
    {
        \AttestTargetWorld::$newMembers = [self::VIEWER];
        $svc  = self::attestations();
        $card = self::cards();

        self::assertFalse($svc->getViewerActionPermissions(self::VIEWER, 100)['can_vouch']['allowed']);
        self::assertTrue($svc->getViewerActionPermissions(self::MEMBER, 100)['can_vouch']['allowed']);
        self::assertFalse(self::canReview($card)['allowed']);
        self::assertTrue(self::canReview($card, self::MEMBER)['allowed']);
    }

    public function testAFailedReadIsNotKeptForTheNextCard(): void
    {
        $svc  = self::attestations();
        $card = self::cards();
        \AttestTargetWorld::$rankUnreadable = true;
        self::assertSame(self::NOT_CHECKED, $svc->getViewerActionPermissions(self::VIEWER, 100)['can_vouch']['unlock_hint']);
        self::assertSame('unavailable', self::canReview($card)['reason_code']);

        \AttestTargetWorld::$rankUnreadable = false;
        self::assertTrue($svc->getViewerActionPermissions(self::VIEWER, 101)['can_vouch']['allowed']);
        self::assertTrue(self::canReview($card)['allowed']);
    }

    /** The permission's memory is for display: a cast reads the rank itself, every time. */
    public function testTheWriteReadsFresh(): void
    {
        $svc = self::attestations();
        self::assertTrue($svc->getViewerActionPermissions(self::VIEWER, self::MEMBER)['can_vouch']['allowed']);

        \AttestTargetWorld::$newMembers = [self::VIEWER];
        self::assertSame(self::APPRENTICE, self::castRefusal($svc, 'vouch')->getMessage());
        self::assertSame(self::APPRENTICE, self::castRefusal($svc, 'vouch')->getMessage());
        self::assertSame(3, \AttestTargetWorld::$rankReads);
    }
}
