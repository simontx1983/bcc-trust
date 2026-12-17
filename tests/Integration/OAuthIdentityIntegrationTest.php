<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Exceptions\AccountAlreadyLinkedException;
use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Repositories\GitHubRepository;
use BCC\Trust\Core\Repositories\OAuthIdentityRepository;
use BCC\Trust\Core\Repositories\XRepository;
use BCC\Trust\Core\Services\OAuthIdentity;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Who holds a sign-in identity, over the REAL two stores: the sign-in link
 * (wp_usermeta) and the connections table, with the bound marker that only
 * the guarded `complete` step writes.
 *
 * The rules pinned here:
 *   - a connection row alone never counts for sign-in (a save, a refresh,
 *     a row from before the marker existed);
 *   - a row counts only when it is ACTIVE and its member carries the marker
 *     for that SAME id; a disconnect ends it;
 *   - placeholder ids never match a connection;
 *   - two members across the two stores are two holders, and nothing is
 *     moved or removed;
 *   - the guarded step refuses another member's identity and releases its
 *     lock whatever happens.
 *
 * Subprocess-only: other integration tests declare a `get_users()` stub in
 * `BCC\Trust\Core\Services`, the namespace of OAuthIdentity, and in one
 * process that stub would answer in place of the one defined here.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class OAuthIdentityIntegrationTest extends TestCase
{
    private const A = 7101;
    private const B = 7102;

    private OAuthIdentity $identity;
    private OAuthIdentityRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        if (!defined('BCC_ENCRYPTION_KEY')) {
            define('BCC_ENCRYPTION_KEY', 'oauth-identity-integration-test-key');
        }
        if (!function_exists('current_time')) {
            eval('function current_time(string $type, $gmt = 0): string { return gmdate("Y-m-d H:i:s"); }');
        }
        if (!function_exists('get_users')) {
            // Only the shape OAuthIdentity::holders() uses: meta_key + meta_value, ordered by ID, capped.
            eval('function get_users(array $args = []): array {
                global $wpdb;
                return array_map("intval", $wpdb->get_col($wpdb->prepare(
                    "SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value = %s ORDER BY user_id ASC LIMIT %d",
                    (string) ($args["meta_key"] ?? ""),
                    (string) ($args["meta_value"] ?? ""),
                    (int) ($args["number"] ?? 100)
                )));
            }');
        }

        $wpdb = $GLOBALS['wpdb'];
        $wpdb->clearFaultInjection();
        $table = TableRegistry::userVerifications();
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
            require_once dirname(__DIR__, 2) . '/includes/database/schema-user-verifications.php';
            \bcc_trust_create_user_verifications_table();
        }
        $this->clean();

        $this->repo     = new OAuthIdentityRepository();
        $this->identity = new OAuthIdentity($this->repo);
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->clean();
        parent::tearDown();
    }

    private function clean(): void
    {
        global $wpdb;
        $ids = implode(',', [self::A, self::B]);
        $wpdb->query("DELETE FROM " . TableRegistry::userVerifications() . " WHERE user_id IN ({$ids}) OR provider_id LIKE 'x\\_%'");
        $wpdb->query("DELETE FROM {$wpdb->usermeta} WHERE user_id IN ({$ids})");
    }

    private function link(int $userId, string $provider, string $providerId): void
    {
        global $wpdb;
        $wpdb->insert($wpdb->usermeta, ['user_id' => $userId, 'meta_key' => '_bcc_oauth_' . $provider, 'meta_value' => $providerId]);
    }

    private function saveGitHub(int $userId, int $id): void
    {
        (new GitHubRepository())->saveConnection($userId, ['id' => $id, 'login' => 'octo' . $id], 'token');
    }

    private function saveX(int $userId, string $id): void
    {
        (new XRepository())->saveConnection($userId, ['id' => $id, 'username' => 'alice' . $id], 'token');
    }

    private function bound(int $userId, string $provider): string
    {
        global $wpdb;
        return (string) $wpdb->get_var($wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s",
            $userId,
            '_bcc_oauth_link_bound_' . $provider
        ));
    }

    private function lockIsFree(string $provider, string $id): bool
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare('SELECT IS_FREE_LOCK(%s)', OAuthIdentity::lockKey($provider, $id))) === 1;
    }

    // ── what counts as a holder ─────────────────────────────────────────

    public function testTheSignInLinkAloneHoldsTheIdentity(): void
    {
        $this->link(self::A, 'github', '4242');

        self::assertSame([self::A], $this->identity->holders('github', '4242'));
        self::assertSame([], $this->identity->holders('github', '4243'));
        self::assertSame([], $this->identity->holders('google', '4242'), 'another provider is another identity');
    }

    public function testAConnectionWithNoMarkerNeverCounts(): void
    {
        $this->saveGitHub(self::A, 4242);
        $this->saveGitHub(self::A, 4242); // a refresh saves the same row again

        self::assertSame([], $this->identity->holders('github', '4242'));
    }

    public function testAConnectionMadeByTheGuardedStepCounts(): void
    {
        $this->identity->bindLink(self::A, 'github', '4242', fn () => $this->saveGitHub(self::A, 4242));

        self::assertSame([self::A], $this->identity->holders('github', '4242'));
        self::assertSame('4242', $this->bound(self::A, 'github'));
    }

    public function testAnXConnectionCountsUnderTheTwitterSignInName(): void
    {
        $this->identity->bindLink(self::A, 'twitter', '555001', fn () => $this->saveX(self::A, '555001'));

        self::assertSame([self::A], $this->identity->holders('twitter', '555001'));
        self::assertSame('555001', $this->bound(self::A, 'twitter'));
        self::assertSame('', $this->bound(self::A, 'x'), 'one marker name');
    }

    public function testADisconnectedConnectionStopsCountingAndTheMarkerGoes(): void
    {
        $this->identity->bindLink(self::A, 'github', '4242', fn () => $this->saveGitHub(self::A, 4242));
        (new GitHubRepository())->disconnect(self::A);

        self::assertSame([], $this->identity->holders('github', '4242'), 'a revoked row never counts, marker or not');

        $this->identity->unbindLink(self::A, 'github');
        self::assertSame('', $this->bound(self::A, 'github'));
    }

    public function testAMarkerForAnotherIdDoesNotCount(): void
    {
        $this->saveGitHub(self::A, 4242);
        $this->repo->setBound(self::A, 'github', '9999');

        self::assertSame([], $this->identity->holders('github', '4242'));
        self::assertSame([], $this->identity->holders('github', '9999'), 'and there is no row for 9999');
    }

    public function testAReLinkReplacesTheMarker(): void
    {
        $this->repo->setBound(self::A, 'github', '1');
        $this->repo->setBound(self::A, 'github', '2');

        self::assertSame('2', $this->bound(self::A, 'github'));
        global $wpdb;
        self::assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s",
            self::A,
            '_bcc_oauth_link_bound_github'
        )));
    }

    public function testPlaceholderIdsNeverMatchAConnection(): void
    {
        global $wpdb;
        foreach (['x_9999', 'user_77'] as $placeholder) {
            $wpdb->insert(TableRegistry::userVerifications(), [
                'user_id' => self::A, 'type' => 'x', 'provider_id' => $placeholder, 'status' => 'active',
                'verified_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $this->repo->setBound(self::A, 'twitter', $placeholder);

            self::assertSame([], $this->identity->holders('twitter', $placeholder), $placeholder);
            $wpdb->query("DELETE FROM " . TableRegistry::userVerifications() . " WHERE user_id = " . self::A);
        }
    }

    // ── two stores, two members ─────────────────────────────────────────

    public function testBindLinkRefusesAnIdentityAnotherMemberHoldsAndWritesNothing(): void
    {
        $this->link(self::A, 'github', '4242');
        $saved = false;

        try {
            $this->identity->bindLink(self::B, 'github', '4242', function () use (&$saved): void {
                $saved = true;
            });
            self::fail('expected AccountAlreadyLinkedException');
        } catch (AccountAlreadyLinkedException) {
            // expected
        }

        self::assertFalse($saved, 'the connection is not written');
        self::assertSame('', $this->bound(self::B, 'github'));
        self::assertTrue($this->lockIsFree('github', '4242'), 'the lock is released');
    }

    public function testExistingDuplicatesAreReportedNotPickedBetween(): void
    {
        global $wpdb;
        // Two members with the same sign-in link (the old store allowed it) ...
        $this->link(self::A, 'github', '4242');
        $this->link(self::B, 'github', '4242');
        self::assertSame([self::A, self::B], $this->identity->holders('github', '4242'));

        // ... and one member by link, another by a bound connection.
        $wpdb->query("DELETE FROM {$wpdb->usermeta} WHERE user_id = " . self::B);
        $this->saveGitHub(self::B, 4242);
        $this->repo->setBound(self::B, 'github', '4242');
        self::assertSame([self::A, self::B], $this->identity->holders('github', '4242'));

        // Reading changed nothing.
        self::assertSame('4242', $this->bound(self::B, 'github'));
    }

    public function testAnUnmarkedConnectionIsAClaimButNotAHolder(): void
    {
        $this->saveGitHub(self::A, 4242); // connected before the marker existed

        self::assertSame([], $this->identity->holders('github', '4242'), 'does not sign anyone in');
        self::assertSame([self::A], $this->identity->claimants('github', '4242'), 'but a writer must see it');
        self::assertSame([self::A], $this->repo->activeConnectionHolders('github', '4242'));

        (new GitHubRepository())->disconnect(self::A);
        self::assertSame([], $this->identity->claimants('github', '4242'), 'a revoked connection claims nothing');
    }

    public function testClaimantsCoverBothStoresAndPlaceholdersNever(): void
    {
        $this->link(self::A, 'github', '4242');
        $this->saveGitHub(self::B, 4242);
        self::assertSame([self::A, self::B], $this->identity->claimants('github', '4242'));

        self::assertSame([], $this->identity->claimants('github', 'x_77'), 'a placeholder id matches no connection');
        self::assertSame([], $this->identity->claimants('google', '4242'), 'another provider, another identity');
    }

    public function testTheSameMemberInBothStoresIsOneHolder(): void
    {
        $this->link(self::A, 'github', '4242');
        $this->identity->bindLink(self::A, 'github', '4242', fn () => $this->saveGitHub(self::A, 4242));

        self::assertSame([self::A], $this->identity->holders('github', '4242'));
    }

    public function testBindLinkSaysWhetherTheConnectionIsNewlyASignInMethod(): void
    {
        self::assertTrue(
            $this->identity->bindLink(self::A, 'github', '4242', fn () => $this->saveGitHub(self::A, 4242)),
            'the first bind makes it a way to sign in'
        );
        self::assertFalse(
            $this->identity->bindLink(self::A, 'github', '4242', fn () => $this->saveGitHub(self::A, 4242)),
            'a repeat of the same identity is not new'
        );
    }

    public function testBindLinkIsNotNewWhenTheMemberAlreadySignsInWithTheIdentity(): void
    {
        $this->link(self::A, 'github', '4242');

        self::assertFalse($this->identity->bindLink(self::A, 'github', '4242', fn () => $this->saveGitHub(self::A, 4242)));
    }

    public function testAFailedSaveWritesNoMarkerAndReleasesTheLock(): void
    {
        try {
            $this->identity->bindLink(self::A, 'github', '4242', static function (): void {
                throw new RepositoryException('save failed');
            });
            self::fail('expected the save to fail');
        } catch (RepositoryException $e) {
            self::assertSame('save failed', $e->getMessage());
        }

        self::assertSame('', $this->bound(self::A, 'github'));
        self::assertTrue($this->lockIsFree('github', '4242'));
    }

    public function testTheLockIsHeldWhileTheConnectionIsSaved(): void
    {
        $free = null;
        $this->identity->bindLink(self::A, 'github', '4242', function () use (&$free): void {
            $free = $this->lockIsFree('github', '4242');
            $this->saveGitHub(self::A, 4242);
        });

        self::assertSame(false, $free, 'held during the save');
        self::assertTrue($this->lockIsFree('github', '4242'), 'free after');
    }

    public function testAConnectionStoreThatCannotBeReadIsAnErrorNotAnEmptyAnswer(): void
    {
        $GLOBALS['wpdb']->failQueriesMatching = '/' . preg_quote(TableRegistry::userVerifications(), '/') . '/';

        $this->expectException(RepositoryException::class);
        $this->identity->holders('github', '4242');
    }

    public function testGoogleIsAnsweredFromTheLinkAloneWithoutReadingConnections(): void
    {
        $GLOBALS['wpdb']->failQueriesMatching = '/' . preg_quote(TableRegistry::userVerifications(), '/') . '/';
        $this->link(self::A, 'google', '1099');

        self::assertSame([self::A], $this->identity->holders('google', '1099'));
    }
}
