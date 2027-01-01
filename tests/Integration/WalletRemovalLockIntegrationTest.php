<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\SignalRepository;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use BCC\Trust\Onchain\Services\WalletLinkWriteService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Removing a wallet, on a real server with TWO connections: an account
 * without a usable recovery email always keeps one wallet that can sign in.
 *
 * GET_LOCK lets the SAME connection in twice, so the overlapping removal
 * runs through a second connection. A test on one connection would pass
 * without any lock.
 *
 * The answers of the REST route are in
 * tests/Unit/WalletRemovalKeepsAWayInTest.php.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(WalletLinkWriteService::class)]
#[CoversClass(WalletRepository::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WalletRemovalLockIntegrationTest extends TestCase
{
    private const MEMBER   = 971301;
    private const STRANGER = 971302;

    private MysqliWpdb $first;
    private MysqliWpdb $second;
    private \mysqli $otherConnection;
    private int $activeChain;
    private int $inactiveChain;

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__) . '/Stubs/profile-groups-integration-stubs.php';

        $name = getenv('BCC_TEST_DB_NAME') ?: 'bcc_test';
        if (!defined('DB_NAME')) {
            define('DB_NAME', $name);
        }
        $this->otherConnection = new \mysqli(
            getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1',
            getenv('BCC_TEST_DB_USER') ?: 'root',
            getenv('BCC_TEST_DB_PASS') ?: 'root',
            $name,
            (int) (getenv('BCC_TEST_DB_PORT') ?: 10005)
        );
        $this->first  = $GLOBALS['wpdb'];
        $this->second = new MysqliWpdb($this->otherConnection, $this->first->prefix);

        // An email address still waiting for its code: not a way back in.
        $GLOBALS['__bcc_pg'] = [
            'viewer' => self::MEMBER,
            'users'  => [self::MEMBER => ['login' => 'walletonly', 'handle' => 'walletonly', 'name' => 'Wallet Only']],
        ];
        $this->first->delete('wp_usermeta', ['user_id' => self::MEMBER]);
        self::assertNotFalse($this->first->insert('wp_usermeta', [
            'user_id'    => self::MEMBER,
            'meta_key'   => AuthSupport::META_EMAIL_VERIFIED,
            'meta_value' => '0',
        ]), 'fixture: email mark ' . $this->first->last_error);

        // The removal reads the wallet's points rows first.
        if ($this->first->get_var($this->first->prepare('SHOW TABLES LIKE %s', SignalRepository::table())) !== SignalRepository::table()) {
            SignalRepository::install_own_table();
        }
        $this->first->query('TRUNCATE TABLE `' . WalletRepository::table() . '`');
        $this->activeChain   = $this->chain('removal-test-on', 1);
        $this->inactiveChain = $this->chain('removal-test-off', 0);
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb'] = $this->first;
        $this->first->clearFaultInjection();
        $this->first->delete('wp_usermeta', ['user_id' => self::MEMBER]);
        $this->first->query("DELETE FROM `" . ChainRepository::table() . "` WHERE slug LIKE 'removal-test-%'");
        $this->otherConnection->query('SELECT RELEASE_ALL_LOCKS()');
        $this->otherConnection->close();
        parent::tearDown();
    }

    private function chain(string $slug, int $active): int
    {
        $ok = $this->first->insert(ChainRepository::table(), [
            'slug'       => $slug,
            'name'       => $slug,
            'chain_type' => 'cosmos',
            'is_active'  => $active,
        ]);
        self::assertNotFalse($ok, 'fixture: chain ' . $this->first->last_error);

        return $this->first->insert_id;
    }

    private function wallet(int $chainId, ?string $verifiedAt = '2026-11-01 00:00:00', int $userId = self::MEMBER): int
    {
        $row = [
            'user_id'        => $userId,
            'post_id'        => 0,
            'wallet_address' => 'cosmos1removal' . uniqid(),
            'chain_id'       => $chainId,
            'wallet_type'    => 'user',
        ];
        if ($verifiedAt !== null) {
            $row['verified_at'] = $verifiedAt;
        }
        self::assertNotFalse($this->first->insert(WalletRepository::table(), $row), 'fixture: wallet ' . $this->first->last_error);

        return $this->first->insert_id;
    }

    private static function remove(int $id): string
    {
        return WalletLinkWriteService::removeOwnWallet(self::MEMBER, $id)['outcome'];
    }

    /** @return list<int> */
    private function left(): array
    {
        return array_map('intval', $this->first->get_col('SELECT id FROM `' . WalletRepository::table() . '` ORDER BY id'));
    }

    /** Run $during on the first connection's next call of $method, before it reaches the server. */
    private function before(string $method, \Closure $during): void
    {
        $GLOBALS['wpdb'] = new class ($this->first, $method, $during) {
            public function __construct(private MysqliWpdb $real, private string $method, private ?\Closure $during)
            {
            }

            public function __get(string $name): mixed
            {
                return $this->real->$name;
            }

            public function __set(string $name, mixed $value): void
            {
                $this->real->$name = $value;
            }

            public function __isset(string $name): bool
            {
                return isset($this->real->$name);
            }

            /** @param array<int, mixed> $args */
            public function __call(string $name, array $args): mixed
            {
                if ($name === $this->method && $this->during !== null) {
                    $during       = $this->during;
                    $this->during = null;
                    $during();
                }

                return $this->real->$name(...$args);
            }
        };
    }

    // ── two removals at the same moment ─────────────────────────────────

    public function testASecondRemovalDuringTheFirstOneLeavesOneWallet(): void
    {
        $a = $this->wallet($this->activeChain);
        $b = $this->wallet($this->activeChain);

        // The first removal has made its check and is about to delete.
        $second = null;
        $this->before('delete', function () use ($b, &$second): void {
            $mine            = $GLOBALS['wpdb'];
            $GLOBALS['wpdb'] = $this->second;
            $second          = self::remove($b);
            $GLOBALS['wpdb'] = $mine;
        });

        self::assertSame(WalletLinkWriteService::REMOVED, self::remove($a));
        self::assertSame(WalletLinkWriteService::UNAVAILABLE, $second, 'the second removal ran, and could not get in');
        self::assertSame([$b], $this->left());

        // Trying again, still on the other connection, gets the real answer.
        $GLOBALS['wpdb'] = $this->second;
        self::assertSame(WalletLinkWriteService::LAST_WAY_IN, self::remove($b));
        self::assertSame([$b], $this->left());
    }

    /** The lock already covers the first read, not only the delete. */
    public function testTheWalletIsReadUnderTheLock(): void
    {
        $a = $this->wallet($this->activeChain);
        $this->wallet($this->activeChain);

        $free = null;
        $this->before('query', function () use (&$free): void {
            $free = $this->otherConnectionGetsTheLock();
        });

        self::assertSame(WalletLinkWriteService::REMOVED, self::remove($a));
        self::assertSame(0, $free, 'nobody else can start a removal for this member');
        self::assertSame(1, $this->otherConnectionGetsTheLock(), 'afterwards the lock is free again');
    }

    private function otherConnectionGetsTheLock(): int
    {
        $lock = WalletLinkWriteService::removalLockName(self::MEMBER);

        return (int) $this->second->get_var($this->second->prepare('SELECT GET_LOCK(%s, 0)', $lock));
    }

    // ── which wallets count as a way back in ────────────────────────────

    public function testAWalletOnASwitchedOffChainDoesNotCount(): void
    {
        $working = $this->wallet($this->activeChain);
        $off     = $this->wallet($this->inactiveChain);

        self::assertSame(0, WalletRepository::countOtherSignInWallets(self::MEMBER, $working));
        self::assertSame(WalletLinkWriteService::LAST_WAY_IN, self::remove($working), 'the working one stays');
        self::assertSame(WalletLinkWriteService::REMOVED, self::remove($off), 'the other one can go');
        self::assertSame([$working], $this->left());
    }

    public function testAnUnverifiedWalletAndAnotherMembersWalletDoNotCount(): void
    {
        $mine = $this->wallet($this->activeChain);
        $this->wallet($this->activeChain, null);
        $theirs = $this->wallet($this->activeChain, '2026-11-01 00:00:00', self::STRANGER);

        self::assertSame(0, WalletRepository::countOtherSignInWallets(self::MEMBER, $mine));
        self::assertSame(WalletLinkWriteService::LAST_WAY_IN, self::remove($mine));
        self::assertSame(WalletLinkWriteService::NOT_FOUND, self::remove($theirs));
    }

    // ── what can't be read or written refuses ───────────────────────────

    public function testAFailedCountRefusesTheRemoval(): void
    {
        $a = $this->wallet($this->activeChain);
        $b = $this->wallet($this->activeChain);
        $this->first->failQueriesMatching = '/COUNT\(\*\).+is_active = 1/s';

        self::assertSame(WalletLinkWriteService::UNAVAILABLE, self::remove($a));
        self::assertSame(1, $this->first->injectedFailures, 'the count did fail');
        self::assertSame([$a, $b], $this->left());
    }

    /** An unreadable wallet is not an absent one, and an unreadable email mark is not a proven address. */
    public function testAnUnreadableWalletOrEmailMarkRefusesTheRemoval(): void
    {
        $a = $this->wallet($this->activeChain);
        $b = $this->wallet($this->activeChain);

        foreach (['/WHERE w\.id = /', '/FROM\s+`?wp_usermeta/'] as $read) {
            $this->first->failQueriesMatching = $read;
            self::assertSame(WalletLinkWriteService::UNAVAILABLE, self::remove($a), $read);
            self::assertSame(1, $this->first->injectedFailures, $read . ' did fail');
            $this->first->clearFaultInjection();
        }
        self::assertSame([$a, $b], $this->left());
        self::assertNull(WalletRepository::getByIdOrThrow($b + 1000), 'an absent wallet is null');
        self::assertSame($a, (int) WalletRepository::getByIdOrThrow($a)?->id);
    }

    /** Before the delete there is a job that finishes the clean-up, or there is no delete. */
    public function testUnreadablePointsRefuseTheRemoval(): void
    {
        $a = $this->wallet($this->activeChain);
        $b = $this->wallet($this->activeChain);
        $this->first->failQueriesMatching = '/FROM ' . SignalRepository::table() . '/';

        self::assertSame(WalletLinkWriteService::UNAVAILABLE, self::remove($a));
        self::assertSame(1, $this->first->injectedFailures, 'the read did fail');
        self::assertSame([], $GLOBALS['bcc_scheduled'], 'and no job was stored');
        self::assertSame([$a, $b], $this->left());

        $this->first->clearFaultInjection();
        self::assertSame(WalletLinkWriteService::REMOVED, self::remove($a));
        self::assertSame([self::MEMBER, $a, [], 0, $this->activeChain], $GLOBALS['bcc_scheduled'][0]['args'] ?? null);
    }

    public function testAFailedDeleteIsReportedAsNotRemoved(): void
    {
        $a = $this->wallet($this->activeChain);
        $b = $this->wallet($this->activeChain);
        $this->first->failQueriesMatching = '/^\s*DELETE\s+FROM\s+\S*bcc_wallet_links/i';

        self::assertSame(WalletLinkWriteService::UNAVAILABLE, self::remove($a));
        self::assertSame(1, $this->first->injectedFailures, 'the delete did fail');
        $this->first->clearFaultInjection();
        self::assertSame([$a, $b], $this->left());
    }
}
