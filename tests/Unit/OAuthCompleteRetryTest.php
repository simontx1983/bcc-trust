<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\REST\Auth\OAuthController;
use BCC\Trust\Core\Services\HandleService;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * F-294 (account flows): a second /auth/oauth-complete with the same
 * provider_token used to answer "That handle is already taken." (two submits
 * racing) or "Session expired." (a retry after the first had succeeded and
 * consumed the token). A retry is now the same sign-up:
 *   - submits for one token are serialised by an advisory lock; a submit
 *     that cannot get it within the wait answers a retryable 503 and
 *     creates nothing;
 *   - after a successful create, ONE retry of the same request signs in
 *     as that account (fresh session, the same 201 shape), audited.
 * The token sits in a URL, so that replay is narrow (review, blocking):
 * one use, OAUTH_RETRY_SECONDS (two minutes), the same handle, no "sign
 * out everywhere" since, and a marker that cannot be deleted is not
 * honoured. Each guard has its own test below.
 *
 * Against the REAL controller, over handle-rename-identity-stubs.php +
 * account-prehijack-stubs.php (whose AdvisoryLock stub records acquire /
 * release and can be told to refuse).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class OAuthCompleteRetryTest extends TestCase
{
    private const TOKEN = 'provider-token-1';

    protected function setUp(): void
    {
        parent::setUp();
        if (!\function_exists('wp_generate_password')) {
            eval('function wp_generate_password(int $length = 12, bool $special = true, bool $extra = false): string { return str_repeat("p", $length); }');
        }
        require_once __DIR__ . '/../Stubs/handle-rename-identity-stubs.php';
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';
        require_once __DIR__ . '/../Stubs/OAuthIdentityReads.php';
        $GLOBALS['__bcc_ph'] = [
            'users' => [], 'meta' => [], 'passwords' => [], 'transients' => [],
            'mail' => [], 'actions' => [], 'audit' => [], 'locks' => [],
        ];
        $GLOBALS['wpdb'] = new class {
            use \BCC\Trust\Core\Tests\Stubs\OAuthIdentityReads;

            /** @param array<int, mixed> $args */
            public function __call(string $name, array $args): never
            {
                throw new \RuntimeException('no database in unit tests');
            }
        };
        AuthSupport::storeOauthProviderToken(self::TOKEN, [
            'provider'       => 'google',
            'provider_id'    => 'google-sub-1',
            'email'          => 'newcomer@example.test',
            'email_verified' => true,
            'display_name'   => 'Newcomer',
        ]);
    }

    /** @return array{status: int, data: array<string, mixed>, code: string} */
    private static function complete(string $handle = 'newcomer', string $token = self::TOKEN, bool $eligible = true): array
    {
        $resp = (new OAuthController())->oauthComplete(new \WP_REST_Request([
            'provider_token' => $token,
            'handle' => $handle,
            'eligibility_token' => $eligible ? AuthSupport::issueSignupEligibilityToken() : null,
        ]));
        $body = $resp->get_data();
        return [
            'status' => $resp->get_status(),
            'data'   => is_array($body) ? (array) ($body['data'] ?? []) : [],
            'code'   => is_array($body) ? (string) ($body['error']['code'] ?? '') : '',
        ];
    }

    public function testARetryAfterSuccessSignsInAsTheSameAccount(): void
    {
        $first = self::complete();
        self::assertSame(201, $first['status']);
        $users = count($GLOBALS['__bcc_ph']['users']);
        $mails = count($GLOBALS['__bcc_ph']['mail']);

        $retry = self::complete(eligible: false);

        self::assertSame(201, $retry['status'], 'was "Session expired."');
        self::assertSame($first['data']['user_id'], $retry['data']['user_id']);
        self::assertSame('newcomer', $retry['data']['handle']);
        self::assertNotEmpty($retry['data']['token'], 'a fresh session');
        self::assertSame(array_keys($first['data']), array_keys($retry['data']), 'the same response shape');
        self::assertCount($users, $GLOBALS['__bcc_ph']['users'], 'no second account');
        self::assertCount($mails, $GLOBALS['__bcc_ph']['mail'], 'no second mail');
        self::assertSame(
            [['oauth_complete_retry_signin', ['user_id' => $first['data']['user_id']]]],
            self::retryAudits(),
            'the replay sign-in is audited, once'
        );
    }

    /** @return list<array{0: string, 1: array<string, mixed>}> */
    private static function retryAudits(): array
    {
        return array_values(array_filter(
            $GLOBALS['__bcc_ph']['audit_log'] ?? [],
            static fn (array $a): bool => $a[0] === 'oauth_complete_retry_signin'
        ));
    }

    /** @param array{status: int, data: array<string, mixed>, code: string} $res */
    private static function assertSpent(array $res, string $why): void
    {
        self::assertSame(400, $res['status'], $why);
        self::assertSame('bcc_invalid_oauth_token', $res['code'], $why);
        self::assertArrayNotHasKey('token', $res['data'], 'no session');
    }

    public function testOnlyOneReplayIsHonoured(): void
    {
        self::complete();
        self::assertSame(201, self::complete()['status'], 'the one replay');

        self::assertSpent(self::complete(), 'a second replay');
        self::assertCount(1, self::retryAudits());
        self::assertCount(1, $GLOBALS['__bcc_ph']['users'], 'no second account');
    }

    public function testARetryWithADifferentHandleIsRefusedAndSpendsTheReplay(): void
    {
        self::complete('newcomer');

        self::assertSpent(self::complete('someone-else'), 'another handle is not the same request');
        self::assertSpent(self::complete('newcomer'), 'and it used up the one replay');
        self::assertSame([], self::retryAudits());
        self::assertCount(1, $GLOBALS['__bcc_ph']['users'], 'no second account');
    }

    public function testTheSameHandleTypedDifferentlyIsTheSameRequest(): void
    {
        self::complete('newcomer');

        self::assertSame(201, self::complete('  NewComer ')['status'], 'normalised as the create normalises it');
    }

    public function testTheReplayWindowIsTwoMinutes(): void
    {
        self::complete();

        self::assertSame(120, OAuthController::OAUTH_RETRY_SECONDS);
        $ttls = array_filter(
            $GLOBALS['__bcc_ph']['transient_ttls'] ?? [],
            static fn ($key): bool => str_starts_with((string) $key, 'bcc_oauth_done_'),
            ARRAY_FILTER_USE_KEY
        );
        self::assertSame([120], array_values($ttls), 'the marker lives two minutes');
    }

    public function testASignOutEverywhereKillsTheReplay(): void
    {
        $first = self::complete();
        \BCC\Trust\Core\Support\JwtToken::revokeAllForUser((int) $first['data']['user_id']);

        self::assertSpent(self::complete(), 'the token version moved since the sign-up');
        self::assertSame([], self::retryAudits());
    }

    /** F-462: a token version that can't be read is not "unchanged": no replay. */
    public function testAnUnreadableTokenVersionKillsTheReplay(): void
    {
        self::complete();
        $GLOBALS['__bcc_token_state'] = ['reads' => [], 'fail' => true];

        self::assertSpent(self::complete(), 'unknown is refused, never taken as unchanged');
        self::assertSame([], self::retryAudits());
    }

    public function testAMarkerThatCannotBeDeletedIsNotHonoured(): void
    {
        self::complete();
        $GLOBALS['__bcc_ph']['delete_transient_fails'] = true;

        self::assertSpent(self::complete(), 'single use or not at all');
        self::assertSame([], self::retryAudits());
    }

    public function testASubmitThatCannotTakeTheLockCreatesNothing(): void
    {
        // The other submit for this token holds the lock (the concurrent case).
        $GLOBALS['__bcc_ph']['lock_deny'] = true;

        $res = self::complete();

        self::assertSame(503, $res['status']);
        self::assertSame('bcc_unavailable', $res['code']);
        self::assertSame([], $GLOBALS['__bcc_ph']['users'], 'nothing created');
        self::assertNotNull(AuthSupport::peekOauthProviderToken(self::TOKEN), 'the token is intact for the retry');
    }

    public function testTheLockIsPerTokenAndAlwaysReleased(): void
    {
        self::complete();

        // The token's lock encloses the identity's lock (taken for the account
        // write, see OAuthIdentity), that one the address's, and all are released.
        $locks = $GLOBALS['__bcc_ph']['locks'];
        self::assertCount(6, $locks);
        self::assertStringStartsWith('acquire:bcc_oauth_complete_', $locks[0]);
        self::assertStringStartsWith('acquire:bcc_oauth_id_', $locks[1]);
        self::assertStringStartsWith('acquire:bcc_address_', $locks[2]);
        self::assertSame(str_replace('acquire:', 'release:', $locks[2]), $locks[3]);
        self::assertSame(str_replace('acquire:', 'release:', $locks[1]), $locks[4]);
        self::assertSame(str_replace('acquire:', 'release:', $locks[0]), $locks[5]);
        self::assertStringNotContainsString(self::TOKEN, $locks[0], 'keyed on a hash, never the token');
        self::assertStringNotContainsString('example.test', $locks[2], 'keyed on a hash, never the address');
    }

    // ── a GitHub sign-up: the identity is checked inside its lock ───────

    private static function githubToken(string $providerId = '4242'): void
    {
        AuthSupport::storeOauthProviderToken(self::TOKEN, [
            'provider'       => 'github',
            'provider_id'    => $providerId,
            'email'          => 'newcomer@example.test',
            'email_verified' => true,
            'display_name'   => 'Newcomer',
        ]);
    }

    private static function otherMemberHolds(string $provider, string $providerId): int
    {
        $id = 900;
        $GLOBALS['__bcc_ph']['users'][$id] = ['email' => 'other@example.test', 'login' => 'other', 'display' => 'Other'];
        $GLOBALS['__bcc_ph']['meta'][$id]  = [AuthSupport::META_OAUTH_PREFIX . $provider => $providerId];
        return $id;
    }

    public function testAGitHubSignUpWritesTheSignInLinkAndNoConnection(): void
    {
        self::githubToken();

        $res = self::complete();

        self::assertSame(201, $res['status']);
        $id = (int) $res['data']['user_id'];
        self::assertSame('4242', $GLOBALS['__bcc_ph']['meta'][$id][AuthSupport::META_OAUTH_PREFIX . 'github']);
        self::assertSame('1', $GLOBALS['__bcc_ph']['meta'][$id][AuthSupport::META_EMAIL_VERIFIED], 'a verified GitHub email starts proven');
        // Not a verified link: no bound marker, no connection (the double throws on any write).
        self::assertArrayNotHasKey('_bcc_link_bound_github', $GLOBALS['__bcc_ph']['meta'][$id]);
        // The identity's lock enclosed the account write and was released.
        $locks = $GLOBALS['__bcc_ph']['locks'];
        self::assertStringStartsWith('acquire:bcc_oauth_id_', $locks[1]);
        self::assertSame(str_replace('acquire:', 'release:', $locks[1]), $locks[4]);
    }

    public function testASignUpForAnIdentityAnotherMemberAlreadyHoldsCreatesNothing(): void
    {
        self::githubToken();
        self::otherMemberHolds('github', '4242');

        $res = self::complete();

        self::assertSame(409, $res['status']);
        self::assertSame('bcc_conflict', $res['code']);
        self::assertCount(1, $GLOBALS['__bcc_ph']['users'], 'only the other member exists');
        self::assertNotNull(AuthSupport::peekOauthProviderToken(self::TOKEN), 'the token is intact');
        self::assertSame('release:', substr((string) end($GLOBALS['__bcc_ph']['locks']), 0, 8), 'the locks are released');
    }

    public function testASignUpForAnIdentityHeldOnlyByABoundConnectionCreatesNothing(): void
    {
        self::githubToken();
        $GLOBALS['__bcc_ph']['conn_holders'] = [77];

        $res = self::complete();

        self::assertSame(409, $res['status']);
        self::assertSame([], $GLOBALS['__bcc_ph']['users']);
    }

    public function testASignUpForAnIdentityWithAnEarlierUnmarkedConnectionCreatesNothing(): void
    {
        self::githubToken();
        $GLOBALS['__bcc_ph']['conn_rows'] = [77]; // connected before the marker existed

        $res = self::complete();

        self::assertSame(409, $res['status']);
        self::assertSame('bcc_conflict', $res['code']);
        self::assertSame([], $GLOBALS['__bcc_ph']['users'], 'no second account for that GitHub identity');
        self::assertNotNull(AuthSupport::peekOauthProviderToken(self::TOKEN));
    }

    public function testTwoSignUpsForOneIdentityCreateOnlyTheFirst(): void
    {
        self::githubToken();
        // While this submit waits for the identity's lock, another request finishes its own sign-up.
        $GLOBALS['__bcc_ph']['on_acquire'] = static function (string $key): void {
            if (str_starts_with($key, 'bcc_oauth_id_')) {
                unset($GLOBALS['__bcc_ph']['on_acquire']);
                self::otherMemberHolds('github', '4242');
            }
        };

        // The token's lock is taken first (the hook ignores it); the identity's is the second.
        $res = self::complete();

        self::assertSame(409, $res['status']);
        self::assertCount(1, $GLOBALS['__bcc_ph']['users'], 'no second account for the identity');
    }

    public function testASignUpWhoseIdentityCannotBeCheckedCreatesNothing(): void
    {
        self::githubToken();
        $GLOBALS['__bcc_ph']['conn_error'] = true;

        $res = self::complete();

        self::assertSame(503, $res['status']);
        self::assertSame([], $GLOBALS['__bcc_ph']['users']);
        self::assertNotNull(AuthSupport::peekOauthProviderToken(self::TOKEN));
    }

    public function testASignUpWhoseSignInLinksCannotBeReadCreatesNothing(): void
    {
        $GLOBALS['__bcc_ph']['link_error'] = true; // Google: the only store it has

        $res = self::complete();

        self::assertSame(503, $res['status']);
        self::assertSame([], $GLOBALS['__bcc_ph']['users']);
        self::assertNotNull(AuthSupport::peekOauthProviderToken(self::TOKEN));
    }

    public function testASignUpWithASuspendedMembersDisconnectedAccountCreatesNothing(): void
    {
        self::githubToken();
        $GLOBALS['__bcc_ph']['conn_former'] = [77];

        foreach ([[true, 409, 'bcc_conflict'], [null, 503, 'bcc_unavailable']] as [$suspended, $status, $code]) {
            $GLOBALS['__bcc_susp'][77] = $suspended;
            $res = self::complete();
            self::assertSame([$status, $code], [$res['status'], $res['code']]);
            self::assertSame([], $GLOBALS['__bcc_ph']['users']);
            self::assertArrayNotHasKey('released', $GLOBALS['__bcc_ph']);
            self::assertNotNull(AuthSupport::peekOauthProviderToken(self::TOKEN), 'the token is intact');
        }
    }

    public function testASignUpTakesADisconnectedAccountOverFromItsFormerMember(): void
    {
        self::githubToken();
        $GLOBALS['__bcc_ph']['conn_former'] = [77];
        $GLOBALS['__bcc_susp'][77]          = false;

        $res = self::complete();

        self::assertSame(201, $res['status']);
        self::assertSame('4242', $GLOBALS['__bcc_ph']['meta'][(int) $res['data']['user_id']][AuthSupport::META_OAUTH_PREFIX . 'github']);
        self::assertSame([77], $GLOBALS['__bcc_ph']['released']);
    }

    public function testASignUpStandsWhenTheFormerRowCannotBeReleased(): void
    {
        self::githubToken();
        $GLOBALS['__bcc_ph']['conn_former']   = [77];
        $GLOBALS['__bcc_ph']['release_error'] = true;
        $GLOBALS['__bcc_susp'][77]            = false;

        self::assertSame(201, self::complete()['status']);
        self::assertContains('[bcc-trust] oauth former connection not released', $GLOBALS['__bcc_ph']['log_errors']);
    }

    public function testOnceTheRetryWindowHasPassedTheTokenIsSpent(): void
    {
        self::complete();
        // The completion marker expired.
        foreach (array_keys($GLOBALS['__bcc_ph']['transients']) as $key) {
            if (str_starts_with((string) $key, 'bcc_oauth_done_')) {
                unset($GLOBALS['__bcc_ph']['transients'][$key]);
            }
        }

        $res = self::complete();

        self::assertSame(400, $res['status']);
        self::assertSame('bcc_invalid_oauth_token', $res['code']);
    }

    public function testAnotherTokenIsNotTheSameSignup(): void
    {
        self::complete();
        AuthSupport::storeOauthProviderToken('provider-token-2', [
            'provider' => 'google', 'provider_id' => 'google-sub-2', 'email' => 'second@example.test',
            'email_verified' => true, 'display_name' => 'Second',
        ]);

        $other = self::complete('second', 'provider-token-2');

        self::assertSame(201, $other['status']);
        self::assertSame('second', $other['data']['handle']);
        self::assertCount(2, $GLOBALS['__bcc_ph']['users']);
    }

    // ── the handle or the address is in use ─────────────────────────────

    /** @return array{int, mixed} the status and the whole error of a sign-up */
    private static function refusal(string $handle, string $token = self::TOKEN, string $typedEmail = ''): array
    {
        $resp = (new OAuthController())->oauthComplete(
            new \WP_REST_Request(['provider_token' => $token, 'handle' => $handle, 'email' => $typedEmail])
        );
        return [$resp->get_status(), $resp->get_data()['error'] ?? null];
    }

    private static function member(string $handle, string $email): void
    {
        $GLOBALS['__bcc_ph']['users'][901] = ['email' => $email, 'login' => AuthSupport::deriveLogin($handle), 'display' => $handle];
        $GLOBALS['__bcc_ph']['meta'][901]  = [
            HandleService::META_HANDLE       => $handle,
            AuthSupport::META_EMAIL_VERIFIED => '0',
        ];
    }

    /** @return array{int, array<string, mixed>} */
    private static function taken(string $message, ?string $reason): array
    {
        return [409, ['code' => 'bcc_conflict', 'message' => $message, 'status' => 409]
            + ($reason === null ? [] : ['data' => ['reason_code' => $reason]])];
    }

    /** The provider confirmed the address, so it is the caller's own: the answer says which of the two is in use. */
    public function testWithAConfirmedAddressTheRefusalNamesWhatIsTaken(): void
    {
        self::member('alice', 'newcomer@example.test');

        self::assertSame(self::taken('That handle is already taken.', 'handle_taken'), self::refusal('alice'));
        self::assertSame(self::taken('An account with that email already exists.', 'email_taken'), self::refusal('newcomer'));

        // Renamed since: the member's sign-up login still has that name.
        $GLOBALS['__bcc_ph']['meta'][901][HandleService::META_HANDLE] = 'renamed';
        self::assertSame(self::taken('That handle is already taken.', 'handle_taken'), self::refusal('alice'));

        self::assertCount(1, $GLOBALS['__bcc_ph']['users'], 'nothing created');
        self::assertNotNull(AuthSupport::peekOauthProviderToken(self::TOKEN), 'the token is intact for the next try');
    }

    /** Free when asked, taken when the account is written: the answer still names the right one of the two. */
    public function testARefusalWhileTheAccountIsWrittenNamesWhatIsTaken(): void
    {
        foreach ([
            'handle_taken' => [AuthSupport::deriveLogin('newcomer'), 'somebody@example.test', 'That handle is already taken.'],
            'email_taken'  => ['u_somebody', 'newcomer@example.test', 'An account with that email already exists.'],
        ] as $reason => [$login, $email, $message]) {
            $GLOBALS['__bcc_ph']['users']      = [];
            $GLOBALS['__bcc_ph']['on_acquire'] = static function (string $key) use ($login, $email): void {
                if (str_starts_with($key, 'bcc_address_')) {
                    $GLOBALS['__bcc_ph']['users'][902] = ['email' => $email, 'login' => $login, 'display' => 'x'];
                }
            };

            self::assertSame(self::taken($message, $reason), self::refusal('newcomer'));
            self::assertCount(1, $GLOBALS['__bcc_ph']['users'], 'nothing created');
        }
        unset($GLOBALS['__bcc_ph']['on_acquire']);
    }

    /** It never says what state the account that has the address is in. */
    public function testTheRefusalIsTheSameForAConfirmedAndAnUnconfirmedAccount(): void
    {
        self::member('alice', 'newcomer@example.test');
        $unconfirmed = self::refusal('newcomer');

        $GLOBALS['__bcc_ph']['meta'][901][AuthSupport::META_EMAIL_VERIFIED] = '1';

        self::assertSame($unconfirmed, self::refusal('newcomer'));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function addressesNobodyConfirmed(): iterable
    {
        yield 'X sends none'                          => [['provider' => 'twitter', 'email' => '']];
        yield 'X, whatever its token claims'          => [['provider' => 'twitter', 'email' => 'alice@example.test', 'email_verified' => true]];
        yield 'GitHub sends none'                     => [['provider' => 'github', 'email' => '']];
        yield 'Google does not call it confirmed'     => [['provider' => 'google', 'email' => 'alice@example.test', 'email_verified' => false]];
        yield 'a token without the claim'             => [['provider' => 'google', 'email' => 'alice@example.test']];
        yield 'a confirmed one on the reserved domain' => [['provider' => 'google', 'email' => 'odd@noreply.bcc.local', 'email_verified' => true]];
    }

    /**
     * Nobody confirmed the address, so the answer carries no reason: not for
     * the address, and not for the handle, which is checked first.
     *
     * @param array<string, mixed> $token
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('addressesNobodyConfirmed')]
    public function testWithoutAConfirmedAddressTheRefusalCarriesNoReason(array $token): void
    {
        self::member('alice', 'alice@example.test');
        AuthSupport::storeOauthProviderToken('typed', $token + ['provider_id' => 'p-1', 'display_name' => 'Birdie']);

        self::assertSame(self::taken('That handle is already taken.', null), self::refusal('alice', 'typed', 'alice@example.test'));
        self::assertSame(self::taken('An account with that email already exists.', null), self::refusal('birdie', 'typed', 'alice@example.test'));

        // Renamed since: the member's sign-up login still has that name.
        $GLOBALS['__bcc_ph']['meta'][901][HandleService::META_HANDLE] = 'renamed';
        self::assertSame(self::taken('That handle is already taken.', null), self::refusal('alice', 'typed', 'free@example.test'));
    }

    /** The provider account itself belongs to a member: neither of the two is the reason. */
    public function testAProviderAccountThatIsAlreadyLinkedCarriesNoReason(): void
    {
        self::githubToken();
        self::otherMemberHolds('github', '4242');

        [$status, $error] = self::refusal('newcomer');

        self::assertSame(409, $status);
        self::assertSame('bcc_conflict', $error['code']);
        self::assertArrayNotHasKey('data', $error);
    }

    // ── F-458: the reserved placeholder domain is never an account's address ──

    /** @return array{status: int, data: array<string, mixed>, code: string} */
    private static function completeTyping(string $token, string $handle, string $typedEmail): array
    {
        $resp = (new OAuthController())->oauthComplete(new \WP_REST_Request([
            'provider_token' => $token,
            'handle' => $handle,
            'email' => $typedEmail,
            'eligibility_token' => AuthSupport::issueSignupEligibilityToken(),
        ]));
        $body = $resp->get_data();
        return [
            'status' => $resp->get_status(),
            'data'   => is_array($body) ? (array) ($body['data'] ?? []) : [],
            'code'   => is_array($body) ? (string) ($body['error']['code'] ?? '') : '',
        ];
    }

    public function testATypedAddressOnTheReservedDomainIsRefusedAndNoAccountIsMade(): void
    {
        AuthSupport::storeOauthProviderToken('x-token', [
            'provider' => 'twitter', 'provider_id' => 'x-1', 'email' => '', 'display_name' => 'Birdie',
        ]);

        $res = self::completeTyping('x-token', 'birdie', 'birdie@NoReply.BCC.Local');

        self::assertSame(422, $res['status']);
        self::assertSame('bcc_invalid_email', $res['code']);
        self::assertSame([], $GLOBALS['__bcc_ph']['users'], 'no account');
    }

    /**
     * A provider address on the reserved domain is not used, and the typed
     * address that replaces it is never taken as provider-verified, whatever
     * the provider's claim said.
     */
    public function testAProviderAddressOnTheReservedDomainFallsBackToAnUnverifiedTypedOne(): void
    {
        AuthSupport::storeOauthProviderToken('odd-token', [
            'provider' => 'google', 'provider_id' => 'google-odd', 'email' => 'odd@noreply.bcc.local',
            'email_verified' => true, 'display_name' => 'Odd',
        ]);

        $res = self::completeTyping('odd-token', 'oddone', 'odd@example.test');

        self::assertSame(201, $res['status']);
        $id = (int) $res['data']['user_id'];
        self::assertSame('odd@example.test', $GLOBALS['__bcc_ph']['meta'][$id]['bcc_pending_signup_email'] ?? null);
        self::assertStringStartsWith('signup-', $GLOBALS['__bcc_ph']['users'][$id]['email'], 'a stand-in address until then');
        self::assertSame('0', $GLOBALS['__bcc_ph']['meta'][$id][AuthSupport::META_EMAIL_VERIFIED] ?? null, 'the typed address still has to be proven');
    }
}
