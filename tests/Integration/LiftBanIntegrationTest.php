<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Log\Logger;
use BCC\Core\Permissions\Permissions;
use BCC\Trust\Core\Admin\AccountStanding;
use BCC\Trust\Core\Application\TrustReadService;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Integration\PeepSoBanListener;
use BCC\Trust\Core\Repositories\MemberBanRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Services\Admin\ModerationService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoUsersTableFixture.php';

/** Staff lift a PeepSo ban, on real rows and with the real listener. */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(ModerationService::class)]
#[CoversClass(MemberBanRepository::class)]
#[CoversClass(AccountStanding::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class LiftBanIntegrationTest extends TestCase
{
    use PeepSoUsersTableFixture;

    private const MEMBER = 938801;
    private const OTHER  = 938802;
    private const RANGE  = 'BETWEEN 938801 AND 938899';

    private const EVENT = ['peepso_action_user_role_change', self::MEMBER, 'member'];
    private const END   = 'peepso_ban_user_date';

    private const LIFTED = 'Ban lifted.';
    private const NO_BAN = 'This account was no longer banned. Nothing was changed.';
    private const FAILED = 'The ban could not be lifted. Please try again.';

    protected function setUp(): void
    {
        require_once __DIR__ . '/member-ban-integration-stubs.php';
        require_once __DIR__ . '/peepso-ban-expiry-stubs.php';
        require_once __DIR__ . '/lift-ban-stubs.php';
        $GLOBALS['__bcc_test_object_cache'] = [];
        $GLOBALS['bcc_itest_hooks']         = [];
        $GLOBALS['bcc_itest_fired']         = [];
        $GLOBALS['bcc_itest_audit']         = [];
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->ensurePeepSoUsersTable();
        $this->purge();
        Logger::$lines = [];
        PeepSoBanListener::register();

        (new \ReflectionProperty(\BCC\Core\ServiceLocator::class, 'cache'))
            ->setValue(null, ['bcc.resolve.trust_read_service' => new TrustReadService(new VoteRepository())]);
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
        $this->dropPeepSoUsersTable();
    }

    private function purge(): void
    {
        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->prefix}peepso_users WHERE usr_id " . self::RANGE);
        $wpdb->query("DELETE FROM {$wpdb->usermeta} WHERE user_id " . self::RANGE);
        $wpdb->query('DELETE FROM ' . TableRegistry::userInfo() . ' WHERE user_id ' . self::RANGE);
    }

    private static function member(int $id, string $role, ?string $end = null): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->query("REPLACE INTO {$wpdb->prefix}peepso_users (usr_id, usr_role) VALUES ({$id}, '{$role}')"), $wpdb->last_error);
        if ($end !== null) {
            self::meta($id, self::END, $end);
        }
    }

    private static function meta(int $id, string $key, string $value): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->usermeta, ['user_id' => $id, 'meta_key' => $key, 'meta_value' => $value]), $wpdb->last_error);
    }

    private static function suspend(int $id): void
    {
        self::assertNotFalse($GLOBALS['wpdb']->insert(TableRegistry::userInfo(), [
            'user_id' => $id, 'user_login' => 'lift_x', 'user_email' => 'lift_x@example.test',
            'display_name' => 'X', 'is_suspended' => 1,
        ]), $GLOBALS['wpdb']->last_error);
    }

    /** @return array{string, list<string>} role and ends */
    private static function state(int $id): array
    {
        global $wpdb;
        return [
            (string) $wpdb->get_var("SELECT usr_role FROM {$wpdb->prefix}peepso_users WHERE usr_id = {$id}"),
            array_values($wpdb->get_col("SELECT meta_value FROM {$wpdb->usermeta} WHERE meta_key = '" . self::END . "' AND user_id = {$id}")),
        ];
    }

    /** What the action answers; staff must read the same sentence. */
    private static function lift(int $userId = self::MEMBER): string
    {
        $service = (new \ReflectionClass(ModerationService::class))->newInstanceWithoutConstructor();
        ob_start();
        $answer = $service->liftBan($userId);
        $notice = (string) ob_get_clean();
        self::assertStringContainsString('<p>' . $answer['message'] . '</p>', $notice);
        self::assertSame($answer['success'], str_contains($notice, 'notice-success'));

        return $answer['message'];
    }

    private static function assertNothingWasTold(): void
    {
        self::assertSame([], $GLOBALS['bcc_itest_fired']);
        self::assertSame([], $GLOBALS['bcc_itest_audit']);
    }

    /** @return array<string, array{?string}> */
    public static function ends(): array
    {
        return [
            'without an end'               => [null],
            'with an end ahead'            => [(string) (time() + 86400)],
            'over, not cleared yet'        => ['1700000000'],
            'with an end nobody can read'  => ['31 December'],
        ];
    }

    #[DataProvider('ends')]
    public function testStaffLiftABan(?string $end): void
    {
        self::member(self::MEMBER, 'ban', $end);
        self::member(self::OTHER, 'ban', '1700000000');

        self::assertSame(self::LIFTED, self::lift());

        self::assertSame(['member', []], self::state(self::MEMBER), 'the end date goes with the ban');
        self::assertSame(['ban', ['1700000000']], self::state(self::OTHER));
        self::assertSame([self::EVENT, ['bcc_user_suspension_changed', self::MEMBER]], $GLOBALS['bcc_itest_fired']);
        self::assertSame([['admin_lift_ban', self::MEMBER, 99, 'user']], $GLOBALS['bcc_itest_audit']);
        self::assertFalse(Permissions::suspensionState(self::MEMBER));
        self::assertSame([], Logger::$lines);

        self::assertSame(self::NO_BAN, self::lift(), 'pressed a second time');
        self::assertCount(1, $GLOBALS['bcc_itest_audit']);
        self::assertCount(2, $GLOBALS['bcc_itest_fired']);
    }

    /** @return array<string, array{?string}> */
    public static function otherRoles(): array
    {
        return ['a member' => ['member'], "PeepSo's administrator" => ['admin'], 'no PeepSo row' => [null]];
    }

    #[DataProvider('otherRoles')]
    public function testWithoutABanNothingChanges(?string $role): void
    {
        if ($role !== null) {
            self::member(self::MEMBER, $role, '1700000000');
        }

        self::assertSame(self::NO_BAN, self::lift());

        self::assertSame($role === null ? ['', []] : [$role, ['1700000000']], self::state(self::MEMBER));
        self::assertNothingWasTold();
    }

    public function testASuspensionStays(): void
    {
        self::member(self::MEMBER, 'ban');
        self::suspend(self::MEMBER);

        self::assertSame(self::LIFTED, self::lift());

        self::assertSame(['member', []], self::state(self::MEMBER));
        self::assertTrue(Permissions::suspensionState(self::MEMBER));
        self::assertSame('Suspended', strip_tags(AccountStanding::ofMember(self::MEMBER, true)['html']));
    }

    /** The database refuses the write: the ban stays, and staff are told so. */
    public function testABanThatCannotBeWritten(): void
    {
        global $wpdb;
        self::member(self::MEMBER, 'ban', '1700000000');
        $trigger = $wpdb->prefix . 'bcc_itest_refuse_lift';
        self::assertNotFalse($wpdb->query(
            "CREATE TRIGGER {$trigger} BEFORE UPDATE ON {$wpdb->prefix}peepso_users
             FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'"
        ), $wpdb->last_error);
        try {
            self::assertSame(self::FAILED, self::lift());
        } finally {
            $wpdb->query("DROP TRIGGER IF EXISTS {$trigger}");
        }

        self::assertSame(['ban', ['1700000000']], self::state(self::MEMBER));
        self::assertNothingWasTold();
        self::assertSame(['[MemberBanRepository] ban not ended'], array_column(Logger::$lines, 'message'));
    }

    /** The ban is over even when somebody who listens fails. */
    public function testAListenerThatThrows(): void
    {
        self::member(self::MEMBER, 'ban', '1700000000');
        $GLOBALS['bcc_itest_hooks'][self::EVENT[0]][] = static function (int $userId): void {
            throw new \LogicException('member ' . $userId);
        };

        self::assertSame(self::LIFTED, self::lift());

        self::assertSame(['member', []], self::state(self::MEMBER));
        self::assertCount(1, $GLOBALS['bcc_itest_audit']);
        self::assertSame([['type' => \LogicException::class]], array_column(Logger::$lines, 'context'), 'no member is named');
    }

    // ── What the Moderate page shows ────────────────────────────────────

    /** @return array<string, array{string, ?string, array{end: int|null, over: bool}|null, string}> */
    public static function storedBans(): array
    {
        return [
            'no end'                       => ['ban', null, ['end' => null, 'over' => false], 'Banned'],
            "PeepSo's 0"                   => ['ban', '0', ['end' => null, 'over' => false], 'Banned'],
            'an end nobody can read'       => ['ban', '31 December', ['end' => null, 'over' => false], 'Banned'],
            'an end ahead'                 => ['ban', '4102444800', ['end' => 4102444800, 'over' => false], 'Banned until Jan 1, 2100, 00:00 UTC'],
            'over, not cleared yet'        => ['ban', '1700000000', ['end' => 1700000000, 'over' => true], 'Banned until Nov 14, 2023, 22:13 UTC'],
            'no ban, an old end stays'     => ['member', '1700000000', null, 'Member'],
        ];
    }

    /** @param array{end: int|null, over: bool}|null $ban */
    #[DataProvider('storedBans')]
    public function testTheStoredBanIsShown(string $role, ?string $end, ?array $ban, string $words): void
    {
        self::member(self::MEMBER, $role, $end);
        self::meta(self::MEMBER, 'bcc_handle', 'someone');
        self::meta(self::MEMBER, '_bcc_email_verified', '1');

        $account = AccountStanding::ofMember(self::MEMBER, false);

        self::assertSame($ban, $account['ban']);
        self::assertSame($words, strip_tags($account['html']));
        self::assertSame('someone', $account['handle']);
        self::assertSame(
            $ban !== null && !$ban['over'],
            (new MemberBanRepository())->isBanned(self::MEMBER),
            'the page and the rule agree on whether the ban still runs'
        );
    }

    public function testAMemberWhoseAddressIsNotConfirmedWaits(): void
    {
        self::member(self::MEMBER, 'member');
        self::meta(self::MEMBER, '_bcc_email_verified', '0');

        self::assertSame('Waiting for email', strip_tags(AccountStanding::ofMember(self::MEMBER, false)['html']));
    }

    /** Unreadable is not "Member", and there is no button to press. */
    public function testABanThatCannotBeRead(): void
    {
        global $wpdb;
        self::member(self::MEMBER, 'ban');
        $alter = "ALTER TABLE {$wpdb->prefix}peepso_users CHANGE %s %s VARCHAR(32) NOT NULL DEFAULT 'member'";
        self::assertNotFalse($wpdb->query(sprintf($alter, 'usr_role', 'usr_role_away')), $wpdb->last_error);
        try {
            $account = AccountStanding::ofMember(self::MEMBER, false);
        } finally {
            self::assertNotFalse($wpdb->query(sprintf($alter, 'usr_role_away', 'usr_role')), $wpdb->last_error);
        }

        self::assertNull($account['ban']);
        self::assertSame('Could not be read', strip_tags($account['html']));
        self::assertSame(['[MemberBanRepository] ban read failed'], array_column(Logger::$lines, 'message'));
    }
}
