<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\Services\AccountRecoveryService;
use BCC\Trust\Core\Services\GoneHandles;
use BCC\Trust\Core\Services\HandleService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The handles of a deleted account stay taken, for everyone and for good.
 *
 * Real code: GoneHandles, GoneHandleRepository, HandleService::isAvailable()
 * and AuthSupport::isUnfinishedSignup(), over an in-memory table and user
 * meta (gone-handles-stubs.php). When a deletion uses it: MemberErasureTest.
 * GoneHandleRepositoryIntegrationTest runs the statements on a real database.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class GoneHandlesTest extends TestCase
{
    private const ALICE = 10;
    private const CAROL = 20;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__bcc_gh'] = ['log' => [], 'created' => 0];
        require_once __DIR__ . '/../Stubs/gone-handles-stubs.php';
        require_once __DIR__ . '/../Stubs/handle-rename-identity-stubs.php';
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';
        $GLOBALS['wpdb']     = new \GoneHandlesWpdb();
        $GLOBALS['__bcc_ph'] = [
            'users'        => [],
            'meta'         => [],
            'passwords'    => [],
            'transients'   => [],
            'mail'         => [],
            'actions'      => [],
            'wallets'      => [],
            'current_user' => 0,
        ];
        self::member(self::ALICE, 'alice');
        self::member(self::CAROL, 'carol');
    }

    private static function member(int $id, string $handle, ?string $login = null): void
    {
        $GLOBALS['__bcc_ph']['users'][$id] = [
            'email'   => $handle . '@example.test',
            'login'   => $login ?? AuthSupport::deriveLogin($handle),
            'display' => $handle,
        ];
        $GLOBALS['__bcc_ph']['meta'][$id] = [
            HandleService::META_HANDLE                => $handle,
            AuthSupport::META_EMAIL_VERIFIED          => '1',
            AccountRecoveryService::META_HAS_PASSWORD => '1',
        ];
    }

    /** An email sign-up that was never finished. */
    private static function unfinished(int $id, string $handle): void
    {
        self::member($id, $handle);
        $GLOBALS['__bcc_ph']['meta'][$id][AuthSupport::META_EMAIL_VERIFIED] = '0';
        $GLOBALS['__bcc_ph']['meta'][$id][AuthSupport::META_WELCOME_DUE]    = '1';
    }

    /** The list is written, then the account and its user meta go. */
    private static function delete(int $id): bool
    {
        $complete = GoneHandles::remember($id);
        unset($GLOBALS['__bcc_ph']['users'][$id], $GLOBALS['__bcc_ph']['meta'][$id]);

        return $complete;
    }

    private static function free(string $handle, ?int $for = null): bool
    {
        return (new HandleService())->isAvailable($handle, $for);
    }

    private static function db(): \GoneHandlesWpdb
    {
        return $GLOBALS['wpdb'];
    }

    /** @return list<array{string, string, array<string, mixed>}> */
    private static function errors(): array
    {
        return array_values(array_filter($GLOBALS['__bcc_gh']['log'], static fn (array $l): bool => $l[0] === 'error'));
    }

    public function testEveryHandleOfADeletedAccountStaysTakenForEveryone(): void
    {
        // Signed up as alice, then alice2, then alice3.
        $GLOBALS['__bcc_ph']['meta'][self::ALICE][HandleService::META_HANDLE]         = 'alice3';
        $GLOBALS['__bcc_ph']['meta'][self::ALICE][HandleService::META_HANDLE_RETIRED] = ['alice2'];

        self::assertTrue(self::delete(self::ALICE));

        foreach (['alice', 'alice2', 'alice3'] as $handle) {
            self::assertFalse(self::free($handle), $handle . ' at sign-up');
            self::assertFalse(self::free($handle, self::CAROL), $handle . ' for a member who renames');
        }
        self::assertTrue(self::free('alice4'));
        self::assertCount(3, (array) self::db()->gone, 'one row per handle');
        self::assertSame([], self::errors());
    }

    public function testAMemberWithManyRetiredHandlesLeavesAllOfThem(): void
    {
        $GLOBALS['__bcc_ph']['meta'][self::ALICE][HandleService::META_HANDLE_RETIRED] = array_map(
            static fn (int $n): string => 'old-' . $n,
            range(1, 12)
        );

        self::assertTrue(self::delete(self::ALICE));

        self::assertFalse(self::free('old-1'));
        self::assertFalse(self::free('old-12'));
        self::assertCount(13, (array) self::db()->gone);
    }

    public function testLetterCaseDoesNotMatter(): void
    {
        $GLOBALS['__bcc_ph']['meta'][self::ALICE][HandleService::META_HANDLE] = ' Alice9 ';
        self::delete(self::ALICE);

        self::assertFalse(self::free('alice9'));
        self::assertFalse(self::free('ALICE9'));
    }

    /** Pinned: another value would stop matching the rows that are already there. */
    public function testTheListHoldsOnlyFingerprints(): void
    {
        self::delete(self::ALICE);

        self::assertSame(
            [hash('sha256', 'bcc-gone-handle:v1:alice') => true],
            self::db()->gone
        );
    }

    /** An imported account: its login says nothing about a handle. */
    public function testALoginThatIsNotOursAddsNothing(): void
    {
        self::member(30, 'dora', 'dora.login');
        self::delete(30);

        self::assertSame([GoneHandles::fingerprint('dora') => true], self::db()->gone);
    }

    public function testAnAccountThatNeverFinishedSigningUpLeavesNothing(): void
    {
        self::unfinished(30, 'erin');

        self::assertTrue(self::delete(30));

        self::assertSame([], self::db()->gone);
        self::assertTrue(self::free('erin'), 'the handle is free again');
    }

    /** @return iterable<string, array{string}> */
    public static function inUse(): iterable
    {
        foreach (['confirmed', 'no sign-up marker', 'an address that changed', 'a wallet', 'created with a wallet', 'a sign-in link', 'a bound connection', 'an unreadable wallet list'] as $case) {
            yield $case => [$case];
        }
    }

    #[DataProvider('inUse')]
    public function testAnAccountInUseLeavesItsHandles(string $case): void
    {
        self::unfinished(30, 'erin');
        $meta = &$GLOBALS['__bcc_ph']['meta'][30];
        switch ($case) {
            case 'confirmed':
                $meta[AuthSupport::META_EMAIL_VERIFIED] = '1';
                break;
            case 'no sign-up marker':
                unset($meta[AuthSupport::META_WELCOME_DUE]);
                break;
            case 'an address that changed':
                AuthSupport::revokeEmailVerification(30);
                break;
            case 'a wallet':
                $GLOBALS['__bcc_ph']['wallets'][30] = [(object) ['id' => 1]];
                break;
            case 'created with a wallet':
                $meta[AccountRecoveryService::META_SIGNUP_WALLET_LINK] = '7';
                break;
            case 'a sign-in link':
                $meta[AuthSupport::META_OAUTH_PREFIX . 'twitter'] = '99';
                break;
            case 'a bound connection':
                $meta['_bcc_link_bound_github'] = '99';
                break;
            default:
                $GLOBALS['__bcc_ph']['wallet_read_fails'] = true;
        }
        unset($meta);

        self::assertTrue(self::delete(30));

        self::assertFalse(self::free('erin'));
    }

    public function testTheFallbackNameOfAMemberIsNeverOnTheListAndNeverAsksIt(): void
    {
        $GLOBALS['__bcc_ph']['meta'][self::ALICE][HandleService::META_HANDLE] = 'member-10';
        self::delete(self::ALICE);
        self::assertSame([GoneHandles::fingerprint('alice') => true], self::db()->gone);

        self::db()->failList = true;
        self::assertTrue(self::free('member-10'));
        self::assertFalse(self::free('member-10-2'), 'an ordinary handle');
    }

    public function testAHandleSomebodyHoldsStaysTheirs(): void
    {
        self::db()->gone = [GoneHandles::fingerprint('carol') => true];

        self::assertTrue(self::free('carol', self::CAROL));
        self::assertFalse(self::free('carol', self::ALICE));
    }

    // ── a list that can't be read or written ─────────────────────────────

    /** @return iterable<string, array{string}> */
    public static function failedReads(): iterable
    {
        yield 'the read fails'                         => ['failList'];
        yield 'the database is not ready, no error set' => ['bail'];
    }

    #[DataProvider('failedReads')]
    public function testNoHandleIsGivenOutWhileTheListCannotBeRead(string $how): void
    {
        self::db()->{$how} = true;

        self::assertFalse(self::free('brand-new'));
        self::assertNotSame([], self::errors());

        self::db()->{$how} = false;
        self::assertTrue(self::free('brand-new'), 'free again with the next read that works');
        self::assertSame(0, $GLOBALS['__bcc_gh']['created'], 'the table is there; nothing is created');
    }

    public function testAMissingTableIsCreatedOnceAndTheReadRepeated(): void
    {
        self::db()->gone = null;

        self::assertTrue(self::free('brand-new'));
        self::assertTrue(self::free('brand-newer'));

        self::assertSame(1, $GLOBALS['__bcc_gh']['created']);
    }

    public function testATableThatCannotBeCreatedKeepsEveryHandleTakenAndSaysSo(): void
    {
        self::db()->gone = null;
        $GLOBALS['__bcc_gh']['create_fails'] = true;

        self::assertFalse(self::free('brand-new'));
        self::assertFalse(self::free('brand-newer'));

        self::assertSame(1, $GLOBALS['__bcc_gh']['created'], 'tried once per request');
        self::assertNotSame([], self::errors());
    }

    public function testAnAccountDeletedBeforeTheTableExistsStillLeavesItsHandle(): void
    {
        self::db()->gone = null;

        self::assertTrue(self::delete(self::ALICE));

        self::assertFalse(self::free('alice'));
        self::assertSame(1, $GLOBALS['__bcc_gh']['created']);
    }

    public function testAFailedWriteIsTriedAgainOnce(): void
    {
        self::db()->failInserts = 1;
        self::assertTrue(self::delete(self::ALICE));
        self::assertFalse(self::free('alice'));
        self::assertSame([], self::errors());
    }

    public function testAWriteThatKeepsFailingIsReportedWithoutTheHandle(): void
    {
        self::db()->failInserts = 2;

        self::assertFalse(self::delete(self::ALICE));

        $errors = self::errors();
        self::assertCount(1, $errors);
        self::assertSame(['user_id' => self::ALICE], $errors[0][2]);
        self::assertStringNotContainsString('alice', (string) json_encode($errors));
        self::assertStringNotContainsString(GoneHandles::fingerprint('alice'), (string) json_encode($errors));
    }

    public function testHandlesThatCannotBeReadAreReportedAndTheFirstOneIsKept(): void
    {
        $GLOBALS['__bcc_ph']['meta'][self::ALICE][HandleService::META_HANDLE] = 'alice2';
        self::db()->failMeta = true;

        self::assertFalse(self::delete(self::ALICE));

        self::assertSame([GoneHandles::fingerprint('alice') => true], self::db()->gone);
        $errors = self::errors();
        self::assertSame(['user_id' => self::ALICE], $errors[count($errors) - 1][2]);
    }

    // ── the account was not deleted after all ───────────────────────────

    public function testTheHandlesOfALivingAccountComeOffAgain(): void
    {
        GoneHandles::remember(self::ALICE);
        GoneHandles::remember(self::CAROL);
        self::assertTrue(GoneHandles::isTaken('alice'));

        self::assertTrue(GoneHandles::forget(self::ALICE));

        self::assertFalse(GoneHandles::isTaken('alice'));
        self::assertTrue(GoneHandles::isTaken('carol'), 'nobody else\'s');
        self::assertFalse(GoneHandles::forget(0));
    }

    /** The caller tries again as long as this is false. */
    public function testAHandleThatMayStillBeOnTheListIsReported(): void
    {
        GoneHandles::remember(self::ALICE);

        self::db()->failDeletes = true;
        self::assertFalse(GoneHandles::forget(self::ALICE), 'they could not be taken off');
        self::assertTrue(GoneHandles::isTaken('alice'));
        self::db()->failDeletes = false;

        self::db()->failMeta = true;
        self::assertFalse(GoneHandles::forget(self::ALICE), 'the handles could not all be read');
    }
}
