<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\REST\Auth\OAuthController;
use BCC\Trust\Core\REST\Auth\PasswordAuthController;
use BCC\Trust\Core\REST\MyProfileEndpoint;
use BCC\Trust\Core\REST\OnboardingEndpoint;
use BCC\Trust\Core\Services\HandleService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Every place that takes or makes a handle or a display name keeps to
 * ReservedWords: sign-up, the rename, the profile PATCH, and the handles the
 * server gives out itself. The real endpoints and HandleService.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ReservedWordsWiringTest extends TestCase
{
    private const MEMBER = 10;
    private const STAFF  = 11;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            'function wp_generate_password(int $length = 12, bool $special = true, bool $extra = false): string { return str_repeat("p", $length); }',
            'function add_filter(string $name, $fn, int $priority = 10, int $args = 1): bool { return true; }',
            'function remove_filter(string $name, $fn, int $priority = 10): bool { return true; }',
            'function user_can(int $id, string $cap): bool { return $id === ' . self::STAFF . ' && $cap === "manage_options"; }',
            'function sanitize_textarea_field(string $s): string { return trim($s); }',
            'function sanitize_title(string $s): string { return trim((string) preg_replace("/[^a-z0-9]+/", "-", strtolower($s)), "-"); }',
        ] as $function) {
            eval($function);
        }
        require_once __DIR__ . '/../Stubs/handle-rename-identity-stubs.php';
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';
        require_once __DIR__ . '/../Stubs/breached-password-stubs.php';
        require_once __DIR__ . '/../Stubs/signup-cleanup-stubs.php';
        require_once __DIR__ . '/../../includes/database/backfill-canonical-handles.php';
        require_once __DIR__ . '/../../includes/database/rotate-login-handles.php';
        $GLOBALS['__bcc_hibp'] = ['calls' => [], 'metrics' => [], 'logs' => []];
        $GLOBALS['__bcc_ph'] = [
            'users' => [], 'meta' => [], 'passwords' => [], 'transients' => [], 'mail' => [], 'actions' => [],
            'audit' => [], 'locks' => [], 'deleted' => [], 'wallets' => [], 'reset_keys' => [], 'current_user' => 0,
        ];
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public string $usermeta = 'wp_usermeta';
            public string $last_error = '';

            /** @param mixed ...$args */
            public function prepare(string $sql, ...$args): string
            {
                return $sql;
            }

            /** @return list<string> */
            public function get_col(string $sql): array
            {
                return [];
            }

            /** @param array<int, mixed> $args */
            public function __call(string $name, array $args): never
            {
                throw new \RuntimeException('no database in unit tests');
            }
        };
        self::member(self::MEMBER, 'alice', 'Alice');
        self::member(self::STAFF, 'paula', 'Paula');
    }

    private static function member(int $id, string $handle, string $name, ?string $login = null): void
    {
        $GLOBALS['__bcc_ph']['users'][$id] = ['email' => "m{$id}@example.test", 'login' => $login ?? 'u_' . $handle, 'display' => $name];
        $GLOBALS['__bcc_ph']['meta'][$id]  = $handle === '' ? [] : [HandleService::META_HANDLE => $handle];
    }

    private static function nameOf(int $id): string
    {
        return $GLOBALS['__bcc_ph']['users'][$id]['display'];
    }

    private static function handleOf(int $id): string
    {
        return (string) get_user_meta($id, HandleService::META_HANDLE, true);
    }

    private static function newestId(): int
    {
        return (int) max(array_keys($GLOBALS['__bcc_ph']['users']));
    }

    // ── sign-up ─────────────────────────────────────────────────────────

    /** @param array<string, string> $params */
    private static function signUp(string $way, array $params): \WP_REST_Response
    {
        if ($way === 'password') {
            return (new PasswordAuthController())->signup(
                new \WP_REST_Request($params + ['email' => 'new@example.test', 'password' => 'correct horse battery'])
            );
        }
        AuthSupport::storeOauthProviderToken('t', ['provider' => 'google', 'provider_id' => 'g1', 'email' => 'new@example.test', 'email_verified' => true]);

        return (new OAuthController())->oauthComplete(new \WP_REST_Request($params + ['provider_token' => 't']));
    }

    /** @return iterable<string, array{string}> */
    public static function waysToSignUp(): iterable
    {
        yield 'with a password' => ['password'];
        yield 'with a provider' => ['provider'];
    }

    #[DataProvider('waysToSignUp')]
    public function testASignUpWithSuchAHandleIsRefusedAndCanGoOn(string $way): void
    {
        $refused = self::signUp($way, ['handle' => 'bcc-supp0rt']);

        self::assertSame(422, $refused->get_status());
        self::assertSame('bcc_handle_reserved', $refused->get_data()['error']['code']);
        self::assertCount(2, $GLOBALS['__bcc_ph']['users']);
        self::assertSame(201, self::signUp($way, ['handle' => 'birdie'])->get_status());
    }

    #[DataProvider('waysToSignUp')]
    public function testASignUpWithSuchANameTakesTheHandleInstead(string $way): void
    {
        self::assertSame(201, self::signUp($way, ['handle' => 'birdie', 'display_name' => 'BCC Support'])->get_status());
        self::assertSame('birdie', self::nameOf(self::newestId()));
    }

    /** The wallet sign-up needs a signature to go through; it asks the same two questions. */
    public function testTheWalletSignUpAsksTheSame(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Domain/Core/REST/Auth/WalletAuthController.php');

        self::assertStringContainsString('$handleService->validate($handle);', $src);
        self::assertStringContainsString("AuthSupport::sanitizePublicDisplayName((string) \$request->get_param('display_name'));", $src);
    }

    // ── the rename ──────────────────────────────────────────────────────

    private static function rename(int $id, string $handle): \WP_REST_Response
    {
        $GLOBALS['__bcc_ph']['current_user'] = $id;

        return (new \ReflectionClass(OnboardingEndpoint::class))->newInstanceWithoutConstructor()
            ->updateHandle(new \WP_REST_Request(['handle' => $handle]));
    }

    public function testARenameToSuchAHandleIsRefusedForStaffToo(): void
    {
        foreach ([self::MEMBER => 'alice', self::STAFF => 'paula'] as $id => $handle) {
            $before = $GLOBALS['__bcc_ph']['meta'][$id];

            $res = self::rename($id, 'ad-min-' . $handle);

            self::assertSame(422, $res->get_status());
            self::assertSame('bcc_handle_reserved', $res->get_data()['error']['code']);
            self::assertSame($before, $GLOBALS['__bcc_ph']['meta'][$id]);
        }
    }

    public function testAMemberWhoHasSuchAHandleKeepsItAndMayLeaveIt(): void
    {
        self::member(20, 'badminton', 'badminton');

        self::assertSame(200, self::rename(20, 'badminton')->get_status());
        self::assertSame('badminton', self::handleOf(20));
        self::assertSame(200, self::rename(20, 'shuttle')->get_status());
        self::assertSame('shuttle', self::nameOf(20));
    }

    // ── the profile ─────────────────────────────────────────────────────

    /**
     * What the PATCH answered: its error code, or null once it wrote. The
     * answer after a write needs more of WordPress than there is here.
     *
     * @param array<string, string> $body
     */
    private static function patchProfile(int $id, array $body): ?string
    {
        $GLOBALS['__bcc_ph']['current_user'] = $id;
        $before = $GLOBALS['__bcc_ph']['actions'];
        try {
            $res = (new MyProfileEndpoint())->patch(new \WP_REST_Request($body));
        } catch (\Throwable) {
            return null;
        }
        self::assertSame(422, $res->get_status());
        self::assertSame($before, $GLOBALS['__bcc_ph']['actions']);

        return (string) $res->get_data()['error']['code'];
    }

    public function testSuchANameIsRefusedAndTheOldOneStays(): void
    {
        self::assertSame(
            'bcc_display_name_reserved',
            self::patchProfile(self::MEMBER, ['display_name' => 'BCC Support', 'bio' => 'x'])
        );
        self::assertSame('Alice', self::nameOf(self::MEMBER));
    }

    public function testStaffMayUseIt(): void
    {
        self::assertNull(self::patchProfile(self::STAFF, ['display_name' => 'BCC Support']));
        self::assertSame('BCC Support', self::nameOf(self::STAFF));
    }

    public function testTheOtherRulesOnANameHoldForStaff(): void
    {
        self::assertSame('bcc_invalid_request', self::patchProfile(self::STAFF, ['display_name' => 'Support @bcc']));
    }

    /** @return iterable<string, array{string, string}> stored, sent */
    public static function unchangedNames(): iterable
    {
        yield 'as it is'                     => ['Support Sam', 'Support Sam'];
        yield 'stored the way WordPress does' => ['Sam &amp; Support', 'Sam & Support'];
    }

    #[DataProvider('unchangedNames')]
    public function testANameFromBeforeMayBeSentAgain(string $stored, string $sent): void
    {
        self::member(20, 'sam', $stored);

        self::assertNull(self::patchProfile(20, ['display_name' => $sent, 'bio' => 'new']));
        self::assertSame($sent, self::nameOf(20), 'it was written');
        self::assertNull(self::patchProfile(20, ['bio' => 'newer']));
        self::assertSame('bcc_display_name_reserved', self::patchProfile(20, ['display_name' => 'Support Samuel']));
    }

    // ── handles the server gives out ────────────────────────────────────

    /** @return iterable<string, array{string}> */
    public static function namesOfNewAccounts(): iterable
    {
        yield 'the word'          => ['Admin'];
        yield 'inside a word'     => ['Badminton Ben'];
        yield 'with a digit'      => ['Supp0rt Desk'];
    }

    #[DataProvider('namesOfNewAccounts')]
    public function testAnAccountMadeByHandGetsTheMemberHandle(string $name): void
    {
        self::member(1234, '', $name, 'somelogin');

        self::assertSame('member-1234', bcc_trust_assign_handle_if_missing(1234));
        self::assertSame('member-1234', self::handleOf(1234));
    }

    #[DataProvider('namesOfNewAccounts')]
    public function testTheLoginRotationDoesToo(string $name): void
    {
        self::member(1234, 'somelogin', $name, 'somelogin');

        self::assertSame(
            'member-1234',
            bcc_trust_rotate_one_login_handle(1234, 'somelogin', $name, 'somelogin', new HandleService())
        );
        self::assertSame(['somelogin'], (array) get_user_meta(1234, HandleService::META_HANDLE_RETIRED, false));
    }

    public function testAnyMemberHandleCanBeGivenOut(): void
    {
        $service = new HandleService();
        foreach ([1, 4, 7, 10, 501, 4141, 71077, 1457014] as $id) {
            self::assertNull($service->validate('member-' . $id, $id));
        }
    }
}
