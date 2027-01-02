<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Services\ClaimService;
use BCC\Trust\Tests\Support\GateOrder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * F-521: a wallet unlink and an account deletion revoke the user's verified
 * claims through ClaimService::revokeClaim() — audited, the page released,
 * the bonus recomputed, the revoke event fired — before any row is purged.
 * The collaborators are the recording doubles of ClaimRevokeServiceTest.
 */
#[CoversClass(ClaimService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ClaimRevokeAllTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/claim-revoke-service-stubs.php';
        \ClaimRevokeWorld::reset();
        \ClaimRevokeWorld::$result = [
            'revoked' => true, 'user_id' => 5, 'entity_type' => 'validator',
            'entity_id' => 12, 'claim_role' => 'operator', 'mirror_page_ids' => [77],
            'bound_page_ids' => [77],
        ];
    }

    /** @return list<string> the reason on each claim_revoked audit row */
    private static function auditedReasons(): array
    {
        $out = [];
        foreach (\ClaimRevokeWorld::$audits as $audit) {
            if (($audit[0] ?? '') !== 'claim_revoked') {
                continue;
            }
            $meta  = is_array($audit[2] ?? null) ? $audit[2] : [];
            $out[] = (string) ($meta['reason'] ?? '');
        }

        return $out;
    }

    public function testEveryVerifiedClaimIsRevokedThroughTheAuditedPath(): void
    {
        \ClaimRevokeWorld::$userClaimIds = [41, 42];

        self::assertSame(2, ClaimService::revokeAllForUser(5, 'wallet_unlinked', '0xabc', 7));

        self::assertSame([41, 42], \ClaimRevokeWorld::$revokeCalls);
        self::assertSame(['wallet_unlinked', 'wallet_unlinked'], self::auditedReasons(), 'each revoke is audited with the reason');
        self::assertSame([[77, 5], [77, 5]], \ClaimRevokeWorld::$released, 'each frees the page it granted');
        self::assertCount(2, array_filter(\ClaimRevokeWorld::$actions, static fn (array $a): bool => $a[0] === 'bcc_onchain_claim_revoked'));
    }

    public function testTheWalletAndChainScopeTheRead(): void
    {
        ClaimService::revokeAllForUser(5, 'wallet_unlinked', '0xabc', 7);
        ClaimService::revokeAllForUser(5, 'account_deleted');

        self::assertSame([[5, '0xabc', 7], [5, null, null]], \ClaimRevokeWorld::$idReads);
    }

    public function testAClaimNoLongerVerifiedIsNotCounted(): void
    {
        \ClaimRevokeWorld::$userClaimIds = [41];
        \ClaimRevokeWorld::$result       = null; // revoke() answers "nothing to revoke"

        self::assertSame(0, ClaimService::revokeAllForUser(5, 'account_deleted'));
        self::assertSame([], \ClaimRevokeWorld::$audits);
    }

    public function testAnUnknownReasonIsRefusedBeforeAnythingIsRead(): void
    {
        try {
            ClaimService::revokeAllForUser(5, 'because');
            self::fail('an unknown reason must be refused');
        } catch (\InvalidArgumentException) {
        }

        self::assertSame([], \ClaimRevokeWorld::$idReads);
        self::assertSame([], \ClaimRevokeWorld::$revokeCalls);
    }

    public function testAFailedReadThrowsAndRevokesNothing(): void
    {
        \ClaimRevokeWorld::$idsThrow = new \RuntimeException('read failed');

        try {
            ClaimService::revokeAllForUser(5, 'wallet_unlinked', '0xabc', 7);
            self::fail('a failed read must throw, so the caller purges nothing');
        } catch (\RuntimeException $e) {
            self::assertSame('read failed', $e->getMessage());
        }

        self::assertSame([], \ClaimRevokeWorld::$revokeCalls);
    }

    public function testAFailedRevokeThrowsAndTheEarlierRevokesStand(): void
    {
        \ClaimRevokeWorld::$userClaimIds = [41, 42, 43];
        \ClaimRevokeWorld::$throw        = new \RuntimeException('COMMIT failed');
        \ClaimRevokeWorld::$throwOnCall  = 2;

        try {
            ClaimService::revokeAllForUser(5, 'wallet_unlinked', '0xabc', 7);
            self::fail('a failed revoke must throw');
        } catch (\RuntimeException $e) {
            self::assertSame('COMMIT failed', $e->getMessage());
        }

        self::assertSame([41, 42], \ClaimRevokeWorld::$revokeCalls, 'the third is never attempted');
        self::assertSame(['wallet_unlinked'], self::auditedReasons(), 'the first revoke is audited and stands');
    }

    // ── account deletion ───────────────────────────────────────────────

    public function testAnAccountDeletionRevokesThenPurges(): void
    {
        \ClaimRevokeWorld::$userClaimIds = [41];

        ClaimService::purgeForDeletedUser(5);

        self::assertSame(['account_deleted'], self::auditedReasons());
        self::assertSame([5], \ClaimRevokeWorld::$deletedFor);
        $order = \ClaimRevokeWorld::$order;
        self::assertSame('delete_for_user', end($order), 'the rows are purged last, after the revoke');
    }

    /** Which rows stay while the account exists: MemberErasurePageFreedIntegrationTest. */
    public function testAPurgeSaysWhetherTheAccountExistsAndAnswersWhetherItRan(): void
    {
        self::assertTrue(ClaimService::purgeForDeletedUser(5));
        self::assertTrue(ClaimService::purgeForDeletedUser(5, 'member', 5, true));
        \ClaimRevokeWorld::$deleteRuns = false;
        self::assertFalse(ClaimService::purgeForDeletedUser(5));

        self::assertSame([false, true, false], \ClaimRevokeWorld::$accountExists);
    }

    /**
     * Like the rest of the account-deletion cleanup, a failed revoke must not
     * block the WordPress deletion: it is logged and the rows are still purged.
     */
    public function testAFailedRevokeIsLoggedAndTheRowsAreStillPurged(): void
    {
        \ClaimRevokeWorld::$idsThrow = new \RuntimeException('read failed');

        ClaimService::purgeForDeletedUser(5);

        self::assertSame([5], \ClaimRevokeWorld::$deletedFor);
        self::assertNotSame([], \ClaimRevokeWorld::$errors, 'the failure is logged');
    }

    /**
     * Security L2: on the deletion path one failed revoke must not leave the
     * user's other pages unreleased. Every other claim is still revoked.
     */
    public function testOnDeletionOneFailedRevokeDoesNotStopTheOthers(): void
    {
        \ClaimRevokeWorld::$userClaimIds = [41, 42, 43];
        \ClaimRevokeWorld::$throw        = new \RuntimeException('COMMIT failed');
        \ClaimRevokeWorld::$throwOnCall  = 2;

        ClaimService::purgeForDeletedUser(5);

        self::assertSame([41, 42, 43], \ClaimRevokeWorld::$revokeCalls, 'the third is still attempted');
        self::assertSame(['account_deleted', 'account_deleted'], self::auditedReasons(), 'the first and third are revoked');
        self::assertCount(2, \ClaimRevokeWorld::$released, 'their pages are released');
        self::assertSame([5], \ClaimRevokeWorld::$deletedFor, 'the rows are still purged');
        $revokeFailures = array_filter(\ClaimRevokeWorld::$errors, static fn (array $e): bool => str_contains($e[0], 'claim revoke failed'));
        $logged         = array_values(array_column(array_column($revokeFailures, 1), 'claim_id'));
        self::assertSame([42], $logged, 'the failed claim is logged by id');
        self::assertContains(['claims_purged_without_revoke', 5, ['count' => 1, 'read_failed' => false], 'user', 0], \ClaimRevokeWorld::$audits, 'L3: the purge without a revoke is on the record');
    }

    /** @return iterable<string, array{bool}> */
    public static function whatCannotBeEnded(): iterable
    {
        yield 'the claims could not be read' => [true];
        yield 'one claim could not be ended' => [false];
    }

    /** While the account exists the deletion may stop, so such a claim stays and the step is not done. */
    #[DataProvider('whatCannotBeEnded')]
    public function testNothingIsPurgedWhileTheAccountExistsAndAClaimCouldNotBeEnded(bool $read): void
    {
        \ClaimRevokeWorld::$userClaimIds = [41, 42, 43];
        if ($read) {
            \ClaimRevokeWorld::$idsThrow = new \RuntimeException('read failed');
        } else {
            \ClaimRevokeWorld::$throw       = new \RuntimeException('COMMIT failed');
            \ClaimRevokeWorld::$throwOnCall = 2;
        }

        self::assertFalse(ClaimService::purgeForDeletedUser(5, 'member', 5, true));

        self::assertSame($read ? [] : [41, 42, 43], \ClaimRevokeWorld::$revokeCalls, 'the others are still ended');
        self::assertSame([], \ClaimRevokeWorld::$deletedFor);
        self::assertNotContains('claims_purged_without_revoke', array_column(\ClaimRevokeWorld::$audits, 0), 'nothing was purged');
        self::assertNotSame([], \ClaimRevokeWorld::$errors, 'the failure is logged');
    }

    public function testAFailedDeletionReadIsOnTheRecord(): void
    {
        \ClaimRevokeWorld::$idsThrow = new \RuntimeException('read failed');

        ClaimService::purgeForDeletedUser(5);

        self::assertContains(['claims_purged_without_revoke', 5, ['count' => null, 'read_failed' => true], 'user', 0], \ClaimRevokeWorld::$audits);
    }

    public function testACleanDeletionWritesNoPurgeRecord(): void
    {
        \ClaimRevokeWorld::$userClaimIds = [41];

        ClaimService::purgeForDeletedUser(5);

        self::assertNotContains('claims_purged_without_revoke', array_column(\ClaimRevokeWorld::$audits, 0));
    }

    /**
     * An account's deletion purges before AND after the wallet links go. The second
     * one ends a claim that was written in between, and frees its page.
     */
    public function testAClaimWrittenBetweenTheTwoPurgesIsEndedAndItsPageFreed(): void
    {
        ClaimService::purgeForDeletedUser(5, 'member', 5);
        self::assertSame([], \ClaimRevokeWorld::$released, 'nothing there yet');

        \ClaimRevokeWorld::$userClaimIds = [41];
        ClaimService::purgeForDeletedUser(5, 'member', 5);

        self::assertSame([41], \ClaimRevokeWorld::$revokeCalls);
        self::assertSame(['account_deleted'], self::auditedReasons());
        self::assertSame([[77, 5]], \ClaimRevokeWorld::$released);
        self::assertSame([5, 5], \ClaimRevokeWorld::$deletedFor);
    }

    public function testASecondPurgeWithNothingLeftPutsNothingOnTheRecord(): void
    {
        \ClaimRevokeWorld::$userClaimIds = [41];
        ClaimService::purgeForDeletedUser(5, 'member', 5);
        $before = [\ClaimRevokeWorld::$audits, \ClaimRevokeWorld::$revokeCalls, \ClaimRevokeWorld::$released, \ClaimRevokeWorld::$actions];

        \ClaimRevokeWorld::$userClaimIds = [];
        ClaimService::purgeForDeletedUser(5, 'member', 5);

        self::assertSame($before, [\ClaimRevokeWorld::$audits, \ClaimRevokeWorld::$revokeCalls, \ClaimRevokeWorld::$released, \ClaimRevokeWorld::$actions]);
    }

    public function testABatchRevokesAtMostTheBatchThroughTheAuditedPath(): void
    {
        \ClaimRevokeWorld::$userClaimIds = [41, 42, 43];

        self::assertSame(2, ClaimService::revokeBatchForUser(5, 'account_deleted', 2));
        self::assertSame([41, 42], \ClaimRevokeWorld::$revokeCalls);
        self::assertSame(['account_deleted', 'account_deleted'], self::auditedReasons());
    }

    public function testABatchRefusesAnUnknownReason(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ClaimService::revokeBatchForUser(5, 'because', 10);
    }

    public function testNoUserIsANoOp(): void
    {
        ClaimService::purgeForDeletedUser(0);

        self::assertSame([], \ClaimRevokeWorld::$idReads);
        self::assertSame([], \ClaimRevokeWorld::$deletedFor);
    }

    /**
     * Wiring (source text; the behaviour is proven above): the account
     * deletion cleanup purges claims ONLY through purgeForDeletedUser(). No
     * bare `ClaimRepository::deleteForUser(` exists anywhere in the plugin
     * outside ClaimService, so no hook can purge claims without revoking
     * them first, whatever the hook order.
     */
    public function testClaimsArePurgedOnlyThroughTheRevokeFirstPath(): void
    {
        // Who the relationship log names, now and in a later try: MemberErasureTest.
        $code  = GateOrder::code('app/Domain/Core/Services/MemberErasureSteps.php');
        $steps = GateOrder::body($code, 'removeWallets');
        $purge = 'self::endClaims($userId, $startedBy)';
        $links = 'WalletRepository::deleteForUser($userId)';
        self::assertSame(1, substr_count($code, 'ClaimService::purgeForDeletedUser('));
        self::assertStringContainsString('ClaimService::purgeForDeletedUser($userId, $startedBy, $actorId, $accountExists)', GateOrder::body($code, 'endClaims'));
        self::assertSame(2, substr_count($steps, $purge), 'before and after the links go, with the same initiator, and every row');
        self::assertSame(1, substr_count($steps, $links));
        self::assertLessThan(strpos($steps, $links), strpos($steps, $purge));
        self::assertGreaterThan(strpos($steps, $links), strrpos($steps, $purge));
        $entry = GateOrder::code('app/Domain/Core/Services/MemberErasure.php');
        self::assertSame(1, substr_count($entry, 'ClaimService::initiatorFor($userId, get_current_user_id())'), 'C1b-2: the initiator is read once, at the boundary');

        $root  = dirname(__DIR__, 2);
        $files = ['bcc-trust.php'];
        foreach (['app', 'includes'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                    $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                }
            }
        }

        $callers = [];
        foreach ($files as $relative) {
            if (str_contains(GateOrder::code($relative), 'ClaimRepository::deleteForUser(')) {
                $callers[] = $relative;
            }
        }
        self::assertContains('bcc-trust.php', $files, 'the scan covers the plugin bootstrap');
        self::assertGreaterThan(100, count($files), 'the scan covers the plugin tree (it is not scanning nothing)');
        self::assertSame(['app/Domain/Onchain/Services/ClaimService.php'], $callers, 'no bare claim purge outside ClaimService');
    }
}
