<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Log\Logger;
use BCC\Core\Permissions\Permissions;
use BCC\Trust\Core\Application\TrustReadService;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Integration\PeepSoBanExpiry;
use BCC\Trust\Core\Integration\PeepSoBanListener;
use BCC\Trust\Core\Repositories\MemberBanRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoUsersTableFixture.php';

/** The hourly job that ends PeepSo bans, on real rows and with the real listener. */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(PeepSoBanExpiry::class)]
#[CoversClass(PeepSoBanListener::class)]
#[CoversClass(MemberBanRepository::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PeepSoBanExpiryIntegrationTest extends TestCase
{
    use PeepSoUsersTableFixture;

    private const FIRST  = 938501;
    private const SECOND = 938502;
    private const OTHER  = 938503;
    private const RANGE  = 'BETWEEN 938501 AND 938799';

    private const EVENT = 'peepso_action_user_role_change';
    private const END   = 'peepso_ban_user_date';

    protected function setUp(): void
    {
        require_once __DIR__ . '/member-ban-integration-stubs.php';
        require_once __DIR__ . '/peepso-ban-expiry-stubs.php';
        $GLOBALS['__bcc_test_object_cache'] = [];
        $GLOBALS['bcc_itest_hooks']         = [];
        $GLOBALS['bcc_itest_fired']         = [];
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->ensurePeepSoUsersTable();
        $this->purge();
        Logger::$lines = [];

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
        $wpdb->query("DELETE FROM {$wpdb->usermeta} WHERE user_id = {$id}");
        if ($end !== null) {
            self::assertNotFalse($wpdb->insert($wpdb->usermeta, ['user_id' => $id, 'meta_key' => self::END, 'meta_value' => $end]), $wpdb->last_error);
        }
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

    /** @return list<int> the members whose change of role was announced */
    private static function announced(): array
    {
        $told = [];
        foreach ($GLOBALS['bcc_itest_fired'] as $fired) {
            if ($fired[0] === self::EVENT) {
                self::assertSame('member', $fired[2]);
                $told[] = $fired[1];
            }
        }
        return $told;
    }

    /** @return array<string, array{string, ?string, bool}> role, end, whether the job ends it */
    public static function bans(): array
    {
        return [
            'ended a minute ago'   => ['ban', (string) (time() - 60), true],
            'ended long ago'       => ['ban', '1700000000', true],
            'runs on'              => ['ban', (string) (time() + 86400), false],
            'no end'               => ['ban', null, false],
            'an empty end'         => ['ban', '', false],
            "PeepSo's 0"           => ['ban', '0', false],
            'an end in words'      => ['ban', '31 December', false],
            'no ban, an old end'   => ['member', '1700000000', false],
            'another PeepSo role'  => ['register', '1700000000', false],
        ];
    }

    #[DataProvider('bans')]
    public function testOnlyABanWhoseEndIsReachedIsEnded(string $role, ?string $end, bool $ended): void
    {
        self::member(self::FIRST, $role, $end);
        PeepSoBanListener::register();

        self::assertTrue((new PeepSoBanExpiry())->run());

        self::assertSame($ended ? ['member', []] : [$role, $end === null ? [] : [$end]], self::state(self::FIRST));
        self::assertSame($ended ? [self::FIRST] : [], self::announced());
        self::assertSame(
            $ended ? [['level' => 'info', 'message' => '[PeepSoBanExpiry] bans ended', 'context' => ['count' => 1]]] : [],
            Logger::$lines
        );
        $before = $GLOBALS['bcc_itest_fired'];
        self::assertTrue((new PeepSoBanExpiry())->run());
        self::assertSame($before, $GLOBALS['bcc_itest_fired'], 'a second run finds nothing');
    }

    /** @return array<string, array{string, ?string}> role and end that staff set */
    public static function changesByStaff(): array
    {
        return [
            'renewed with an end'             => ['ban', (string) (time() + 86400)],
            'renewed without an end'          => ['ban', null],
            'another role, the old end stays' => ['register', '1700000000'],
        ];
    }

    /** Staff change the second member after the list was read and before their turn. */
    #[DataProvider('changesByStaff')]
    public function testWhatStaffChangeBeforeTheTurnStays(string $role, ?string $end): void
    {
        self::member(self::FIRST, 'ban', '1700000000');
        self::member(self::SECOND, 'ban', '1700000000');
        $GLOBALS['bcc_itest_hooks'][self::EVENT][] = static function (int $userId) use ($role, $end): void {
            self::assertSame(self::FIRST, $userId);
            self::member(self::SECOND, $role, $end);
        };
        PeepSoBanListener::register();

        self::assertTrue((new PeepSoBanExpiry())->run());

        self::assertSame(['member', []], self::state(self::FIRST));
        self::assertSame([$role, $end === null ? [] : [$end]], self::state(self::SECOND));
        self::assertSame([self::FIRST], self::announced());
        self::assertSame(['count' => 1], Logger::$lines[0]['context']);
    }

    /** Staff ban again between the end of the old ban and its announcement. */
    public function testABanSetWhileTheOldOneIsAnnouncedKeepsItsEnd(): void
    {
        $end = (string) (time() + 86400);
        self::member(self::FIRST, 'ban', '1700000000');
        $GLOBALS['bcc_itest_hooks'][self::EVENT][] = static function () use ($end): void {
            self::member(self::FIRST, 'ban', $end);
        };
        PeepSoBanListener::register();

        self::assertTrue((new PeepSoBanExpiry())->run());

        self::assertSame(['ban', [$end]], self::state(self::FIRST));
        self::assertTrue(Permissions::suspensionState(self::FIRST));
    }

    /** Only PeepSo's ban ends; what BCC suspended stays suspended. */
    public function testAMemberSuspendedByBccStaysSuspended(): void
    {
        self::member(self::FIRST, 'ban', '1700000000');
        self::member(self::OTHER, 'ban', '1700000000');
        self::assertNotFalse($GLOBALS['wpdb']->insert(TableRegistry::userInfo(), [
            'user_id' => self::FIRST, 'user_login' => 'ban_x', 'user_email' => 'ban_x@example.test',
            'display_name' => 'X', 'is_suspended' => 1,
        ]), $GLOBALS['wpdb']->last_error);
        PeepSoBanListener::register();

        self::assertTrue((new PeepSoBanExpiry())->run());

        self::assertSame(['member', []], self::state(self::FIRST));
        self::assertTrue(Permissions::suspensionState(self::FIRST));
        self::assertFalse(Permissions::suspensionState(self::OTHER));
    }

    public function testTheNextRunTakesTheRest(): void
    {
        for ($i = 0; $i < PeepSoBanExpiry::PER_RUN + 1; $i++) {
            self::member(938600 + $i, 'ban', '1700000000');
        }
        PeepSoBanListener::register();

        self::assertTrue((new PeepSoBanExpiry())->run());
        self::assertCount(100, self::announced());
        self::assertTrue((new PeepSoBanExpiry())->run());
        self::assertCount(101, self::announced());
        self::assertSame([100, 1], array_column(array_column(Logger::$lines, 'context'), 'count'));
    }

    /** A listener that throws doesn't keep the others in their ban, and the run doesn't count. */
    public function testAListenerThatThrows(): void
    {
        self::member(self::FIRST, 'ban', '1700000000');
        self::member(self::SECOND, 'ban', '1700000000');
        PeepSoBanListener::register();
        $GLOBALS['bcc_itest_hooks'][self::EVENT][] = static function (int $userId): void {
            throw new \LogicException('member ' . $userId);
        };

        self::assertFalse((new PeepSoBanExpiry())->run());

        self::assertSame(['member', []], self::state(self::FIRST));
        self::assertSame(['member', []], self::state(self::SECOND));
        self::assertSame([['type' => \LogicException::class], ['type' => \LogicException::class], ['count' => 2]], array_column(Logger::$lines, 'context'), 'no member is named');
        // The announcement is over: a ban lifted by staff loses an end that is ahead, too.
        $GLOBALS['bcc_itest_hooks'] = [];
        self::member(self::SECOND, 'member', (string) (time() + 86400));
        PeepSoBanListener::onRoleChange(self::SECOND, 'member');
        self::assertSame([], self::state(self::SECOND)[1]);
    }

    /** The table is there, the list can't be read: nothing changes, and the run doesn't count. */
    public function testAListThatCannotBeRead(): void
    {
        global $wpdb;
        self::member(self::FIRST, 'ban', '1700000000');
        PeepSoBanListener::register();
        $alter = "ALTER TABLE {$wpdb->prefix}peepso_users CHANGE %s %s VARCHAR(32) NOT NULL DEFAULT 'member'";
        self::assertNotFalse($wpdb->query(sprintf($alter, 'usr_role', 'usr_role_away')), $wpdb->last_error);
        try {
            self::assertFalse((new PeepSoBanExpiry())->run());
        } finally {
            self::assertNotFalse($wpdb->query(sprintf($alter, 'usr_role_away', 'usr_role')), $wpdb->last_error);
        }

        self::assertSame(['ban', ['1700000000']], self::state(self::FIRST));
        self::assertSame([], self::announced());
        self::assertSame(['[MemberBanRepository] ban read failed'], array_column(Logger::$lines, 'message'));
    }

    /** The database refuses the write: the ban stays, nobody is told, and the run doesn't count. */
    public function testABanThatCannotBeWritten(): void
    {
        global $wpdb;
        self::member(self::FIRST, 'ban', '1700000000');
        PeepSoBanListener::register();
        $trigger = $wpdb->prefix . 'bcc_itest_refuse';
        self::assertNotFalse($wpdb->query(
            "CREATE TRIGGER {$trigger} BEFORE UPDATE ON {$wpdb->prefix}peepso_users
             FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'"
        ), $wpdb->last_error);
        try {
            self::assertFalse((new PeepSoBanExpiry())->run());
        } finally {
            $wpdb->query("DROP TRIGGER IF EXISTS {$trigger}");
        }

        self::assertSame(['ban', ['1700000000']], self::state(self::FIRST));
        self::assertSame([], self::announced());
        self::assertSame(['[MemberBanRepository] ban not ended'], array_column(Logger::$lines, 'message'));
        self::assertTrue((new PeepSoBanExpiry())->run(), 'the next run ends it');
        self::assertSame(['member', []], self::state(self::FIRST));
    }

    /** A site without PeepSo's tables has nothing to end. */
    public function testWithoutPeepSoThereIsNothingToEnd(): void
    {
        global $wpdb;
        $p = $wpdb->prefix;
        self::assertNotFalse($wpdb->query("RENAME TABLE {$p}peepso_users TO {$p}peepso_users_away"), $wpdb->last_error);
        try {
            self::assertTrue((new PeepSoBanExpiry())->run());
        } finally {
            self::assertNotFalse($wpdb->query("RENAME TABLE {$p}peepso_users_away TO {$p}peepso_users"), $wpdb->last_error);
        }
        self::assertSame([], Logger::$lines);
    }
}
