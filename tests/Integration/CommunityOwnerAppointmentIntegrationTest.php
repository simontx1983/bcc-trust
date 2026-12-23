<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Services\Capability\CapabilityResolver;
use BCC\Trust\Core\Services\CommunityOwnerAppointmentService as Service;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * E-59: a community without an owner gets one, with the real service, the real
 * bcc-core reads, writer and locks, the real limit and 30-day wait, and the
 * real ownership log, on a real database.
 *
 * Doubled: PeepSo's two models (their writes land in the real tables), the
 * suspension read, the password and the audit log.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(Service::class)]
final class CommunityOwnerAppointmentIntegrationTest extends TestCase
{
    private const MEMBER = 962101;
    private const OTHER  = 962102;
    private const ADMIN  = 962103;
    /** No account with this number. */
    private const GONE   = 962199;

    private const GROUP  = 9621001;
    private const SECRET = 9621002;
    private const HALL   = 9621003;
    private const OWNED  = 9621100;

    private const NOT_FOUND = ['error' => 'bcc_not_found', 'message' => 'Community not found.'];

    protected function setUp(): void
    {
        require_once __DIR__ . '/community-cover-integration-stubs.php';
        require_once __DIR__ . '/community-owner-integration-stubs.php';
        $GLOBALS['__owner_admins']  = [self::ADMIN];
        $GLOBALS['__owner_actions'] = [];
        $GLOBALS['__owner_audits']  = [];

        $wpdb = self::db();
        self::sql("CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}peepso_group_members` (
            gm_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, gm_user_id BIGINT UNSIGNED NOT NULL, gm_group_id BIGINT UNSIGNED NOT NULL,
            gm_user_status VARCHAR(32) NOT NULL DEFAULT 'member', gm_joined DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (gm_id))");
        $ledger = TableRegistry::communityOwnershipLog();
        if ((string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $ledger)) !== $ledger) {
            require_once dirname(__DIR__, 2) . '/includes/database/schema-community-ownership-log.php';
            bcc_trust_create_community_ownership_log_table();
        }

        $now = gmdate('Y-m-d H:i:s');
        foreach ([self::MEMBER, self::OTHER, self::ADMIN] as $id) {
            self::assertNotFalse($wpdb->insert($wpdb->users, ['ID' => $id, 'user_login' => 'u' . $id, 'display_name' => 'Member ' . $id]), $wpdb->last_error);
            self::assertNotFalse($wpdb->insert(TableRegistry::rankState(), ['user_id' => $id, 'rank_slug' => 'apprentice', 'apprentice_awarded_at' => $now, 'updated_at' => $now]), $wpdb->last_error);
        }
        // As the eraser leaves a community, and as an older deletion left it.
        self::group(self::GROUP, self::GONE);
        self::group(self::SECRET, 0, ['peepso_group_privacy' => '2']);
        self::group(self::HALL, 0, ['_bcc_group_kind' => 'hall']);
        self::member(self::GROUP, self::GONE, 'member_owner');
        foreach ([self::GROUP, self::SECRET, self::HALL] as $group) {
            self::member($group, self::MEMBER);
            self::member($group, self::OTHER, 'member_manager');
        }
        self::member(self::HALL, self::ADMIN);

        // Only the suspension read is answered for the real resolver.
        (new \ReflectionProperty(Plugin::class, 'capabilityResolver'))->setValue(Plugin::instance(), new class extends CapabilityResolver {
            protected function notSuspended(int $userId): bool
            {
                return true;
            }
        });
    }

    private static function db(): MysqliWpdb
    {
        self::assertInstanceOf(MysqliWpdb::class, $GLOBALS['wpdb']);
        return $GLOBALS['wpdb'];
    }

    private static function sql(string $sql): void
    {
        self::assertNotFalse(self::db()->query($sql), self::db()->last_error);
    }

    /** @param array<string, string> $meta */
    private static function group(int $id, int $owner, array $meta = []): void
    {
        $wpdb = self::db();
        self::assertNotFalse($wpdb->insert($wpdb->posts, ['ID' => $id, 'post_title' => 'G' . $id, 'post_name' => 'g-' . $id, 'post_type' => 'peepso-group', 'post_status' => 'publish', 'post_author' => $owner]), $wpdb->last_error);
        foreach ($meta + ['peepso_group_privacy' => '1'] as $key => $value) {
            self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $id, 'meta_key' => $key, 'meta_value' => $value]), $wpdb->last_error);
        }
    }

    private static function member(int $group, int $user, string $role = 'member'): void
    {
        $wpdb = self::db();
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_group_members', ['gm_user_id' => $user, 'gm_group_id' => $group, 'gm_user_status' => $role]), $wpdb->last_error);
    }

    /** @return array<string, mixed> */
    private static function appoint(int $group, int $user = self::MEMBER): array
    {
        return (new Service())->appoint($group, $user, new \WP_REST_Request(), self::ADMIN);
    }

    /** @return array{int, array<int, string>} the owner field, and every row */
    private static function books(int $group): array
    {
        $wpdb = self::db();
        $rows = [];
        foreach ((array) $wpdb->get_results("SELECT gm_user_id, gm_user_status FROM {$wpdb->prefix}peepso_group_members WHERE gm_group_id = {$group} ORDER BY gm_user_id") as $row) {
            $rows[(int) $row->gm_user_id] = (string) $row->gm_user_status;
        }
        return [(int) $wpdb->get_var("SELECT post_author FROM {$wpdb->posts} WHERE ID = {$group}"), $rows];
    }

    /** @return list<string> */
    private static function ledger(): array
    {
        return array_map(
            static fn (object $r): string => "{$r->user_id}:{$r->group_id}:{$r->event}:" . ($r->counterparty_user_id ?? 'nobody'),
            (array) self::db()->get_results('SELECT * FROM ' . TableRegistry::communityOwnershipLog() . ' ORDER BY id')
        );
    }

    /** @return list<int> */
    private static function listed(): array
    {
        return array_column((new Service())->withoutOwner(0, 50)['items'], 'id');
    }

    /** ⭐ From the list to an owner, and the 30-day wait that starts with it. */
    public function testACommunityGetsAnOwnerAndTheMembersWaitStarts(): void
    {
        self::assertSame([self::GROUP, self::SECRET, self::HALL], self::listed());

        $result = self::appoint(self::GROUP);

        self::assertSame([self::GROUP, self::MEMBER, false], [$result['group_id'], $result['owner']['user_id'], $result['audit_degraded']]);
        self::assertSame([self::MEMBER, [self::MEMBER => 'member_owner', self::OTHER => 'member_manager']], self::books(self::GROUP));
        self::assertSame([self::MEMBER . ':' . self::GROUP . ':receive:nobody'], self::ledger());
        self::assertSame([['admin_community_owner_appointed', self::GROUP, [self::GONE]]], $GLOBALS['__owner_audits']);
        self::assertSame([self::SECRET, self::HALL], self::listed());

        // The same call again starts nothing again; a second community has to wait.
        self::assertArrayNotHasKey('error', self::appoint(self::GROUP));
        self::assertCount(1, self::ledger());
        self::assertSame('receiver_ineligible', self::appoint(self::SECRET)['data']['reason']);
        self::assertSame([0, [self::MEMBER => 'member', self::OTHER => 'member_manager']], self::books(self::SECRET));
    }

    /** ⭐ The limit is the real count of communities the member owns. */
    public function testTheLimitCounts(): void
    {
        $cap = Plugin::instance()->rankScoringConfig()->communityCaps['apprentice'];
        for ($i = 0; $i < $cap; $i++) {
            self::group(self::OWNED + $i, self::MEMBER);
            self::member(self::OWNED + $i, self::MEMBER, 'member_owner');
        }
        $before = self::books(self::GROUP);

        self::assertSame('receiver_ineligible', self::appoint(self::GROUP)['data']['reason']);

        self::assertSame($before, self::books(self::GROUP));
        self::assertSame([[], []], [self::ledger(), $GLOBALS['__owner_audits']]);
    }

    /**
     * ⭐ The first call stops at the owner field. The member then holds the
     * owner row, which fills their limit, and must still be able to finish.
     */
    public function testAnAppointmentThatStopsHalfwayIsFinishedAtTheLimit(): void
    {
        $cap = Plugin::instance()->rankScoringConfig()->communityCaps['apprentice'];
        for ($i = 1; $i < $cap; $i++) {
            self::group(self::OWNED + $i, self::MEMBER);
            self::member(self::OWNED + $i, self::MEMBER, 'member_owner');
        }
        self::db()->failQueriesMatching = '/^UPDATE \S*posts SET post_author/';

        self::assertSame(['bcc_unavailable', 'unconfirmed'], [($r = self::appoint(self::GROUP))['error'], $r['data']['reason']]);
        self::assertGreaterThan(0, self::db()->injectedFailures);
        self::db()->clearFaultInjection();

        self::assertSame([['admin_community_owner_unconfirmed', self::GROUP, [self::GONE]]], $GLOBALS['__owner_audits'], 'the row that went is on record');
        self::assertSame([], self::ledger());
        $item = (new Service())->withoutOwner(0, 1)['items'][0];
        self::assertSame([self::GROUP, self::MEMBER], [$item['id'], $item['unfinished_for']['user_id']]);
        self::assertSame('cap_reached', Plugin::instance()->capabilityResolver()->can(self::MEMBER, 'receive_community')->reason);
        self::assertSame('other_member_started', self::appoint(self::GROUP, self::OTHER)['data']['reason']);

        self::assertArrayNotHasKey('error', self::appoint(self::GROUP));
        self::assertSame(self::MEMBER, self::books(self::GROUP)[0]);
        self::assertCount(1, self::ledger());
    }

    /** ⭐ Owner ruling 2026-12-22. */
    public function testASecretCommunityIsVisibleHereOnlyWithoutAnOwner(): void
    {
        $item = (new Service())->withoutOwner(self::GROUP, 1)['items'][0];
        self::assertSame([self::SECRET, 'secret', true], [$item['id'], $item['privacy'], $item['can_appoint']['allowed']]);

        self::assertArrayNotHasKey('error', self::appoint(self::SECRET));

        self::assertNotContains(self::SECRET, self::listed());
        foreach ([self::MEMBER, self::OTHER, self::GONE] as $user) {
            self::assertSame(self::NOT_FOUND, self::appoint(self::SECRET, $user));
            self::assertSame(self::NOT_FOUND, self::appoint(self::SECRET + 500, $user));
        }
    }

    public function testAHallTakesAnAdministratorAndLeavesTheLimitAlone(): void
    {
        self::assertSame('not_administrator', self::appoint(self::HALL)['data']['reason']);
        self::assertArrayNotHasKey('error', self::appoint(self::HALL, self::ADMIN));
        self::assertSame([self::ADMIN, 'member_owner'], [self::books(self::HALL)[0], self::books(self::HALL)[1][self::ADMIN]]);
        self::assertSame([], self::ledger());
        self::assertTrue(Plugin::instance()->capabilityResolver()->can(self::ADMIN, 'receive_community')->isAllowed());
    }

    /** ⭐ A transfer of the community, or to the member, holds these locks in its own request. */
    public function testAnotherRequestsLockMakesItRetryable(): void
    {
        $other = mysqli_connect(
            getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1',
            getenv('BCC_TEST_DB_USER') ?: 'root',
            getenv('BCC_TEST_DB_PASS') !== false ? (string) getenv('BCC_TEST_DB_PASS') : 'root',
            '',
            (int) (getenv('BCC_TEST_DB_PORT') ?: 10005)
        );
        self::assertNotFalse($other);
        foreach (['bcc_community_custody_group_' . self::GROUP, 'bcc_community_custody_' . self::MEMBER] as $key) {
            self::assertSame('1', (string) $other->query("SELECT GET_LOCK('{$key}', 0)")->fetch_row()[0]);
            self::assertSame('busy', self::appoint(self::GROUP)['data']['reason'], $key);
            self::assertSame('1', (string) $other->query("SELECT RELEASE_LOCK('{$key}')")->fetch_row()[0]);
        }
        self::assertSame(self::GONE, self::books(self::GROUP)[0]);
        self::assertArrayNotHasKey('error', self::appoint(self::GROUP), 'and none of them stayed behind');
        self::assertSame('1', (string) $other->query("SELECT GET_LOCK('bcc_group_owner_" . self::GROUP . "', 0)")->fetch_row()[0]);
        $other->close();
    }
}
