<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Services\AttestationService;
use BCC\Trust\Core\Services\Capability\CapabilityResolver;
use BCC\Trust\Core\Services\CardViewService;
use BCC\Trust\Core\Services\PageOwnerResolver;
use BCC\Trust\Core\ValueObjects\CapabilityDecision;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionObject;

/**
 * can_review on a page card. Order when several reasons apply: a validator
 * nobody has claimed, then the viewer's own page, then the viewer's standing.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PageReviewPermissionTest extends TestCase
{
    private const VIEWER = 5;
    private const OWNER  = 7;
    private const PAGE   = 2015;

    private const UNCLAIMED = ['allowed' => false, 'unlock_hint' => null, 'reason_code' => 'unclaimed'];
    private const OWN_PAGE  = ['allowed' => false, 'unlock_hint' => "You can't review your own page.", 'reason_code' => 'self_action_blocked'];
    private const ALLOWED   = ['allowed' => true, 'unlock_hint' => null, 'reason_code' => null];

    protected function setUp(): void
    {
        parent::setUp();
        require_once CoreSibling::require('src/Contracts/PageOwnerResolverInterface.php');
        require_once __DIR__ . '/../Stubs/rank-unit-stubs.php';
        if (!function_exists('get_post')) {
            eval('function get_post(int $id): mixed { return null; }'); // who owns the page comes from its records, see permissions()
        }
    }

    /** @return array<string, array{allowed: bool, unlock_hint: string|null, reason_code: string|null}> */
    private function permissions(string $targetKind, int $viewerId, int $ownerId, CapabilityDecision $standing): array
    {
        $allowed     = ['allowed' => true, 'unlock_hint' => null];
        $attestation = (new \ReflectionClass(AttestationService::class))->newInstanceWithoutConstructor();
        (new ReflectionObject($attestation))->getProperty('viewerActionPermsCache')->setValue($attestation, [
            $viewerId . ':' . $ownerId => ['can_vouch' => $allowed, 'can_stand_behind' => $allowed, 'can_report' => $allowed],
        ]);
        $capability = new class ($standing) extends CapabilityResolver {
            public function __construct(private CapabilityDecision $standing)
            {
            }

            public function can(int $userId, string $key, array $context = []): CapabilityDecision
            {
                return $this->standing;
            }
        };
        (new \ReflectionProperty(PageOwnerResolver::class, 'ownerCache'))->setValue(null, [self::PAGE => $ownerId > 0 ? [$ownerId] : []]);

        $card = (new \ReflectionClass(CardViewService::class))->newInstanceWithoutConstructor();
        $o    = new ReflectionObject($card);
        $o->getProperty('attestationService')->setValue($card, $attestation);
        $o->getProperty('capabilityResolver')->setValue($card, $capability);

        /** @var array<string, array{allowed: bool, unlock_hint: string|null, reason_code: string|null}> $out */
        $out = (new ReflectionMethod(CardViewService::class, 'resolvePagePermissions'))
            ->invoke($card, $viewerId, false, self::ALLOWED, $ownerId, $targetKind, self::PAGE, self::ALLOWED);

        return $out;
    }

    /** @return array<string, array{int, bool}> */
    public static function viewers(): array
    {
        return ['signed out' => [0, true], 'may review' => [self::VIEWER, true], 'may not review yet' => [self::VIEWER, false]];
    }

    #[DataProvider('viewers')]
    public function testAnUnclaimedValidatorTakesNoReviewFromAnybody(int $viewerId, bool $mayReview): void
    {
        $standing = $mayReview ? CapabilityDecision::allowed('test') : CapabilityDecision::denied('rank', 'test');

        $permissions = $this->permissions('validator_card', $viewerId, 0, $standing);

        self::assertSame(self::UNCLAIMED, $permissions['can_review']);
        self::assertSame($permissions['can_vouch'], $permissions['can_review'], 'one answer for both');
    }

    public function testOtherUnclaimedPagesTakeReviews(): void
    {
        foreach (['project_card', 'creator_card'] as $kind) {
            self::assertSame(self::ALLOWED, $this->permissions($kind, self::VIEWER, 0, CapabilityDecision::allowed('test'))['can_review'], $kind);
        }
    }

    public function testTheOwnerOfAnyPageIsToldWhy(): void
    {
        foreach (['validator_card', 'project_card', 'creator_card'] as $kind) {
            foreach ([CapabilityDecision::allowed('test'), CapabilityDecision::denied('rank', 'test')] as $standing) {
                self::assertSame(self::OWN_PAGE, $this->permissions($kind, self::OWNER, self::OWNER, $standing)['can_review'], $kind);
            }
        }
    }

    public function testSomebodyElsesPageAsksForTheViewersStanding(): void
    {
        self::assertSame(self::ALLOWED, $this->permissions('validator_card', self::VIEWER, self::OWNER, CapabilityDecision::allowed('test'))['can_review']);
        self::assertSame('feature_locked', $this->permissions('validator_card', self::VIEWER, self::OWNER, CapabilityDecision::denied('rank', 'test'))['can_review']['reason_code']);
    }

    public function testASignedOutViewerOfAClaimedPageIsAskedToSignIn(): void
    {
        $review = $this->permissions('validator_card', 0, self::OWNER, CapabilityDecision::allowed('test'))['can_review'];

        self::assertFalse($review['allowed']);
        self::assertNotNull($review['unlock_hint']);
        self::assertNotContains($review['reason_code'], ['unclaimed', 'self_action_blocked']);
    }
}
