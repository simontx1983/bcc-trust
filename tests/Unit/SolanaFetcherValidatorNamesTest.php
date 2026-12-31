<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Fetchers\SolanaFetcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Solana validator names on the index run: what the rows carry, and that a
 * names read which fails in ANY way costs the run nothing and the chain's
 * circuit breaker nothing.
 *
 * The real ApiRetry, breaker and fetcher run; only the wire is scripted. Both
 * requests go to one JSON-RPC URL, so the scripted queue is ordered:
 * `getVoteAccounts` first, then the names read.
 */
#[CoversClass(SolanaFetcher::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SolanaFetcherValidatorNamesTest extends TestCase
{
    private const CHAIN = 18;
    private const TAG   = 'Va1idator1nfo111111111111111111111111111111';

    // Real, valid 32-byte base58 keys (system and sysvar accounts) for the
    // vote accounts; identities only need to be distinct strings.
    private const VOTE_A = 'Vote111111111111111111111111111111111111111';
    private const VOTE_B = 'Stake11111111111111111111111111111111111111';
    private const VOTE_C = 'Config1111111111111111111111111111111111111';

    private const ID_A = 'IdentityAAAA11111111111111111111111111111aaaa';
    private const ID_B = 'IdentityBBBB11111111111111111111111111111bbbb';
    private const ID_C = 'IdentityCCCC11111111111111111111111111111cccc';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/near-fetcher-wire-stubs.php';

        \BccWire::reset();
        \BccBreakerStore::reset();
    }

    private function fetcher(string $rpcUrl = 'https://rpc.solana.test'): SolanaFetcher
    {
        return new SolanaFetcher((object) [
            'id'         => self::CHAIN,
            'slug'       => 'solana',
            'chain_type' => 'solana',
            'rest_url'   => '',
            'rpc_url'    => $rpcUrl,
            'is_active'  => 1,
            'decimals'   => 9,
        ]);
    }

    /** @return array{code: int, body: string} */
    private static function voteAccounts(): array
    {
        $entry = static fn (string $node, string $vote, int $stake): array => [
            'nodePubkey' => $node, 'votePubkey' => $vote, 'activatedStake' => $stake, 'commission' => 5,
        ];

        return ['code' => 200, 'body' => (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => [
            'current'    => [$entry(self::ID_A, self::VOTE_A, 3000), $entry(self::ID_B, self::VOTE_B, 2000)],
            'delinquent' => [$entry(self::ID_C, self::VOTE_C, 1000)],
        ]])];
    }

    /** @param array<string, string|null> $names identity => name (null = published nothing) */
    private static function infoAccounts(array $names): array
    {
        $accounts = [];
        foreach ($names as $identity => $name) {
            $accounts[] = ['pubkey' => 'acct' . $identity, 'account' => ['data' => ['program' => 'config', 'parsed' => [
                'type' => 'validatorInfo',
                'info' => [
                    'keys'       => [['pubkey' => self::TAG, 'signer' => false], ['pubkey' => $identity, 'signer' => true]],
                    'configData' => $name === null ? [] : ['name' => $name],
                ],
            ]]]];
        }

        return ['code' => 200, 'body' => (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => $accounts])];
    }

    /** @return array<string, array<string, mixed>> identity => row */
    private function index(): array
    {
        $rows = [];
        foreach ($this->fetcher()->fetch_all_validators() as $row) {
            $rows[(string) $row['operator_address']] = $row;
        }

        return $rows;
    }

    private function placeholder(string $identity): string
    {
        return substr($identity, 0, 6) . '...' . substr($identity, -4);
    }

    /** @return list<string> */
    private function namesLog(): array
    {
        return array_values(array_filter(
            \BccBreakerStore::$log,
            static fn (string $l): bool => str_contains($l, '[Solana names]')
        ));
    }

    private function charges(): int
    {
        return \BccBreakerStore::counter(self::CHAIN) ?? 0;
    }

    public function testNamesBecomeMonikersAndTheRunLogsHowManyWereNamed(): void
    {
        \BccWire::$queue = [self::voteAccounts(), self::infoAccounts([self::ID_A => 'Alpha Staking', self::ID_B => null])];

        $rows = $this->index();

        self::assertCount(3, $rows);
        self::assertSame('Alpha Staking', $rows[self::ID_A]['moniker']);
        self::assertSame($this->placeholder(self::ID_B), $rows[self::ID_B]['moniker'], 'no name published: short address');
        self::assertSame($this->placeholder(self::ID_C), $rows[self::ID_C]['moniker'], 'no info account: short address');
        foreach ($rows as $row) {
            self::assertFalse($row['keep_moniker']);
        }

        $log = $this->namesLog();
        self::assertCount(1, $log, 'one line per run');
        self::assertStringContainsString('named 1 of 3', $log[0]);
        self::assertStringContainsString('source=chain', $log[0]);
    }

    public function testASharedNameShowsEveryHolderWithItsShortAddress(): void
    {
        \BccWire::$queue = [self::voteAccounts(), self::infoAccounts([
            self::ID_A => 'Coinbase Cloud',
            self::ID_B => 'COINBASE  cloud',
            self::ID_C => 'Different',
        ])];

        $rows = $this->index();

        self::assertSame('Coinbase Cloud (Iden...aaaa)', $rows[self::ID_A]['moniker']);
        self::assertSame('COINBASE cloud (Iden...bbbb)', $rows[self::ID_B]['moniker']);
        self::assertSame('Different', $rows[self::ID_C]['moniker']);
    }

    public function testAnUnusableNameFallsBackToTheShortAddress(): void
    {
        \BccWire::$queue = [self::voteAccounts(), self::infoAccounts([
            self::ID_A => 'https://evil.example',
            self::ID_B => "\u{202E}Beta\u{202C}",
        ])];

        $rows = $this->index();

        self::assertSame($this->placeholder(self::ID_A), $rows[self::ID_A]['moniker']);
        self::assertSame('Beta', $rows[self::ID_B]['moniker'], 'invisible overrides are removed, the name kept');
    }

    /**
     * ⚠ NAMED, NOT CONSTRUCTED: a data provider runs before setUp(), when the
     * WP_Error stub is not loaded yet.
     *
     * @return array<string, array{array<string, mixed>|string}>
     */
    public static function failedReads(): array
    {
        return [
            'transport failure'        => ['transport'],
            'http 429'                 => [['code' => 429, 'body' => '{"error":"rate limited"}']],
            'http 503'                 => [['code' => 503, 'body' => '{"error":"busy"}']],
            'http 500'                 => [['code' => 500, 'body' => '{"error":"internal"}']],
            'http 403 method refused'  => [['code' => 403, 'body' => '{"error":"forbidden"}']],
            'rpc error in a 200'       => [['code' => 200, 'body' => '{"jsonrpc":"2.0","id":1,"error":{"code":-32010,"message":"excluded from account secondary indexes"}}']],
            'method not found'         => [['code' => 200, 'body' => '{"jsonrpc":"2.0","id":1,"error":{"code":-32601,"message":"Method not found"}}']],
            'empty list'               => [['code' => 200, 'body' => '{"jsonrpc":"2.0","id":1,"result":[]}']],
            'not a list'               => [['code' => 200, 'body' => '{"jsonrpc":"2.0","id":1,"result":"nope"}']],
            'html page'                => [['code' => 200, 'body' => '<html>gateway</html>']],
            'only unrelated accounts'  => [['code' => 200, 'body' => '{"jsonrpc":"2.0","id":1,"result":[{"pubkey":"x","account":{"data":"base64"}}]}']],
        ];
    }

    /**
     * THE CENTRAL CLAIM. Whatever way the names read fails: every row is still
     * returned, carries the short address AND the keep flag (so the repository
     * leaves stored names alone), the breaker is untouched, and exactly one
     * `[Solana names]` line is logged.
     *
     * @param array{code: int, body: string}|string $failure
     */
    #[DataProvider('failedReads')]
    public function testAFailedNamesReadKeepsEveryStoredNameAndNeverChargesTheBreaker($failure): void
    {
        \BccWire::$queue  = [self::voteAccounts()];
        \BccWire::$always = $failure === 'transport' ? new \WP_Error('http_request_failed', 'cURL error 28') : $failure;

        $rows = $this->index();

        self::assertCount(3, $rows, 'the index run is unaffected');
        foreach ($rows as $identity => $row) {
            self::assertTrue($row['keep_moniker'], 'a failed read must keep the stored name');
            self::assertSame($this->placeholder($identity), $row['moniker']);
        }

        self::assertSame(0, $this->charges(), 'an optional read must not charge the chain\'s breaker');
        self::assertNull(\BccBreakerStore::state(self::CHAIN)['open'] ?? null, 'nor open it');

        $log = $this->namesLog();
        self::assertCount(1, $log, 'logged once per run');
        self::assertStringContainsString('names unavailable', $log[0]);
        self::assertGreaterThanOrEqual(2, count(\BccWire::$urls), 'the read WAS attempted');
    }

    public function testASuccessfulReadIsCachedAndNotRepeated(): void
    {
        \BccWire::$queue = [self::voteAccounts(), self::infoAccounts([self::ID_A => 'Alpha'])];
        $first = $this->index();
        $requests = count(\BccWire::$urls);

        $second = $this->index();

        self::assertSame($requests, count(\BccWire::$urls), 'no second request inside the cache window');
        self::assertSame('Alpha', $second[self::ID_A]['moniker']);
        self::assertSame($first[self::ID_A]['moniker'], $second[self::ID_A]['moniker']);
        $log = $this->namesLog();
        self::assertCount(2, $log);
        self::assertStringContainsString('source=cache', $log[1]);
    }

    public function testAValidatorListedAfterTheNamesWereReadStillGetsItsName(): void
    {
        $two = ['code' => 200, 'body' => (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => [
            'current'    => [['nodePubkey' => self::ID_A, 'votePubkey' => self::VOTE_A, 'activatedStake' => 3000, 'commission' => 5]],
            'delinquent' => [],
        ]])];
        \BccWire::$queue = [$two, self::infoAccounts([self::ID_A => 'Alpha', self::ID_B => 'Beta'])];
        $this->index();

        // A later run: the vote-account list is cached per process by URL, so
        // a second URL stands in for the next run's fresh read.
        \BccWire::$queue = [self::voteAccounts()];
        $rows = [];
        foreach ($this->fetcher('https://rpc2.solana.test')->fetch_all_validators() as $row) {
            $rows[(string) $row['operator_address']] = $row;
        }

        self::assertSame('Beta', $rows[self::ID_B]['moniker']);
        self::assertFalse($rows[self::ID_B]['keep_moniker']);
    }

    public function testAFailedReadIsNotRetriedStraightAway(): void
    {
        \BccWire::$queue  = [self::voteAccounts()];
        \BccWire::$always = ['code' => 403, 'body' => '{"error":"forbidden"}'];
        $this->index();
        $requests = count(\BccWire::$urls);

        $rows = $this->index();

        self::assertSame($requests, count(\BccWire::$urls), 'a refusing provider is not hit again on every run');
        self::assertTrue($rows[self::ID_A]['keep_moniker']);
    }

    /**
     * A resting provider is not asked. Called through the seam directly: with
     * the breaker open the vote-account read is blocked too, so a whole index
     * run would return nothing and prove nothing about the names.
     */
    public function testARestingBreakerSkipsTheReadAndKeepsNames(): void
    {
        \BccBreakerStore::seedOpen(self::CHAIN, 5, time());
        \BccWire::$always = self::infoAccounts([self::ID_A => 'Alpha']);

        $m = new \ReflectionMethod(SolanaFetcher::class, 'validatorMonikers');
        $m->setAccessible(true);
        $out = $m->invoke($this->fetcher(), [['nodePubkey' => self::ID_A, 'votePubkey' => self::VOTE_A]]);

        self::assertNull($out, 'null means every stored name is kept');
        self::assertSame([], \BccWire::$urls, 'no request while the provider is resting');
        $log = $this->namesLog();
        self::assertCount(1, $log);
        self::assertStringContainsString('resting', $log[0]);
    }

    public function testASingleValidatorFetchUsesTheCacheAndNeverReads(): void
    {
        \BccWire::$queue = [self::voteAccounts(), self::infoAccounts([self::ID_A => 'Alpha'])];
        $this->index();
        $requests = count(\BccWire::$urls);

        $row = $this->fetcher()->fetch_validator(self::ID_A);

        self::assertSame($requests, count(\BccWire::$urls), 'no network for a single fetch');
        self::assertSame('Alpha', $row['moniker']);
        self::assertFalse($row['keep_moniker']);
    }

    public function testASingleValidatorFetchWithNoCacheKeepsTheStoredName(): void
    {
        \BccWire::$queue = [self::voteAccounts()];

        $row = $this->fetcher()->fetch_validator(self::ID_A);

        self::assertTrue($row['keep_moniker']);
        self::assertCount(1, \BccWire::$urls, 'only the vote-account read: the names read is the index run\'s');
    }

    /** The names were read and this identity published none: the short address never replaces a stored name here. */
    public function testASingleReadOfAnUnnamedValidatorKeepsTheStoredName(): void
    {
        \BccWire::$queue = [self::voteAccounts(), self::infoAccounts([self::ID_B => 'Beta'])];
        $this->index();

        $data = $this->fetcher()->enrich_validator(self::ID_A, (object) ['id' => '7', 'vote_account' => self::VOTE_A]);

        self::assertSame(self::ID_A, $data['operator_address']);
        self::assertTrue($data['keep_moniker']);
    }

    // ── what the index run needs to know which validator an entry is ───

    /** Each entry carries its own vote account and history, also when its identity names two. */
    public function testEachEntrySaysWhoseItIs(): void
    {
        eval('namespace BCC\\Core\\Observability; final class DegradationMetrics { public static function record(string $subsystem, string $event): void {} }');
        $list = json_decode(self::voteAccounts()['body'], true);
        $list['result']['current'][1]['nodePubkey']   = self::ID_A;
        $list['result']['current'][0]['epochCredits'] = [[900, 5400, 5000]];
        $list['result']['delinquent'][0]['votePubkey'] = 'not an account';
        \BccWire::$queue = [['code' => 200, 'body' => (string) json_encode($list)], self::infoAccounts([self::ID_A => 'Alpha', self::ID_C => null])];

        $rows = $this->fetcher()->fetch_all_validators();

        self::assertSame([self::VOTE_A, self::VOTE_B, ''], array_column($rows, 'own_vote_account'));
        self::assertSame([null, null, null], array_column($rows, 'vote_account'), 'no account can be told from the identity alone');
        self::assertSame([[[900, 5400, 5000]], null, null], array_column($rows, 'epoch_credits'));
        self::assertSame([true, true, false], array_column($rows, 'name_published'));
    }

    /** @return array<string, array{string|null, string, bool}> stored vote account, stored identity, is there an answer */
    public static function storedValidators(): array
    {
        return [
            'its account under its identity'     => [self::VOTE_A, self::ID_A, true],
            'another account under its identity' => [self::VOTE_B, self::ID_A, false],
            'its account under a new identity'   => [self::VOTE_A, self::ID_C, false],
            'no account stored'                  => [null, self::ID_A, false],
        ];
    }

    /** A single read takes the figures of the stored vote account only, never of whoever has the identity. */
    #[DataProvider('storedValidators')]
    public function testASingleReadFollowsTheStoredVoteAccount(?string $vote, string $identity, bool $answers): void
    {
        \BccWire::$queue = [self::voteAccounts(), self::infoAccounts([])];
        $this->index();

        $data = $this->fetcher()->enrich_validator($identity, (object) ['id' => '7', 'vote_account' => $vote]);

        self::assertSame($answers ? self::ID_A : null, $data['operator_address'] ?? null);
        self::assertSame([], $this->fetcher()->enrich_validator($identity), 'and without the stored row there is no answer');
    }
}
