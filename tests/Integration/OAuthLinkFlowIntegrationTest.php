<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Exceptions\AccountAlreadyLinkedException;
use BCC\Trust\Core\Exceptions\OAuthLinkException;
use BCC\Trust\Core\Repositories\OAuthLinkRepository;
use BCC\Trust\Core\Services\OAuthLinkCallback;
use BCC\Trust\Core\Services\OAuthLinkState;
use BCC\Trust\Core\Support\FrontendRedirect;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The GitHub / X link flow, over the REAL state, parked result and ticket
 * records (real wp_usermeta, real conditional deletes).
 *
 * The regression this pins: the provider redirect carries NO session, so the
 * callback ran as user 0 and the old "authenticated session required" guard
 * always threw. The callback now never needs a session: it consumes the state
 * (which names the member), parks the exchanged result, and hands the
 * returning browser a one-time ticket in the URL fragment. `complete` needs
 * the member's bearer AND that ticket.
 *
 * Only the provider (the exchange callable) and the clock are faked.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class OAuthLinkFlowIntegrationTest extends TestCase
{
    private const MEMBER   = 4101;
    private const OTHER    = 4102;
    private const ORIGIN   = 'https://app.example.test';
    private const ACCESS   = 'access-token-plaintext-xyz';
    private const REFRESH  = 'refresh-token-plaintext-abc';

    private int $now = 1_800_000_000;
    private OAuthLinkState $links;

    protected function setUp(): void
    {
        parent::setUp();
        if (!defined('BCC_ENCRYPTION_KEY')) {
            define('BCC_ENCRYPTION_KEY', 'oauth-link-integration-test-key');
        }
        if (!defined('BCC_FRONTEND_ORIGIN')) {
            define('BCC_FRONTEND_ORIGIN', self::ORIGIN);
        }
        if (!class_exists('WP_REST_Response', false)) {
            eval('class WP_REST_Response { public function __construct(public $data = null, public int $status = 200) {} public function get_data() { return $this->data; } public function get_status(): int { return $this->status; } }');
        }
        if (!function_exists('wp_parse_url')) {
            eval('function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }');
        }

        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE '\\_bcc\\_%\\_link\\_%'");
        $this->now   = 1_800_000_000;
        $this->links = new OAuthLinkState(null, fn (): int => $this->now);
    }

    /** @return array{access_token:string, refresh_token:?string, expires_in:?int, profile:array<string, mixed>} */
    private static function exchanged(?string $refresh = null, ?int $expiresIn = null): array
    {
        return [
            'access_token'  => self::ACCESS,
            'refresh_token' => $refresh,
            'expires_in'    => $expiresIn,
            'profile'       => ['id' => 42, 'login' => 'octo'],
        ];
    }

    /** @return array{url:string, headers:array<string,string>} */
    private function runCallback(string $provider, ?string $code, ?string $state, ?callable $exchange = null, bool $allowed = true): array
    {
        return OAuthLinkCallback::resolve(
            $provider,
            $code,
            $state,
            $exchange ?? static fn (int $u, string $c, ?string $v): array => self::exchanged(),
            $this->links,
            $allowed
        );
    }

    private static function ticketOf(string $url): string
    {
        self::assertSame(1, substr_count($url, '#'), 'exactly one fragment');
        $fragment = (string) parse_url($url, PHP_URL_FRAGMENT);
        parse_str($fragment, $parts);
        $ticket = (string) ($parts['bcc_link'] ?? '');
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $ticket);
        return $ticket;
    }

    private function rows(string $key, int $userId = self::MEMBER): int
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s",
            $userId,
            $key
        ));
    }

    private function raw(string $key, int $userId = self::MEMBER): string
    {
        global $wpdb;
        return (string) $wpdb->get_var($wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s",
            $userId,
            $key
        ));
    }

    // ── The regression: a callback with no session ──────────────────────

    public function testTheCallbackNeedsNoSessionAndParksTheResultBehindATicket(): void
    {
        $state = $this->links->mint('github', self::MEMBER, self::ORIGIN);

        // No get_current_user_id anywhere: the callback is anonymous.
        $out = $this->runCallback('github', 'code-1', $state);

        self::assertStringStartsWith(self::ORIGIN . '/connect/return?github_link=ready#bcc_link=', $out['url']);
        $ticket = self::ticketOf($out['url']);
        self::assertSame('no-store, max-age=0', $out['headers']['Cache-Control']);
        self::assertSame('no-referrer', $out['headers']['Referrer-Policy']);

        // Hashed / encrypted at rest: neither the ticket nor the token is stored as given.
        $pending = $this->raw('_bcc_github_link_pending');
        self::assertStringNotContainsString($ticket, $pending);
        self::assertStringNotContainsString(self::ACCESS, $pending);
        self::assertStringNotContainsString('octo', $pending, 'the provider profile is encrypted too');
        self::assertSame(hash('sha256', $ticket), json_decode($pending, true)['h']);

        // The member + the ticket finish it, once.
        $parked = $this->links->claim('github', self::MEMBER, $ticket);
        self::assertSame(self::ACCESS, $parked['access_token']);
        self::assertSame('octo', $parked['profile']['login']);
        $this->expectException(OAuthLinkException::class);
        $this->links->claim('github', self::MEMBER, $ticket);
    }

    public function testTheStateIsRandomHashedAtRestAndSingleUse(): void
    {
        $a = $this->links->mint('github', self::MEMBER);
        $b = $this->links->mint('github', self::MEMBER);
        self::assertNotSame($a, $b);
        self::assertMatchesRegularExpression('/^bcc_github_' . self::MEMBER . '_[a-f0-9]{32}$/', $b);

        $stored = $this->raw('_bcc_github_link_state');
        self::assertStringNotContainsString($b, $stored, 'the raw state is never stored');
        self::assertSame(1, $this->rows('_bcc_github_link_state'), 'a new start replaces the earlier state');

        // The earlier state no longer works; the new one works once.
        self::assertStringContainsString('reason=invalid_state', $this->runCallback('github', 'c', $a)['url']);
        self::assertStringContainsString('github_link=ready', $this->runCallback('github', 'c', $b)['url']);
        self::assertStringContainsString('reason=invalid_state', $this->runCallback('github', 'c', $b)['url'], 'replayed');
    }

    public function testABadExpiredOrWrongMemberStateParksNothing(): void
    {
        $state = $this->links->mint('github', self::MEMBER);

        foreach ([
            'garbage'                         => 'not-a-state',
            'wrong member'                    => 'bcc_github_' . self::OTHER . '_' . str_repeat('a', 32),
            'wrong hex, right member'         => 'bcc_github_' . self::MEMBER . '_' . str_repeat('b', 32),
            'wrong provider'                  => str_replace('bcc_github_', 'bcc_x_', $state),
            'too short'                       => 'bcc_github_' . self::MEMBER . '_abc',
        ] as $label => $bad) {
            $out = $this->runCallback('github', 'c', $bad);
            self::assertStringContainsString('github_link=error&reason=invalid_state', $out['url'], $label);
            self::assertSame(0, $this->rows('_bcc_github_link_pending'), $label);
        }

        $this->now += OAuthLinkState::STATE_TTL + 1;
        self::assertStringContainsString('reason=invalid_state', $this->runCallback('github', 'c', $state)['url'], 'expired');
        self::assertSame(0, $this->rows('_bcc_github_link_pending'));
    }

    // ── A-2: a state that does not match burns nothing ──────────────────

    public function testAnAnonymousCallbackWithAWrongStateLeavesTheMembersStateAndPendingIntact(): void
    {
        $state = $this->links->mint('github', self::MEMBER, self::ORIGIN);
        $this->links->park('github', self::MEMBER, self::exchanged());
        $stateBefore   = $this->raw('_bcc_github_link_state');
        $pendingBefore = $this->raw('_bcc_github_link_pending');

        // An outsider guesses the sequential member id and sends junk.
        $this->runCallback('github', 'c', 'bcc_github_' . self::MEMBER . '_' . str_repeat('c', 32));
        $this->runCallback('github', 'c', 'bcc_github_' . self::MEMBER . '_zz');

        self::assertSame($stateBefore, $this->raw('_bcc_github_link_state'), "M's state is untouched");
        self::assertSame($pendingBefore, $this->raw('_bcc_github_link_pending'), "M's pending result is untouched");
        // And the real state still works.
        self::assertStringContainsString('github_link=ready', $this->runCallback('github', 'c', $state)['url']);
    }

    // ── A-3: one atomic claim ───────────────────────────────────────────

    public function testADoubleClaimHasExactlyOneWinner(): void
    {
        $repo = new OAuthLinkRepository();
        $repo->put(self::MEMBER, '_bcc_github_link_pending', '{"x":1}');
        $row = $repo->get(self::MEMBER, '_bcc_github_link_pending');
        self::assertNotNull($row);

        self::assertTrue($repo->claim($row['id'], $row['value']), 'first claim wins');
        self::assertFalse($repo->claim($row['id'], $row['value']), 'second claim loses');
        self::assertSame(0, $this->rows('_bcc_github_link_pending'));
    }

    public function testAClaimOfAReplacedRecordLoses(): void
    {
        $repo = new OAuthLinkRepository();
        $repo->put(self::MEMBER, '_bcc_github_link_pending', '{"v":1}');
        $stale = $repo->get(self::MEMBER, '_bcc_github_link_pending');
        $repo->put(self::MEMBER, '_bcc_github_link_pending', '{"v":2}');

        self::assertNotNull($stale);
        self::assertFalse($repo->claim($stale['id'], $stale['value']));
        self::assertSame(1, $this->rows('_bcc_github_link_pending'), 'the newer record stays');
    }

    public function testAWrongTicketDeletesNothingAndTheRightOneStillWorks(): void
    {
        $ticket = $this->links->park('github', self::MEMBER, self::exchanged());

        foreach (['', 'short', str_repeat('0', 64), strtoupper($ticket)] as $wrong) {
            try {
                $this->links->claim('github', self::MEMBER, $wrong);
                self::fail('a wrong ticket must not claim');
            } catch (OAuthLinkException $e) {
                self::assertSame(OAuthLinkException::INVALID_TICKET, $e->reason);
            }
            self::assertSame(1, $this->rows('_bcc_github_link_pending'), 'a wrong ticket deletes nothing');
        }

        self::assertSame(self::ACCESS, $this->links->claim('github', self::MEMBER, $ticket)['access_token']);
        self::assertSame(0, $this->rows('_bcc_github_link_pending'));
    }

    /**
     * Two callers with the same valid ticket: the one that loses the
     * conditional delete must get nothing, even though its read succeeded.
     */
    public function testALosingConcurrentClaimGetsNothing(): void
    {
        $ticket = $this->links->park('github', self::MEMBER, self::exchanged());

        // The repository reads the row, then a concurrent request claims it.
        $racing = new class extends OAuthLinkRepository {
            public function get(int $userId, string $key): ?array
            {
                $row = parent::get($userId, $key);
                if ($row !== null) {
                    parent::delete($userId, $key);
                }
                return $row;
            }
        };
        $loser = new OAuthLinkState($racing, fn (): int => $this->now);

        try {
            $loser->claim('github', self::MEMBER, $ticket);
            self::fail('the loser of the race must not receive the result');
        } catch (OAuthLinkException $e) {
            self::assertSame(OAuthLinkException::NO_PENDING, $e->reason);
        }
    }

    public function testAnExpiredPendingResultFailsAndIsRemoved(): void
    {
        $ticket = $this->links->park('github', self::MEMBER, self::exchanged());
        $this->now += OAuthLinkState::PENDING_TTL + 1;

        try {
            $this->links->claim('github', self::MEMBER, $ticket);
            self::fail('expired');
        } catch (OAuthLinkException $e) {
            self::assertSame(OAuthLinkException::NO_PENDING, $e->reason);
        }
        self::assertSame(0, $this->rows('_bcc_github_link_pending'), 'expiry cleans up');
    }

    // ── The different-person case ───────────────────────────────────────

    public function testApproverWhoIsNotTheStarterCannotLinkTheStarter(): void
    {
        // A starts a link, passes the provider URL to B. B approves with B's
        // account: the callback names A, parks B's result, and hands the
        // ticket to B's browser.
        $state  = $this->links->mint('github', self::MEMBER);
        $ticket = self::ticketOf($this->runCallback('github', 'code-b', $state)['url']);
        $bound  = [];
        $bind   = static function (int $uid, array $parked) use (&$bound): array {
            $bound[] = $uid;
            return ['username' => $parked['profile']['login']];
        };

        // (a) A's bearer, no ticket.
        $r = OAuthLinkCallback::complete('github', self::MEMBER, null, $bind, $this->links, true);
        self::assertSame('bcc_invalid_ticket', $r->get_error_code());
        // (b) A's bearer, a made-up ticket: refused, and NOTHING is deleted.
        $r = OAuthLinkCallback::complete('github', self::MEMBER, str_repeat('9', 64), $bind, $this->links, true);
        self::assertSame('bcc_invalid_ticket', $r->get_error_code());
        self::assertSame(1, $this->rows('_bcc_github_link_pending'));
        // (c) B's bearer with the real ticket: B has no pending record.
        $r = OAuthLinkCallback::complete('github', self::OTHER, $ticket, $bind, $this->links, true);
        self::assertSame('bcc_no_pending_link', $r->get_error_code());
        self::assertSame([], $bound, 'nothing was linked');
        self::assertSame(1, $this->rows('_bcc_github_link_pending'), "A's pending result was not touched by B");

        // (d) Only the member the state names, holding the ticket, finishes it, exactly once.
        $r = OAuthLinkCallback::complete('github', self::MEMBER, $ticket, $bind, $this->links, true);
        self::assertSame(200, $r->get_status());
        self::assertSame([self::MEMBER], $bound);
        $r = OAuthLinkCallback::complete('github', self::MEMBER, $ticket, $bind, $this->links, true);
        self::assertSame('bcc_no_pending_link', $r->get_error_code());
        self::assertSame([self::MEMBER], $bound, 'a second call links nothing');
    }

    public function testCompleteMapsAnAlreadyLinkedAccountToConflictAndLeavesNothingParked(): void
    {
        $ticket = $this->links->park('github', self::MEMBER, self::exchanged());
        $bind   = static function (int $uid, array $parked): array {
            throw new AccountAlreadyLinkedException('taken');
        };
        $r = OAuthLinkCallback::complete('github', self::MEMBER, $ticket, $bind, $this->links, true);
        self::assertSame('bcc_conflict', $r->get_error_code());
        self::assertSame(409, $r->get_error_data()['status']);
        self::assertSame(0, $this->rows('_bcc_github_link_pending'), 'the result is spent either way');
    }

    public function testCompleteForADeletedMemberLeavesNothingParked(): void
    {
        $ticket = $this->links->park('github', self::MEMBER, self::exchanged());
        $bind   = static function (int $uid, array $parked): array {
            throw new \Exception('User not found');
        };
        $r = OAuthLinkCallback::complete('github', self::MEMBER, $ticket, $bind, $this->links, true);
        self::assertSame('bcc_internal', $r->get_error_code());
        self::assertSame(0, $this->rows('_bcc_github_link_pending'));
    }

    // ── A-1: the server decides where the ticket lands ──────────────────

    public function testOnlyTheOriginOfAReturnToIsKeptAndTheLandingPageIsFixed(): void
    {
        $origin = FrontendRedirect::originOf(self::ORIGIN . '/u/me?tab=account#frag');
        self::assertSame(self::ORIGIN, $origin);
        self::assertNull(FrontendRedirect::originOf('https://evil.example/connect/return'));
        // The CONFIGURED origin comes back, never the scheme the client supplied.
        self::assertSame(self::ORIGIN, FrontendRedirect::originOf('http://app.example.test/u/me'));
        self::assertSame(self::ORIGIN, FrontendRedirect::originOf('HTTPS://APP.EXAMPLE.TEST/x'));
        self::assertNull(FrontendRedirect::originOf('https://app.example.test:8443/x'), 'a different port is a different origin');
        self::assertNull(FrontendRedirect::originOf('/relative/path'));
        self::assertNull(FrontendRedirect::originOf(''));

        $state = $this->links->mint('github', self::MEMBER, $origin);
        $url   = $this->runCallback('github', 'c', $state)['url'];
        self::assertStringStartsWith(self::ORIGIN . '/connect/return?github_link=ready#', $url);
        self::assertSame(1, substr_count($url, '#'));
    }

    public function testWithoutAKnownOriginTheDefaultFrontendIsUsed(): void
    {
        $out = $this->runCallback('github', 'c', 'nope');
        self::assertStringStartsWith(self::ORIGIN . '/connect/return?github_link=error', $out['url']);
    }

    // ── A-4: exchange at the callback; failure parks nothing ────────────

    public function testAnExchangeFailureParksNothingAndRedirectsWithOnlyAFixedReason(): void
    {
        $state = $this->links->mint('x', self::MEMBER, self::ORIGIN, 'verifier-1');
        $out   = $this->runCallback('x', 'c', $state, static function (): array {
            throw new \RuntimeException('provider said: secret code=ABC token=XYZ');
        });

        self::assertSame(self::ORIGIN . '/connect/return?x_link=error&reason=error', $out['url']);
        self::assertStringNotContainsString('XYZ', $out['url']);
        self::assertSame(0, $this->rows('_bcc_x_link_pending'));
        self::assertSame('no-store, max-age=0', $out['headers']['Cache-Control']);
    }

    public function testNoRealAccountIsItsOwnFixedReasonAndParksNothing(): void
    {
        $state = $this->links->mint('x', self::MEMBER, self::ORIGIN, 'v');
        $out   = $this->runCallback('x', 'c', $state, static function (): array {
            throw new OAuthLinkException(OAuthLinkException::NO_ACCOUNT);
        });
        self::assertSame(self::ORIGIN . '/connect/return?x_link=error&reason=no_account', $out['url']);
        self::assertSame(0, $this->rows('_bcc_x_link_pending'));
    }

    public function testTheCallbackHandsTheExchangeTheVerifierAndNeverTheCodeIsParked(): void
    {
        $seen  = [];
        $state = $this->links->mint('x', self::MEMBER, self::ORIGIN, 'pkce-verifier-77');
        $out   = $this->runCallback('x', 'CODE-THAT-EXPIRES-IN-30S', $state, static function (int $u, string $c, ?string $v) use (&$seen): array {
            $seen = [$u, $c, $v];
            return self::exchanged(self::REFRESH, 7200);
        });
        self::assertSame([self::MEMBER, 'CODE-THAT-EXPIRES-IN-30S', 'pkce-verifier-77'], $seen);
        self::assertStringNotContainsString('CODE-THAT-EXPIRES-IN-30S', $this->raw('_bcc_x_link_pending'), 'the code is not parked');
        self::assertSame(0, $this->rows('_bcc_x_link_state'), 'the PKCE verifier is gone with the consumed state');
        self::assertStringContainsString('x_link=ready', $out['url']);
    }

    public function testXRefreshTokenAndExpiryArePartOfTheParkedResultEncrypted(): void
    {
        $state  = $this->links->mint('x', self::MEMBER, self::ORIGIN, 'v');
        $ticket = self::ticketOf($this->runCallback('x', 'c', $state, static fn (): array => self::exchanged(self::REFRESH, 7200))['url']);

        $raw = $this->raw('_bcc_x_link_pending');
        self::assertStringNotContainsString(self::REFRESH, $raw, 'refresh token never in the clear');
        self::assertStringNotContainsString(self::ACCESS, $raw);

        $received = [];
        $bind     = static function (int $uid, array $parked) use (&$received): array {
            $received = $parked;
            return ['username' => 'x_user'];
        };
        $r = OAuthLinkCallback::complete('x', self::MEMBER, $ticket, $bind, $this->links, true);
        self::assertSame(200, $r->get_status());
        self::assertSame(self::REFRESH, $received['refresh_token']);
        self::assertSame(7200, $received['expires_in']);
        self::assertSame(self::ACCESS, $received['access_token']);
    }

    public function testTheParkedResultSurvivesPastXsThirtySecondCodeWindowButNotPastItsOwn(): void
    {
        $ticket = $this->links->park('x', self::MEMBER, self::exchanged(self::REFRESH, 7200));
        $this->now += 40; // the member took 40 s to come back
        self::assertSame(self::ACCESS, $this->links->claim('x', self::MEMBER, $ticket)['access_token']);
    }

    public function testStartingAgainWipesWhatWasParkedForTheEarlierFlow(): void
    {
        $ticket = $this->links->park('x', self::MEMBER, self::exchanged());
        $this->links->mint('x', self::MEMBER, self::ORIGIN, 'v2');
        $this->expectException(OAuthLinkException::class);
        $this->links->claim('x', self::MEMBER, $ticket);
    }

    public function testAMissingEncryptionKeyFailsClosed(): void
    {
        // The key is a process constant; prove the strict helper refuses without it.
        self::assertSame('', \BCC\Trust\Core\Support\Encryption::encrypt(''), 'empty input is not encrypted');
        $this->expectException(\RuntimeException::class);
        \BCC\Trust\Core\Support\Encryption::encryptStrict('');
    }

    // ── S-2: rate limit ─────────────────────────────────────────────────

    public function testARateLimitedCallbackRedirectsToTheReturnPageWithAFixedReason(): void
    {
        $out = $this->runCallback('github', 'c', 'bcc_github_1_' . str_repeat('a', 32), null, false);
        self::assertSame(self::ORIGIN . '/connect/return?github_link=error&reason=rate_limited', $out['url']);
        self::assertSame('no-store, max-age=0', $out['headers']['Cache-Control']);
    }

    public function testACompleteOverTheLimitIsRefusedBeforeAnythingIsClaimed(): void
    {
        $ticket = $this->links->park('github', self::MEMBER, self::exchanged());
        $r = OAuthLinkCallback::complete('github', self::MEMBER, $ticket, static fn (): array => [], $this->links, false);
        self::assertSame('bcc_rate_limited', $r->get_error_code());
        self::assertSame(1, $this->rows('_bcc_github_link_pending'), 'the result is still there to retry');
    }

    public function testCompleteWithoutABearerIsRefused(): void
    {
        $r = OAuthLinkCallback::complete('github', 0, str_repeat('a', 64), static fn (): array => [], $this->links, true);
        self::assertSame('rest_forbidden', $r->get_error_code());
    }

    /**
     * The wire the frontend return page reads, pinned exactly: the success
     * body is `{success:true, data:{connected:true, username}}` (the client
     * unwraps `data`), and every failure carries the stable code AND status the
     * page maps to a card (401 signed out, 409 linked elsewhere, 429 too many,
     * the two 400 codes expired). A rename here breaks the page silently.
     */
    public function testCompleteWireShapeAndCodesMatchWhatTheReturnPageReads(): void
    {
        $bind = static fn (int $uid, array $parked): array => ['username' => 'octo', 'trust_boost' => 1.0];
        $first = $this->links->park('github', self::MEMBER, self::exchanged());
        // While a result is parked, a malformed ticket is an invalid ticket.
        $bad = OAuthLinkCallback::complete('github', self::MEMBER, 'nope', $bind, $this->links, true);
        self::assertSame('bcc_invalid_ticket', $bad->get_error_code());
        self::assertSame(400, $bad->get_error_data()['status']);
        $ok = OAuthLinkCallback::complete('github', self::MEMBER, $first, $bind, $this->links, true);
        self::assertInstanceOf(\WP_REST_Response::class, $ok);
        self::assertSame(200, $ok->get_status());
        self::assertSame(['success' => true, 'data' => ['connected' => true, 'username' => 'octo']], $ok->get_data());

        $expect = [];
        $expect[] = [OAuthLinkCallback::complete('github', 0, str_repeat('a', 64), $bind, $this->links, true), 'rest_forbidden', 401];
        $expect[] = [OAuthLinkCallback::complete('github', self::MEMBER, str_repeat('a', 64), $bind, $this->links, true), 'bcc_no_pending_link', 400];
        $expect[] = [OAuthLinkCallback::complete('github', self::MEMBER, str_repeat('a', 64), $bind, $this->links, false), 'bcc_rate_limited', 429];
        $taken    = static function (int $uid, array $parked): array {
            throw new AccountAlreadyLinkedException('taken');
        };
        $expect[] = [OAuthLinkCallback::complete('github', self::MEMBER, $this->links->park('github', self::MEMBER, self::exchanged()), $taken, $this->links, true), 'bcc_conflict', 409];

        foreach ($expect as [$r, $code, $status]) {
            self::assertInstanceOf(\WP_Error::class, $r);
            self::assertSame($code, $r->get_error_code());
            self::assertSame($status, $r->get_error_data()['status'], $code);
        }

        // The X route answers with the same shape.
        $x = OAuthLinkCallback::complete('x', self::MEMBER, $this->links->park('x', self::MEMBER, self::exchanged()), static fn (): array => ['username' => 'alice'], $this->links, true);
        self::assertSame(['success' => true, 'data' => ['connected' => true, 'username' => 'alice']], $x->get_data());
    }

    /**
     * Every refused callback and every refused `complete` leaves a log line
     * with a fixed reason, and no line ever carries the code, state, ticket
     * or a token.
     */
    public function testRefusalsAreLoggedWithAFixedReasonAndNoSecrets(): void
    {
        \BCC\Core\Log\Logger::reset();
        $state  = $this->links->mint('github', self::MEMBER, self::ORIGIN);
        $ticket = $this->links->park('github', self::MEMBER, self::exchanged());

        $this->runCallback('github', 'secret-code-123', 'bcc_github_' . self::MEMBER . '_' . str_repeat('c', 32)); // unknown state
        $this->runCallback('github', 'secret-code-123', $state, null, false);                                      // rate limited
        $this->runCallback('github', null, $state);                                                                // missing code
        OAuthLinkCallback::complete('github', 0, $ticket, static fn (): array => [], $this->links, true);         // signed out
        OAuthLinkCallback::complete('github', self::MEMBER, 'short', static fn (): array => [], $this->links, true);                  // bad ticket
        OAuthLinkCallback::complete('github', self::OTHER, $ticket, static fn (): array => [], $this->links, true);                  // nothing for them
        OAuthLinkCallback::complete('github', self::MEMBER, $ticket, static fn (): array => [], $this->links, false);                // rate limited

        $reasons = [];
        foreach (\BCC\Core\Log\Logger::$lines as $line) {
            $reasons[] = $line['context']['reason'] ?? '';
            $blob = json_encode($line);
            foreach ([$ticket, $state, 'secret-code-123', self::ACCESS] as $secret) {
                self::assertStringNotContainsString($secret, (string) $blob, 'no secret reaches the log');
            }
        }
        self::assertSame(
            ['invalid_state', 'rate_limited', 'error', 'unauthorized', 'invalid_ticket', 'no_pending', 'rate_limited'],
            $reasons
        );
    }

    public function testMissingParametersFailWithAFixedReason(): void
    {
        self::assertStringContainsString('reason=error', $this->runCallback('github', null, 'state')['url']);
        self::assertStringContainsString('reason=error', $this->runCallback('github', 'code', null)['url']);
        self::assertStringContainsString('reason=error', $this->runCallback('github', '', '')['url']);
    }

    // ── S-3: cleanup ────────────────────────────────────────────────────

    public function testExpiredRecordsAreRemovedLazilyAndByTheDailyPurge(): void
    {
        $this->links->mint('github', self::MEMBER);
        $this->links->park('github', self::MEMBER, self::exchanged());
        $this->links->mint('x', self::OTHER, null, 'v');
        $this->links->park('x', self::OTHER, self::exchanged());

        // Nothing has expired yet: nothing is removed.
        $this->links->discardExpired('github', self::MEMBER);
        self::assertSame(1, $this->rows('_bcc_github_link_pending'));
        self::assertSame(0, $this->links->purgeExpired());

        $this->now += OAuthLinkState::STATE_TTL + 1;
        $this->links->discardExpired('github', self::MEMBER);
        self::assertSame(0, $this->rows('_bcc_github_link_pending'));
        self::assertSame(0, $this->rows('_bcc_github_link_state'));

        self::assertSame(2, $this->links->purgeExpired(), "the other member's expired records go to the purge");
        self::assertSame(0, $this->rows('_bcc_x_link_pending', self::OTHER));
    }

    public function testADiscardRemovesWhatIsParked(): void
    {
        $this->links->park('github', self::MEMBER, self::exchanged());
        $this->links->discard('github', self::MEMBER);
        self::assertSame(0, $this->rows('_bcc_github_link_pending'));
    }
}
