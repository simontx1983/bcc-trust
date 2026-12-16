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
            public string $prefix = 'wp_';
            public string $last_error = '';
            /** @var list<string> */
            public array $calls = [];

            /** @param mixed ...$args */
            public function prepare(string $sql, ...$args): string
            {
                return $sql;
            }

            /** @param array<int, mixed> $args */
            public function __call(string $name, array $args): mixed
            {
                $this->calls[] = $name;
                return null;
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

    public function testGitHubBindFailsClosedWithoutARealAccount(): void
    {
        $svc  = (new \ReflectionClass(GitHubVerificationService::class))->newInstanceWithoutConstructor();
        $repo = new class extends GitHubRepository {
            public bool $saved = false;

            public function __construct()
            {
            }

            public function saveConnection(int $userId, array $githubData, string $accessToken): void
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
    private function xService(?array &$saved): XVerificationService
    {
        $saved = [];
        $repo  = new class($saved) extends XRepository {
            /** @param list<array{int, string, ?string, ?int}> $saved */
            public function __construct(private array &$saved)
            {
            }

            public function getConnection(int $userId): ?\BCC\Trust\Core\DTO\XConnectionDTO
            {
                return null;
            }

            public function saveConnection(
                int $userId,
                array $xData,
                string $accessToken,
                ?string $refreshToken = null,
                ?int $expiresIn = null
            ): void {
                $this->saved[] = [$userId, $accessToken, $refreshToken, $expiresIn];
                throw new \LogicException('stop-after-save');
            }
        };
        $svc = (new \ReflectionClass(XVerificationService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(XVerificationService::class, 'repository'))->setValue($svc, $repo);

        return $svc;
    }
}
