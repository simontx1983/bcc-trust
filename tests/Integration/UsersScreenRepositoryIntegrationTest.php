<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Repositories\UsersScreenRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoUsersTableFixture.php';

/** The Users screen's reads on real rows: a number, and the list behind it. */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(UsersScreenRepository::class)]
final class UsersScreenRepositoryIntegrationTest extends TestCase
{
    use PeepSoUsersTableFixture;

    private const RANGE     = 'BETWEEN 938901 AND 938999';
    private const BOSS      = 938901;
    private const SAM       = 938902;
    private const WAITS     = 938903;
    private const SUSPENDED = 938904;
    private const BANNED    = 938905;
    private const BOTH      = 938906;
    private const FREED     = 938907;

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $this->ensurePeepSoUsersTable();
        $this->purge();

        foreach ([
            self::BOSS => ['boss-x', 'Boss'], self::SAM => ['u_sammy-x', 'Sam Rivets'], self::WAITS => ['u_kit-x', 'Kit'],
            self::SUSPENDED => ['u_jo-x', 'Jo 100%'], self::BANNED => ['u_ray-x', 'Ray_Torch'], self::BOTH => ['u_max-x', 'Max'], self::FREED => ['u_dee-x', 'Dee'],
        ] as $id => [$login, $name]) {
            self::assertNotFalse($wpdb->query($wpdb->prepare(
                "INSERT INTO {$wpdb->users} (ID, user_login, user_email, display_name) VALUES (%d, %s, %s, %s)",
                $id,
                $login,
                $login . '@lists.test',
                $name
            )), $wpdb->last_error);
        }
        self::meta(self::BOSS, $wpdb->prefix . 'capabilities', 'a:1:{s:13:"administrator";b:1;}');
        self::meta(self::SAM, $wpdb->prefix . 'capabilities', 'a:1:{s:10:"subscriber";b:1;}');
        self::meta(self::SAM, 'bcc_handle', 'sam-rivets');
        self::meta(self::SAM, '_bcc_email_verified', '1');
        self::meta(self::WAITS, '_bcc_email_verified', '0');
        self::info(self::SAM, 0, '2026-12-25 02:00:00');
        self::info(self::SUSPENDED, 1, null);
        self::info(self::BOTH, 1, null);
        foreach ([self::BANNED, self::BOTH, self::FREED] as $id) {
            $wpdb->query("REPLACE INTO {$wpdb->prefix}peepso_users (usr_id, usr_role) VALUES ({$id}, 'ban')");
        }
        self::meta(self::FREED, 'peepso_ban_user_date', '1700000000'); // this ban is over
        Logger::$lines = [];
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
        $wpdb->query("DELETE FROM {$wpdb->users} WHERE ID " . self::RANGE);
        $wpdb->query("DELETE FROM {$wpdb->usermeta} WHERE user_id " . self::RANGE);
        $wpdb->query("DELETE FROM {$wpdb->prefix}peepso_users WHERE usr_id " . self::RANGE);
        $wpdb->query('DELETE FROM ' . TableRegistry::userInfo() . ' WHERE user_id ' . self::RANGE);
    }

    private static function meta(int $id, string $key, string $value): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->usermeta, ['user_id' => $id, 'meta_key' => $key, 'meta_value' => $value]), $wpdb->last_error);
    }

    private static function info(int $id, int $suspended, ?string $lastLogin): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert(TableRegistry::userInfo(), [
            'user_id' => $id, 'user_login' => 'x' . $id, 'user_email' => $id . '@lists.test', 'display_name' => 'x', 'is_suspended' => $suspended,
        ]), $wpdb->last_error);
        if ($lastLogin !== null) {
            $wpdb->query('UPDATE ' . TableRegistry::userInfo() . " SET last_login = '{$lastLogin}' WHERE user_id = {$id}");
        }
    }

    /** @return list<int> the accounts of this test that fit */
    private static function listed(string $condition): array
    {
        global $wpdb;
        $ids = $wpdb->get_col("SELECT ID FROM {$wpdb->users} WHERE ID " . self::RANGE . " AND {$condition} ORDER BY ID");
        self::assertSame('', (string) $wpdb->last_error);

        return array_map('intval', $ids);
    }

    /** @return array<string, array{string, list<int>}> */
    public static function kinds(): array
    {
        return [
            'administrators' => ['administrators', [self::BOSS]],
            'waiting'        => ['waiting', [self::WAITS]],
            'suspended'      => ['suspended', [self::SUSPENDED, self::BOTH]],
            'banned'         => ['banned', [self::BANNED, self::BOTH]],
        ];
    }

    /** @param list<int> $ids */
    #[DataProvider('kinds')]
    public function testTheNumberAndTheListAgree(string $kind, array $ids): void
    {
        self::assertSame($ids, self::listed(UsersScreenRepository::kindSql($kind)));

        $with = UsersScreenRepository::counts();
        $this->purge();
        $without = UsersScreenRepository::counts();

        self::assertNotNull($with);
        self::assertNotNull($without);
        self::assertSame(count($ids), $with[$kind] - $without[$kind]);
        self::assertSame(7, $with['all'] - $without['all']);
        self::assertSame([], self::listed(UsersScreenRepository::kindSql($kind)), 'nobody is not everybody');
    }

    public function testAKindNobodyKnowsIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        UsersScreenRepository::kindSql("x' OR 1=1");
    }

    /** @return array<string, array{string, list<int>}> */
    public static function searches(): array
    {
        return [
            'the handle, which the sign-in name does not hold' => ['sam-riv', [self::SAM]],
            'a name'                                           => ['rivets', [self::SAM]],
            'an email'                                         => ['u_kit-x@lists', [self::WAITS]],
            'a number'                                         => ['938904', [self::SUSPENDED]],
            'a percent sign is a letter'                       => ['100%', [self::SUSPENDED]],
            'a percent sign is no wildcard'                    => ['u%kit', []],
            'an underscore is a letter'                        => ['ray_t', [self::BANNED]],
            'a quote'                                          => ["x' OR '1'='1", []],
            'nobody'                                           => ['no-such-person', []],
        ];
    }

    /** @param list<int> $ids */
    #[DataProvider('searches')]
    public function testTheSearch(string $term, array $ids): void
    {
        self::assertSame($ids, self::listed(UsersScreenRepository::searchSql($term)));
    }

    public function testTheStatesOfOnePage(): void
    {
        self::assertSame([
            self::SAM       => ['suspended' => false, 'last_login' => '2026-12-25 02:00:00'],
            self::SUSPENDED => ['suspended' => true, 'last_login' => null],
        ], UsersScreenRepository::states([self::SUSPENDED, self::SAM, self::SAM, self::BOSS, 0]));
        self::assertSame([], UsersScreenRepository::states([]));
    }

    public function testAFailedReadIsNotNobody(): void
    {
        global $wpdb;
        $info = TableRegistry::userInfo();
        self::assertNotFalse($wpdb->query("RENAME TABLE {$info} TO {$info}_away"), $wpdb->last_error);
        try {
            self::assertNull(UsersScreenRepository::counts());
            self::assertNull(UsersScreenRepository::states([self::SAM]));
        } finally {
            self::assertNotFalse($wpdb->query("RENAME TABLE {$info}_away TO {$info}"), $wpdb->last_error);
        }
        self::assertCount(2, Logger::$lines, 'both are in the log');
    }
}
