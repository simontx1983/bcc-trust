<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\DB\AdvisoryLock;
use BCC\Trust\Core\Services\AccountRecoveryService;
use BCC\Trust\Core\Services\PendingEmailService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * An address goes to one account only, also when two requests give it away at
 * the same moment. wp_users has no unique key on user_email, so looking and
 * writing happen under one database lock per address.
 *
 * Over the real wp_users, wp_usermeta and GET_LOCK, with a second connection
 * for the other request. WordPress's user functions are small stand-ins that
 * read and write those tables.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class OneAddressOneAccountIntegrationTest extends TestCase
{
    private const ONE   = 7301;
    private const TWO   = 7302;
    private const TYPED = 'alice@example.test';

    private \mysqli $peer;

    /** What the other request does at each step of this one: 'look' | 'write' => callable. @var array<string, callable> */
    public static array $meanwhile = [];

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/one-address-one-account-stubs.php';
        self::$meanwhile = [];

        mysqli_report(MYSQLI_REPORT_OFF);
        $this->peer = new \mysqli(
            getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1',
            getenv('BCC_TEST_DB_USER') ?: 'root',
            getenv('BCC_TEST_DB_PASS') ?: 'root',
            getenv('BCC_TEST_DB_NAME') ?: 'bcc_test',
            (int) (getenv('BCC_TEST_DB_PORT') ?: 10005)
        );
        self::assertSame(0, $this->peer->connect_errno, 'the second connection must succeed');

        $this->clean();
        foreach ([self::ONE, self::TWO] as $id) {
            $GLOBALS['wpdb']->insert('wp_users', ['ID' => $id, 'user_login' => 'u' . $id, 'user_email' => "signup-{$id}@noreply.bcc.local"]);
            update_user_meta($id, PendingEmailService::META_PENDING_SIGNUP_EMAIL, self::TYPED);
        }
    }

    protected function tearDown(): void
    {
        $this->clean();
        $this->peer->close();
        parent::tearDown();
    }

    private function clean(): void
    {
        global $wpdb;
        $wpdb->query("DELETE FROM wp_users WHERE ID IN (7301, 7302) OR user_email = '" . self::TYPED . "'");
        $wpdb->query('DELETE FROM wp_usermeta WHERE user_id IN (7301, 7302)');
    }

    private static function lockName(): string
    {
        return AdvisoryLock::nameOnServer('bcc_address_' . substr(hash('sha256', self::TYPED), 0, 32));
    }

    /** GET_LOCK on the second connection. */
    private function peerTakes(int $wait): int
    {
        return (int) $this->peer->query("SELECT GET_LOCK('" . self::lockName() . "', {$wait})")->fetch_row()[0];
    }

    /** @return list<int> */
    private static function owners(): array
    {
        return array_map('intval', $GLOBALS['wpdb']->get_col("SELECT ID FROM wp_users WHERE user_email = '" . self::TYPED . "' ORDER BY ID"));
    }

    public function testTheOtherRequestCanNeitherLookNorWriteBetweenLookAndWrite(): void
    {
        $got = [];
        self::$meanwhile = [
            'look'  => function () use (&$got): void { $got['look'] = $this->peerTakes(0); },
            'write' => function () use (&$got): void { $got['write'] = $this->peerTakes(0); },
        ];

        self::assertSame(PendingEmailService::SIGNUP_EMAIL_APPLIED, PendingEmailService::applyPendingSignupEmail(self::ONE));

        self::assertSame(['look' => 0, 'write' => 0], $got);
        self::assertSame(1, $this->peerTakes(0), 'given back afterwards');
        self::assertSame([self::ONE], self::owners());
    }

    /** The other request asks while this one is writing, and gets its turn only when the address is taken. */
    public function testARequestThatWaitedFindsTheAddressTaken(): void
    {
        self::$meanwhile = ['write' => function (): void {
            $this->peer->query("SELECT GET_LOCK('" . self::lockName() . "', 5)", MYSQLI_ASYNC);
        }];

        self::assertSame(PendingEmailService::SIGNUP_EMAIL_APPLIED, PendingEmailService::applyPendingSignupEmail(self::ONE));

        self::assertSame(1, (int) $this->peer->reap_async_query()->fetch_row()[0], 'now it is the turn of the other one');
        $seen = $this->peer->query("SELECT ID FROM wp_users WHERE user_email = '" . self::TYPED . "'")->fetch_row();
        self::assertSame(self::ONE, (int) $seen[0]);
        $this->peer->query("SELECT RELEASE_LOCK('" . self::lockName() . "')");

        self::$meanwhile = [];
        self::assertSame(PendingEmailService::SIGNUP_EMAIL_CONFLICT, PendingEmailService::applyPendingSignupEmail(self::TWO));
        self::assertSame([self::ONE], self::owners());
        self::assertSame('', get_user_meta(self::TWO, PendingEmailService::META_PENDING_SIGNUP_EMAIL, true));
    }

    public function testANewAccountAndAWaitingOneNeverBothGetTheAddress(): void
    {
        self::$meanwhile = ['write' => function () use (&$got): void { $got = $this->peerTakes(0); }];

        $id = AccountRecoveryService::createAccount(['user_login' => 'alice', 'user_email' => self::TYPED, 'user_pass' => 'x'], true);

        self::assertIsInt($id);
        self::assertSame(0, $got, 'held while the account is made');
        self::assertSame(PendingEmailService::SIGNUP_EMAIL_CONFLICT, PendingEmailService::applyPendingSignupEmail(self::ONE));
        self::assertSame([$id], self::owners());
    }

    public function testAnAddressThatStaysBusyChangesNothingAndCanBeTriedAgain(): void
    {
        self::assertSame(1, $this->peerTakes(0));

        self::assertSame(PendingEmailService::SIGNUP_EMAIL_FAILED, PendingEmailService::applyPendingSignupEmail(self::ONE));
        self::assertSame([], self::owners());

        $this->peer->query("SELECT RELEASE_LOCK('" . self::lockName() . "')");
        self::assertSame(PendingEmailService::SIGNUP_EMAIL_APPLIED, PendingEmailService::applyPendingSignupEmail(self::ONE));
        self::assertSame([self::ONE], self::owners());
    }
}
