<?php
/**
 * One shared limit for password confirmations, and the password read from
 * the request body (the security review's two follow-ups on trust #934).
 *
 * AccountCredentialCheck::confirm() is the one place a password is
 * compared: the account changes (email, password, delete), the validator
 * step-up and Hall archive all confirm through it. So it counts every
 * password check, right or wrong, in ONE bucket per account, whatever the
 * purpose, and neither step-up keeps a limit of its own. `current_password`
 * is read from the JSON body or a form body, never the query string.
 *
 * These run the REAL AccountCredentialCheck against the account-flow doubles
 * (account-prehijack-stubs: a counting Throttle, the user and password
 * records). The step-ups' own tests (ValidatorStepUpServiceTest,
 * AdminHallArchiveTest) pin how each maps confirm()'s 429.
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\REST\AccountCredentialCheck as C;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PasswordConfirmSharedLimitTest extends TestCase
{
    private const USER     = 80;
    private const OTHER    = 81;
    private const PASSWORD = 'correct horse battery staple';
    private const BUCKET   = 'bcc_throttle_password_confirm_80';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/pending-email-stubs.php';
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';

        $GLOBALS['__bcc_ph'] = [
            'users'        => [
                self::USER  => ['email' => 'a@example.com', 'login' => 'a', 'display' => 'A'],
                self::OTHER => ['email' => 'b@example.com', 'login' => 'b', 'display' => 'B'],
            ],
            'meta'         => [],
            'transients'   => [],
            'mail'         => [],
            'actions'      => [],
            'options'      => [],
            'audit'        => [],
            'canary'       => [],
            'current_user' => self::USER,
            'passwords'    => [self::USER => self::PASSWORD, self::OTHER => self::PASSWORD],
            // Count per bucket, like the real limiter.
            'throttle_counting' => true,
        ];
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';

            /** @param array<int, mixed> $args */
            public function __call(string $name, array $args): never
            {
                throw new \RuntimeException('no database in unit tests');
            }
        };
    }

    /** @param array<string, mixed> $body */
    private static function request(array $body = [], array $query = []): \WP_REST_Request
    {
        $request = new \WP_REST_Request($body);
        $request->query = $query;
        return $request;
    }

    private static function errorCode(mixed $result): ?string
    {
        return $result instanceof \WP_REST_Response ? ($result->get_data()['error']['code'] ?? null) : null;
    }

    public function testABodyPasswordIsCheckedInTheAccountsOneBucket(): void
    {
        $result = C::confirm(self::request(['current_password' => self::PASSWORD]), self::USER, C::PURPOSE_VERIFY);

        self::assertSame(C::BY_PASSWORD, $result);
        self::assertSame([self::BUCKET], $GLOBALS['__bcc_ph']['throttle_keys']);
        self::assertSame(C::PASSWORD_LIMIT, $GLOBALS['__bcc_ph']['throttle_limits'][self::BUCKET]);
        self::assertSame(C::PASSWORD_WINDOW, $GLOBALS['__bcc_ph']['throttle_windows'][self::BUCKET]);
        self::assertSame([10, 900], [C::PASSWORD_LIMIT, C::PASSWORD_WINDOW], 'the step-ups\' numbers, now shared');
    }

    public function testAPasswordInTheQueryStringIsNotRead(): void
    {
        $result = C::confirm(self::request([], ['current_password' => self::PASSWORD]), self::USER, C::PURPOSE_VERIFY);

        self::assertInstanceOf(\WP_REST_Response::class, $result);
        self::assertSame(422, $result->get_status(), 'no password sent, as far as confirm() is concerned');
        self::assertSame([], $GLOBALS['__bcc_ph']['password_checks'] ?? [], 'never compared');
        self::assertNotContains(self::BUCKET, $GLOBALS['__bcc_ph']['throttle_keys'] ?? [], 'and never counted');
    }

    public function testBodyPasswordReadsTheBodyOnly(): void
    {
        self::assertSame('pw', C::bodyPassword(self::request(['current_password' => 'pw'])));
        self::assertNull(C::bodyPassword(self::request([], ['current_password' => 'pw'])), 'the query string');
        self::assertNull(C::bodyPassword(self::request(['current_password' => ['pw']])), 'not a string');
        self::assertNull(C::bodyPassword(self::request(['current_password' => null], ['current_password' => 'pw'])), 'the body answers, even when empty');
    }

    /** ⭐ Every purpose spends the same ten; the eleventh is refused before it is compared. */
    public function testEveryPurposeSharesTheLimitAndTheEleventhIsRefusedUncompared(): void
    {
        $purposes = [C::PURPOSE_VERIFY, C::PURPOSE_EMAIL_CHANGE, C::PURPOSE_PASSWORD_CHANGE, C::PURPOSE_ACCOUNT_DELETE];
        for ($i = 0; $i < C::PASSWORD_LIMIT; $i++) {
            $result = C::confirm(self::request(['current_password' => 'wrong']), self::USER, $purposes[$i % 4]);
            self::assertSame('bcc_invalid_request', self::errorCode($result), "attempt {$i}: a wrong password");
        }

        // The right password, the step-ups' purpose: refused anyway.
        $result = C::confirm(self::request(['current_password' => self::PASSWORD]), self::USER, C::PURPOSE_VERIFY);

        self::assertSame('bcc_rate_limited', self::errorCode($result));
        self::assertInstanceOf(\WP_REST_Response::class, $result);
        self::assertSame(429, $result->get_status());
        self::assertCount(C::PASSWORD_LIMIT, $GLOBALS['__bcc_ph']['password_checks'], 'the eleventh was never compared');
        self::assertSame([self::BUCKET], array_values(array_unique($GLOBALS['__bcc_ph']['throttle_keys'])), 'one bucket for all four purposes');
    }

    public function testAnotherAccountKeepsItsOwnLimit(): void
    {
        $GLOBALS['__bcc_ph']['throttle_hits'][self::BUCKET] = C::PASSWORD_LIMIT; // this account is spent

        self::assertSame('bcc_rate_limited', self::errorCode(C::confirm(self::request(['current_password' => self::PASSWORD]), self::USER, C::PURPOSE_VERIFY)));
        self::assertSame(C::BY_PASSWORD, C::confirm(self::request(['current_password' => self::PASSWORD]), self::OTHER, C::PURPOSE_VERIFY));
    }

    public function testRetryAfterIsThrottlesRecordElseTheWindow(): void
    {
        $GLOBALS['__bcc_ph']['throttle_last_denial'] = ['limit' => 10, 'window' => 900, 'at' => 1, 'retry_after' => 321];
        self::assertSame(321, C::passwordRetryAfter());

        unset($GLOBALS['__bcc_ph']['throttle_last_denial']);
        self::assertSame(C::PASSWORD_WINDOW, C::passwordRetryAfter());
    }

    /**
     * Source pins, so a later edit can't quietly bring back a second bucket
     * or a query-string read: the step-ups confirm through
     * AccountCredentialCheck and keep no password limit of their own, and
     * nothing under app/ reads `current_password` with get_param().
     */
    public function testNoStepUpKeepsItsOwnPasswordLimitAndNothingReadsThePasswordFromTheQuery(): void
    {
        $root = dirname(__DIR__, 2) . '/app';
        foreach (['Domain/Core/Services/AdminHallsService.php', 'Domain/Onchain/Services/ValidatorStepUpService.php'] as $file) {
            $src = (string) file_get_contents($root . '/' . $file);
            self::assertStringContainsString('AccountCredentialCheck::confirm(', $src, $file);
            self::assertStringContainsString('AccountCredentialCheck::bodyPassword(', $src, $file);
            self::assertDoesNotMatchRegularExpression('/(hall_archive|validator_step_up)_password/', $src, $file . ' keeps no password bucket of its own');
        }

        $readers = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f instanceof \SplFileInfo && $f->getExtension() === 'php'
                && preg_match("/get_param\(\s*['\"]current_password['\"]/", (string) file_get_contents($f->getPathname())) === 1) {
                $readers[] = substr($f->getPathname(), strlen($root) + 1);
            }
        }
        self::assertSame([], $readers, 'read current_password with AccountCredentialCheck::bodyPassword()');
    }
}
