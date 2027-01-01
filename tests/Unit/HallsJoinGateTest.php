<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Services\GroupContextResolver;
use BCC\Trust\Core\Services\HallsService;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A1 security regression — Halls join gate.
 *
 * POST /bcc/v1/me/halls/{id}/membership → HallsService::joinHall must
 * NOT let a user join a non-Hall group (NFT holder / plain user group) or
 * a closed/secret Hall through the PeepSoGroupWriter::join door. That
 * writer lands membership as `member` UNCONDITIONALLY (it bypasses PeepSo's
 * UI approval), so the server-side type + privacy gate is the only thing
 * standing between an attacker and a closed, secret, or NFT-gated holder
 * group. The gate keys on the `_bcc_group_kind = 'hall'` meta (the sole
 * discriminator — no title parsing).
 *
 * ## Isolation
 * Runs in its own subprocess; setUp() pulls in tests/Stubs/halls-gate-stubs.php
 * which defines the WordPress functions (get_post / get_post_meta) that the
 * REAL GroupContextResolver + PeepSoPrivacy call, backed by a per-test
 * fixture, and tests/Stubs/halls-join-membership-stubs.php for bcc-core's
 * Hall look-up, membership reads and writer. The main process is untouched.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class HallsJoinGateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/halls-gate-stubs.php';
        require_once __DIR__ . '/../Stubs/halls-join-membership-stubs.php';
        $GLOBALS['__bcc_halls_gate_fixture'] = [];
        $GLOBALS['__bcc_halls_join']         = ['status' => null, 'writes' => []];
    }

    /**
     * @param int    $id      group post id
     * @param string $kind    `_bcc_group_kind` meta (hall|holders|system|'' )
     * @param int    $privacy `peepso_group_privacy` meta (0 open, 1 closed, 2 secret)
     */
    private function registerGroup(int $id, string $kind, int $privacy): void
    {
        $GLOBALS['__bcc_halls_gate_fixture'][$id] = [
            'post_type' => 'peepso-group',
            'title'     => '',
            'meta'      => [
                '_bcc_group_kind'      => $kind,
                'peepso_group_privacy' => (string) $privacy,
            ],
        ];
    }

    private function service(): HallsService
    {
        return new HallsService(new GroupContextResolver());
    }

    public function testNftHolderGroupIsRejectedAsNotFound(): void
    {
        // The live "Holders: Bad Kids" shape: kind=holders, privacy=1 (closed).
        $this->registerGroup(2043, 'holders', 1);
        $result = $this->service()->joinHall(7, 2043);
        self::assertSame('bcc_not_found', $result['error'] ?? null);
    }

    public function testPlainUserGroupIsRejectedAsNotFound(): void
    {
        // No `_bcc_group_kind` → GroupType::User. Not a Hall.
        $this->registerGroup(500, '', 0);
        $result = $this->service()->joinHall(7, 500);
        self::assertSame('bcc_not_found', $result['error'] ?? null);
    }

    public function testClosedHallIsRejectedAsForbidden(): void
    {
        // kind='hall' passes the TYPE gate (else this would be not_found);
        // privacy=1 (closed) is rejected at the privacy gate → forbidden.
        $this->registerGroup(600, 'hall', 1);
        $result = $this->service()->joinHall(7, 600);
        self::assertSame('bcc_forbidden', $result['error'] ?? null, 'hall-kind group must pass the type gate');
        // F-505: the frontend may not render the message, so the code is
        // what tells "not open" from a ban or a suspension.
        self::assertSame(['reason_code' => 'hall_not_open'], $result['data'] ?? null);
    }

    /** A person who may not see the Hall gets the answer of a Hall that is not there. */
    public function testSecretHallIsNotFoundForAnOutsider(): void
    {
        $this->registerGroup(601, 'hall', 2);

        self::assertSame($this->service()->joinHall(7, 999999), $this->service()->joinHall(7, 601));
        self::assertSame([], $GLOBALS['__bcc_halls_join']['writes']);
    }

    /** Its members know it exists; the door is as closed as before. */
    public function testSecretHallIsNotOpenForAMember(): void
    {
        $GLOBALS['__bcc_halls_join']['status'] = 'member';
        $this->registerGroup(601, 'hall', 2);
        $result = $this->service()->joinHall(7, 601);
        self::assertSame('bcc_forbidden', $result['error'] ?? null);
        self::assertSame(['reason_code' => 'hall_not_open'], $result['data'] ?? null);
        self::assertSame([], $GLOBALS['__bcc_halls_join']['writes']);
    }

    /** Neither "no such Hall" nor a way in, and the same for every Hall. */
    public function testALookupThatDidNotRunIsTryAgainForEveryHall(): void
    {
        $GLOBALS['__bcc_halls_join']['lookup_fails'] = true;
        $this->registerGroup(601, 'hall', 2);
        $this->registerGroup(603, 'hall', 0);

        $secret = $this->service()->joinHall(7, 601);

        self::assertSame('bcc_unavailable', $secret['error'] ?? null);
        self::assertSame($secret, $this->service()->joinHall(7, 603));
        self::assertSame($secret, $this->service()->joinHall(7, 999999));
        self::assertSame([], $GLOBALS['__bcc_halls_join']['writes']);
    }

    /** The look-up found the Hall, and its post can't be read a moment later. */
    public function testAHallWhosePostCannotBeReadIsTryAgain(): void
    {
        $this->registerGroup(604, 'hall', 0);
        $GLOBALS['__bcc_halls_gate_fixture'][604]['unreadable'] = true;

        $result = $this->service()->joinHall(7, 604);

        self::assertSame('bcc_unavailable', $result['error'] ?? null);
        self::assertSame([], $GLOBALS['__bcc_halls_join']['writes']);
    }

    public function testABannedViewerIsRefusedAsRemovedBeforeTheWriter(): void
    {
        $GLOBALS['__bcc_halls_join']['status'] = 'banned';
        $this->registerGroup(602, 'hall', 0);

        $result = $this->service()->joinHall(7, 602);

        self::assertSame('bcc_forbidden', $result['error'] ?? null);
        // F-505: the code the holder and delegator joins already send for a
        // moderator removal.
        self::assertSame(['reason_code' => 'opt_out_active'], $result['data'] ?? null);
        self::assertSame([], $GLOBALS['__bcc_halls_join']['writes'], 'a banned viewer must never reach the writer');
    }

    public function testAnOpenHallWithNoBanReachesTheWriter(): void
    {
        // Control for the case above: the same fixture without the ban gets
        // to PeepSoGroupWriter::join (the double answers false, so the
        // service reports the writer as unavailable).
        $this->registerGroup(603, 'hall', 0);

        $result = $this->service()->joinHall(7, 603);

        self::assertSame('bcc_unavailable', $result['error'] ?? null);
        self::assertArrayNotHasKey('data', $result);
        self::assertSame([[7, 603]], $GLOBALS['__bcc_halls_join']['writes']);
    }

    public function testUnknownGroupIsRejectedAsNotFound(): void
    {
        // No fixture row → get_post returns null → not a peepso-group.
        $result = $this->service()->joinHall(7, 999999);
        self::assertSame('bcc_not_found', $result['error'] ?? null);
    }
}
