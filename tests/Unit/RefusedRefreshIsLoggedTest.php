<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\REST\Auth\SessionController;
use BCC\Trust\Core\Support\JwtToken;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * POST /auth/refresh: a refused renewal can be seen in the log.
 *
 *   - each refusal is counted per kind and UTC hour, and one line stands for
 *     many: at the 1st, 10th, 100th and 1,000th of a kind;
 *   - a sign-in that ended is normal (audit); a limit, a state that can't be
 *     read or written and a missing handle are worth a warning;
 *   - the line never carries the member, an address or anything of the token;
 *   - the answers are the ones the route gave before.
 *
 * Runs the REAL SessionController, JwtToken and bcc-core DegradationMetrics.
 *
 * ## Isolation
 * Subprocess-only; load() requires the counter first, then
 * tests/Stubs/auth-session-stubs.php and tests/Stubs/account-prehijack-stubs.php.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RefusedRefreshIsLoggedTest extends TestCase
{
    private const USER    = 8147;
    private const MESSAGE = '[bcc-trust] sign-in renewal refused';

    private static function load(?string $counter = null): void
    {
        require_once $counter ?? CoreSibling::require('src/Observability/DegradationMetrics.php');
        require_once __DIR__ . '/../Stubs/auth-session-stubs.php';
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';
        $GLOBALS['__bcc_ph'] = [
            'users'      => [self::USER => ['email' => 'u@example.com', 'login' => 'u8147', 'display' => 'U']],
            'meta'       => [self::USER => ['bcc_handle' => 'handle8147']],
            'transients' => [],
            'mail'       => [],
            'actions'    => [],
            'options'    => [],
        ];
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';

            /** @param array<int, mixed> $args */
            public function __call(string $name, array $args): never
            {
                throw new \RuntimeException('no database in unit tests');
            }
        };
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
    }

    private static function refresh(?string $authorization): \WP_REST_Response
    {
        $req = new \WP_REST_Request([]);
        if ($authorization !== null) {
            $req->set_header('Authorization', $authorization);
        }

        return (new SessionController())->refresh($req);
    }

    /** @return list<array{0: string, 1: string, 2: int}> level, kind, count of every line about a refused renewal */
    private static function lines(): array
    {
        $out = [];
        foreach (['audit' => 'audit_log', 'warning' => 'log_warnings', 'info' => 'log_info'] as $level => $key) {
            foreach ($GLOBALS['__bcc_ph'][$key] ?? [] as [$message, $context]) {
                if ($message === self::MESSAGE) {
                    self::assertSame(['kind', 'this_hour'], array_keys($context));
                    $out[] = [$level, $context['kind'], $context['this_hour']];
                }
            }
        }

        return $out;
    }

    /** A token as JwtToken signs it, with claims changed. @param array<string, mixed> $claims */
    private static function tokenWith(array $claims): string
    {
        [$head, $body] = explode('.', JwtToken::encodeNewSession(self::USER, 'handle8147'));
        $b64     = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $payload = json_decode((string) base64_decode(strtr($body, '-_', '+/')), true);
        $body    = $b64((string) json_encode($claims + $payload));

        return "{$head}.{$body}." . $b64(hash_hmac('sha256', "{$head}.{$body}", wp_salt('auth'), true));
    }

    /** @return iterable<string, array{string, string, int, string, string}> kind, level, status, code, message */
    public static function refusals(): iterable
    {
        $refused = 'Token cannot be refreshed.';
        yield 'ended too long ago'        => ['ended', 'audit', 401, 'bcc_unauthorized', $refused];
        yield 'signed out'                => ['signed_out', 'audit', 401, 'bcc_unauthorized', $refused];
        yield 'switched off'              => ['switched_off', 'audit', 401, 'bcc_unauthorized', $refused];
        yield 'renewed before'            => ['replaced', 'audit', 401, 'bcc_unauthorized', $refused];
        yield 'not a token of ours'       => ['invalid', 'audit', 401, 'bcc_unauthorized', $refused];
        yield 'suspended'                 => ['suspended', 'audit', 403, 'bcc_forbidden', 'Your account is suspended. Sign in again to browse read-only.'];
        yield 'no header'                 => ['no_token', 'audit', 401, 'bcc_unauthorized', 'Bearer token required.'];
        yield 'an empty bearer'           => ['no_token empty', 'audit', 401, 'bcc_unauthorized', 'Bearer token required.'];
        yield 'too many'                  => ['limited', 'warning', 429, 'bcc_rate_limited', 'Too many refresh attempts.'];
        yield 'state not readable'        => ['unavailable', 'warning', 503, 'bcc_unavailable', 'Your session could not be checked just now. Please try again.'];
        yield 'old token not switched off' => ['unavailable late', 'warning', 503, 'bcc_unavailable', 'Your session could not be checked just now. Please try again.'];
        yield 'no handle'                 => ['no_handle', 'warning', 409, 'bcc_invalid_state', 'Account is missing a handle — re-login required.'];
    }

    #[DataProvider('refusals')]
    public function testEachRefusalLeavesOneLineOfItsKindAndAnswersAsBefore(string $case, string $level, int $status, string $code, string $message): void
    {
        self::load();
        $token = JwtToken::encodeNewSession(self::USER, 'handle8147');
        switch ($case) {
            case 'ended':
                $token = self::tokenWith(['exp' => time() - 3 * 86400]);
                break;
            case 'signed_out':
                JwtToken::logOut(JwtToken::decode($token)['payload']);
                break;
            case 'switched_off':
                JwtToken::revokeAllForUser(self::USER);
                break;
            case 'replaced':
                JwtToken::retireAfterRefresh(JwtToken::decode($token)['payload']);
                foreach ($GLOBALS['__bcc_ph']['meta'][self::USER][JwtToken::RETIRED_META_KEY] as &$entry) {
                    $entry['from'] = time() - 1;
                }
                unset($entry);
                break;
            case 'invalid':
                $token = substr($token, 0, -6) . 'AAAAAA';
                break;
            case 'suspended':
                JwtToken::revokeAllForUser(self::USER);
                $GLOBALS['__bcc_susp'] = [self::USER => true];
                break;
            case 'limited':
                $GLOBALS['__bcc_ph']['throttle_deny'] = true;
                break;
            case 'unavailable':
                $GLOBALS['__bcc_token_state'] = ['reads' => [], 'fail' => true];
                break;
            case 'unavailable late':
                $GLOBALS['__bcc_token_state'] = ['reads' => [], 'fail_from' => 2];
                break;
            case 'no_handle':
                unset($GLOBALS['__bcc_ph']['meta'][self::USER]['bcc_handle']);
                break;
        }
        $header = match ($case) {
            'no_token'       => null,
            'no_token empty' => 'Bearer  ',
            default          => 'Bearer ' . $token,
        };

        $answer = self::refresh($header);

        self::assertSame($status, $answer->get_status());
        $error = $answer->get_data()['error'] ?? [];
        self::assertSame([$code, $message], [$error['code'] ?? null, $error['message'] ?? null]);
        self::assertSame([[$level, explode(' ', $case)[0], 1]], self::lines());

        $written = (string) json_encode([
            array_filter($GLOBALS['__bcc_ph']['audit_log'] ?? [], static fn (array $l): bool => $l[0] === self::MESSAGE),
            array_filter($GLOBALS['__bcc_ph']['log_warnings'] ?? [], static fn (array $l): bool => $l[0] === self::MESSAGE),
        ]);
        foreach ([(string) self::USER, '203.0.113.7', ...explode('.', $token)] as $private) {
            self::assertStringNotContainsString($private, $written);
        }
    }

    public function testARenewalThatWorksLeavesNoSuchLine(): void
    {
        self::load();

        self::assertSame(200, self::refresh('Bearer ' . JwtToken::encodeNewSession(self::USER, 'handle8147'))->get_status());

        self::assertSame([], self::lines());
    }

    public function testOneLineStandsForManyAndEachKindCountsAlone(): void
    {
        self::load();
        for ($i = 0; $i < 120; $i++) {
            self::refresh(null);
        }
        self::refresh('Bearer not.a.token');

        self::assertSame(
            [['audit', 'no_token', 1], ['audit', 'no_token', 10], ['audit', 'no_token', 100], ['audit', 'invalid', 1]],
            self::lines()
        );
    }

    /** The 1,000th is the last line of the hour. */
    public function testAfterAThousandTheHourIsQuiet(): void
    {
        self::load();
        $GLOBALS['__bcc_ph']['transients']['bcc_deg_auth_refresh_refused_no_token_' . gmdate('YmdH')] = 998;
        self::refresh(null);
        self::assertSame([], self::lines(), 'the 999th');
        for ($i = 0; $i < 50; $i++) {
            self::refresh(null);
        }

        self::assertSame([['audit', 'no_token', 1000]], self::lines());
    }

    /** Two at the same moment: the counter jumps over the step, the line still comes. */
    public function testAStepIsNeverSkipped(): void
    {
        self::load(__DIR__ . '/../Stubs/degradation-metrics-two-at-once-stub.php');
        for ($i = 0; $i < 6; $i++) {
            self::refresh(null);
        }

        self::assertSame([['audit', 'no_token', 2], ['audit', 'no_token', 10]], self::lines());
    }

    /** Every reason JwtToken can give has a kind that exists. */
    public function testEveryReasonOfTheTokenHasAKind(): void
    {
        self::load();
        $kindOf = new \ReflectionMethod(SessionController::class, 'refusedRefreshKind');
        $kinds  = [];
        foreach ((new \ReflectionClass(JwtToken::class))->getConstants() as $name => $value) {
            if (str_starts_with($name, 'ERR_')) {
                $kinds[$name] = $kindOf->invoke(null, $value);
                self::assertArrayHasKey($kinds[$name], SessionController::REFUSED_REFRESH_KINDS, $name);
            }
        }

        self::assertGreaterThan(10, count($kinds));
        self::assertSame(
            ['ERR_EXPIRED' => 'ended', 'ERR_REVOKED' => 'switched_off', 'ERR_LOGGED_OUT' => 'signed_out', 'ERR_SUPERSEDED' => 'replaced', 'ERR_CUT_OFF' => 'switched_off'],
            array_filter($kinds, static fn (string $kind): bool => $kind !== 'invalid')
        );
    }

    /** A new way to refuse can't be added without its line. */
    public function testRefreshHasNoOtherWayToRefuse(): void
    {
        self::load();
        $method = new \ReflectionMethod(SessionController::class, 'refresh');
        $source = array_slice((array) file((string) $method->getFileName()), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1);
        $code   = '';
        foreach (token_get_all('<?php ' . implode('', $source)) as $t) {
            $code .= is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $t[1]) : $t;
        }

        self::assertSame(1, substr_count($code, 'return $response;'));
        self::assertSame(substr_count($code, 'return ') - 1, substr_count($code, 'return self::refusedRefresh('));
    }
}
