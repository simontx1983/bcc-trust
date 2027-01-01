<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Application\TrustReadService;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Security\SuspendedWriteGate;
use BCC\Trust\Core\Support\SendOnce;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoUsersTableFixture.php';

/**
 * SendOnce with the database's real lock, held by a second connection, and
 * with the real gate in front of it.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(SendOnce::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SendOnceIntegrationTest extends TestCase
{
    use PeepSoUsersTableFixture;

    private const MEMBER = 939701;
    private const PRESS  = '0123456789abcdef0123456789abcdef';

    private int $ran = 0;

    protected function setUp(): void
    {
        require_once __DIR__ . '/send-once-integration-stubs.php';
        require_once __DIR__ . '/member-ban-integration-stubs.php';
        $GLOBALS['bcc_itest_admins']        = [];
        $GLOBALS['bcc_itest_user']          = self::MEMBER;
        $GLOBALS['__bcc_test_object_cache'] = [];
        $GLOBALS['__bcc_test_ext_object_cache'] = true;
        $this->ensurePeepSoUsersTable();
        $this->purge();
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_users', ['usr_id' => self::MEMBER, 'usr_role' => 'member']), $wpdb->last_error);
        self::assertNotFalse($wpdb->insert(TableRegistry::userInfo(), [
            'user_id' => self::MEMBER, 'user_login' => 'once', 'user_email' => 'once@example.test', 'display_name' => 'O', 'is_suspended' => 0,
        ]), $wpdb->last_error);
        (new \ReflectionProperty(\BCC\Core\ServiceLocator::class, 'cache'))
            ->setValue(null, ['bcc.resolve.trust_read_service' => new TrustReadService(new VoteRepository())]);
    }

    protected function tearDown(): void
    {
        $this->purge();
        $this->dropPeepSoUsersTable();
    }

    private function purge(): void
    {
        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->prefix}peepso_users WHERE usr_id = " . self::MEMBER);
        $wpdb->query('DELETE FROM ' . TableRegistry::userInfo() . ' WHERE user_id = ' . self::MEMBER);
    }

    /** One request in WordPress's order: the gate, then the filter, then the route. */
    private function send(): \WP_REST_Response
    {
        $request = new \WP_REST_Request('POST', '/bcc/v1/posts', ['content' => 'Hello', 'send_id' => self::PRESS]);
        $refused = SuspendedWriteGate::filter(null, null, $request);
        if ($refused !== null) {
            return $refused;
        }
        $callback = function (): \WP_REST_Response {
            return $GLOBALS['bcc_itest_user'] > 0
                ? new \WP_REST_Response(['id' => ++$this->ran], 200)
                : new \WP_REST_Response(['error' => 'bcc_unauthorized'], 401); // as every one of the routes does
        };
        return SendOnce::filter(null, $request, '/bcc/v1/posts', ['callback' => $callback]) ?? $callback();
    }

    private function peer(): \mysqli
    {
        mysqli_report(MYSQLI_REPORT_OFF);
        $peer = new \mysqli(
            getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1',
            getenv('BCC_TEST_DB_USER') ?: 'root',
            getenv('BCC_TEST_DB_PASS') ?: 'root',
            getenv('BCC_TEST_DB_NAME') ?: 'bcc_test',
            (int) (getenv('BCC_TEST_DB_PORT') ?: 10005)
        );
        self::assertSame(0, $peer->connect_errno);
        return $peer;
    }

    private static function lock(): string
    {
        $key = (new \ReflectionMethod(SendOnce::class, 'key'))->invoke(null, self::MEMBER, self::PRESS, new \WP_REST_Request('POST', '/bcc/v1/posts', ['content' => 'Hello', 'send_id' => self::PRESS]));
        return 'bcc_send:' . substr((string) $key, 0, 40);
    }

    /** The first request runs on another connection and ends after a second. */
    public function testARepeatWaitsForTheRequestThatHoldsTheLock(): void
    {
        $peer = $this->peer();
        $peer->query("SELECT GET_LOCK('" . self::lock() . "', 0)");
        $peer->query('SELECT SLEEP(1), RELEASE_LOCK(\'' . self::lock() . '\')', MYSQLI_ASYNC);

        $start = microtime(true);
        self::assertSame(200, $this->send()->get_status());
        $waited = microtime(true) - $start;
        self::assertSame(1, $this->ran);
        self::assertGreaterThan(0.7, $waited);
        self::assertLessThan(4.0, $waited);
    }

    public function testALockThatIsNotFreeInTimeStoresNothing(): void
    {
        $peer = $this->peer();
        $peer->query("SELECT GET_LOCK('" . self::lock() . "', 0)");
        self::assertSame(503, $this->send()->get_status());
        self::assertSame(0, $this->ran);

        $peer->close(); // the connection of a request that died
        self::assertSame(200, $this->send()->get_status());
        self::assertSame(200, $this->send()->get_status());
        self::assertSame(1, $this->ran);
        $free = $this->peer()->query("SELECT IS_FREE_LOCK('" . self::lock() . "')");
        self::assertInstanceOf(\mysqli_result::class, $free);
        self::assertSame('1', (string) $free->fetch_row()[0], 'the lock is given back');
    }

    public function testAMemberWhoMayNoLongerWriteGetsNoKeptAnswer(): void
    {
        global $wpdb;
        self::assertSame(['id' => 1], $this->send()->get_data());
        self::assertSame(['id' => 1], $this->send()->get_data(), 'the answer is kept');

        $wpdb->update(TableRegistry::userInfo(), ['is_suspended' => 1], ['user_id' => self::MEMBER]);
        $GLOBALS['bcc_itest_cache_new_request']();
        self::assertSame(403, $this->send()->get_status(), 'suspended');

        $wpdb->update(TableRegistry::userInfo(), ['is_suspended' => 0], ['user_id' => self::MEMBER]);
        $wpdb->update($wpdb->prefix . 'peepso_users', ['usr_role' => 'ban'], ['usr_id' => self::MEMBER]);
        $GLOBALS['bcc_itest_cache_new_request']();
        self::assertSame(403, $this->send()->get_status(), 'banned');

        $wpdb->update($wpdb->prefix . 'peepso_users', ['usr_role' => 'member'], ['usr_id' => self::MEMBER]);
        $GLOBALS['bcc_itest_cache_new_request']();
        $GLOBALS['bcc_itest_user'] = 0;
        self::assertSame(401, $this->send()->get_status(), 'signed out');

        $GLOBALS['bcc_itest_user'] = self::MEMBER;
        self::assertSame(['id' => 1], $this->send()->get_data(), 'a refusal in between does not drop the first answer');
        self::assertSame(1, $this->ran);
    }

    /** The gate in front covers all of them, not just the one tried above. */
    public function testTheGateCoversEveryRouteOnTheList(): void
    {
        foreach (SendOnce::ROUTES as $route) {
            $path = (string) preg_replace('/\(\?P<\w+>[^)]+\)/', '12', $route);
            self::assertSame(SuspendedWriteGate::GATE, SuspendedWriteGate::classify('POST', $path), $path);
        }
    }
}
