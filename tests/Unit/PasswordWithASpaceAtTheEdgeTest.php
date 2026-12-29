<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\REST\Auth\PasswordAuthController;
use BCC\Trust\Core\REST\MyAccountEndpoint;
use BCC\Trust\Core\Security\CorePasswordPolicy;
use BCC\Trust\Core\Services\HandleService;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * WordPress stores a password without the spaces at its ends, but compares it
 * as it was typed. The stand-ins here do the same.
 */
#[CoversNothing]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PasswordWithASpaceAtTheEdgeTest extends TestCase
{
    private const ID     = 10;
    private const TYPED  = " correct horse battery \n";
    private const STORED = 'correct horse battery';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . (str_starts_with($this->name(), 'testSettings')
            ? '/../Stubs/pending-email-stubs.php'
            : '/../Stubs/handle-rename-identity-stubs.php');
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';
        require_once __DIR__ . '/../Stubs/breached-password-stubs.php';
        $GLOBALS['__bcc_hibp'] = ['calls' => [], 'metrics' => [], 'logs' => []];
        $GLOBALS['__bcc_ph']   = [
            'users'        => [self::ID => ['email' => 'alice@example.test', 'login' => AuthSupport::deriveLogin('alice'), 'display' => 'Alice']],
            'meta'         => [self::ID => [HandleService::META_HANDLE => 'alice', AuthSupport::META_EMAIL_VERIFIED => '1']],
            'passwords'    => [self::ID => self::STORED],
            'reset_keys'   => [self::ID => 'k'],
            'transients'   => [],
            'mail'         => [],
            'actions'      => [],
            'options'      => [],
            'audit'        => [],
            'canary'       => [],
            'deleted'      => [],
            'wallets'      => [],
            'current_user' => self::ID,
        ];
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public string $last_error = '';

            /** @param array<string, mixed> $where */
            public function delete(string $table, array $where): int
            {
                return 1;
            }

            /** @param array<int, mixed> $args */
            public function __call(string $name, array $args): never
            {
                throw new \RuntimeException('no database in unit tests');
            }
        };
    }

    /** @return array<string, array{string}> */
    public static function typedTheSame(): array
    {
        return [
            'as it was set, with the spaces' => [self::TYPED],
            'without them'                   => [self::STORED],
        ];
    }

    #[DataProvider('typedTheSame')]
    public function testSignInTakesIt(string $typed): void
    {
        self::assertSame(200, self::signIn($typed)->get_status());
    }

    public function testASpaceInsideStillCounts(): void
    {
        self::assertSame(401, self::signIn('correct horsebattery')->get_status());
    }

    /** Exactly what WordPress leaves out, so a no-break space stays. */
    public function testOnlyTheEndsAreTrimmedAndOnlyAsWordPressDoes(): void
    {
        self::assertSame('two  spaces inside', AuthSupport::typedPassword("\t two  spaces inside\r\n"));
        self::assertSame("\u{00A0}kept\u{00A0}", AuthSupport::typedPassword(" \u{00A0}kept\u{00A0} "));
        self::assertSame('', AuthSupport::typedPassword(null));
    }

    public function testSpacesAloneNeverSignIn(): void
    {
        $GLOBALS['__bcc_ph']['passwords'][self::ID] = ''; // what WordPress stores for a password of spaces

        self::assertSame(422, self::signIn('        ')->get_status());
    }

    public function testSignUpCountsTheLengthWithoutTheSpaces(): void
    {
        self::assertSame(400, self::signUp('    seven77    ')->get_status());
        self::assertCount(1, $GLOBALS['__bcc_ph']['users'], 'no account');
        self::assertSame(201, self::signUp('  eight888  ')->get_status());
        self::assertSame('eight888', end($GLOBALS['__bcc_ph']['passwords']));
        self::assertSame(201, self::signUp('  eight888  ')->get_status(), 'sent twice is the same sign-up');
        self::assertCount(2, $GLOBALS['__bcc_ph']['users']);
    }

    public function testResetCountsTheLengthWithoutTheSpaces(): void
    {
        self::assertSame(422, self::reset('        ')->get_status());
        self::assertSame(422, self::reset('   seven77   ')->get_status());
        self::assertSame(self::STORED, $GLOBALS['__bcc_ph']['passwords'][self::ID], 'unchanged');
        self::assertSame('k', $GLOBALS['__bcc_ph']['reset_keys'][self::ID] ?? null, 'the link still works');

        self::assertSame(200, self::reset(' a brand new password ')->get_status());
        self::assertSame(200, self::signIn(' a brand new password ')->get_status());
    }

    /** The list of leaked passwords holds no spaces at the ends either. */
    public function testALeakedPasswordIsFoundWithSpacesAroundIt(): void
    {
        $GLOBALS['__bcc_hibp']['response'] = [
            'response' => ['code' => 200],
            'body'     => substr(strtoupper(sha1('password123')), 5) . ":12\r\n",
        ];

        self::assertSame(422, self::signUp(' password123 ')->get_status());
        self::assertSame(422, self::reset(' password123 ')->get_status());
        self::assertSame('bcc_password_breached', CorePasswordPolicy::violation(' password123 ')['code'] ?? null);
    }

    public function testWordPresssOwnFormsCountTheSame(): void
    {
        self::assertSame('bcc_invalid_request', CorePasswordPolicy::violation('   seven77   ')['code'] ?? null);
        self::assertNull(CorePasswordPolicy::violation('  eight888  '));
    }

    #[DataProvider('typedTheSame')]
    public function testSettingsTakesTheCurrentPassword(string $typed): void
    {
        self::assertSame(200, self::change($typed, ' a brand new password ')->get_status());
        self::assertSame('a brand new password', $GLOBALS['__bcc_ph']['passwords'][self::ID]);
    }

    public function testSettingsCountsTheNewLengthWithoutTheSpaces(): void
    {
        foreach (['        ', '   seven77   '] as $new) {
            self::assertSame(422, self::change(self::STORED, $new)->get_status());
        }
        self::assertSame(self::STORED, $GLOBALS['__bcc_ph']['passwords'][self::ID], 'unchanged');
    }

    public function testSettingsNeverTakesSpacesAloneAsTheCurrentPassword(): void
    {
        $GLOBALS['__bcc_ph']['passwords'][self::ID] = '';

        self::assertSame(422, self::change('        ', 'a brand new password')->get_status());
        self::assertSame('', $GLOBALS['__bcc_ph']['passwords'][self::ID], 'unchanged');
    }

    private static function signIn(string $password): \WP_REST_Response
    {
        return (new PasswordAuthController())->login(new \WP_REST_Request(['identifier' => 'alice', 'password' => $password]));
    }

    private static function signUp(string $password): \WP_REST_Response
    {
        return (new PasswordAuthController())->signup(
            new \WP_REST_Request(['handle' => 'dana', 'email' => 'dana@example.test', 'password' => $password])
        );
    }

    private static function reset(string $password): \WP_REST_Response
    {
        return (new PasswordAuthController())->resetPassword(
            new \WP_REST_Request(['key' => 'k', 'login' => AuthSupport::deriveLogin('alice'), 'password' => $password])
        );
    }

    private static function change(string $current, string $new): \WP_REST_Response
    {
        return (new MyAccountEndpoint())->patchPassword(
            new \WP_REST_Request(['current_password' => $current, 'password' => $new])
        );
    }
}
