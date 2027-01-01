<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Services\SolanaVoteAuthorityFetcher as Fetcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * S1 of the Solana validator claim: the vote account's withdraw authority
 * and node key, as two independent endpoints agree on them.
 *
 * The real ApiRetry and breaker run; only the wire is scripted, by URL.
 */
#[CoversClass(Fetcher::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SolanaVoteAuthorityFetcherTest extends TestCase
{
    private const HELIUS = 'https://mainnet.helius-rpc.test/?api-key=SECRETKEY123';
    private const PUBLIC = 'https://api.mainnet-beta.solana.com';
    private const VOTE   = 'VVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVV';
    private const NODE   = 'NNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNN';
    private const OWNER  = 'WWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWW';
    private const OTHER  = 'XXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXX';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/solana-vote-authority-stubs.php';
        \BccSolanaWire::reset();
        \BccBreakerStore::reset();
        \BCC\Core\Observability\DegradationMetrics::$records = [];
    }

    /** @return array<string, string> */
    private static function pair(): array
    {
        return ['helius' => self::HELIUS, 'public' => self::PUBLIC];
    }

    /** @return array<string, mixed> */
    private static function fetch(?array $endpoints = null, string $vote = self::VOTE, string $identity = self::NODE): array
    {
        return Fetcher::fetchFrom($endpoints ?? self::pair(), $vote, $identity, time() + Fetcher::DEADLINE);
    }

    public function testBothEndpointsAgreeingOnTheStoredIdentityGiveTheWithdrawAuthority(): void
    {
        \BccSolanaWire::route('helius-rpc.test', \BccSolanaWire::voteAccount(self::OWNER, self::NODE));
        \BccSolanaWire::route('mainnet-beta', \BccSolanaWire::voteAccount(self::OWNER, self::NODE));

        $history = [[898, 4000, 3000], [899, 5000, 4000], [900, 5400, 5000]];
        self::assertSame(['ok' => true, 'withdrawer' => self::OWNER, 'node' => self::NODE, 'histories' => [$history, $history]], self::fetch());

        self::assertCount(2, \BccSolanaWire::$bodies);
        foreach (\BccSolanaWire::$bodies as [, $body]) {
            $request = json_decode($body, true);
            self::assertSame('getAccountInfo', $request['method'] ?? null);
            self::assertSame([self::VOTE, ['encoding' => 'jsonParsed', 'commitment' => 'finalized']], $request['params'] ?? null);
        }
    }

    /**
     * Each endpoint's credit history is its own answer: the running epoch
     * moves between two reads, so a difference is no disagreement, and an
     * answer without a readable one says so instead of borrowing the other's.
     */
    public function testEachEndpointsOwnCreditHistoryIsHandedOver(): void
    {
        \BccSolanaWire::route('helius-rpc.test', \BccSolanaWire::voteAccount(self::OWNER, self::NODE, credits: [['epoch' => 900, 'credits' => '5400', 'previousCredits' => '5000']]));
        \BccSolanaWire::route('mainnet-beta', \BccSolanaWire::voteAccount(self::OWNER, self::NODE, credits: [['epoch' => 900, 'credits' => '5416', 'previousCredits' => '5000']]));
        self::assertSame([[[900, 5400, 5000]], [[900, 5416, 5000]]], self::fetch()['histories'] ?? null);

        \BccSolanaWire::reset();
        \BccSolanaWire::route('helius-rpc.test', \BccSolanaWire::voteAccount(self::OWNER, self::NODE, credits: null));
        \BccSolanaWire::route('mainnet-beta', \BccSolanaWire::voteAccount(self::OWNER, self::NODE, credits: []));
        self::assertSame([null, []], self::fetch()['histories'] ?? null, 'unreadable is not the same as empty');
        self::assertSame([], \BCC\Core\Observability\DegradationMetrics::$records);
    }

    public function testEndpointsThatDisagreeOnTheWithdrawerRefuse(): void
    {
        \BccSolanaWire::route('helius-rpc.test', \BccSolanaWire::voteAccount(self::OWNER, self::NODE));
        \BccSolanaWire::route('mainnet-beta', \BccSolanaWire::voteAccount(self::OTHER, self::NODE));

        self::assertSame(['ok' => false, 'reason' => 'disagreement'], self::fetch());
        self::assertSame([['solana_vote_authority', 'disagreement']], \BCC\Core\Observability\DegradationMetrics::$records);
    }

    public function testAgreementAndAFailedReadRecordNoDisagreement(): void
    {
        \BccSolanaWire::route('helius-rpc.test', \BccSolanaWire::voteAccount(self::OWNER, self::NODE));
        \BccSolanaWire::route('mainnet-beta', \BccSolanaWire::voteAccount(self::OWNER, self::NODE));
        self::fetch();
        \BccSolanaWire::reset();
        \BccSolanaWire::route('helius-rpc.test', ['code' => 500, 'body' => 'fail']);
        \BccSolanaWire::route('mainnet-beta', \BccSolanaWire::voteAccount(self::OWNER, self::NODE));
        self::fetch();

        self::assertSame([], \BCC\Core\Observability\DegradationMetrics::$records);
    }

    public function testBothReadsShareOneDeadlineAndASpentOneAsksNothing(): void
    {
        \BccSolanaWire::route('helius-rpc.test', \BccSolanaWire::voteAccount(self::OWNER, self::NODE));
        \BccSolanaWire::route('mainnet-beta', \BccSolanaWire::voteAccount(self::OWNER, self::NODE));

        self::assertSame(
            ['ok' => false, 'reason' => 'unavailable'],
            Fetcher::fetchFrom(self::pair(), self::VOTE, self::NODE, time())
        );
        self::assertSame([], \BccSolanaWire::$bodies, 'no attempt starts past the shared deadline');
        self::assertLessThanOrEqual(20, Fetcher::DEADLINE, 'both reads together stay well inside a 30 s PHP limit');
    }

    public function testFailingReadsNeverChargeTheChainBreaker(): void
    {
        \BccSolanaWire::route('helius-rpc.test', ['code' => 500, 'body' => 'fail']);
        \BccSolanaWire::route('mainnet-beta', \BccSolanaWire::voteAccount(self::OWNER, self::NODE));

        for ($i = 0; $i < 6; $i++) {
            self::assertSame(['ok' => false, 'reason' => 'unavailable'], self::fetch());
        }

        self::assertSame([], \BccBreakerStore::$options, 'no breaker counter, open state or success stamp');
        self::assertSame([], \BccBreakerStore::$transients);
    }

    public function testEndpointsThatDisagreeOnTheNodeKeyRefuse(): void
    {
        \BccSolanaWire::route('helius-rpc.test', \BccSolanaWire::voteAccount(self::OWNER, self::NODE));
        \BccSolanaWire::route('mainnet-beta', \BccSolanaWire::voteAccount(self::OWNER, self::OTHER));

        self::assertSame(['ok' => false, 'reason' => 'disagreement'], self::fetch());
    }

    public function testAVoteAccountOfAnotherIdentityRefuses(): void
    {
        \BccSolanaWire::route('helius-rpc.test', \BccSolanaWire::voteAccount(self::OWNER, self::OTHER));
        \BccSolanaWire::route('mainnet-beta', \BccSolanaWire::voteAccount(self::OWNER, self::OTHER));

        self::assertSame(['ok' => false, 'reason' => 'identity_mismatch'], self::fetch());
    }

    public function testAnEndpointThatFailsMakesTheAnswerUnavailable(): void
    {
        \BccSolanaWire::route('helius-rpc.test', \BccSolanaWire::voteAccount(self::OWNER, self::NODE));
        \BccSolanaWire::route('mainnet-beta', ['code' => 503, 'body' => 'busy']);

        self::assertSame(['ok' => false, 'reason' => 'unavailable'], self::fetch());
    }

    public function testAnRpcErrorMakesTheAnswerUnavailable(): void
    {
        \BccSolanaWire::route('helius-rpc.test', \BccSolanaWire::rpcError());
        \BccSolanaWire::route('mainnet-beta', \BccSolanaWire::voteAccount(self::OWNER, self::NODE));

        self::assertSame(['ok' => false, 'reason' => 'unavailable'], self::fetch());
    }

    public function testAnAccountTheVoteProgramDoesNotOwnIsNoAnswer(): void
    {
        \BccSolanaWire::route('helius-rpc.test', \BccSolanaWire::voteAccount(self::OWNER, self::NODE, '11111111111111111111111111111111'));
        \BccSolanaWire::route('mainnet-beta', \BccSolanaWire::voteAccount(self::OWNER, self::NODE, '11111111111111111111111111111111'));

        self::assertSame(['ok' => false, 'reason' => 'unavailable'], self::fetch());
    }

    public function testAVoteProgramAccountThatDoesNotParseAsAVoteAccountIsNoAnswer(): void
    {
        \BccSolanaWire::route('helius-rpc.test', \BccSolanaWire::voteAccount(self::OWNER, self::NODE, 'Vote111111111111111111111111111111111111111', 'uninitialized'));
        \BccSolanaWire::route('mainnet-beta', \BccSolanaWire::voteAccount(self::OWNER, self::NODE, 'Vote111111111111111111111111111111111111111', 'uninitialized'));

        self::assertSame(['ok' => false, 'reason' => 'unavailable'], self::fetch());
    }

    public function testAVoteAccountWithoutUsableKeysIsNoAnswer(): void
    {
        \BccSolanaWire::route('helius-rpc.test', \BccSolanaWire::voteAccount('not a key', self::NODE));
        \BccSolanaWire::route('mainnet-beta', \BccSolanaWire::voteAccount('not a key', self::NODE));

        self::assertSame(['ok' => false, 'reason' => 'unavailable'], self::fetch());
    }

    public function testAnAccountNeitherEndpointHasIsNotAVoteAccountAndOneMissingIsADisagreement(): void
    {
        \BccSolanaWire::route('helius-rpc.test', \BccSolanaWire::result(null));
        \BccSolanaWire::route('mainnet-beta', \BccSolanaWire::result(null));
        self::assertSame(['ok' => false, 'reason' => 'not_a_vote_account'], self::fetch());

        \BccSolanaWire::reset();
        \BccSolanaWire::route('helius-rpc.test', \BccSolanaWire::result(null));
        \BccSolanaWire::route('mainnet-beta', \BccSolanaWire::voteAccount(self::OWNER, self::NODE));
        self::assertSame(['ok' => false, 'reason' => 'disagreement'], self::fetch());
    }

    public function testOneHostTwiceIsNeverTwoSourcesAndNothingIsAsked(): void
    {
        $same = ['helius' => self::PUBLIC, 'public' => self::PUBLIC . '/'];
        self::assertSame(['ok' => false, 'reason' => 'unconfigured'], self::fetch($same));
        self::assertSame(['ok' => false, 'reason' => 'unconfigured'], self::fetch(['only' => self::PUBLIC]));
        self::assertSame(['ok' => false, 'reason' => 'unconfigured'], self::fetch(['helius' => 'not a url', 'public' => self::PUBLIC]));
        self::assertSame([], \BccSolanaWire::$bodies);
    }

    public function testMalformedKeysAreRefusedBeforeAnyRequest(): void
    {
        self::assertSame(['ok' => false, 'reason' => 'invalid_input'], self::fetch(null, 'bad vote'));
        self::assertSame(['ok' => false, 'reason' => 'invalid_input'], self::fetch(null, self::VOTE, '0OIl'));
        self::assertSame([], \BccSolanaWire::$bodies);
    }

    public function testNoEndpointUrlOrKeyIsEverLogged(): void
    {
        \BccSolanaWire::route('helius-rpc.test', ['code' => 500, 'body' => 'fail']);
        \BccSolanaWire::route('mainnet-beta', \BccSolanaWire::voteAccount(self::OTHER, self::NODE));
        self::fetch();
        \BccSolanaWire::reset();
        \BccSolanaWire::route('helius-rpc.test', \BccSolanaWire::voteAccount(self::OWNER, self::NODE));
        \BccSolanaWire::route('mainnet-beta', \BccSolanaWire::voteAccount(self::OTHER, self::NODE));
        self::fetch();

        self::assertNotSame([], \BccBreakerStore::$log);
        foreach (\BccBreakerStore::$log as $line) {
            self::assertStringNotContainsString('SECRETKEY123', $line);
            self::assertStringNotContainsString('helius-rpc.test', $line);
            self::assertStringNotContainsString('mainnet-beta.solana.com', $line);
        }
    }

    public function testTheEndpointsAreHeliusAndThePublicDefaultOnlyWhenHeliusIsConfiguredElsewhere(): void
    {
        self::assertNull(Fetcher::endpoints(), 'no Helius configuration: no second source');
        self::assertSame(['ok' => false, 'reason' => 'unconfigured'], Fetcher::fetch(self::VOTE, self::NODE));

        define('BCC_HELIUS_API_KEY', 'SECRETKEY123');
        self::assertSame(
            ['helius' => 'https://mainnet.helius-rpc.com/?api-key=SECRETKEY123', 'public' => self::PUBLIC],
            Fetcher::endpoints()
        );
    }

    public function testAHeliusUrlPointingAtThePublicHostIsNoSecondSource(): void
    {
        define('BCC_HELIUS_RPC_URL', 'https://API.mainnet-beta.solana.com./?x=1');

        self::assertNull(Fetcher::endpoints());
    }
}
