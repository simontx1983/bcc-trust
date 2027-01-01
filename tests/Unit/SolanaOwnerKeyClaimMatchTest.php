<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Services\ClaimReverifySweepService;
use BCC\Trust\Onchain\Services\ClaimService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The Solana owner-key match a validator claim runs (rev 3.13 §3), through
 * the real SolanaVoteAuthorityFetcher over a scripted wire:
 *
 *  - the member is rate limited on every attempt; the validator only on a
 *    chain read, since a settled answer from the last minute is reused
 *    (never by the sweep); a refused limit reads nothing;
 *  - only the STORED vote account and identity are sent;
 *  - a linked wallet equal to the identity is never a candidate (R5), and
 *    with no candidate nothing is limited or read;
 *  - an answer the endpoints cannot settle is "not now", never "your wallet
 *    does not match";
 *  - so is everything that leaves open whether the vote account is still the
 *    one BCC stored: both endpoints must show its stored credit history going
 *    on, also when the answer comes from the cache.
 *
 * Separate processes: the Throttle stub and the endpoint constant must not leak.
 */
#[CoversClass(ClaimService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SolanaOwnerKeyClaimMatchTest extends TestCase
{
    private const USER      = 42;
    private const VALIDATOR = 9;
    private const CHAIN     = 19;
    private const VOTE      = 'VVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVV';
    private const NODE      = 'NNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNN';
    private const OWNER     = 'WWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWW';
    private const OTHER     = 'XXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXX';

    private const VALIDATOR_KEY = 'bcc_throttle_solana_owner_key_claim_validator_' . self::VALIDATOR;

    protected function setUp(): void
    {
        parent::setUp();
        if (!function_exists('wp_cache_set')) {
            // The stubs' object cache (BccBreakerStore, `group:key`), with
            // each set also recorded with its group and lifetime. Declared
            // first, so the stub file keeps its own get and delete over the
            // same store.
            eval('function wp_cache_set(string $key, $data, string $group = "", int $expire = 0): bool { \BccBreakerStore::$cache[$group . ":" . $key] = $data; $GLOBALS["__cache_sets"][] = [$key, $group, $expire]; return true; }');
        }
        require_once __DIR__ . '/../Stubs/solana-vote-authority-stubs.php';
        \BccSolanaWire::reset();
        if (!defined('BCC_HELIUS_RPC_URL')) {
            define('BCC_HELIUS_RPC_URL', 'https://mainnet.helius-rpc.test/?api-key=TESTKEY');
        }
        if (!class_exists('\\BCC\\Core\\Security\\Throttle', false)) {
            // Records every call and counts per key, refusing past the limit
            // (as the real limiter does within one window) or a listed key.
            eval('namespace BCC\\Core\\Security; final class Throttle { public static function allow(string $action, int $limit = 10, int $window = 60, ?string $key = null, bool $countDenied = true): bool { $GLOBALS["__throttle"][] = [$action, $limit, $window, $key]; $n = $GLOBALS["__throttle_n"][$key] = ($GLOBALS["__throttle_n"][$key] ?? 0) + 1; return $n <= $limit && !in_array($key, $GLOBALS["__throttle_deny"], true); } }');
        }
        $GLOBALS['__throttle']      = [];
        $GLOBALS['__throttle_n']    = [];
        $GLOBALS['__throttle_deny'] = [];
        $GLOBALS['__cache_sets']    = [];
        $GLOBALS['wpdb']            = new \BccSolanaVoteDb();
        self::stored();
    }

    /**
     * What is stored for the validator: a history that BccSolanaWire::CREDITS
     * goes on from, unless a test says otherwise.
     *
     * @param array<string, mixed> $columns
     */
    private static function stored(array $columns = []): void
    {
        /** @var \BccSolanaVoteDb $db */
        $db      = $GLOBALS['wpdb'];
        $db->row = array_replace([
            'id' => '9', 'operator_address' => self::NODE, 'vote_account' => self::VOTE, 'last_indexed_at' => '2026-11-23 12:00:00',
            's_vote_account' => self::VOTE, 'epoch' => '899', 'credits' => '5000', 'case_kind' => null, 'case_state' => null,
            'seen_identity' => null, 'seen_vote' => null, 'case_since' => null, 'unclear_since' => null,
            'checked_at' => '2026-11-23 12:00:00', 'keep_name' => '0',
        ], $columns);
    }

    /** Both endpoints answer the vote account with $withdrawer and $node. */
    private static function chainSays(string $withdrawer, string $node = self::NODE): void
    {
        \BccSolanaWire::route('helius-rpc.test', \BccSolanaWire::voteAccount($withdrawer, $node));
        \BccSolanaWire::route('mainnet-beta', \BccSolanaWire::voteAccount($withdrawer, $node));
    }

    /**
     * One owner-key attempt by $userId against the validator as stored
     * (its chain, vote account and identity).
     *
     * @param list<array{0: string, 1: int}> $wallets [address, chain id]
     * @return array<string, mixed>
     */
    private static function match(array $wallets, string $vote = self::VOTE, int $userId = self::USER, string $identity = self::NODE, int $chainId = self::CHAIN): array
    {
        $m = new ReflectionMethod(ClaimService::class, 'matchOwnerKey');
        $m->setAccessible(true);

        $result = $m->invoke(
            null,
            $userId,
            array_map(static fn (array $w): object => (object) ['wallet_address' => $w[0], 'chain_id' => $w[1]], $wallets),
            (object) ['id' => self::VALIDATOR, 'chain_id' => $chainId, 'operator_address' => $identity, 'vote_account' => $vote]
        );
        self::assertIsArray($result);

        return $result;
    }

    /** How many times the validator limit was charged. */
    private static function validatorCharges(): int
    {
        return count(array_filter($GLOBALS['__throttle'], static fn (array $call): bool => $call[3] === self::VALIDATOR_KEY));
    }

    /**
     * The owner-key match the claim path makes, as member $userId with an unrelated wallet.
     *
     * @return array<string, mixed>
     */
    private static function otherMemberTries(int $userId): array
    {
        return self::match([[self::OTHER, self::CHAIN]], self::VOTE, $userId);
    }

    /** @return list<array{0: string, 1: int, 2: int, 3: string}> */
    private static function expectedLimits(): array
    {
        return [
            ['solana_owner_key_claim', 5, 600, 'bcc_throttle_solana_owner_key_claim_user_' . self::USER],
            ['solana_owner_key_claim', 20, 600, 'bcc_throttle_solana_owner_key_claim_validator_' . self::VALIDATOR],
        ];
    }

    public function testTheWalletHoldingTheWithdrawAuthorityIsTheMatch(): void
    {
        self::chainSays(self::OWNER);

        $result = self::match([[self::OTHER, self::CHAIN], [self::OWNER, self::CHAIN]]);

        self::assertSame(['match' => ['wallet_address' => self::OWNER, 'chain_id' => self::CHAIN, 'role' => 'operator', 'owner_key' => true, 'proven' => ['vote_account' => self::VOTE, 'identity' => self::NODE]]], $result);
        self::assertSame(self::expectedLimits(), $GLOBALS['__throttle'], 'the member and the validator, each limited once');
    }

    public function testOnlyTheStoredVoteAccountIsRead(): void
    {
        self::chainSays(self::OWNER);

        self::match([[self::OWNER, self::CHAIN]]);

        self::assertCount(2, \BccSolanaWire::$bodies, 'one read per endpoint');
        foreach (\BccSolanaWire::$bodies as [, $body]) {
            $request = json_decode($body, true);
            self::assertSame('getAccountInfo', $request['method'] ?? null);
            self::assertSame(self::VOTE, $request['params'][0] ?? null);
            self::assertStringNotContainsString(self::OWNER, $body, 'never a value the member supplied');
        }
    }

    public function testARefusedMemberLimitReadsNothing(): void
    {
        self::chainSays(self::OWNER);
        $GLOBALS['__throttle_deny'] = ['bcc_throttle_solana_owner_key_claim_user_' . self::USER];

        self::assertSame('rate_limited', self::match([[self::OWNER, self::CHAIN]])['error'] ?? null);
        self::assertSame([], \BccSolanaWire::$bodies);
    }

    public function testARefusedValidatorLimitReadsNothing(): void
    {
        self::chainSays(self::OWNER);
        $GLOBALS['__throttle_deny'] = ['bcc_throttle_solana_owner_key_claim_validator_' . self::VALIDATOR];

        self::assertSame('rate_limited', self::match([[self::OWNER, self::CHAIN]])['error'] ?? null);
        self::assertSame(self::expectedLimits(), $GLOBALS['__throttle']);
        self::assertSame([], \BccSolanaWire::$bodies);
    }

    /** R5: the identity key is proven only through its own challenge, never as a linked wallet. */
    public function testTheIdentityWalletIsNeverACandidate(): void
    {
        self::chainSays(self::NODE);

        self::assertSame(['match' => null], self::match([[self::NODE, self::CHAIN]]));
        self::assertSame([], $GLOBALS['__throttle'], 'no candidate: nothing is limited');
        self::assertSame([], \BccSolanaWire::$bodies, 'and nothing is read');
    }

    public function testNoWalletOnTheChainReadsNothing(): void
    {
        self::assertSame(['match' => null], self::match([[self::OWNER, self::CHAIN + 1]]));
        self::assertSame([], $GLOBALS['__throttle']);
        self::assertSame([], \BccSolanaWire::$bodies);
    }

    public function testAnAgreedWithdrawerNoWalletHoldsIsNoMatch(): void
    {
        self::chainSays(self::OTHER);

        self::assertSame(['match' => null], self::match([[self::OWNER, self::CHAIN]]));
    }

    /** "Not now": the endpoints disagree, the chain names another identity, or there is no vote account on record. */
    public function testAnAnswerTheEndpointsCannotSettleIsNotNow(): void
    {
        \BccSolanaWire::route('helius-rpc.test', \BccSolanaWire::voteAccount(self::OWNER, self::NODE));
        \BccSolanaWire::route('mainnet-beta', \BccSolanaWire::voteAccount(self::OTHER, self::NODE));
        self::assertSame('owner_key_unavailable', self::match([[self::OWNER, self::CHAIN]])['error'] ?? null);

        \BccSolanaWire::reset();
        self::chainSays(self::OWNER, self::OTHER);
        self::assertSame('owner_key_unavailable', self::match([[self::OWNER, self::CHAIN]])['error'] ?? null, 'the stored identity must be the one the chain names');

        \BccSolanaWire::reset();
        self::assertSame('owner_key_unavailable', self::match([[self::OWNER, self::CHAIN]], '')['error'] ?? null);
        self::assertSame([], \BccSolanaWire::$bodies, 'no vote account on record: nothing is read');
    }

    // ── the validator limit counts chain reads, not attempts ───────────

    /**
     * ⭐ The validator limit counts chain reads, not attempts: attempts
     * answered from a recent settled answer are not counted, so after more
     * attempts than the limit the owner's is still answered.
     */
    public function testTheValidatorLimitCountsReadsNotAttempts(): void
    {
        self::chainSays(self::OWNER);
        self::assertSame(['match' => null], self::otherMemberTries(100), 'the first attempt reads and caches the answer');

        // 24 more attempts, from several members.
        for ($member = 101; $member <= 106; $member++) {
            for ($attempt = 1; $attempt <= 4; $attempt++) {
                self::assertSame(['match' => null], self::otherMemberTries($member), "member {$member}, attempt {$attempt}");
            }
        }

        self::assertSame(
            self::OWNER,
            self::match([[self::OWNER, self::CHAIN]])['match']['wallet_address'] ?? null
        );
        self::assertSame(1, self::validatorCharges(), 'only the one read was charged');
        self::assertCount(2, \BccSolanaWire::$bodies, 'one read, one request per endpoint');
    }

    /** A hit reads nothing and charges only the member. A settled answer is cached once, for 60 s, in the chain-read group. */
    public function testAHitReadsNothingAndChargesOnlyTheMember(): void
    {
        self::chainSays(self::OWNER);
        self::match([[self::OWNER, self::CHAIN]]);

        self::assertCount(1, $GLOBALS['__cache_sets']);
        [$key, $group, $ttl] = $GLOBALS['__cache_sets'][0];
        self::assertSame(['bcc_onchain', 60], [$group, $ttl]);
        self::assertStringNotContainsString(self::VOTE, (string) $key, 'keyed by a hash of the stored row');

        $GLOBALS['__throttle'] = [];
        $result = self::match([[self::OWNER, self::CHAIN]], self::VOTE, self::USER + 1);

        self::assertSame(self::OWNER, $result['match']['wallet_address'] ?? null);
        self::assertCount(2, \BccSolanaWire::$bodies, 'no second read');
        self::assertSame(
            [['solana_owner_key_claim', 5, 600, 'bcc_throttle_solana_owner_key_claim_user_' . (self::USER + 1)]],
            $GLOBALS['__throttle'],
            'the member only'
        );
        self::assertCount(1, $GLOBALS['__cache_sets'], 'a hit never extends the answer\'s minute');
    }

    /** With no settled answer every attempt is a read, and the validator limit still caps the reads. */
    public function testWithNoSettledAnswerTheValidatorLimitStillCapsReads(): void
    {
        self::chainCannotSettle('disagree');

        // 5 members × 4 attempts: 20 reads, the validator's limit.
        for ($member = 101; $member <= 105; $member++) {
            for ($attempt = 1; $attempt <= 4; $attempt++) {
                self::assertSame('owner_key_unavailable', self::otherMemberTries($member)['error'] ?? null, "member {$member}, attempt {$attempt}");
            }
        }
        self::assertCount(40, \BccSolanaWire::$bodies, 'every attempt read both endpoints');

        self::assertSame('rate_limited', self::otherMemberTries(106)['error'] ?? null, 'the 21st read in the window is refused');
        self::assertCount(40, \BccSolanaWire::$bodies, 'and reads nothing');
        self::assertSame([], $GLOBALS['__cache_sets']);
    }

    /** @return array<string, array{string}> */
    public static function unsettledAnswers(): array
    {
        return [
            'the endpoints disagree'      => ['disagree'],
            'the chain names another identity' => ['identity'],
            'not a vote account'          => ['absent'],
            'an endpoint cannot answer'   => ['rpc_error'],
        ];
    }

    /** Script one way the endpoints fail to settle an answer. */
    private static function chainCannotSettle(string $how): void
    {
        $answers = [
            'disagree'  => [\BccSolanaWire::voteAccount(self::OWNER, self::NODE), \BccSolanaWire::voteAccount(self::OTHER, self::NODE)],
            'identity'  => array_fill(0, 2, \BccSolanaWire::voteAccount(self::OWNER, self::OTHER)),
            'absent'    => array_fill(0, 2, \BccSolanaWire::result(null)),
            'rpc_error' => array_fill(0, 2, \BccSolanaWire::rpcError()),
        ][$how];
        \BccSolanaWire::route('helius-rpc.test', $answers[0]);
        \BccSolanaWire::route('mainnet-beta', $answers[1]);
    }

    /** Only a settled answer is cached: after any other, the next attempt reads again. */
    #[DataProvider('unsettledAnswers')]
    public function testOnlyASettledAnswerIsCached(string $how): void
    {
        self::chainCannotSettle($how);
        self::assertSame('owner_key_unavailable', self::match([[self::OWNER, self::CHAIN]])['error'] ?? null);
        self::assertSame([], $GLOBALS['__cache_sets'], 'nothing is cached');

        \BccSolanaWire::reset();
        self::chainSays(self::OWNER);
        self::assertSame(self::OWNER, self::match([[self::OWNER, self::CHAIN]], self::VOTE, self::USER + 1)['match']['wallet_address'] ?? null);
        self::assertCount(2, \BccSolanaWire::$bodies, 'the next attempt reads');
        self::assertSame(2, self::validatorCharges(), 'and both attempts were charged as reads');
    }

    /** The key is the stored row: another vote account, identity or chain is a miss, and is read. */
    public function testTheCachedAnswerFollowsTheStoredRow(): void
    {
        self::chainSays(self::OWNER);
        self::match([[self::OWNER, self::CHAIN]]);
        self::assertCount(2, \BccSolanaWire::$bodies);

        self::stored(['s_vote_account' => 'VVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVW']);
        self::match([[self::OWNER, self::CHAIN]], 'VVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVW', self::USER + 1);
        self::assertCount(4, \BccSolanaWire::$bodies, 'another vote account');

        self::stored();
        self::match([[self::OWNER, self::CHAIN]], self::VOTE, self::USER + 2, self::OTHER);
        self::assertCount(6, \BccSolanaWire::$bodies, 'another identity');

        self::match([[self::OWNER, self::CHAIN + 1]], self::VOTE, self::USER + 3, self::NODE, self::CHAIN + 1);
        self::assertCount(8, \BccSolanaWire::$bodies, 'another chain');
        self::assertSame(4, self::validatorCharges());
    }

    /** The weekly sweep never uses the claim path's cache: it reads even with a settled answer cached. */
    public function testTheSweepReadsFreshWithASettledAnswerCached(): void
    {
        self::chainSays(self::OWNER);
        self::match([[self::OWNER, self::CHAIN]]);
        self::assertCount(2, \BccSolanaWire::$bodies);

        $read = new ReflectionMethod(ClaimReverifySweepService::class, 'voteAuthority');
        $read->setAccessible(true);

        $answer = $read->invoke(new ClaimReverifySweepService(), self::VOTE, self::NODE);
        self::assertSame([true, self::OWNER, self::NODE], [$answer['ok'], $answer['withdrawer'], $answer['node']]);
        self::assertCount(4, \BccSolanaWire::$bodies, 'a fresh read');
    }

    /** The member limit is unchanged: it counts every attempt, hits included. */
    public function testTheMemberLimitStillCountsEveryAttempt(): void
    {
        self::chainSays(self::OWNER);
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            self::assertSame(self::OWNER, self::match([[self::OWNER, self::CHAIN]])['match']['wallet_address'] ?? null, "attempt {$attempt}");
        }

        self::assertSame('rate_limited', self::match([[self::OWNER, self::CHAIN]])['error'] ?? null, 'the 6th attempt, with the answer still cached');
        self::assertCount(2, \BccSolanaWire::$bodies);
    }

    /** @return array<string, array{mixed}> */
    public static function untrustedCacheValues(): array
    {
        return [
            'no withdrawer'         => [['ok' => true, 'node' => self::NODE]],
            'an empty withdrawer'   => [['ok' => true, 'withdrawer' => '', 'node' => self::NODE]],
            'no node key'           => [['ok' => true, 'withdrawer' => self::OTHER]],
            'ok is merely truthy'   => [['ok' => 1, 'withdrawer' => self::OTHER, 'node' => self::NODE]],
            'an unsettled answer'   => [['ok' => false, 'reason' => 'unavailable']],
            'no credit histories'   => [['ok' => true, 'withdrawer' => self::OTHER, 'node' => self::NODE]],
            'not an array'          => ['ok'],
        ];
    }

    /** A cached value that is not a well-formed settled answer is never used: the chain is read and the limit charged. */
    #[DataProvider('untrustedCacheValues')]
    public function testACachedValueThatIsNotASettledAnswerIsReadAfresh(mixed $value): void
    {
        self::chainSays(self::OWNER);
        self::match([[self::OWNER, self::CHAIN]]);
        [$key, $group] = $GLOBALS['__cache_sets'][0];
        \BccBreakerStore::$cache[$group . ':' . $key] = $value;

        $result = self::match([[self::OWNER, self::CHAIN]], self::VOTE, self::USER + 1);

        self::assertSame(self::OWNER, $result['match']['wallet_address'] ?? null);
        self::assertCount(4, \BccSolanaWire::$bodies, 'read afresh');
        self::assertSame(2, self::validatorCharges());
    }

    // ── is it still the vote account BCC stored? ───────────────────────

    /** @return array<string, array{array<string, mixed>|null}> what is stored; null = the read fails */
    public static function nothingToCompareWith(): array
    {
        return [
            'no history stored yet'               => [['s_vote_account' => null, 'epoch' => null, 'credits' => null]],
            'the account, but no finished epoch'  => [['epoch' => null, 'credits' => null]],
            'a history of another vote account'   => [['s_vote_account' => self::OTHER]],
            'a suspected history'                 => [['case_kind' => 'history', 'case_state' => 'suspected']],
            'a held case'                         => [['case_kind' => 'other_vote', 'case_state' => 'held']],
            'the read fails'                      => [null],
        ];
    }

    /**
     * ⭐ Without a stored history to compare with, or with an open question
     * about it, the claim waits, and the chain is not even asked.
     *
     * @param array<string, mixed>|null $columns
     */
    #[DataProvider('nothingToCompareWith')]
    public function testWithNothingToCompareWithTheClaimWaits(?array $columns): void
    {
        self::chainSays(self::OWNER);
        self::stored($columns ?? []);
        $GLOBALS['wpdb']->fails = $columns === null;

        self::assertSame('owner_key_unavailable', self::match([[self::OWNER, self::CHAIN]])['error'] ?? null);
        self::assertSame([], \BccSolanaWire::$bodies);
        self::assertSame(0, self::validatorCharges());
    }

    /** A new identity address that waits for staff leaves the vote account itself in no doubt. */
    public function testACaseAboutTheIdentityAloneIsLeftToTheChain(): void
    {
        self::chainSays(self::OWNER);
        self::stored(['case_kind' => 'new_identity', 'case_state' => 'waiting', 'seen_identity' => self::OTHER]);

        self::assertSame(self::OWNER, self::match([[self::OWNER, self::CHAIN]])['match']['wallet_address'] ?? null);

        \BccSolanaWire::reset();
        \BccBreakerStore::$cache = [];
        self::chainSays(self::OWNER, self::OTHER);
        self::assertSame('owner_key_unavailable', self::match([[self::OWNER, self::CHAIN]])['error'] ?? null, 'the chain names the new one');
    }

    /** @return array<string, array{string, string}> what the first and the second endpoint show */
    public static function notTheStoredHistory(): array
    {
        return [
            'both show another one'       => ['another', 'another'],
            'only the first goes on'      => ['stored', 'another'],
            'only the second goes on'     => ['another', 'stored'],
            'one shows an empty one'      => ['stored', 'empty'],
            'one leaves the field out'    => ['stored', 'absent'],
            'one no longer has the epoch' => ['stored', 'later'],
        ];
    }

    /** ⭐ One endpoint alone never proves it: both must show the stored history going on. */
    #[DataProvider('notTheStoredHistory')]
    public function testBothEndpointsMustShowTheStoredHistoryGoingOn(string $first, string $second): void
    {
        $shows = [
            'stored'  => \BccSolanaWire::CREDITS,
            'another' => [['epoch' => 899, 'credits' => '700', 'previousCredits' => '0'], ['epoch' => 900, 'credits' => '900', 'previousCredits' => '700']],
            'empty'   => [],
            'absent'  => null,
            'later'   => [['epoch' => 990, 'credits' => '9000', 'previousCredits' => '8000']],
        ];
        \BccSolanaWire::route('helius-rpc.test', \BccSolanaWire::voteAccount(self::OWNER, self::NODE, credits: $shows[$first]));
        \BccSolanaWire::route('mainnet-beta', \BccSolanaWire::voteAccount(self::OWNER, self::NODE, credits: $shows[$second]));

        self::assertSame('owner_key_unavailable', self::match([[self::OWNER, self::CHAIN]])['error'] ?? null);
        self::assertCount(2, \BccSolanaWire::$bodies, 'both were asked');
    }

    /** A cached answer is compared with what is stored NOW, not with what was stored when it was read. */
    public function testACachedAnswerIsStillCompared(): void
    {
        self::chainSays(self::OWNER);
        self::assertSame(self::OWNER, self::match([[self::OWNER, self::CHAIN]])['match']['wallet_address'] ?? null);

        self::stored(['credits' => '5001']);
        self::assertSame('owner_key_unavailable', self::match([[self::OWNER, self::CHAIN]])['error'] ?? null);

        self::stored(['case_kind' => 'history', 'case_state' => 'held']);
        self::assertSame('owner_key_unavailable', self::match([[self::OWNER, self::CHAIN]])['error'] ?? null);
        self::assertCount(2, \BccSolanaWire::$bodies, 'the answer came from the cache');
    }
}
