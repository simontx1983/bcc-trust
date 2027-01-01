<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Permissions\Permissions;
use BCC\Trust\Core\Application\TrustReadService;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Repositories\MemberBanRepository;
use BCC\Trust\Core\Repositories\UserInfoRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Security\SuspendedWriteGate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoUsersTableFixture.php';

/**
 * A ban in PeepSo counts as a suspension, on real rows and through the real
 * chain: MemberBanRepository → TrustReadService → bcc-core Permissions →
 * SuspendedWriteGate.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(MemberBanRepository::class)]
#[CoversClass(TrustReadService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MemberBanIntegrationTest extends TestCase
{
    use PeepSoUsersTableFixture;

    private const FREE      = 938401;
    private const FOREVER   = 938402; // banned, no end date
    private const EMPTY_END = 938403; // banned, an empty end date
    private const ZERO_END  = 938404; // banned, end date '0': PeepSo's "none"
    private const RUNNING   = 938405; // banned until tomorrow
    private const OVER      = 938406; // the ban ended a minute ago
    private const WORDS     = 938407; // banned, an end date that is no number
    private const LIFTED    = 938408; // a member again, an old end date left behind
    private const NO_ROW    = 938409; // no PeepSo row at all
    private const SUSPENDED = 938410; // suspended by BCC, not banned

    private const ALL = [
        self::FREE, self::FOREVER, self::EMPTY_END, self::ZERO_END, self::RUNNING,
        self::OVER, self::WORDS, self::LIFTED, self::NO_ROW, self::SUSPENDED,
    ];

    private const BANNED = [self::FOREVER, self::EMPTY_END, self::ZERO_END, self::RUNNING, self::WORDS];

    protected function setUp(): void
    {
        require_once __DIR__ . '/member-ban-integration-stubs.php';
        $GLOBALS['bcc_itest_admins']        = [];
        $GLOBALS['__bcc_test_object_cache'] = [];
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->ensurePeepSoUsersTable();
        $this->purge();

        foreach ([self::FREE, self::LIFTED, self::SUSPENDED] as $id) {
            $this->member($id, 'member');
        }
        $this->member(self::LIFTED, 'member', (string) (time() + 86400));
        $this->member(self::FOREVER, 'ban');
        // Another past time kept for the same member is not the end of the ban.
        self::assertNotFalse($GLOBALS['wpdb']->insert($GLOBALS['wpdb']->usermeta, ['user_id' => self::FOREVER, 'meta_key' => 'last_seen_at', 'meta_value' => '1700000000']));
        $this->member(self::EMPTY_END, 'ban', '');
        $this->member(self::ZERO_END, 'ban', '0');
        $this->member(self::RUNNING, 'ban', (string) (time() + 86400));
        $this->member(self::OVER, 'ban', (string) (time() - 60));
        $this->member(self::WORDS, 'ban', '31 December');
        self::assertNotFalse($GLOBALS['wpdb']->insert(TableRegistry::userInfo(), [
            'user_id' => self::SUSPENDED, 'user_login' => 'ban_s', 'user_email' => 'ban_s@example.test',
            'display_name' => 'S', 'is_suspended' => 1,
        ]));

        // The real service behind bcc-core's Permissions.
        (new \ReflectionProperty(\BCC\Core\ServiceLocator::class, 'cache'))
            ->setValue(null, ['bcc.resolve.trust_read_service' => new TrustReadService(new VoteRepository())]);
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
        $this->dropPeepSoUsersTable();
    }

    private function member(int $id, string $role, ?string $end = null): void
    {
        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->prefix}peepso_users WHERE usr_id = {$id}");
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_users', ['usr_id' => $id, 'usr_role' => $role]), $wpdb->last_error);
        if ($end !== null) {
            self::assertNotFalse($wpdb->insert($wpdb->usermeta, [
                'user_id' => $id, 'meta_key' => 'peepso_ban_user_date', 'meta_value' => $end,
            ]), $wpdb->last_error);
        }
    }

    private function endOf(int $id): ?string
    {
        global $wpdb;
        return $wpdb->get_var("SELECT meta_value FROM {$wpdb->usermeta} WHERE meta_key = 'peepso_ban_user_date' AND user_id = {$id}");
    }

    /** @return list<string> the ends of the four members the test cleaned up */
    private function ends(): array
    {
        return array_values(array_filter(array_map(fn (int $id): ?string => $this->endOf($id), [self::OVER, self::RUNNING, self::ZERO_END, self::WORDS]), static fn (?string $end): bool => $end !== null));
    }

    private function purge(): void
    {
        global $wpdb;
        $ids = implode(',', self::ALL);
        $wpdb->query("DELETE FROM {$wpdb->prefix}peepso_users WHERE usr_id IN ({$ids})");
        $wpdb->query("DELETE FROM {$wpdb->usermeta} WHERE user_id IN ({$ids})");
        $wpdb->query('DELETE FROM ' . TableRegistry::userInfo() . " WHERE user_id IN ({$ids})");
    }

    /** Every read of the ban fails until it is called with false: the table is there, its column is not. */
    private static function banUnreadable(bool $unreadable): void
    {
        global $wpdb;
        [$from, $to] = $unreadable ? ['usr_role', 'usr_role_away'] : ['usr_role_away', 'usr_role'];
        self::assertNotFalse($wpdb->query(
            "ALTER TABLE {$wpdb->prefix}peepso_users CHANGE {$from} {$to} VARCHAR(32) NOT NULL DEFAULT 'member'"
        ), $wpdb->last_error);
    }

    /** A site without PeepSo's tables is not a failed read. */
    public function testWithoutPeepSoNobodyIsBanned(): void
    {
        global $wpdb;
        $p = $wpdb->prefix;
        self::assertNotFalse($wpdb->query("RENAME TABLE {$p}peepso_users TO {$p}peepso_users_away"), $wpdb->last_error);
        try {
            self::assertFalse(Permissions::suspensionState(self::FOREVER));
            self::assertTrue(Permissions::suspensionState(self::SUSPENDED));
        } finally {
            self::assertNotFalse($wpdb->query("RENAME TABLE {$p}peepso_users_away TO {$p}peepso_users"), $wpdb->last_error);
        }
    }

    public function testWhoIsBanned(): void
    {
        $repo = new MemberBanRepository();

        self::assertEqualsCanonicalizing(self::BANNED, $repo->bannedAmong([...self::ALL, 0, -4]));
        foreach (self::ALL as $id) {
            self::assertSame(in_array($id, self::BANNED, true), $repo->isBanned($id), (string) $id);
        }
        self::assertSame([], $repo->bannedAmong([]));
        self::assertSame(self::BANNED, array_values(array_intersect($repo->allBanned(), self::ALL)), 'the whole site, by the same rule');
    }

    /**
     * Banned again from PeepSo's member list, which leaves an old end date
     * where it is: without the clean-up the new ban counts as over.
     */
    public function testAnOldEndDoesNotEndANewBan(): void
    {
        $repo = new MemberBanRepository();
        // A minute ago can be this ban's own end, "until today": it stays.
        $repo->removeLeftoverEnd(self::OVER, true);
        self::assertFalse(Permissions::suspensionState(self::OVER));

        $this->purge();
        $this->member(self::OVER, 'ban', (string) (time() - 2 * 86400));
        $this->member(self::LIFTED, 'member', (string) (time() + 86400));
        $this->member(self::ZERO_END, 'ban', '0');
        $this->member(self::RUNNING, 'ban', (string) (time() + 86400));
        $this->member(self::WORDS, 'ban', '31 December');
        foreach ([self::OVER, self::RUNNING, self::ZERO_END, self::WORDS] as $id) {
            $repo->removeLeftoverEnd($id, true);
        }
        $GLOBALS['__bcc_test_object_cache'] = [];

        self::assertTrue(Permissions::suspensionState(self::OVER));
        self::assertEqualsCanonicalizing(['0', '31 December', (string) $this->endOf(self::RUNNING)], $this->ends(), 'every other end stays');

        // Unban leaves the date as well; the next ban must not run out with it.
        $repo->removeLeftoverEnd(self::LIFTED, false);
        self::assertNull($this->endOf(self::LIFTED));
    }

    /** One rule for one member and for a list. */
    public function testBothReadersOfASuspensionCountABan(): void
    {
        $expected = [...self::BANNED, self::SUSPENDED];

        self::assertEqualsCanonicalizing($expected, (new UserInfoRepository())->suspendedAmongOrUnknown(self::ALL));
        self::assertEqualsCanonicalizing($expected, array_intersect((new UserInfoRepository())->allSuspendedOrUnknown() ?? [], self::ALL), 'the whole site');
        self::assertEqualsCanonicalizing($expected, (new UserInfoRepository())->getSuspendedUserIds(self::ALL), 'the daily fraud refresh skips them');
        foreach (self::ALL as $id) {
            self::assertSame(in_array($id, $expected, true), Permissions::suspensionState($id), (string) $id);
        }
    }

    /** @return array<string, array{string, string}> one of each kind of write */
    public static function writes(): array
    {
        return [
            'post'          => ['POST', '/bcc/v1/posts'],
            'comment'       => ['POST', '/bcc/v1/posts/feed_5/comments'],
            'vouch, review' => ['POST', '/bcc/v1/me/attestations'],
            'report'        => ['POST', '/bcc/v1/me/reports'],
            'message'       => ['POST', '/bcc/v1/me/messages'],
            'page claim'    => ['POST', '/bcc/v1/pages/5/claim'],
            'join a group'  => ['POST', '/bcc/v1/me/groups/5/join'],
            'profile'       => ['PATCH', '/bcc/v1/me/profile'],
            'wallet'        => ['POST', '/bcc/v1/me/wallets'],
            'dispute'       => ['POST', '/bcc-trust/v1/disputes'],
            'account email' => ['PATCH', '/bcc/v1/me/account/email'],
        ];
    }

    #[DataProvider('writes')]
    public function testABannedMemberIsReadOnly(string $method, string $route): void
    {
        // Administrators as well, wherever the caller allows no exception.
        $GLOBALS['bcc_itest_admins'] = [self::RUNNING];

        foreach ([self::FOREVER, self::RUNNING] as $id) {
            $refused = SuspendedWriteGate::decide($method, $route, $id);
            self::assertInstanceOf(\WP_REST_Response::class, $refused);
            self::assertSame(403, $refused->get_status());
        }
        foreach ([self::FREE, self::OVER, self::LIFTED, self::NO_ROW] as $id) {
            self::assertNull(SuspendedWriteGate::decide($method, $route, $id), (string) $id);
        }
    }

    public function testWhatASuspendedMemberKeepsABannedOneKeeps(): void
    {
        foreach ([['POST', '/bcc/v1/auth/logout'], ['PATCH', '/bcc/v1/me/account/password'], ['PATCH', '/bcc/v1/me/privacy'], ['POST', '/bcc/v1/me/blocks'], ['GET', '/bcc/v1/feed']] as [$method, $route]) {
            self::assertNull(SuspendedWriteGate::decide($method, $route, self::FOREVER), $route);
        }
    }

    /** The admin screens' question: nobody locks out the last administrator. */
    public function testABannedAdministratorKeepsTheAdminExemption(): void
    {
        $GLOBALS['bcc_itest_admins'] = [self::FOREVER];

        self::assertFalse(Permissions::suspensionState(self::FOREVER));
        self::assertTrue(Permissions::suspensionState(self::FOREVER, false));
    }

    public function testABanThatCannotBeReadIsUnknownAndTheNextReadCounts(): void
    {
        self::banUnreadable(true);
        try {
            self::assertNull(Permissions::suspensionState(self::FOREVER));
            self::assertNull(Permissions::suspensionState(self::FREE), 'nobody is cleared by a failed read');
            self::assertTrue(Permissions::suspensionState(self::SUSPENDED), 'our own suspension is known without it');
            self::assertNull((new UserInfoRepository())->suspendedAmongOrUnknown([self::FREE]));
            self::assertSame([self::SUSPENDED], (new UserInfoRepository())->getSuspendedUserIds(self::ALL), 'this one never stops its job');
            self::assertFalse(Permissions::is_not_suspended(self::FREE), 'a check in a route refuses');
            self::assertSame(503, SuspendedWriteGate::decide('POST', '/bcc/v1/posts', self::FREE)?->get_status(), 'a write waits');
            self::assertNull(SuspendedWriteGate::decide('POST', '/bcc/v1/auth/logout', self::FREE), 'signing out does not');
        } finally {
            self::banUnreadable(false);
        }

        self::assertNull(SuspendedWriteGate::decide('POST', '/bcc/v1/posts', self::FREE), 'the next request reads again');
        self::assertTrue(Permissions::suspensionState(self::FOREVER));
        self::assertFalse(Permissions::suspensionState(self::FREE));
    }

    /** A list is read at once; afterwards nobody is asked for alone. */
    public function testAListIsReadWithOneQuery(): void
    {
        global $wpdb;
        $repo = new MemberBanRepository();

        $wpdb->queryCount = 0;
        $repo->primeFor([...self::ALL, self::FREE]);
        self::assertSame(1, $wpdb->queryCount);
        foreach (self::ALL as $id) {
            self::assertSame(in_array($id, self::BANNED, true), $repo->isBanned($id), (string) $id);
        }
        $repo->primeFor(self::ALL);
        self::assertSame(1, $wpdb->queryCount, 'answered from what the list read');

        // A change is not hidden by it once PeepSo has reported the change.
        $this->member(self::FREE, 'ban');
        self::assertFalse($repo->isBanned(self::FREE));
        $repo->forget(self::FREE);
        self::assertTrue($repo->isBanned(self::FREE));
    }

    public function testAFailedListReadRemembersNothing(): void
    {
        $repo = new MemberBanRepository();
        self::banUnreadable(true);
        try {
            $repo->primeFor(self::ALL);
            $this->expectException(RepositoryException::class);
            $repo->isBanned(self::FREE);
        } finally {
            self::banUnreadable(false);
            self::assertTrue($repo->isBanned(self::FOREVER));
        }
    }
}
