<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Services\BonusService;
use BCC\Trust\Onchain\Services\WalletLinkWriteService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * F-521: BonusService::handleWalletDisconnect() revokes the wallet's
 * verified claims through the audited revoke-and-release path BEFORE it
 * purges the rows and signals, and purges nothing when that revoke fails.
 *
 * The real BonusService runs; its collaborators are the recording fakes in
 * tests/Stubs/wallet-disconnect-revoke-stubs.php, loaded in the child
 * process before the real classes can load.
 */
#[CoversClass(BonusService::class)]
#[CoversClass(WalletLinkWriteService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WalletDisconnectRevokesClaimsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/wallet-disconnect-revoke-stubs.php';
        require_once \BCC\Trust\Tests\Support\CoreSibling::require('src/Cron/AsyncDispatcher.php');
        $GLOBALS['__f521'] = ['calls' => [], 'revoke_throws' => false, 'chain_id' => 7, 'current_user' => 0, 'initiator' => ['system', null], 'initiator_reads' => [], 'actors' => []];
    }

    public function testTheClaimsAreRevokedBeforeTheRowsArePurged(): void
    {
        BonusService::handleWalletDisconnect(5, 'cosmoshub', 'cosmos1abc');

        self::assertSame(
            [
                ['revokeAllForUser', 5, 'wallet_unlinked', 'cosmos1abc', 7],
                ['purgeDisconnectedWallet', 5, 'cosmos1abc', 7, 'cosmoshub'],
            ],
            $GLOBALS['__f521']['calls']
        );
    }

    /** C1b-2: the initiator is read once, at the boundary, and handed to the revoke. */
    public function testTheInitiatorIsReadAtTheBoundaryAndPassedToTheRevoke(): void
    {
        $GLOBALS['__f521']['current_user'] = 5;
        $GLOBALS['__f521']['initiator']    = ['member', 5];

        BonusService::handleWalletDisconnect(5, 'cosmoshub', 'cosmos1abc');

        self::assertSame([[5, 5]], $GLOBALS['__f521']['initiator_reads'], 'the subject and the current user');
        self::assertSame([['member', 5]], $GLOBALS['__f521']['actors']);
    }

    /** L4: a deactivated chain still scopes the unlink to that chain. */
    public function testADeactivatedChainStillScopesTheUnlink(): void
    {
        $GLOBALS['__f521']['chain_id']     = null; // not among the active chains
        $GLOBALS['__f521']['chain_id_any'] = 9;    // but known

        BonusService::handleWalletDisconnect(5, 'retired-chain', 'cosmos1abc');

        self::assertSame(['revokeAllForUser', 5, 'wallet_unlinked', 'cosmos1abc', 9], $GLOBALS['__f521']['calls'][0]);
    }

    public function testAnUnresolvedChainRevokesByWalletAlone(): void
    {
        $GLOBALS['__f521']['chain_id'] = null;

        BonusService::handleWalletDisconnect(5, 'unknown-chain', 'cosmos1abc');

        self::assertSame(['revokeAllForUser', 5, 'wallet_unlinked', 'cosmos1abc', null], $GLOBALS['__f521']['calls'][0]);
    }

    /**
     * A blank address is no wallet. Matching on it would reach every claim
     * that stores none (staff-approved), so it is a no-op. Whitespace counts
     * as blank: the column collation pads, so '' = '   '.
     */
    public function testABlankAddressRevokesAndPurgesNothing(): void
    {
        foreach (['', '   ', "\t"] as $blank) {
            BonusService::handleWalletDisconnect(5, 'cosmoshub', $blank);
        }

        self::assertSame([], $GLOBALS['__f521']['calls']);
    }

    public function testAFailedRevokePurgesNothingAndThrows(): void
    {
        $GLOBALS['__f521']['revoke_throws'] = true;

        try {
            BonusService::handleWalletDisconnect(5, 'cosmoshub', 'cosmos1abc');
            self::fail('a failed revoke must throw');
        } catch (\RuntimeException $e) {
            self::assertSame('revoke failed', $e->getMessage());
        }

        self::assertSame([['revokeAllForUser', 5, 'wallet_unlinked', 'cosmos1abc', 7]], $GLOBALS['__f521']['calls'], 'no purge after a failed revoke');
    }

    // ── W-M1: the generic unlink (WalletLinkWriteService) ───────────────
    //
    // The claims go BEFORE the link: a claim must never outlive the wallet
    // behind it. A failed revoke deletes nothing and answers false, so the
    // disconnect event (fired by the caller only on true) does not fire.

    public function testTheGenericUnlinkRevokesTheClaimsBeforeItDeletesTheLink(): void
    {
        $GLOBALS['__f521']['wallet_link_id'] = 88;

        self::assertTrue(self::linkWrite()->unlinkWallet(5, 'cosmoshub', 'cosmos1abc'));

        self::assertSame(
            [
                ['revokeAllForUser', 5, 'wallet_unlinked', 'cosmos1abc', 7],
                ['delete', 88, 5],
            ],
            $GLOBALS['__f521']['calls']
        );
    }

    public function testAFailedRevokeKeepsTheLinkAndAnswersFalse(): void
    {
        $GLOBALS['__f521']['wallet_link_id'] = 88;
        $GLOBALS['__f521']['revoke_throws']  = true;

        self::assertFalse(self::linkWrite()->unlinkWallet(5, 'cosmoshub', 'cosmos1abc'));

        self::assertSame([['revokeAllForUser', 5, 'wallet_unlinked', 'cosmos1abc', 7]], $GLOBALS['__f521']['calls'], 'no delete after a failed revoke');
    }

    /** The real service; its interface comes from the bcc-core checkout beside this plugin. */
    private static function linkWrite(): WalletLinkWriteService
    {
        require_once \BCC\Trust\Tests\Support\CoreSibling::require('src/Contracts/WalletLinkWriteInterface.php');

        return new WalletLinkWriteService();
    }

    /** A blank address has no claims to revoke (see the REST test): the link still goes. */
    public function testABlankAddressRevokesNothingAndTheLinkIsStillDeleted(): void
    {
        $GLOBALS['__f521']['wallet_link_id'] = 88;
        $GLOBALS['__f521']['wallet_address'] = '';

        self::assertTrue(self::linkWrite()->unlinkWallet(5, 'cosmoshub', ''));

        self::assertSame([['delete', 88, 5]], $GLOBALS['__f521']['calls']);
    }

    public function testNoLinkMeansNothingIsRevoked(): void
    {
        $GLOBALS['__f521']['wallet_link_id'] = 0;

        self::assertFalse(self::linkWrite()->unlinkWallet(5, 'cosmoshub', 'cosmos1abc'));

        self::assertSame([], $GLOBALS['__f521']['calls']);
    }
}
