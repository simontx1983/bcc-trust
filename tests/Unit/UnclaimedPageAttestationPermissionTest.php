<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Services\AttestationService;
use BCC\Trust\Core\Services\Capability\CapabilityResolver;
use BCC\Trust\Core\Services\CardViewService;
use BCC\Trust\Core\ValueObjects\CapabilityDecision;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionObject;

/**
 * An UNCLAIMED page card (post_author 0) offers no vouch, back or report —
 * to anyone, anon included — and says why: `reason_code: "unclaimed"`.
 *
 * ── WHY ─────────────────────────────────────────────────────────────────
 * The cast write already refuses the target: checkCastEligibility() resolves
 * the owner from the same post_author and 404s on 0 ("Target not found."),
 * which the frontend rendered as "Attestation not found." (2026-11-11 live
 * report). The card used to offer the buttons anyway. Product decision: on
 * an unclaimed page, Message replaces Vouch; vouch/back/report are hidden.
 *
 * ── WHERE, AND WHY NOT IN AttestationService ────────────────────────────
 * getViewerActionPermissions(viewer, 0) means "viewer gates only" to the
 * endorse gate (EndorsementService::resolveViewerVouchGate). Denying target 0
 * THERE would lock every viewer out of endorsing. The page-card resolver is
 * the one place that knows target 0 means "unclaimed page".
 *
 * Isolation: CardViewService and AttestationService are built without their
 * constructors; the attestation resolver's per-request memo is pre-seeded so
 * it never reaches its repositories.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class UnclaimedPageAttestationPermissionTest extends TestCase
{
    private const VIEWER = 5;
    private const OWNER  = 7;
    private const PAGE   = 2015;

    private const ALLOWED = ['allowed' => true, 'unlock_hint' => null];

    protected function setUp(): void
    {
        parent::setUp();
        require_once CoreSibling::require('src/Contracts/PageOwnerResolverInterface.php');
        require_once __DIR__ . '/../Stubs/rank-unit-stubs.php';
        if (!function_exists('get_post')) {
            eval('function get_post(int $id): mixed { return null; }'); // the page's author is not the viewer
        }
    }

    private function service(): CardViewService
    {
        $attestation = (new \ReflectionClass(AttestationService::class))->newInstanceWithoutConstructor();
        (new ReflectionObject($attestation))->getProperty('viewerActionPermsCache')->setValue($attestation, [
            // Authed + eligible, against either target: the card layer alone
            // must turn the unclaimed case into a hidden slot.
            self::VIEWER . ':0'           => ['can_vouch' => self::ALLOWED, 'can_stand_behind' => self::ALLOWED, 'can_report' => self::ALLOWED],
            self::VIEWER . ':' . self::OWNER => ['can_vouch' => self::ALLOWED, 'can_stand_behind' => self::ALLOWED, 'can_report' => self::ALLOWED],
        ]);

        $capability = new class extends CapabilityResolver {
            public function __construct() {}

            public function can(int $userId, string $key, array $context = []): CapabilityDecision
            {
                return CapabilityDecision::allowed('test');
            }
        };

        $card = (new \ReflectionClass(CardViewService::class))->newInstanceWithoutConstructor();
        $o = new ReflectionObject($card);
        $o->getProperty('attestationService')->setValue($card, $attestation);
        $o->getProperty('capabilityResolver')->setValue($card, $capability);

        return $card;
    }

    /**
     * @param list<int>|null $owners by the page's records; null = $ownerId alone
     * @return array<string, array{allowed: bool, unlock_hint: string|null, reason_code: string|null}>
     */
    private function perms(int $viewerId, int $ownerId, ?array $owners = null, bool $read = true): array
    {
        $resolver = Plugin::instance()->pageOwnerResolver();
        (new ReflectionObject($resolver))->getProperty('ownerCache')->setValue($resolver, $read ? [self::PAGE => $owners ?? ($ownerId > 0 ? [$ownerId] : [])] : []);

        $m = new ReflectionMethod(CardViewService::class, 'resolvePagePermissions');
        $canMessage = ['allowed' => true, 'unlock_hint' => null, 'reason_code' => null];

        /** @var array<string, array{allowed: bool, unlock_hint: string|null, reason_code: string|null}> $out */
        $out = $m->invoke($this->service(), $viewerId, false, ['allowed' => true, 'unlock_hint' => null, 'reason_code' => null], $ownerId, 'validator_card', self::PAGE, $canMessage);
        return $out;
    }

    private static function assertUnclaimed(array $perm, string $key): void
    {
        self::assertSame(
            ['allowed' => false, 'unlock_hint' => null, 'reason_code' => 'unclaimed'],
            $perm,
            "{$key}: hidden (no hint, §N7 structural) and says why"
        );
    }

    /**
     * F-469 (review agent 2's Low 2): a viewer whose standing could not be
     * read is allowed nothing, and the hint says it could not be checked,
     * never "Reach Neutral standing…" (which would tell a good member they
     * are below Neutral). Runs computeViewerActionPermissions() itself, not
     * the seeded cache above.
     */
    public function testAnUnreadableStandingAllowsNothingAndSaysItCouldNotBeChecked(): void
    {
        $attestation = (new \ReflectionClass(AttestationService::class))->newInstanceWithoutConstructor();
        $reputation  = new class extends \BCC\Trust\Core\Repositories\ReputationRepository {
            public function __construct()
            {
            }

            public function getTierOrUnknown(int $userId): ?string
            {
                return null;
            }
        };
        (new ReflectionObject($attestation))->getProperty('reputationRepo')->setValue($attestation, $reputation);

        $perms = (new ReflectionMethod(AttestationService::class, 'computeViewerActionPermissions'))
            ->invoke($attestation, self::VIEWER, self::OWNER);

        foreach (['can_vouch', 'can_stand_behind', 'can_report'] as $key) {
            self::assertFalse($perms[$key]['allowed'], $key);
            self::assertStringContainsString('could not be checked', (string) $perms[$key]['unlock_hint'], $key);
            self::assertStringNotContainsString('Reach Neutral', (string) $perms[$key]['unlock_hint'], $key);
        }
    }

    public function testAnUnclaimedPageHidesVouchBackAndReportForASignedInViewer(): void
    {
        $p = $this->perms(self::VIEWER, 0);

        foreach (['can_vouch', 'can_stand_behind', 'can_report'] as $key) {
            self::assertUnclaimed($p[$key], $key);
        }
        self::assertTrue($p['can_message']['allowed'], 'Message stays — it is what replaces Vouch here');
        self::assertTrue($p['can_watch']['allowed'], 'everyone can still watch');
    }

    public function testAnUnclaimedPageHidesThemForAnAnonViewerToo(): void
    {
        // Not "Sign in to vouch": signing in would not unlock it.
        $p = $this->perms(0, 0);

        foreach (['can_vouch', 'can_stand_behind', 'can_report'] as $key) {
            self::assertUnclaimed($p[$key], $key);
        }
    }

    public function testAClaimedPageIsUnchangedForASignedInViewer(): void
    {
        $p = $this->perms(self::VIEWER, self::OWNER);

        foreach (['can_vouch', 'can_stand_behind', 'can_report'] as $key) {
            self::assertSame(['allowed' => true, 'unlock_hint' => null, 'reason_code' => null], $p[$key], $key);
        }
        self::assertSame('not_page_owner', $p['can_open_dispute']['reason_code']);
        self::assertTrue($this->perms(self::OWNER, self::OWNER)['can_open_dispute']['allowed']);
    }

    /** An owner that could not be read is neither a yes nor a no, on the card and in the capability check. */
    public function testAnOwnerThatCouldNotBeReadIsUnavailable(): void
    {
        defined('HOUR_IN_SECONDS') || define('HOUR_IN_SECONDS', 3600);
        (new \ReflectionProperty(\BCC\Trust\Core\Database\TableRegistry::class, 'existsMemo'))->setValue(null, ['wp_peepso_page_members' => true]);
        $GLOBALS['wpdb']       = new \BCC\Trust\Tests\Stubs\FakeReportWpdb();
        $GLOBALS['wpdb']->fail = true;

        $p = $this->perms(self::VIEWER, self::OWNER, [], false);
        self::assertSame(['allowed' => false, 'unlock_hint' => null, 'reason_code' => 'unavailable'], $p['can_open_dispute']);
        foreach (['can_vouch', 'can_stand_behind'] as $key) {
            self::assertSame(['allowed' => false, 'unlock_hint' => 'We could not complete this right now. Please try again.', 'reason_code' => null], $p[$key], $key);
        }

        $capability = (new \ReflectionClass(CapabilityResolver::class))->newInstanceWithoutConstructor();
        self::assertNull((new ReflectionMethod(CapabilityResolver::class, 'ownsPage'))->invoke($capability, self::PAGE, self::OWNER));
    }

    /** An owner by the page's owner records, who is not its author. */
    public function testAnOwnerIsNotOfferedToVouchForTheirOwnPage(): void
    {
        $p = $this->perms(self::VIEWER, self::OWNER, [self::OWNER, self::VIEWER]);

        foreach (['can_vouch', 'can_stand_behind', 'can_report'] as $key) {
            self::assertSame(['allowed' => false, 'unlock_hint' => null, 'reason_code' => null], $p[$key], $key);
        }
    }

    public function testAClaimedPageStillInvitesAnAnonViewerToSignIn(): void
    {
        $p = $this->perms(0, self::OWNER);

        self::assertFalse($p['can_vouch']['allowed']);
        self::assertSame('Sign in to vouch for operators.', $p['can_vouch']['unlock_hint']);
        self::assertNull($p['can_vouch']['reason_code']);
    }
}
