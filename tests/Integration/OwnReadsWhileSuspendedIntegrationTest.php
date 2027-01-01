<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Permissions\Permissions;
use BCC\Trust\Core\Application\TrustReadService;
use BCC\Trust\Core\Controllers\GitHubController;
use BCC\Trust\Core\Controllers\XController;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\REST\MyAccountActivityEndpoint;
use BCC\Trust\Core\Security\SuspendedWriteGate;
use BCC\Trust\Onchain\Controllers\WalletController;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoUsersTableFixture.php';
require_once __DIR__ . '/UserVerificationsTableFixture.php';

/**
 * What a suspended member may read about their own account: their wallets,
 * whether X and GitHub are connected, and the account's security activity.
 * Everything beside these reads stays refused, starting a connection too.
 *
 * On real rows, the real registered routes and the real suspension answer:
 * TrustReadService → bcc-core Permissions → SuspendedWriteGate and the
 * routes' own checks.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(WalletController::class)]
#[CoversClass(XController::class)]
#[CoversClass(GitHubController::class)]
#[CoversClass(MyAccountActivityEndpoint::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class OwnReadsWhileSuspendedIntegrationTest extends TestCase
{
    use PeepSoUsersTableFixture;
    use UserVerificationsTableFixture;

    private const MEMBER = 938501;
    private const OTHER  = 938502;

    private const WALLETS  = ['GET', '/bcc/v1/wallets'];
    private const X        = ['GET', '/bcc-trust/v1/x/status'];
    private const GITHUB   = ['GET', '/bcc-trust/v1/github/status'];
    private const ACTIVITY = ['GET', '/bcc/v1/me/account-activity'];

    private MysqliWpdb $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $GLOBALS['wpdb'];
        if (!function_exists('get_current_user_id')) {
            eval('function get_current_user_id(): int { return (int) ($GLOBALS["__bcc_viewer"] ?? 0); }
                  function is_user_logged_in(): bool { return get_current_user_id() > 0; }
                  function __return_true(): bool { return true; }
                  function rest_url(string $path = ""): string { return "https://cms.example.test/wp-json/" . $path; }');
        }
        // The real class first: the stand-ins below only fill what is missing.
        self::assertTrue(method_exists(Permissions::class, 'restCallback'), 'the real bcc-core Permissions');
        require_once dirname(__DIR__) . '/Stubs/account-prehijack-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/admin-route-capture-stubs.php';
        require_once __DIR__ . '/member-ban-integration-stubs.php';
        $GLOBALS['__bcc_ph']         = ['users' => [], 'meta' => [], 'transients' => [], 'mail' => [], 'actions' => [], 'options' => []];
        $GLOBALS['bcc_itest_admins'] = [];

        $this->ensurePeepSoUsersTable();
        $this->ensureUserVerificationsTable();
        $this->purge();
        foreach ([self::MEMBER, self::OTHER] as $id) {
            $this->insert($this->db->prefix . 'peepso_users', ['usr_id' => $id, 'usr_role' => 'member']);
            $this->insert(TableRegistry::userInfo(), [
                'user_id' => $id, 'user_login' => 'reads' . $id, 'user_email' => "reads{$id}@example.test",
                'display_name' => 'R', 'is_suspended' => 0,
            ]);
            $this->insert(WalletRepository::table(), [
                'user_id' => $id, 'post_id' => 0, 'wallet_address' => 'cosmos1reads' . $id, 'chain_id' => 1,
                'wallet_type' => 'user', 'verified_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $this->seedVerification($id, 'x');
            $this->seedVerification($id, 'github');
            $this->insert(TableRegistry::activity(), ['user_id' => $id, 'action' => 'wallet_linked', 'target_type' => 'user', 'target_id' => $id]);
        }

        (new \ReflectionProperty(\BCC\Core\ServiceLocator::class, 'cache'))
            ->setValue(null, ['bcc.resolve.trust_read_service' => new TrustReadService(new VoteRepository())]);

        $GLOBALS['__bcc_arc'] = [];
        WalletController::register_rest_routes();
        XController::register_routes();
        GitHubController::register_routes();
        MyAccountActivityEndpoint::register();
        $this->state('member');
    }

    protected function tearDown(): void
    {
        $this->purge();
        $this->removeUserVerifications(self::MEMBER, self::OTHER);
        $this->dropPeepSoUsersTable();
        parent::tearDown();
    }

    private function purge(): void
    {
        $ids = self::MEMBER . ', ' . self::OTHER;
        foreach ([
            $this->db->prefix . 'peepso_users' => 'usr_id',
            TableRegistry::userInfo()          => 'user_id',
            TableRegistry::userVerifications() => 'user_id',
            TableRegistry::activity()          => 'user_id',
            WalletRepository::table()          => 'user_id',
            $this->db->usermeta                => 'user_id',
        ] as $table => $column) {
            self::assertNotFalse($this->db->query("DELETE FROM `{$table}` WHERE {$column} IN ({$ids})"), $this->db->last_error);
        }
    }

    /** @param array<string, mixed> $row */
    private function insert(string $table, array $row): void
    {
        self::assertNotFalse($this->db->insert($table, $row), "fixture {$table}: {$this->db->last_error}");
    }

    /** 'member' (in good standing), 'suspended', or 'banned' in PeepSo. */
    private function state(string $state): void
    {
        $this->db->update(TableRegistry::userInfo(), ['is_suspended' => $state === 'suspended' ? 1 : 0], ['user_id' => self::MEMBER]);
        $this->db->update($this->db->prefix . 'peepso_users', ['usr_role' => $state === 'banned' ? 'ban' : 'member'], ['usr_id' => self::MEMBER]);
        $GLOBALS['__bcc_test_object_cache'] = [];
        self::assertSame($state !== 'member', Permissions::suspensionState(self::MEMBER, false), 'control: ' . $state);
    }

    /**
     * One request, in WordPress's order: the write gate, the route's own
     * permission check, the handler.
     *
     * @param array<string, mixed> $query what the caller adds to the request
     * @return array{int, mixed} status, body
     */
    private function answer(string $method, string $path, int $viewer = self::MEMBER, array $query = []): array
    {
        $GLOBALS['__bcc_viewer'] = $viewer;
        $refusal = SuspendedWriteGate::decide($method, $path, $viewer);
        if ($refusal !== null) {
            return [$refusal->get_status(), $refusal->get_data()];
        }
        foreach ($GLOBALS['__bcc_arc'] as [$namespace, $route, $args]) {
            if ($args['methods'] !== $method || preg_match('@^/' . $namespace . $route . '$@i', $path, $match) !== 1) {
                continue;
            }
            $request = new \WP_REST_Request(array_filter($match, 'is_string', ARRAY_FILTER_USE_KEY) + $query);
            if (!$args['permission_callback']($request)) {
                return [$viewer > 0 ? 403 : 401, ['code' => 'rest_forbidden']];
            }
            $response = $args['callback']($request);
            self::assertInstanceOf(\WP_REST_Response::class, $response);

            return [$response->get_status(), $response->get_data()];
        }
        self::fail("no route {$method} {$path}");
    }

    /** @return iterable<string, array{array{string, string}, string}> the read, and what only this member's answer holds */
    public static function ownReads(): iterable
    {
        yield 'wallets'  => [self::WALLETS, 'cosmos1reads%d'];
        yield 'X'        => [self::X, '"x_%d"'];
        yield 'GitHub'   => [self::GITHUB, '"github_%d"'];
        yield 'activity' => [self::ACTIVITY, '"target_id":%d'];
    }

    /** @param array{string, string} $read */
    #[DataProvider('ownReads')]
    public function testASuspendedMemberReadsTheirOwnAccountAsBefore(array $read, string $mark): void
    {
        $before = $this->answer(...$read);
        self::assertSame(200, $before[0]);

        foreach (['suspended', 'banned'] as $state) {
            $this->state($state);
            $answer = $this->answer(...$read);

            self::assertSame($before, $answer, $state);
            $body = (string) json_encode($answer[1]);
            self::assertStringContainsString(sprintf($mark, self::MEMBER), $body);
            self::assertStringNotContainsString((string) self::OTHER, $body, "nobody else's rows");
            $asked = $this->answer($read[0], $read[1], self::MEMBER, ['user_id' => self::OTHER, 'member_id' => self::OTHER, 'id' => self::OTHER]);
            self::assertSame($before, $asked, 'the member is the one signed in, whatever the request says');
        }
    }

    /** @param array{string, string} $read */
    #[DataProvider('ownReads')]
    public function testSignedOutIsStill401(array $read): void
    {
        self::assertSame(401, $this->answer($read[0], $read[1], 0)[0]);
    }

    /** @return iterable<string, array{string}> */
    public static function connectionStarts(): iterable
    {
        yield 'X'      => ['/bcc-trust/v1/x/auth'];
        yield 'GitHub' => ['/bcc-trust/v1/github/auth'];
    }

    /** A GET by name, but it starts a connection. */
    #[DataProvider('connectionStarts')]
    public function testStartingAConnectionStaysClosed(string $path): void
    {
        foreach (['suspended', 'banned'] as $state) {
            $this->state($state);

            self::assertSame(403, $this->answer('GET', $path)[0], $state);
            self::assertSame('0', (string) $this->db->get_var("SELECT COUNT(*) FROM {$this->db->usermeta} WHERE user_id = " . self::MEMBER), 'nothing was started');
        }
    }

    public function testOnlyTheReadsAreOpenAndEachChangeKeepsItsOwnCheck(): void
    {
        $open = $closed = [];
        foreach (['suspended', 'banned', 'member'] as $state) {
            $this->state($state);
            $GLOBALS['__bcc_viewer'] = self::MEMBER;
            foreach ($GLOBALS['__bcc_arc'] as [$namespace, $route, $args]) {
                if ($args['permission_callback'] === '__return_true') {
                    continue; // public, or asks in its handler
                }
                $allowed = $args['permission_callback'](new \WP_REST_Request());
                $name    = "{$args['methods']} {$namespace}{$route}";
                if ($state === 'member') {
                    self::assertTrue($allowed, "control: {$name}");
                } elseif ($allowed) {
                    $open[$state][] = $name;
                } else {
                    $closed[$state][] = $name;
                }
            }
        }

        $reads = ['GET bcc/v1/wallets', 'GET bcc-trust/v1/x/status', 'GET bcc-trust/v1/github/status'];
        self::assertSame(['suspended' => $reads, 'banned' => $reads], $open);
        $changes = [
            'DELETE bcc/v1/wallets/(?P<id>\d+)',
            'GET bcc-trust/v1/x/auth',
            'POST bcc-trust/v1/x/complete',
            'POST bcc-trust/v1/x/disconnect',
            'POST bcc-trust/v1/x/verify-share',
            'GET bcc-trust/v1/github/auth',
            'POST bcc-trust/v1/github/complete',
            'POST bcc-trust/v1/github/disconnect',
            'POST bcc-trust/v1/github/refresh',
        ];
        self::assertSame(['suspended' => $changes, 'banned' => $changes], $closed);
    }

    #[TestWith(['suspended'])]
    #[TestWith(['banned'])]
    public function testRemovingAWalletAndDisconnectingAreRefusedAndChangeNothing(string $state): void
    {
        $this->state($state);
        $wallet = (int) $this->db->get_var('SELECT id FROM ' . WalletRepository::table() . ' WHERE user_id = ' . self::MEMBER);
        $before = [$this->answer(...self::WALLETS), $this->answer(...self::X), $this->answer(...self::GITHUB)];

        foreach ([['DELETE', '/bcc/v1/wallets/' . $wallet], ['POST', '/bcc-trust/v1/x/disconnect'], ['POST', '/bcc-trust/v1/github/disconnect']] as $change) {
            [$status, $body] = $this->answer(...$change);
            self::assertSame(403, $status, $change[1]);
            self::assertSame('account_suspended', $body['error']['data']['reason_code'] ?? null, $change[1]);
        }

        self::assertSame($before, [$this->answer(...self::WALLETS), $this->answer(...self::X), $this->answer(...self::GITHUB)]);
    }
}
