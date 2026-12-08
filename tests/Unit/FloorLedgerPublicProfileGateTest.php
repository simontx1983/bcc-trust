<?php
/**
 * ProfileAccess::publicProfileAmong() — the viewer-INDEPENDENT §F-02 leg
 * the floor ledger needs.
 *
 * The gate itself runs for real here; only PeepSo's two readers are
 * doubled (the shared `profile-access-stubs.php` harness). What is under
 * test is the gate's own guards:
 *
 *  - it admits ONLY the public rung, so "members only" is OUT — a
 *    logged-out reader is not a member, and this answer is served to one;
 *  - it fails CLOSED on a level it cannot read, which is the one case a
 *    permissive default would silently publish;
 *  - the SNAPPING matters: a stray 15 is a MEMBERS rung, not a public one,
 *    which is why the comparison is `=== LEVEL_PUBLIC` and not `<=`;
 *  - the role list is shared with hiddenOnlyByProfileLevel() rather than
 *    copied, so the two cannot drift apart over 'verified'.
 *
 * ⚠ The allow-path test is an ANTI-VACUITY control, not a nicety: a gate
 * that denied everybody would pass every deny assertion below while
 * emptying the landing page for good.
 */

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Support\ProfileAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FloorLedgerPublicProfileGateTest extends TestCase
{
    private const PUBLIC_MEMBER  = 101;
    private const MEMBERS_ONLY   = 102;
    private const PRIVATE_MEMBER = 103;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/profile-access-stubs.php';
        $GLOBALS['__bcc_profile_access'] = [
            'levels'    => [],
            'roles'     => [],
            'verdicts'  => [],
            'calls'     => [],
            'viewer_id' => 0,
            'is_admin'  => false,
            'suspended' => [],
        ];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_profile_access']);
        parent::tearDown();
    }

    /** ⭐ Anti-vacuity: it admits, it denies, and it does both at once. */
    public function testAdmitsThePublicRungAndDeniesTheOthersInOneSet(): void
    {
        $GLOBALS['__bcc_profile_access']['levels'] = [
            self::PUBLIC_MEMBER  => 10,
            self::MEMBERS_ONLY   => 20,
            self::PRIVATE_MEMBER => 40,
        ];

        self::assertSame(
            [self::PUBLIC_MEMBER],
            ProfileAccess::publicProfileAmong([
                self::PUBLIC_MEMBER,
                self::MEMBERS_ONLY,
                self::PRIVATE_MEMBER,
            ])
        );
    }

    /**
     * "Members only" is the rung most likely to be waved through by
     * mistake, because on every signed-in surface it looks public. The
     * ledger is served to logged-out readers, so it is not.
     */
    public function testMembersOnlyIsDenied(): void
    {
        $GLOBALS['__bcc_profile_access']['levels'] = [self::MEMBERS_ONLY => 20];

        self::assertSame([], ProfileAccess::publicProfileAmong([self::MEMBERS_ONLY]));
    }

    public function testFriendsRungIsDenied(): void
    {
        $GLOBALS['__bcc_profile_access']['levels'] = [self::MEMBERS_ONLY => 30];

        self::assertSame([], ProfileAccess::publicProfileAmong([self::MEMBERS_ONLY]));
    }

    /**
     * ⚠ The column is a TINYINT nobody validates, so a stray value is
     * real. 15 snaps to the MEMBERS rung and must be denied — a `<= 10`
     * comparison would have denied it too, but a `<= 20` one would have
     * admitted it, and a raw `=== 10` would deny a FORCE_PUBLIC -1 that
     * ought to pass. Both directions are pinned here.
     */
    public function testAStrayLevelSnapsToTheStricterRung(): void
    {
        $GLOBALS['__bcc_profile_access']['levels'] = [
            self::PUBLIC_MEMBER => -1, // PeepSo ACCESS_FORCE_PUBLIC
            self::MEMBERS_ONLY  => 15, // snaps to 20
        ];

        self::assertSame(
            [self::PUBLIC_MEMBER],
            ProfileAccess::publicProfileAmong([self::PUBLIC_MEMBER, self::MEMBERS_ONLY])
        );
    }

    /**
     * A level that cannot be read is null, never a rung — and null leaves
     * the member out. This is the leg a permissive default would turn
     * into a disclosure.
     */
    public function testAnUnreadableLevelIsDenied(): void
    {
        $GLOBALS['__bcc_profile_access']['levels'] = [self::PUBLIC_MEMBER => 'not-a-number'];

        self::assertSame([], ProfileAccess::publicProfileAmong([self::PUBLIC_MEMBER]));
    }

    /**
     * @param mixed $role
     */
    #[DataProvider('rolesNeverShown')]
    public function testARoleAListNeverShowsIsDenied($role, string $why): void
    {
        $GLOBALS['__bcc_profile_access']['levels'] = [self::PUBLIC_MEMBER => 10];
        $GLOBALS['__bcc_profile_access']['roles']  = [self::PUBLIC_MEMBER => $role];

        self::assertSame([], ProfileAccess::publicProfileAmong([self::PUBLIC_MEMBER]), $why);
    }

    /** @return array<string, array{0: mixed, 1: string}> */
    public static function rolesNeverShown(): array
    {
        return [
            'banned'       => ['ban', 'a banned account is on no public list'],
            'registered'   => ['register', 'registered but not activated'],
            'verified'     => ['verified', 'the same rung hiddenOnlyByProfileLevel() excludes'],
            'empty string' => ['', 'PeepSo answers \'\' for a row it could not read — unreadable, not "passes"'],
            'non-string'   => [null, 'a non-string role casts to \'\' and so is unreadable too'],
        ];
    }

    public function testAnOrdinaryMemberRolePasses(): void
    {
        $GLOBALS['__bcc_profile_access']['levels'] = [self::PUBLIC_MEMBER => 10];
        $GLOBALS['__bcc_profile_access']['roles']  = [self::PUBLIC_MEMBER => 'member'];

        self::assertSame([self::PUBLIC_MEMBER], ProfileAccess::publicProfileAmong([self::PUBLIC_MEMBER]));
    }

    public function testOrderIsPreservedDuplicatesCollapseAndJunkIdsGo(): void
    {
        $GLOBALS['__bcc_profile_access']['levels'] = [
            self::PUBLIC_MEMBER  => 10,
            self::PRIVATE_MEMBER => 10,
        ];

        self::assertSame(
            [self::PRIVATE_MEMBER, self::PUBLIC_MEMBER],
            ProfileAccess::publicProfileAmong([
                self::PRIVATE_MEMBER,
                0,
                self::PUBLIC_MEMBER,
                self::PRIVATE_MEMBER,
                -7,
            ]),
            'the caller filters its own list against this, so the order it gave must survive'
        );
    }

    public function testAnEmptySetAnswersEmpty(): void
    {
        self::assertSame([], ProfileAccess::publicProfileAmong([]));
    }

    /**
     * ⚠ The role list is ONE constant with two readers. If somebody adds
     * a rung to {@see ProfileAccess::hiddenOnlyByProfileLevel()}'s copy
     * instead, this is the test that notices the copy exists.
     */
    public function testTheRoleListIsTheSharedConstant(): void
    {
        self::assertSame(
            ['', 'ban', 'register', 'verified'],
            ProfileAccess::ROLES_LISTS_NEVER_SHOW
        );

        $src = (string) file_get_contents(
            __DIR__ . '/../../app/Domain/Core/Support/ProfileAccess.php'
        );
        self::assertNotSame('', $src, 'the source could not be read, so this test proves nothing');
        self::assertSame(
            1,
            preg_match_all("/\\['', 'ban', 'register', 'verified'\\]/", $src),
            'the role list must appear exactly ONCE — as the constant, never as a second literal'
        );
    }
}
