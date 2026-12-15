<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Repositories\UserInfoRepository;
use BCC\Trust\Onchain\Repositories\AdminValidatorRepository;
use BCC\Trust\Onchain\Repositories\PagePowerReadRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Actual bounded SQL producers; runs only in disposable MySQL/MariaDB CI. */
#[Group('integration')]
#[Group('mariadb')]
final class BasicPageAuthorityProducerIntegrationTest extends TestCase
{
    private const FIRST = 1320101;

    protected function setUp(): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->query("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}peepso_users (
            usr_id BIGINT UNSIGNED NOT NULL, usr_role VARCHAR(32) NOT NULL DEFAULT 'member', PRIMARY KEY (usr_id))"));
        if ($wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}peepso_users LIKE 'usr_role'") === null) {
            self::assertNotFalse($wpdb->query("ALTER TABLE {$wpdb->prefix}peepso_users ADD COLUMN usr_role VARCHAR(32) NOT NULL DEFAULT 'member'"));
        }
        $this->purge();
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $this->purge();
    }

    public function testBasicUserSqlPreservesFirstHandleOrderingAndConfirmedAbsentAccounts(): void
    {
        global $wpdb;
        $this->account(self::FIRST);
        foreach (['first-public-handle', 'later-public-handle'] as $handle) {
            self::assertNotFalse($wpdb->insert($wpdb->usermeta, ['user_id' => self::FIRST, 'meta_key' => 'bcc_handle', 'meta_value' => $handle]));
        }
        $wpdb->resetQueryCount();
        $strict = AdminValidatorRepository::usersStrictOrUnknown([self::FIRST, self::FIRST + 1]);
        self::assertSame(1, $wpdb->queryCount);
        self::assertSame([self::FIRST], array_keys($strict));
        self::assertSame('first-public-handle', $strict[self::FIRST]['handle']);
        self::assertSame(['user_id', 'user_login', 'display_name', 'handle'], array_keys($strict[self::FIRST]));
        self::assertEquals(AdminValidatorRepository::users([self::FIRST]), $strict);
        $wpdb->failSilentlyMatching = '/SELECT u.ID AS user_id, u.user_login/';
        self::assertNull(AdminValidatorRepository::usersStrictOrUnknown([self::FIRST]));
        self::assertSame(1, $wpdb->silentFailures);
    }

    public function testBasicMaximum100UsesOneQueryAndRejectsRawOverflowWithoutReading(): void
    {
        global $wpdb;
        $ids = range(self::FIRST, self::FIRST + 99);
        foreach ($ids as $id) { $this->account($id); }
        $wpdb->resetQueryCount();
        self::assertCount(100, AdminValidatorRepository::usersStrictOrUnknown($ids));
        self::assertSame(1, $wpdb->queryCount);
        $wpdb->resetQueryCount();
        self::assertNull(AdminValidatorRepository::usersStrictOrUnknown([...$ids, self::FIRST + 100]));
        self::assertSame(0, $wpdb->queryCount);
    }

    public function testFiveHundredAuthorityProducersUseOneRoleAndFiveStrictSuspensionReads(): void
    {
        global $wpdb;
        $ids = range(self::FIRST, self::FIRST + 499);
        foreach ($ids as $id) { $this->account($id); }
        self::assertNotFalse($wpdb->update($wpdb->prefix . 'peepso_users', ['usr_role' => 'ban'], ['usr_id' => self::FIRST + 1]));
        self::assertNotFalse($wpdb->insert(TableRegistry::userInfo(), [
            'user_id' => self::FIRST + 499, 'user_login' => 'authority-fixture', 'user_email' => '',
            'display_name' => 'Authority fixture', 'is_suspended' => 1,
        ]));
        $wpdb->resetQueryCount();
        $roles = PagePowerReadRepository::accountRoles($ids);
        $suspended = [];
        $repo = new UserInfoRepository();
        foreach (array_chunk($ids, 100) as $chunk) {
            $known = $repo->suspendedAmongStrictOrUnknown($chunk);
            self::assertNotNull($known);
            array_push($suspended, ...$known);
        }
        self::assertSame(6, $wpdb->queryCount);
        self::assertCount(500, $roles);
        self::assertSame('ban', $roles[self::FIRST + 1]);
        self::assertSame([self::FIRST + 499], $suspended, 'A suspension in the last chunk is not lost.');
        $wpdb->failSilentlyMatching = '/SELECT user_id, is_suspended/';
        self::assertNull($repo->suspendedAmongStrictOrUnknown(array_slice($ids, 400)));
        self::assertSame(1, $wpdb->silentFailures);
    }

    private function account(int $id): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->users, ['ID' => $id, 'user_login' => 'authority-fixture-' . $id,
            'user_email' => '', 'display_name' => 'Authority fixture']));
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_users', ['usr_id' => $id, 'usr_role' => 'member']));
    }

    private function purge(): void
    {
        global $wpdb;
        $last = self::FIRST + 499;
        foreach ([$wpdb->usermeta => 'user_id', $wpdb->users => 'ID', $wpdb->prefix . 'peepso_users' => 'usr_id',
            TableRegistry::userInfo() => 'user_id'] as $table => $column) {
            $wpdb->query("DELETE FROM {$table} WHERE {$column} BETWEEN " . self::FIRST . " AND {$last}");
        }
    }
}
