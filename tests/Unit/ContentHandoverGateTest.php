<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Security\ContentHandoverGate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Deleting an account with "Attribute all content to another user". */
#[CoversClass(ContentHandoverGate::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ContentHandoverGateTest extends TestCase
{
    private const BOSS   = 1;
    private const OWNER  = 2;
    private const MEMBER = 3;
    private const OTHER  = 4;
    private const FORMER = 5;

    private const PAGE  = "This account's content can't be handed to another user. Choose 'Delete all content'.";
    private const CLI   = "This account's content can't be handed to another user. Leave out --reassign.";
    private const AGAIN = 'This account was not deleted, and nothing about it was changed. Try again.';

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/content-handover-stubs.php';
        eval('namespace BCC\Trust\Onchain\Repositories; final class ClaimRepository {
            public static bool $fails = false;
            /** @var list<int> */
            public static array $asked = [];
            public static function verifiedEntityClaimIdsBatch(int $userId, int $limit): array {
                self::$asked[] = $userId;
                if (self::$fails) { throw new \RuntimeException("read failed"); }
                return $userId === 2 ? [77] : [];
            }
            public static function isAuthorOfAPageTheyOwned(int $userId): bool { return $userId === 5; }
        }');
        if (!class_exists('BCC\Core\Log\Logger', false)) {
            eval('namespace BCC\Core\Log; final class Logger {
                /** @var list<string> */
                public static array $errors = [];
                public static function error(string $m, array $c = []): void { self::$errors[] = $m; }
            }');
        }
        \HandoverWorld::$admins = [self::BOSS, self::OWNER, self::FORMER];
        // Somebody who is there first and already removes things.
        \HandoverWorld::$hooks['delete_user'][-1000][] = [static function (int $id): void {
            \HandoverWorld::$done[] = "votes of {$id} removed";
        }, 1];
        ContentHandoverGate::register();
    }

    /** @param callable(): void $request */
    private static function stopped(callable $request): \HandoverStopped
    {
        try {
            $request();
        } catch (\HandoverStopped $e) {
            return $e;
        }
        self::fail('it went on: ' . implode(', ', \HandoverWorld::$done));
    }

    /** @param list<int|string> $users */
    private static function choose(array $users, string $option, string $to = '4'): void
    {
        $_REQUEST = ['action' => 'dodelete', 'users' => $users, 'delete_option' => $option, 'reassign_user' => $to];
    }

    /** @return iterable<string, array{int, mixed}> */
    public static function refused(): iterable
    {
        yield 'a member, to another member'  => [self::MEMBER, self::OTHER];
        yield 'a member, to staff'           => [self::MEMBER, self::BOSS];
        yield 'a member, to nobody'          => [self::MEMBER, 0];
        yield 'a member, nobody chosen'      => [self::MEMBER, ''];
        yield 'a member, to themselves'      => [self::MEMBER, self::MEMBER];
        yield 'an administrator with a page' => [self::OWNER, self::BOSS];
        yield 'their page is not freed yet'  => [self::FORMER, self::BOSS];
    }

    #[DataProvider('refused')]
    public function testItStopsBeforeAnythingIsTouched(int $userId, mixed $to): void
    {
        $e = self::stopped(static fn () => \HandoverWorld::deleteUser($userId, $to));

        self::assertSame(self::PAGE, $e->getMessage());
        self::assertSame(['response' => 400, 'back_link' => true], $e->args);
        self::assertSame([], \HandoverWorld::$done);
    }

    public function testDeletingTheContentIsNoneOfItsBusiness(): void
    {
        foreach ([self::MEMBER, self::OWNER, self::BOSS] as $id) {
            \HandoverWorld::deleteUser($id);
        }

        self::assertContains('account 3 deleted', \HandoverWorld::$done);
        self::assertContains('account 2 deleted', \HandoverWorld::$done);
        self::assertContains('account 1 deleted', \HandoverWorld::$done);
        self::assertSame([], \BCC\Trust\Onchain\Repositories\ClaimRepository::$asked, 'and nothing is read for it');
    }

    public function testAnAdministratorWithoutAPageHandsOver(): void
    {
        \HandoverWorld::deleteUser(self::BOSS, self::OTHER);

        self::assertSame(['votes of 1 removed', 'content of 1 to 4', 'account 1 deleted'], \HandoverWorld::$done);
    }

    public function testClaimsThatCannotBeReadAreNotNoClaims(): void
    {
        \BCC\Trust\Onchain\Repositories\ClaimRepository::$fails = true;
        $e = self::stopped(static fn () => \HandoverWorld::deleteUser(self::BOSS, self::OTHER));

        self::assertSame(self::AGAIN, $e->getMessage());
        self::assertSame(503, $e->args['response']);
        self::assertSame([], \HandoverWorld::$done);
        self::assertCount(1, \BCC\Core\Log\Logger::$errors);
    }

    /** The whole selection is refused before the first account goes. */
    public function testOneMemberStopsTheWholeSelection(): void
    {
        self::choose(['1', '3', '4'], 'reassign');
        $e = self::stopped(\HandoverWorld::usersScreen(...));

        self::assertSame(self::PAGE, $e->getMessage());
        self::assertSame([], \HandoverWorld::$done);
    }

    public function testTheSelectionWithoutHandingOverIsDeleted(): void
    {
        self::choose(['1', '3'], 'delete');
        \HandoverWorld::usersScreen();
        self::assertContains('account 1 deleted', \HandoverWorld::$done);
        self::assertContains('account 3 deleted', \HandoverWorld::$done);
    }

    public function testAdministratorsWithoutAPageAreHandedOverFromTheScreen(): void
    {
        self::choose(['1'], 'reassign');
        \HandoverWorld::usersScreen();
        self::assertContains('content of 1 to 4', \HandoverWorld::$done);
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> */
    public static function otherRequests(): iterable
    {
        yield 'the list'                      => [['action' => '-1'], true];
        yield 'the page that asks'            => [['action' => 'delete', 'users' => ['3']], true];
        yield 'nobody chosen'                 => [['action' => 'dodelete', 'delete_option' => 'reassign', 'users' => []], true];
        yield 'who may not delete accounts'   => [['action' => 'dodelete', 'delete_option' => 'reassign', 'users' => ['1', '3']], false];
    }

    /** @param array<string, mixed> $request */
    #[DataProvider('otherRequests')]
    public function testOtherRequestsOfTheScreenGoOn(array $request, bool $mayDelete): void
    {
        $_REQUEST                  = $request;
        \HandoverWorld::$mayDelete = $mayDelete;
        \HandoverWorld::usersScreen();

        self::assertSame([], \HandoverWorld::$done);
        self::assertSame([], \BCC\Trust\Onchain\Repositories\ClaimRepository::$asked);
    }

    public function testWpCliGetsItsOwnSentence(): void
    {
        define('WP_CLI', true);
        eval('final class WP_CLI { public static function error(string $m): never { throw new HandoverStopped($m, [], true); } }');

        $e = self::stopped(static fn () => \HandoverWorld::deleteUser(self::MEMBER, self::BOSS));
        self::assertSame([self::CLI, true], [$e->getMessage(), $e->inWpCli]);

        \BCC\Trust\Onchain\Repositories\ClaimRepository::$fails = true;
        $e = self::stopped(static fn () => \HandoverWorld::deleteUser(self::BOSS, self::OTHER));
        self::assertSame([self::AGAIN, true], [$e->getMessage(), $e->inWpCli]);
        self::assertSame([], \HandoverWorld::$done);
    }

    public function testThePluginRegistersIt(): void
    {
        self::assertSame([PHP_INT_MIN, -1000], array_values(array_intersect([PHP_INT_MIN, -1000], array_keys(\HandoverWorld::$hooks['delete_user']))));
        self::assertMatchesRegularExpression(
            '/^\\\\BCC\\\\Trust\\\\Core\\\\Security\\\\ContentHandoverGate::register\(\);$/m',
            str_replace("\r", '', (string) file_get_contents(dirname(__DIR__, 2) . '/bcc-trust.php'))
        );
    }
}
