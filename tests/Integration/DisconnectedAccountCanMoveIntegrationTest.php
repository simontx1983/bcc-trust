<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Application\TrustReadService;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Exceptions\AccountAlreadyLinkedException;
use BCC\Trust\Core\Exceptions\OAuthLinkException;
use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Repositories\GitHubRepository;
use BCC\Trust\Core\Repositories\OAuthIdentityRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Repositories\XRepository;
use BCC\Trust\Core\Services\OAuthIdentity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoUsersTableFixture.php';
require_once __DIR__ . '/UserVerificationsTableFixture.php';

/**
 * An X or GitHub account that a member disconnected can be connected by
 * another member, on real rows with the real unique key:
 *   - a disconnect keeps the account's id on the row and nothing else about it;
 *   - the row gives up the id only together with the other member's save;
 *   - it doesn't while its member is suspended or banned, still signs in with
 *     the account, or has it connected; what can't be read is not "free";
 *   - a new account made with it follows the same rule.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class DisconnectedAccountCanMoveIntegrationTest extends TestCase
{
    use PeepSoUsersTableFixture;
    use UserVerificationsTableFixture;

    private const A   = 939101;
    private const B   = 939102;
    private const C   = 939103;
    private const ALL = [self::A, self::B, self::C];
    private const ID  = '674674';

    private const EMPTIED = [
        'provider_username' => null, 'provider_avatar' => null, 'meta' => null,
        'access_token' => null, 'refresh_token' => null, 'token_expires_at' => null,
    ];

    private OAuthIdentity $identity;

    protected function setUp(): void
    {
        require_once __DIR__ . '/member-ban-integration-stubs.php';
        if (!defined('BCC_ENCRYPTION_KEY')) {
            define('BCC_ENCRYPTION_KEY', 'oauth-identity-integration-test-key');
        }
        $GLOBALS['bcc_itest_admins']        = [];
        $GLOBALS['__bcc_test_object_cache'] = [];
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->ensurePeepSoUsersTable();
        $this->ensureUserVerificationsTable();
        $this->purge();
        foreach (self::ALL as $id) {
            self::assertNotFalse($GLOBALS['wpdb']->insert($GLOBALS['wpdb']->users, ['ID' => $id, 'user_login' => 'dac_' . $id]), $GLOBALS['wpdb']->last_error);
        }
        (new \ReflectionProperty(\BCC\Core\ServiceLocator::class, 'cache'))
            ->setValue(null, ['bcc.resolve.trust_read_service' => new TrustReadService(new VoteRepository())]);

        $this->identity = new OAuthIdentity();
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
        $this->removeUserVerifications(self::A, self::C);
        $this->dropPeepSoUsersTable();
    }

    private function purge(): void
    {
        global $wpdb;
        $ids = implode(',', self::ALL);
        $wpdb->query("DELETE FROM {$wpdb->prefix}peepso_users WHERE usr_id IN ({$ids})");
        $wpdb->query("DELETE FROM {$wpdb->usermeta} WHERE user_id IN ({$ids})");
        $wpdb->query("DELETE FROM {$wpdb->users} WHERE ID IN ({$ids})");
        $wpdb->query('DELETE FROM ' . TableRegistry::userInfo() . " WHERE user_id IN ({$ids})");
        $wpdb->query('DELETE FROM ' . TableRegistry::userVerifications() . " WHERE user_id IN ({$ids}) OR provider_id = '" . self::ID . "'");
    }

    /** @return iterable<string, array{string, string}> the sign-in name and the connection's type */
    public static function providers(): iterable
    {
        yield 'X'      => ['twitter', 'x'];
        yield 'GitHub' => ['github', 'github'];
    }

    private function save(int $userId, string $type, string $id = self::ID): void
    {
        if ($type === 'x') {
            (new XRepository())->saveConnection(
                $userId,
                ['id' => $id, 'username' => 'name', 'profile_image_url' => 'https://example.test/p.png', 'email' => 'p@example.test'],
                'access',
                'refresh',
                7200
            );
            return;
        }
        (new GitHubRepository())->saveConnection($userId, ['id' => (int) $id, 'login' => 'name', 'avatar_url' => 'https://example.test/p.png'], 'access');
    }

    private function connect(int $userId, string $provider, string $id = self::ID): bool
    {
        return $this->identity->bindLink($userId, $provider, $id, fn () => $this->save($userId, (string) OAuthIdentity::connectionType($provider), $id));
    }

    private function disconnect(int $userId, string $provider): void
    {
        ($provider === 'twitter' ? new XRepository() : new GitHubRepository())->disconnect($userId);
        $this->identity->unbindLink($userId, $provider);
    }

    private function signInLink(int $userId, string $provider): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->usermeta, ['user_id' => $userId, 'meta_key' => '_bcc_oauth_' . $provider, 'meta_value' => self::ID]), $wpdb->last_error);
    }

    /** @return array<string, string|null>|null */
    private function row(int $userId, string $type): ?array
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            'SELECT provider_id, status, provider_username, provider_avatar, meta, access_token, refresh_token, token_expires_at
               FROM ' . TableRegistry::userVerifications() . ' WHERE user_id = %d AND type = %s',
            $userId,
            $type
        ), ARRAY_A);
    }

    private function suspend(int $userId, bool $suspended = true): void
    {
        global $wpdb;
        $wpdb->query('DELETE FROM ' . TableRegistry::userInfo() . " WHERE user_id = {$userId}");
        self::assertNotFalse($wpdb->insert(TableRegistry::userInfo(), [
            'user_id' => $userId, 'user_login' => 'm' . $userId, 'user_email' => "m{$userId}@example.test",
            'display_name' => 'M', 'is_suspended' => $suspended ? 1 : 0,
        ]), $wpdb->last_error);
        $GLOBALS['__bcc_test_object_cache'] = [];
    }

    private function ban(int $userId): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_users', ['usr_id' => $userId, 'usr_role' => 'ban']), $wpdb->last_error);
    }

    /** B can't connect, for this reason, and nothing has changed on either side. */
    private function assertRefused(string $provider, string $type, string $exception, ?string $reason = null): void
    {
        $before = $this->row(self::A, $type);
        try {
            $this->connect(self::B, $provider);
            self::fail('expected ' . $exception);
        } catch (AccountAlreadyLinkedException | OAuthLinkException | RepositoryException $e) {
            self::assertSame($exception, $e::class);
            self::assertSame($reason, $e instanceof OAuthLinkException ? $e->reason : null);
        }
        $GLOBALS['wpdb']->clearFaultInjection();
        self::assertSame($before, $this->row(self::A, $type));
        self::assertNull($this->row(self::B, $type));
        self::assertNotContains(self::B, $this->identity->holders($provider, self::ID));
        self::assertSame('1', (string) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare('SELECT IS_FREE_LOCK(%s)', OAuthIdentity::lockKey($provider, self::ID))));
    }

    #[DataProvider('providers')]
    public function testADisconnectKeepsTheIdAndNothingElse(string $provider, string $type): void
    {
        $this->connect(self::A, $provider);
        $this->disconnect(self::A, $provider);

        self::assertEquals(['provider_id' => self::ID, 'status' => 'revoked'] + self::EMPTIED, $this->row(self::A, $type));
    }

    #[DataProvider('providers')]
    public function testAnotherMemberCanConnectADisconnectedAccount(string $provider, string $type): void
    {
        $this->connect(self::A, $provider);
        $this->disconnect(self::A, $provider);

        self::assertTrue($this->connect(self::B, $provider), 'a new way to sign in for B');

        self::assertSame([self::B], $this->identity->holders($provider, self::ID));
        self::assertSame([self::ID, 'active', 'name'], array_slice(array_values((array) $this->row(self::B, $type)), 0, 3));
        self::assertEquals(['provider_id' => null, 'status' => 'revoked'] + self::EMPTIED, $this->row(self::A, $type));

        // It is B's now: neither A nor anybody else can take it.
        foreach ([self::A, self::C] as $other) {
            try {
                $this->connect($other, $provider);
                self::fail('expected a refusal for ' . $other);
            } catch (AccountAlreadyLinkedException) {
                self::assertSame([self::B], $this->identity->holders($provider, self::ID));
            }
        }

        // A's row is free for another account, and B's for a way back to A.
        $this->connect(self::A, $provider, '674675');
        self::assertSame([self::A], $this->identity->holders($provider, '674675'));
        $this->disconnect(self::A, $provider);
        $this->disconnect(self::B, $provider);
        $this->connect(self::A, $provider);
        self::assertSame([self::A], $this->identity->holders($provider, self::ID));
        self::assertNull($this->row(self::B, $type)['provider_id']);
    }

    /** What an earlier version left on the row goes with the id. */
    public function testARowDisconnectedEarlierIsEmptiedWhenItGivesUpTheId(): void
    {
        global $wpdb;
        $this->connect(self::A, 'twitter');
        $this->identity->unbindLink(self::A, 'twitter');
        $wpdb->update(TableRegistry::userVerifications(), ['status' => 'revoked'], ['user_id' => self::A, 'type' => 'x']);
        self::assertNotNull($this->row(self::A, 'x')['refresh_token']);

        $this->connect(self::B, 'twitter');

        self::assertEquals(['provider_id' => null, 'status' => 'revoked'] + self::EMPTIED, $this->row(self::A, 'x'));
    }

    #[DataProvider('providers')]
    public function testItStaysWithASuspendedMemberUntilTheSuspensionEnds(string $provider, string $type): void
    {
        $this->connect(self::A, $provider);
        $this->disconnect(self::A, $provider);
        $this->suspend(self::A);
        $this->assertRefused($provider, $type, AccountAlreadyLinkedException::class);

        // An administrator's account is no exception.
        $GLOBALS['bcc_itest_admins']        = [self::A];
        $GLOBALS['__bcc_test_object_cache'] = [];
        $this->assertRefused($provider, $type, AccountAlreadyLinkedException::class);

        $this->suspend(self::A, false);
        $this->connect(self::B, $provider);
        self::assertSame([self::B], $this->identity->holders($provider, self::ID));
    }

    #[DataProvider('providers')]
    public function testItStaysWithABannedMember(string $provider, string $type): void
    {
        $this->connect(self::A, $provider);
        $this->disconnect(self::A, $provider);
        $this->ban(self::A);

        $this->assertRefused($provider, $type, AccountAlreadyLinkedException::class);
    }

    #[DataProvider('providers')]
    public function testItStaysWithAMemberWhoStillSignsInWithItOrHasItConnected(string $provider, string $type): void
    {
        global $wpdb;
        // Connected, without the marker of the guarded step.
        $this->save(self::A, $type);
        $this->assertRefused($provider, $type, AccountAlreadyLinkedException::class);

        // Disconnected, but the account was made with it.
        $this->disconnect(self::A, $provider);
        $this->signInLink(self::A, $provider);
        $this->assertRefused($provider, $type, AccountAlreadyLinkedException::class);
    }

    public function testWhatCannotBeReadIsNotFree(): void
    {
        $this->connect(self::A, 'twitter');
        $this->disconnect(self::A, 'twitter');

        $GLOBALS['wpdb']->failQueriesMatching = "/status = 'revoked' AND user_id !=/";
        $this->assertRefused('twitter', 'x', OAuthLinkException::class, OAuthLinkException::UNAVAILABLE);

        $GLOBALS['__bcc_test_object_cache']   = [];
        $GLOBALS['wpdb']->failQueriesMatching = '/' . preg_quote(TableRegistry::userInfo(), '/') . '/';
        $this->assertRefused('twitter', 'x', OAuthLinkException::class, OAuthLinkException::UNAVAILABLE);

        // A still signs in with it, and that is what can't be read.
        $this->signInLink(self::A, 'twitter');
        $GLOBALS['wpdb']->failQueriesMatching = '/' . $GLOBALS['wpdb']->users . ' u/';
        $this->assertRefused('twitter', 'x', OAuthLinkException::class, OAuthLinkException::UNAVAILABLE);
    }

    /** What a sign-up asks before it makes an account, and what it leaves behind. */
    #[DataProvider('providers')]
    public function testASignUpFollowsTheSameRule(string $provider, string $type): void
    {
        $this->connect(self::A, $provider);
        $this->disconnect(self::A, $provider);

        $this->suspend(self::A);
        self::assertSame([self::A], $this->identity->claimants($provider, self::ID));
        $GLOBALS['bcc_itest_admins']        = [self::A];
        $GLOBALS['__bcc_test_object_cache'] = [];
        self::assertSame([self::A], $this->identity->claimants($provider, self::ID));
        self::assertSame([], $this->identity->holders($provider, self::ID), 'it signs nobody in');
        $GLOBALS['bcc_itest_admins'] = [];

        $this->suspend(self::A, false);
        self::assertSame([], $this->identity->claimants($provider, self::ID));
        $this->ban(self::A);
        $GLOBALS['__bcc_test_object_cache'] = [];
        self::assertSame([self::A], $this->identity->claimants($provider, self::ID));
        $GLOBALS['wpdb']->query("DELETE FROM {$GLOBALS['wpdb']->prefix}peepso_users WHERE usr_id = " . self::A);
        $GLOBALS['__bcc_test_object_cache'] = [];

        $this->signInLink(self::B, $provider);
        $this->identity->releaseFormer(self::B, $provider, self::ID);
        self::assertEquals(['provider_id' => null, 'status' => 'revoked'] + self::EMPTIED, $this->row(self::A, $type));

        // The new member can connect it too, whatever becomes of A.
        $this->suspend(self::A);
        self::assertFalse($this->connect(self::B, $provider), 'they sign in with it already');
        self::assertSame([self::B], $this->identity->holders($provider, self::ID));
    }

    #[DataProvider('providers')]
    public function testReleasingLeavesTheMembersOwnRowAlone(string $provider, string $type): void
    {
        $this->connect(self::A, $provider);
        $this->disconnect(self::A, $provider);

        $this->identity->releaseFormer(self::A, $provider, self::ID);

        self::assertSame(self::ID, $this->row(self::A, $type)['provider_id']);
    }

    public function testAnUnreadableSuspensionStopsASignUp(): void
    {
        $this->connect(self::A, 'twitter');
        $this->disconnect(self::A, 'twitter');
        $GLOBALS['wpdb']->failQueriesMatching = '/' . preg_quote(TableRegistry::userInfo(), '/') . '/';

        $this->expectException(RepositoryException::class);
        $this->identity->claimants('twitter', self::ID);
    }

    /** GitHub answers a refresh after the member has disconnected. */
    public function testARefreshOnlyWritesToAConnectedAccount(): void
    {
        $github = new GitHubRepository();
        $fresh  = ['id' => (int) self::ID, 'login' => 'renamed', 'avatar_url' => 'https://example.test/q.png'];
        $this->connect(self::A, 'github');
        $github->saveConnection(self::A, $fresh, 'access', true);
        self::assertSame(['active', 'renamed'], [$this->row(self::A, 'github')['status'], $this->row(self::A, 'github')['provider_username']]);

        $this->disconnect(self::A, 'github');
        $github->saveConnection(self::A, $fresh, 'access', true);
        self::assertEquals(['provider_id' => self::ID, 'status' => 'revoked'] + self::EMPTIED, $this->row(self::A, 'github'));

        $github->saveConnection(self::B, ['id' => 674675] + $fresh, 'access', true);
        self::assertNull($this->row(self::B, 'github'));
    }

    #[DataProvider('providers')]
    public function testTheIdStaysWhereItIsWhenTheMoveFailsHalfway(string $provider, string $type): void
    {
        $this->connect(self::A, $provider);
        $this->disconnect(self::A, $provider);
        $table = preg_quote(TableRegistry::userVerifications(), '/');

        $GLOBALS['wpdb']->failQueriesMatching = '/INSERT INTO `?' . $table . '/';
        $this->assertRefused($provider, $type, RepositoryException::class);

        $GLOBALS['wpdb']->failQueriesMatching = '/UPDATE ' . $table . '\s+SET provider_id = NULL/';
        $this->assertRefused($provider, $type, RepositoryException::class);
    }

    public function testOnlyADisconnectedRowWithThisIdGivesItUp(): void
    {
        $repository = new OAuthIdentityRepository();
        $this->connect(self::A, 'twitter');
        $active = $this->row(self::A, 'x');

        $repository->releaseDisconnected(self::A, 'x', self::ID);
        self::assertSame($active, $this->row(self::A, 'x'), 'connected again in the meantime');

        $this->disconnect(self::A, 'twitter');
        $repository->releaseDisconnected(self::A, 'x', '674675');
        $repository->releaseDisconnected(self::A, 'github', self::ID);
        $repository->releaseDisconnected(self::B, 'x', self::ID);
        self::assertSame(self::ID, $this->row(self::A, 'x')['provider_id']);
        self::assertNull($repository->disconnectedHolder('x', self::ID, self::A), 'their own row is not in their way');
        self::assertSame(self::A, $repository->disconnectedHolder('x', self::ID, self::B));
    }

    public function testATokenRenewedDuringADisconnectIsNotStored(): void
    {
        $x = new XRepository();
        $this->connect(self::A, 'twitter');
        $before = $this->row(self::A, 'x');
        $x->updateTokens(self::A, 'access-2', 'refresh-2', 7200);
        self::assertNotSame($before['refresh_token'], $this->row(self::A, 'x')['refresh_token']);

        $this->disconnect(self::A, 'twitter');
        $x->updateTokens(self::A, 'access-3', 'refresh-3', 7200);

        self::assertEquals(['provider_id' => self::ID, 'status' => 'revoked'] + self::EMPTIED, $this->row(self::A, 'x'));
    }
}
