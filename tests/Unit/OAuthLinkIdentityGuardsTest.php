<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Exceptions\OAuthLinkException;
use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Repositories\GitHubRepository;
use BCC\Trust\Core\Repositories\XRepository;
use BCC\Trust\Core\Services\github\GitHubVerificationService;
use BCC\Trust\Core\Services\OAuthLinkCallback;
use BCC\Trust\Core\Services\x\XVerificationService;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The identity guards of the account-link flow, pinned against the REAL
 * repositories and verification services:
 *
 *   - a connection without a provider account id is refused and writes
 *     nothing (a NULL id escapes the unique_provider index);
 *   - an X result without a numeric id plus a username (the old placeholder
 *     identities) is refused and nothing is saved;
 *   - a real X result is saved WITH its refresh token and expiry;
 *   - every callback redirect carries the no-store and no-referrer headers.
 *
 * Subprocess-only; loads the same in-memory WordPress stand-in as
 * XTokenFailClosedTest.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class OAuthLinkIdentityGuardsTest extends TestCase
{
    private const USER = 71;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/core-dtoassert-stub.php';
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';
        require_once __DIR__ . '/../Stubs/OAuthIdentityReads.php';
        $GLOBALS['__bcc_ph'] = [
            'users'      => [self::USER => ['email' => 'm@example.test', 'login' => 'member', 'display' => 'Member']],
            'meta'       => [],
            'transients' => [],
            'mail'       => [],
            'actions'    => [],
        ];
        if (!defined('BCC_ENCRYPTION_KEY')) {
            define('BCC_ENCRYPTION_KEY', 'identity-guards-test-key');
        }
        $GLOBALS['wpdb'] = new class {
            use \BCC\Trust\Core\Tests\Stubs\OAuthIdentityReads { prepare as private fill; }

            /** @var list<string> */
            public array $calls = [];
            /** @var list<array{string, array<int, mixed>}> */
            public array $prepared = [];

            /** @param mixed ...$args */
            public function prepare(string $sql, ...$args): string
            {
                $this->prepared[] = [$sql, $args];
                return $this->fill($sql, ...$args);
            }

            /** @param array<int, mixed> $args */
            public function __call(string $name, array $args): mixed
            {
                $this->calls[] = $name;
                // No other member holds the identity (unless a test says so); writes succeed.
                return match ($name) {
                    'query'   => 1,
                    default   => null,
                };
            }
        };
        if (!function_exists('current_time')) {
            eval('function current_time(string $type, $gmt = 0): string { return gmdate("Y-m-d H:i:s"); }');
        }
    }

    /** @return list<string> */
    private static function dbCalls(): array
    {
        return $GLOBALS['wpdb']->calls;
    }

    /** @return iterable<string, array{mixed}> */
    public static function missingIds(): iterable
    {
        yield 'absent'      => [null];
        yield 'empty'       => [''];
        yield 'zero int'    => [0];
        yield 'zero string' => ['0'];
    }

    /** @param mixed $id */
    #[\PHPUnit\Framework\Attributes\DataProvider('missingIds')]
    public function testXRepositoryRefusesAConnectionWithoutAnAccountId($id): void
    {
        try {
            (new XRepository())->saveConnection(self::USER, ['id' => $id, 'username' => 'alice'], 'tok', 'ref', 7200);
            self::fail('expected a RepositoryException');
        } catch (RepositoryException $e) {
            self::assertStringContainsString('id missing', $e->getMessage());
        }
        self::assertSame([], self::dbCalls(), 'nothing is read or written');
    }

    /** @param mixed $id */
    #[\PHPUnit\Framework\Attributes\DataProvider('missingIds')]
    public function testGitHubRepositoryRefusesAConnectionWithoutAnAccountId($id): void
    {
        try {
            (new GitHubRepository())->saveConnection(self::USER, ['id' => $id, 'login' => 'octo'], 'tok');
            self::fail('expected a RepositoryException');
        } catch (RepositoryException $e) {
            self::assertStringContainsString('id missing', $e->getMessage());
        }
        self::assertSame([], self::dbCalls(), 'nothing is read or written');
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function notRealXAccounts(): iterable
    {
        yield 'placeholder x_ id'    => [['id' => 'x_9999', 'username' => 'alice']];
        yield 'placeholder user_ id' => [['id' => 'user_9999', 'username' => 'alice']];
        yield 'numeric id, no name'  => [['id' => '123456', 'username' => '']];
        yield 'no id'                => [['username' => 'alice']];
        yield 'id zero string'       => [['id' => '0', 'username' => 'alice']];
        yield 'id zero int'          => [['id' => 0, 'username' => 'alice']];
        yield 'id leading zeros'     => [['id' => '007', 'username' => 'alice']];
        yield 'non-numeric id'       => [['id' => '12ab', 'username' => 'alice']];
    }

    /** @param array<string, mixed> $profile */
    #[\PHPUnit\Framework\Attributes\DataProvider('notRealXAccounts')]
    public function testXBindFailsClosedWithoutARealAccountAndSavesNothing(array $profile): void
    {
        $svc = $this->xService($saved);
        try {
            $svc->bind(self::USER, ['access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 7200, 'profile' => $profile]);
            self::fail('expected an OAuthLinkException');
        } catch (OAuthLinkException $e) {
            self::assertSame(OAuthLinkException::NO_ACCOUNT, $e->reason);
        }
        self::assertSame([], $saved, 'no connection is stored');
    }

    public function testXBindSavesARealAccountWithItsRefreshTokenAndExpiry(): void
    {
        $svc = $this->xService($saved);
        try {
            $svc->bind(self::USER, [
                'access_token'  => 'access-1',
                'refresh_token' => 'refresh-1',
                'expires_in'    => 7200,
                'profile'       => ['id' => '123456', 'username' => 'alice'],
            ]);
        } catch (\LogicException $e) {
            self::assertSame('stop-after-save', $e->getMessage());
        }
        self::assertSame([[self::USER, 'access-1', 'refresh-1', 7200]], $saved);
    }

    // ── the sign-in marker: written by the guarded step only ─────────────

    /** @return list<array<int, mixed>> the args of every marker write */
    private static function markerWrites(string $provider): array
    {
        $out = [];
        foreach ($GLOBALS['wpdb']->prepared as [$sql, $args]) {
            if (str_starts_with(ltrim($sql), 'INSERT INTO') && in_array('_bcc_link_bound_' . $provider, $args, true)) {
                $out[] = $args;
            }
        }
        return $out;
    }

    /** @param list<string>|null $events */
    private function gitHubService(?array &$events, bool $failSave = false, bool $gone = false): GitHubVerificationService
    {
        $events = [];
        $svc  = (new \ReflectionClass(GitHubVerificationService::class))->newInstanceWithoutConstructor();
        $repo = new class($events, $failSave, $gone) extends GitHubRepository {
            /** @param list<string> $events */
            public function __construct(private array &$events, private bool $failSave, private bool $gone)
            {
            }

            public function getConnection(int $userId): ?\BCC\Trust\Core\DTO\GitHubConnectionDTO
            {
                return $this->gone && $this->events !== [] ? null : new \BCC\Trust\Core\DTO\GitHubConnectionDTO(
                    '4242', 'octo', null, 0.0, 0, 'enc', null, null, 0, 0, 0, null, 0, 0, 'access-token'
                );
            }

            public function saveConnection(int $userId, array $githubData, string $accessToken, bool $onlyIfConnected = false): void
            {
                $this->events[] = $onlyIfConnected ? 'save-if-connected' : 'save';
                if ($this->failSave) {
                    throw new \RuntimeException('save failed');
                }
            }

            public function disconnect(int $userId): void
            {
                $this->events[] = 'disconnect';
            }
        };
        $score = new class extends \BCC\Trust\Core\Services\github\GitHubScoreService {
            public function __construct()
            {
            }

            public function calculateTrustBoost(array $githubData): float
            {
                $GLOBALS['__bcc_ph']['order'][] = 'score';
                throw new \LogicException('stop-after-marker');
            }
        };
        $api = new class extends \BCC\Trust\Core\Services\github\GitHubApiService {
            public function __construct()
            {
            }

            public function getUserData(string $accessToken): array
            {
                return ['id' => 4242, 'login' => 'octo'];
            }
        };
        foreach (['repository' => $repo, 'scoreService' => $score, 'apiService' => $api] as $prop => $value) {
            (new \ReflectionProperty(GitHubVerificationService::class, $prop))->setValue($svc, $value);
        }

        return $svc;
    }

    private static function gitHubParked(): array
    {
        return ['access_token' => 'a', 'refresh_token' => null, 'expires_in' => null, 'profile' => ['id' => 4242, 'login' => 'octo']];
    }

    public function testGitHubBindMarksTheConnectionAsASignInAfterSavingIt(): void
    {
        $svc = $this->gitHubService($events);
        try {
            $svc->bind(self::USER, self::gitHubParked());
            self::fail('expected the score stub to stop the run');
        } catch (\LogicException $e) {
            self::assertSame('stop-after-marker', $e->getMessage());
        }

        self::assertSame(['save'], $events);
        self::assertSame([[self::USER, '_bcc_link_bound_github', '4242']], self::markerWrites('github'));
        $locks = $GLOBALS['__bcc_ph']['locks'];
        self::assertStringStartsWith('acquire:bcc_oauth_id_', $locks[0]);
        self::assertSame(str_replace('acquire:', 'release:', $locks[0]), $locks[1]);
    }

    // ── members are told when a connection becomes a sign-in method ──────

    /** @return list<array{to: string, subject: string, body: string}> */
    private static function securityMail(): array
    {
        return $GLOBALS['__bcc_ph']['security_mail'] ?? [];
    }

    private function proven(): void
    {
        $GLOBALS['__bcc_ph']['meta'][self::USER]['_bcc_email_verified'] = '1';
    }

    private function bindGitHub(): void
    {
        try {
            $this->gitHubService($events)->bind(self::USER, self::gitHubParked());
        } catch (\LogicException $e) {
            self::assertSame('stop-after-marker', $e->getMessage());
        }
    }

    public function testAGitHubConnectThatBecomesASignInTellsTheMemberOnce(): void
    {
        $this->proven();

        $this->bindGitHub();

        self::assertCount(1, self::securityMail());
        $mail = self::securityMail()[0];
        self::assertSame('m@example.test', $mail['to']);
        self::assertStringContainsString('sign in with GitHub', $mail['body']);
        self::assertStringContainsString('remove the connection in your account settings', $mail['body'], 'Connect has a setting to remove it under');
        self::assertStringNotContainsString('4242', $mail['body']);
    }

    public function testTheNoticeGoesAfterTheScoreStepsEvenWhenTheyFail(): void
    {
        $this->proven();

        $this->bindGitHub();

        self::assertSame(['score', 'mail'], $GLOBALS['__bcc_ph']['order'] ?? []);
    }

    public function testAnXConnectTellsTheMemberWithTheXName(): void
    {
        $this->proven();
        $svc = $this->xService($saved, throwAfterSave: false);
        try {
            $svc->bind(self::USER, [
                'access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 7200,
                'profile'      => ['id' => '123456', 'username' => 'alice'],
            ]);
        } catch (\Throwable $e) {
            // The score stage needs more than this double.
        }

        self::assertCount(1, self::securityMail());
        self::assertStringContainsString('sign in with X was just added', self::securityMail()[0]['body']);
    }

    public function testARepeatXConnectOfAnIdentityAlreadyBoundSendsNothing(): void
    {
        $this->proven();
        $GLOBALS['__bcc_ph']['conn_holders'] = [self::USER];
        $svc = $this->xService($saved, throwAfterSave: false);
        try {
            $svc->bind(self::USER, [
                'access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 7200,
                'profile'      => ['id' => '123456', 'username' => 'alice'],
            ]);
        } catch (\Throwable $e) {
            // The score stage needs more than this double.
        }

        self::assertSame([], self::securityMail());
        self::assertSame([self::alreadyHeldLog('twitter')], self::noticeLog(), 'and the log says why');
    }

    /** @return list<array<string, mixed>> the sign-in notice log lines */
    private static function noticeLog(): array
    {
        $lines = [];
        foreach ($GLOBALS['__bcc_ph']['log_info'] ?? [] as [$message, $context]) {
            if ($message === '[bcc-trust] sign-in notice') {
                $lines[] = $context;
            }
        }

        return $lines;
    }

    /** @return array<string, mixed> */
    private static function alreadyHeldLog(string $provider): array
    {
        return ['event' => 'sign_in_method_added', 'outcome' => 'skipped', 'provider' => $provider, 'user_id' => self::USER, 'reason' => 'already_held'];
    }

    public function testARepeatConnectOfAnIdentityAlreadyBoundSendsNothing(): void
    {
        $this->proven();
        $GLOBALS['__bcc_ph']['conn_holders'] = [self::USER]; // already bound to this member

        $this->bindGitHub();

        self::assertSame([], self::securityMail());
        self::assertSame([self::alreadyHeldLog('github')], self::noticeLog(), 'and the log says why');
        self::assertCount(1, self::markerWrites('github'), 'the connection is still saved and marked');
    }

    public function testAConnectOfAnIdentityAlreadyLinkedBySignInSendsNothing(): void
    {
        $this->proven();
        $GLOBALS['__bcc_ph']['meta'][self::USER]['_bcc_oauth_github'] = '4242'; // linked at an earlier sign-in

        $this->bindGitHub();

        self::assertSame([], self::securityMail(), 'it already was a way to sign in');
        self::assertSame([self::alreadyHeldLog('github')], self::noticeLog());
    }

    public function testAnUnprovenOrPlaceholderAddressIsToldNothing(): void
    {
        // The address is not proven.
        $this->bindGitHub();
        self::assertSame([], self::securityMail());
        self::assertSame('address_unproven', self::noticeLog()[0]['reason']);

        // Proven, but the wallet placeholder.
        $this->proven();
        $GLOBALS['__bcc_ph']['users'][self::USER]['email'] = 'wallet_1@noreply.bcc.local';
        $this->bindGitHub();
        self::assertSame([], self::securityMail());
        self::assertSame('address_unusable', self::noticeLog()[1]['reason']);
    }

    public function testAFailingMailerLeavesTheConnectAndItsMarkerIntact(): void
    {
        $this->proven();
        $GLOBALS['__bcc_ph']['wp_mail_throws'] = true;

        $this->bindGitHub();

        self::assertSame([[self::USER, '_bcc_link_bound_github', '4242']], self::markerWrites('github'));
        self::assertSame([], self::securityMail());
    }

    public function testAFailedSaveSendsNothing(): void
    {
        $this->proven();
        try {
            $this->gitHubService($events, failSave: true)->bind(self::USER, self::gitHubParked());
        } catch (\RuntimeException $e) {
            // expected
        }

        self::assertSame([], self::securityMail());
    }

    public function testARefreshSendsNothing(): void
    {
        $this->proven();
        try {
            $this->gitHubService($events)->refresh(self::USER);
        } catch (\LogicException $e) {
            // stop-after-marker
        }

        self::assertSame([], self::securityMail());
    }

    /** The member disconnected while GitHub was being asked. */
    public function testARefreshOfAnAccountThatIsGoneStopsBeforeThePoints(): void
    {
        $svc = $this->gitHubService($events, gone: true);
        try {
            $svc->refresh(self::USER);
            self::fail('expected the refresh to stop');
        } catch (\Exception $e) {
            self::assertSame('GitHub not connected', $e->getMessage());
        }

        self::assertSame(['save-if-connected'], $events);
    }

    public function testAFailedSaveWritesNoMarkerAndReleasesTheLock(): void
    {
        $svc = $this->gitHubService($events, failSave: true);
        try {
            $svc->bind(self::USER, self::gitHubParked());
            self::fail('expected the save to fail');
        } catch (\RuntimeException $e) {
            self::assertSame('save failed', $e->getMessage());
        }

        self::assertSame([], self::markerWrites('github'));
        self::assertSame('release:', substr((string) end($GLOBALS['__bcc_ph']['locks']), 0, 8));
    }

    public function testBindIsRefusedWhenAnotherMemberHoldsTheIdentity(): void
    {
        $GLOBALS['__bcc_ph']['meta'][99] = ['_bcc_oauth_github' => '4242'];
        $svc = $this->gitHubService($events);

        $this->expectException(\BCC\Trust\Core\Exceptions\AccountAlreadyLinkedException::class);
        try {
            $svc->bind(self::USER, self::gitHubParked());
        } finally {
            self::assertSame([], $events, 'nothing is saved');
            self::assertSame([], self::markerWrites('github'));
            self::assertSame('release:', substr((string) end($GLOBALS['__bcc_ph']['locks']), 0, 8));
        }
    }

    public function testBindIsRefusedWhenTheLockCannotBeTaken(): void
    {
        $GLOBALS['__bcc_ph']['lock_deny'] = true;
        $svc = $this->gitHubService($events);

        try {
            $svc->bind(self::USER, self::gitHubParked());
            self::fail('expected UNAVAILABLE');
        } catch (OAuthLinkException $e) {
            self::assertSame(OAuthLinkException::UNAVAILABLE, $e->reason);
        }
        self::assertSame([], $events);
    }

    public function testARefreshNeverMarksAConnectionAsASignIn(): void
    {
        $svc = $this->gitHubService($events);
        try {
            $svc->refresh(self::USER);
            self::fail('expected the score stub to stop the run');
        } catch (\LogicException $e) {
            self::assertSame('stop-after-marker', $e->getMessage());
        }

        self::assertSame(['save-if-connected'], $events, 'the connection was re-saved');
        self::assertSame([], self::markerWrites('github'), 'and no marker was written');
        self::assertSame([], $GLOBALS['__bcc_ph']['locks'] ?? []);
    }

    public function testADisconnectClearsTheMarker(): void
    {
        $svc = $this->gitHubService($events);
        try {
            $svc->disconnect(self::USER);
        } catch (\Throwable $e) {
            // Past the repository call the rest needs the page tables.
        }

        self::assertSame(['disconnect'], $events);
        $deletes = array_filter(
            $GLOBALS['wpdb']->prepared,
            static fn (array $p): bool => str_starts_with(ltrim($p[0]), 'DELETE FROM') && in_array('_bcc_link_bound_github', $p[1], true)
        );
        self::assertCount(1, $deletes);
    }

    public function testXBindMarksTheConnectionUnderTheSignInName(): void
    {
        $svc = $this->xService($saved, throwAfterSave: false);
        try {
            $svc->bind(self::USER, [
                'access_token'  => 'access-1',
                'refresh_token' => 'refresh-1',
                'expires_in'    => 7200,
                'profile'       => ['id' => '123456', 'username' => 'alice'],
            ]);
        } catch (\Throwable $e) {
            // The score stage needs more than this double.
        }

        self::assertCount(1, $saved);
        self::assertSame([[self::USER, '_bcc_link_bound_twitter', '123456']], self::markerWrites('twitter'));
        self::assertSame([], self::markerWrites('x'), 'the marker never uses the connection name');
    }

    public function testAnXDisconnectClearsTheMarkerUnderTheSignInName(): void
    {
        $svc = $this->xService($saved);
        try {
            $svc->disconnect(self::USER);
        } catch (\Throwable $e) {
            // Past the repository call the rest needs the page tables.
        }

        self::assertSame([[self::USER, 'disconnect', null, null]], $saved);
        $deletes = array_filter(
            $GLOBALS['wpdb']->prepared,
            static fn (array $p): bool => str_starts_with(ltrim($p[0]), 'DELETE FROM') && in_array('_bcc_link_bound_twitter', $p[1], true)
        );
        self::assertCount(1, $deletes);
    }

    public function testGitHubBindFailsClosedWithoutARealAccount(): void
    {
        $svc  = (new \ReflectionClass(GitHubVerificationService::class))->newInstanceWithoutConstructor();
        $repo = new class extends GitHubRepository {
            public bool $saved = false;

            public function __construct()
            {
            }

            public function saveConnection(int $userId, array $githubData, string $accessToken, bool $onlyIfConnected = false): void
            {
                $this->saved = true;
            }
        };
        (new \ReflectionProperty(GitHubVerificationService::class, 'repository'))->setValue($svc, $repo);

        foreach ([['id' => 0, 'login' => 'octo'], ['id' => 42, 'login' => '']] as $profile) {
            try {
                $svc->bind(self::USER, ['access_token' => 'a', 'refresh_token' => null, 'expires_in' => null, 'profile' => $profile]);
                self::fail('expected an OAuthLinkException');
            } catch (OAuthLinkException $e) {
                self::assertSame(OAuthLinkException::NO_ACCOUNT, $e->reason);
            }
        }
        self::assertFalse($repo->saved);
    }

    public function testEveryCallbackRedirectIsNotCachedAndSendsNoReferrer(): void
    {
        $h = OAuthLinkCallback::headers();
        self::assertSame('no-store, max-age=0', $h['Cache-Control']);
        self::assertSame('no-referrer', $h['Referrer-Policy']);
    }

    /**
     * @param list<array{int, string, ?string, ?int}>|null $saved
     */
    private function xService(?array &$saved, bool $throwAfterSave = true): XVerificationService
    {
        $saved = [];
        $repo  = new class($saved, $throwAfterSave) extends XRepository {
            /** @param list<array{int, string, ?string, ?int}> $saved */
            public function __construct(private array &$saved, private bool $throwAfterSave)
            {
            }

            public function getConnection(int $userId): ?\BCC\Trust\Core\DTO\XConnectionDTO
            {
                return null;
            }

            public function disconnect(int $userId): void
            {
                $this->saved[] = [$userId, 'disconnect', null, null];
            }

            public function saveConnection(
                int $userId,
                array $xData,
                string $accessToken,
                ?string $refreshToken = null,
                ?int $expiresIn = null
            ): void {
                $this->saved[] = [$userId, $accessToken, $refreshToken, $expiresIn];
                if ($this->throwAfterSave) {
                    throw new \LogicException('stop-after-save');
                }
            }
        };
        $svc = (new \ReflectionClass(XVerificationService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(XVerificationService::class, 'repository'))->setValue($svc, $repo);

        return $svc;
    }
}
