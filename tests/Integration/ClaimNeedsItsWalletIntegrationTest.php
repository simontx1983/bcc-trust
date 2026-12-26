<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorRelationshipLogRepository as Log;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use BCC\Trust\Onchain\Services\ClaimService;
use BCC\Trust\Onchain\Services\PageOwnershipAligner;
use BCC\Trust\Onchain\Services\ValidatorRelationshipService;
use BCC\Trust\Onchain\Support\RelationshipLogAnchor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A claim never outlives the wallet it was proven with, on a real server
 * with TWO connections.
 *
 * The wallet is matched first and the claim is written later, so the wallet
 * can be removed in between. Whoever comes second must see the other:
 *
 *   - removal first: the claim finds no link and writes nothing;
 *   - claim first: the removal waits for it, and the clean-up that runs
 *     after the removal finds the claim.
 *
 * Both ways of writing a claim are covered: a validator claim
 * (claimByWallet()) and the one for collections and their page
 * (createExclusiveClaim()).
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(ClaimRepository::class)]
#[CoversClass(ValidatorRelationshipService::class)]
#[CoversClass(WalletRepository::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ClaimNeedsItsWalletIntegrationTest extends TestCase
{
    private const MEMBER     = 971501;
    private const STRANGER   = 971502;
    private const PAGE       = 971511;
    private const COLLECTION = 971521;
    private const WALLET     = 'cosmos1claimneedsitswallet';

    private const TRY_AGAIN = 'Could not complete the claim right now. Please try again.';

    private MysqliWpdb $first;
    private \mysqli $second;
    private int $chainId     = 0;
    private int $validatorId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        if (!defined('BCC_ENCRYPTION_KEY')) {
            define('BCC_ENCRYPTION_KEY', 'claim-needs-its-wallet-test-key');
        }
        if (!function_exists('do_action')) {
            eval('function do_action(string $hook, ...$args): void { $GLOBALS["__actions"][] = [$hook, ...$args]; }');
        }
        if (!function_exists('wp_next_scheduled')) {
            eval('function wp_next_scheduled(string $hook, array $args = []): int|false { return false; }');
        }
        $GLOBALS['__actions']     = [];
        $GLOBALS['bcc_scheduled'] = [];

        $this->first  = $GLOBALS['wpdb'];
        mysqli_report(MYSQLI_REPORT_OFF);
        $this->second = new \mysqli(
            getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1',
            getenv('BCC_TEST_DB_USER') ?: 'root',
            getenv('BCC_TEST_DB_PASS') ?: 'root',
            getenv('BCC_TEST_DB_NAME') ?: 'bcc_test',
            (int) (getenv('BCC_TEST_DB_PORT') ?: 10005)
        );
        // Whoever has to wait gives up after a second.
        $this->first->query('SET SESSION innodb_lock_wait_timeout = 1');
        $this->second->query('SET SESSION innodb_lock_wait_timeout = 1');

        $this->cleanUp();
        foreach ([self::MEMBER, self::STRANGER] as $userId) {
            $this->first->insert($this->first->users, ['ID' => $userId, 'user_login' => 'cnw' . $userId, 'display_name' => 'Member']);
        }
        $this->first->insert(ChainRepository::table(), ['slug' => 'cnw-chain', 'name' => 'CNW', 'chain_type' => 'cosmos']);
        $this->chainId = $this->first->insert_id;
        $this->first->insert($this->first->prefix . 'bcc_onchain_validators', [
            'wallet_link_id' => null, 'operator_address' => 'cosmosvaloper1cnw' . uniqid(), 'chain_id' => $this->chainId,
            'moniker' => 'CNW Fixture', 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
        ]);
        $this->validatorId = $this->first->insert_id;
        $this->first->insert($this->first->postmeta, ['post_id' => self::PAGE, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $this->validatorId]);
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb'] = $this->first;
        $this->first->clearFaultInjection();
        $this->second->rollback();
        $this->second->close();
        $this->cleanUp();
        $this->first->query('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        parent::tearDown();
    }

    private function cleanUp(): void
    {
        $db = $this->first;
        foreach ([ClaimRepository::table(), WalletRepository::table()] as $table) {
            $db->query($db->prepare("DELETE FROM `{$table}` WHERE user_id IN (%d, %d)", self::MEMBER, self::STRANGER));
        }
        $db->query($db->prepare("DELETE FROM `{$db->users}` WHERE ID IN (%d, %d)", self::MEMBER, self::STRANGER));
        $db->query('DELETE FROM `' . Log::table() . '`');
        $db->query("DELETE FROM `{$db->prefix}bcc_onchain_validators` WHERE moniker = 'CNW Fixture'");
        $db->query('DELETE FROM `' . ChainRepository::table() . "` WHERE slug = 'cnw-chain'");
        $db->query($db->prepare("DELETE FROM `{$db->postmeta}` WHERE post_id = %d AND meta_key = '_bcc_onchain_validator_id'", self::PAGE));
        delete_option(RelationshipLogAnchor::OPTION);
        delete_option(PageOwnershipAligner::PENDING);
    }

    // ── fixtures ────────────────────────────────────────────────────────

    private function link(int $userId = self::MEMBER, ?string $verifiedAt = '2026-11-01 00:00:00'): int
    {
        $row = [
            'user_id' => $userId, 'post_id' => 0, 'wallet_address' => self::WALLET,
            'chain_id' => $this->chainId, 'wallet_type' => 'user',
        ];
        if ($verifiedAt !== null) {
            $row['verified_at'] = $verifiedAt;
        }
        self::assertNotFalse($this->first->insert(WalletRepository::table(), $row), 'fixture: ' . $this->first->last_error);

        return $this->first->insert_id;
    }

    /** @return iterable<string, array{string}> */
    public static function bothWaysToClaim(): iterable
    {
        yield 'a validator claim' => ['validator'];
        yield 'a collection claim' => ['collection'];
        yield "a collection's page row" => ['page'];
    }

    /** @return array<string, mixed> */
    private function claim(string $what): array
    {
        return match ($what) {
            'validator'  => ValidatorRelationshipService::claimByWallet(self::MEMBER, $this->validatorId, self::WALLET, $this->chainId, self::PAGE),
            'collection' => ClaimRepository::createExclusiveClaim(self::MEMBER, 'collection', self::COLLECTION, self::WALLET, $this->chainId, 'creator'),
            'page'       => ClaimRepository::createExclusiveClaim(self::MEMBER, 'page', self::PAGE, self::WALLET, $this->chainId, 'creator'),
            default      => throw new \LogicException($what),
        };
    }

    /** @return list<string> "entity status", every claim row of the member */
    private function claims(): array
    {
        return $this->first->get_col($this->first->prepare(
            'SELECT CONCAT(entity_type, " ", status) FROM `' . ClaimRepository::table() . '` WHERE user_id = %d ORDER BY entity_type',
            self::MEMBER
        ));
    }

    /** @return list<string> */
    private static function written(string $what): array
    {
        return $what === 'validator' ? ['page verified', 'validator verified'] : ["{$what} verified"];
    }

    /** @param array<string, mixed> $result */
    private function assertRefusedAndNothingWritten(array $result, string $message = self::TRY_AGAIN): void
    {
        self::assertSame(['success' => false, 'error' => 'transient', 'message' => $message], $result);
        self::assertSame([], $this->claims());
        self::assertSame([], Log::rowsAfter(0, 5), 'nor a log row');
        self::assertSame([], $GLOBALS['__actions']);
    }

    /**
     * Pass every statement of the first connection through $seen, before it
     * reaches the server.
     *
     * @param \Closure(string): void $seen
     */
    private function watch(\Closure $seen): void
    {
        $GLOBALS['wpdb'] = new class ($this->first, $seen) {
            public function __construct(private MysqliWpdb $real, private \Closure $seen)
            {
            }

            public function __get(string $name): mixed
            {
                return $this->real->$name;
            }

            public function __set(string $name, mixed $value): void
            {
                $this->real->$name = $value;
            }

            public function __isset(string $name): bool
            {
                return isset($this->real->$name);
            }

            /** @param array<int, mixed> $args */
            public function __call(string $name, array $args): mixed
            {
                if (in_array($name, ['query', 'get_results', 'get_row', 'get_var', 'get_col'], true)) {
                    ($this->seen)((string) ($args[0] ?? ''));
                }

                return $this->real->$name(...$args);
            }
        };
    }

    private function removeOnTheOtherConnection(int $linkId): bool|int
    {
        $sql = 'DELETE FROM `' . WalletRepository::table() . "` WHERE id = {$linkId}";
        if ($this->second->query($sql) === false) {
            self::assertSame(1205, $this->second->errno, $this->second->error);

            return false; // it had to wait
        }

        return (int) $this->second->affected_rows;
    }

    // ── the link has to be there ────────────────────────────────────────

    #[DataProvider('bothWaysToClaim')]
    public function testAClaimOnALinkedWalletIsWritten(string $what): void
    {
        $this->link();

        self::assertTrue($this->claim($what)['success']);
        self::assertSame(self::written($what), $this->claims());
    }

    #[DataProvider('bothWaysToClaim')]
    public function testAWalletThatIsNoLongerLinkedClaimsNothing(string $what): void
    {
        $this->assertRefusedAndNothingWritten($this->claim($what));
    }

    #[DataProvider('bothWaysToClaim')]
    public function testAnUnverifiedWalletClaimsNothing(string $what): void
    {
        $this->link(self::MEMBER, null);

        $this->assertRefusedAndNothingWritten($this->claim($what));
    }

    #[DataProvider('bothWaysToClaim')]
    public function testAWalletThatIsAnotherMembersNowClaimsNothing(string $what): void
    {
        $this->link(self::STRANGER);

        $this->assertRefusedAndNothingWritten($this->claim($what));
    }

    #[DataProvider('bothWaysToClaim')]
    public function testALinkThatCannotBeReadClaimsNothing(string $what): void
    {
        $this->link();
        $this->first->failQueriesMatching = '/LOCK IN SHARE MODE/';

        $result = $this->claim($what);

        self::assertSame(1, $this->first->injectedFailures, 'the read did fail');
        $this->assertRefusedAndNothingWritten(
            $result,
            $what === 'validator' ? self::TRY_AGAIN : 'Temporary database error — please try again in a moment.'
        );
    }

    /** A claim that already stands is confirmed as before; nothing is written. */
    #[DataProvider('bothWaysToClaim')]
    public function testAClaimThatStandsIsStillConfirmed(string $what): void
    {
        $linkId = $this->link();
        $this->claim($what);
        self::assertSame(1, $this->removeOnTheOtherConnection($linkId));

        self::assertTrue($this->claim($what)['success']);
        self::assertSame(self::written($what), $this->claims());
    }

    /** "Somebody else has it" is the better answer than "try again". */
    #[DataProvider('bothWaysToClaim')]
    public function testAnEntityThatIsTakenSaysSoEvenWithoutTheWallet(string $what): void
    {
        [$type, $id, $role] = match ($what) {
            'validator'  => ['validator', $this->validatorId, 'operator'],
            'collection' => ['collection', self::COLLECTION, 'creator'],
            default      => ['page', self::PAGE, 'creator'],
        };
        self::assertNotFalse(ClaimRepository::upsert(self::STRANGER, $type, $id, 'cosmos1theirs', $this->chainId, $role));

        self::assertSame('already_claimed', $this->claim($what)['error'] ?? null);
        self::assertSame([], $this->claims());
    }

    // ── both at the same moment ─────────────────────────────────────────

    /** Claim first: the removal waits, and what cleans up after it finds the claim. */
    #[DataProvider('bothWaysToClaim')]
    public function testARemovalWaitsForAClaimThatIsBeingWritten(string $what): void
    {
        $linkId = $this->link();

        $during = null;
        $this->watch(function (string $sql) use ($linkId, &$during): void {
            if ($during === null && str_contains($sql, 'INSERT INTO ' . ClaimRepository::table())) {
                $during = $this->removeOnTheOtherConnection($linkId);
            }
        });
        $result = $this->claim($what);
        $GLOBALS['wpdb'] = $this->first;

        self::assertFalse($during, 'the removal could not get past the claim');
        self::assertTrue($result['success']);
        self::assertSame(1, $this->removeOnTheOtherConnection($linkId), 'afterwards it can');
        self::assertSame(self::written($what), $this->claims(), 'and the claim is there to be found');
    }

    /** Removal first, not committed yet: the claim waits for it and never overtakes it. */
    #[DataProvider('bothWaysToClaim')]
    public function testAClaimWaitsForARemovalThatIsUnderWay(string $what): void
    {
        $linkId = $this->link();
        $this->second->begin_transaction();
        self::assertSame(1, $this->removeOnTheOtherConnection($linkId));

        $waited = $this->claim($what);

        self::assertSame('transient', $waited['error'] ?? null);
        self::assertSame([], $this->claims());

        $this->second->commit();
        $this->assertRefusedAndNothingWritten($this->claim($what));
    }

    /** The link row is locked before any claim row is locked or written. */
    #[DataProvider('bothWaysToClaim')]
    public function testTheLinkIsLockedBeforeAnyClaimRow(string $what): void
    {
        $this->link();
        $locks = [];
        $this->watch(static function (string $sql) use (&$locks): void {
            $claimTable = ClaimRepository::table();
            if (str_contains($sql, 'LOCK IN SHARE MODE')) {
                $locks[] = 'link';
            } elseif (str_contains($sql, $claimTable) && preg_match('/FOR UPDATE|^\s*(INSERT|UPDATE|DELETE)/', $sql) === 1) {
                $locks[] = 'claim';
            }
        });

        self::assertTrue($this->claim($what)['success']);
        self::assertSame(['link', 'claim'], array_values(array_unique($locks)));
        self::assertSame('link', $locks[0]);
    }

    /** A deadlock on the claim write is tried again, as every run() is. */
    public function testADeadlockOnTheWriteIsTriedAgain(): void
    {
        $this->link();
        $this->first->failQueriesMatching  = '/INSERT INTO ' . ClaimRepository::table() . '/';
        $this->first->failQueriesLimit     = 1;
        $this->first->injectedErrorMessage = 'Deadlock found when trying to get lock; try restarting transaction';

        self::assertTrue($this->claim('collection')['success']);
        self::assertSame(1, $this->first->injectedFailures);
        self::assertSame(['collection verified'], $this->claims());
    }

    /** A write that fails for good is "try again later", never a claim. */
    #[DataProvider('bothWaysToClaim')]
    public function testAWriteThatFailsForGoodIsTransient(string $what): void
    {
        $this->link();
        $this->first->failQueriesMatching = '/INSERT INTO ' . ClaimRepository::table() . '/';

        $result = $this->claim($what);

        self::assertGreaterThan(0, $this->first->injectedFailures, 'the write did fail');
        self::assertFalse($result['success']);
        self::assertSame('transient', $result['error'] ?? null);
        self::assertSame([], $this->claims());
        self::assertSame([], Log::rowsAfter(0, 5), 'nor a log row');
    }

    public function testTheLinkIsOnlyAskedInsideATransaction(): void
    {
        $this->expectException(\LogicException::class);

        WalletRepository::lockVerifiedLinkOrThrow(self::MEMBER, $this->chainId, self::WALLET);
    }

    /**
     * An account deletion, in onUserDelete()'s order: claims, links, claims
     * again. A claim written after the first step held the link, so the
     * delete of the links came after it, and the last step finds it.
     */
    public function testAnAccountDeletionEndsAClaimWrittenWhileItRuns(): void
    {
        $this->link();
        ClaimService::purgeForDeletedUser(self::MEMBER, 'member', self::MEMBER);
        self::assertTrue($this->claim('validator')['success'], 'a second request, before the links go');
        WalletRepository::deleteForUser(self::MEMBER);
        self::assertSame(self::written('validator'), $this->claims(), 'without the last step it would stay');

        ClaimService::purgeForDeletedUser(self::MEMBER, 'member', self::MEMBER);

        self::assertSame([], $this->claims());
        $ended = static fn (): array => array_values(array_filter(Log::rowsAfter(0, 10), static fn (object $r): bool => $r->action === 'owner_revoked'));
        self::assertCount(1, $ended());
        self::assertSame((string) self::MEMBER, (string) $ended()[0]->subject_user_id);
        self::assertContains([self::PAGE], array_column($GLOBALS['bcc_scheduled'], 'args'), 'and the page is on its way to being freed');
        $this->assertRefused($this->claim('validator'), 'no link, no new claim');

        ClaimService::purgeForDeletedUser(self::MEMBER, 'member', self::MEMBER);
        self::assertCount(1, $ended(), 'nothing left, nothing more on the record');
    }

    /** @param array<string, mixed> $result */
    private function assertRefused(array $result, string $why): void
    {
        self::assertSame(['success' => false, 'error' => 'transient', 'message' => self::TRY_AGAIN], $result, $why);
    }

    // ── what the hand-over of the page asks ─────────────────────────────

    public function testTheClaimBehindAHandOver(): void
    {
        $this->link();
        self::assertFalse(ClaimRepository::userOwnsPageThroughClaim(self::MEMBER, self::PAGE), 'before the claim');

        $claimId = (int) ($this->claim('validator')['claim_id'] ?? 0);
        self::assertTrue(ClaimRepository::userOwnsPageThroughClaim(self::MEMBER, self::PAGE));
        self::assertFalse(ClaimRepository::userOwnsPageThroughClaim(self::STRANGER, self::PAGE), "not anybody else's");

        self::assertTrue(ClaimRepository::revoke($claimId)['revoked']);
        self::assertFalse(ClaimRepository::userOwnsPageThroughClaim(self::MEMBER, self::PAGE), 'after the removal');
    }

    /** A page row alone is not a claim, and a holder never owns a page. */
    public function testOnlyAnOwningClaimCounts(): void
    {
        $this->link();
        $this->claim('page');
        self::assertFalse(ClaimRepository::userOwnsPageThroughClaim(self::MEMBER, self::PAGE));

        self::assertNotFalse(ClaimRepository::upsert(self::MEMBER, 'validator', $this->validatorId, self::WALLET, $this->chainId, 'holder'));
        self::assertTrue(ClaimRepository::userHoldsPageThroughAnyClaim(self::MEMBER, self::PAGE), 'the wider question');
        self::assertFalse(ClaimRepository::userOwnsPageThroughClaim(self::MEMBER, self::PAGE));
    }

    public function testAClaimThatCannotBeReadIsNotGone(): void
    {
        $this->first->failQueriesMatching = '/COUNT\(\*\) AS n\s+FROM ' . ClaimRepository::table() . '/';

        $this->expectException(RepositoryReadFailure::class);

        ClaimRepository::userOwnsPageThroughClaim(self::MEMBER, self::PAGE);
    }
}
