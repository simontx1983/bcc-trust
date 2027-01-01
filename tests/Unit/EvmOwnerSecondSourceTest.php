<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Services\EvmOwnerSecondSource as Second;
use BCC\Trust\Onchain\Support\NftLaunchChains;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A contract's owner as a second, independent endpoint names it: a clear
 * owner on the right chain, or a reason why not.
 *
 * The real ApiRetry and breaker run; only the wire is scripted.
 */
#[CoversClass(Second::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class EvmOwnerSecondSourceTest extends TestCase
{
    private const CONTRACT = '0xAbCdEf0000000000000000000000000000000002';
    private const OWNER    = '0xabcdef0000000000000000000000000000000009';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/evm-owner-second-source-stubs.php';
        \BccEvmWire::reset();
        \BccBreakerStore::reset();
    }

    private static function chain(string $hex = '0x2105', string $rpcUrl = 'https://base.example.test', string $type = 'evm'): object
    {
        return (object) ['id' => '8', 'slug' => 'base', 'chain_type' => $type, 'chain_id_hex' => $hex, 'rpc_url' => $rpcUrl];
    }

    /** @return array{code: int, body: string} */
    private static function owned(string $chainId = '0x2105', string $owner = self::OWNER): array
    {
        return \BccEvmWire::batch(\BccEvmWire::result(1, $chainId), \BccEvmWire::result(2, \BccEvmWire::word($owner)));
    }

    public function testAClearOwnerOnTheRightChainIsTheAnswer(): void
    {
        \BccWire::$always = self::owned();

        self::assertSame(['ok' => true, 'owner' => self::OWNER], Second::owner(self::chain(), self::CONTRACT));
        self::assertCount(1, \BccEvmWire::$requests, 'one question');
    }

    /** @return array<string, array{string, string}> */
    public static function chains(): array
    {
        return [
            'Ethereum' => ['0x1', 'https://ethereum-rpc.publicnode.com'],
            'Base'     => ['0x2105', 'https://base-rpc.publicnode.com'],
        ];
    }

    #[DataProvider('chains')]
    public function testEachChainHasItsOwnFixedEndpoint(string $hex, string $url): void
    {
        \BccWire::$always = self::owned($hex);

        self::assertTrue(Second::owner(self::chain($hex), self::CONTRACT)['ok']);
        self::assertSame($url, \BccEvmWire::$requests[0][0]);
    }

    public function testTheListIsTheLaunchChainsOverHttpsOnly(): void
    {
        self::assertEqualsCanonicalizing(NftLaunchChains::launchChainIds(), array_keys(Second::ENDPOINTS));
        foreach (Second::ENDPOINTS as $url) {
            self::assertSame('https', parse_url($url, PHP_URL_SCHEME));
        }
    }

    /** The contract is all that leaves the server, and no redirect is followed. */
    public function testOnlyTheContractIsSentAndNoRedirectIsFollowed(): void
    {
        \BccWire::$always = self::owned();

        Second::owner(self::chain(), self::CONTRACT);

        [, $args] = \BccEvmWire::$requests[0];
        self::assertSame([
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'eth_chainId', 'params' => []],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'eth_call', 'params' => [['to' => strtolower(self::CONTRACT), 'data' => '0x8da5cb5b'], 'latest']],
        ], json_decode((string) $args['body'], true));
        self::assertSame(0, $args['redirection']);
        self::assertTrue($args['sslverify']);
        self::assertLessThanOrEqual(5, $args['timeout']);
    }

    public function testARedirectIsNoAnswer(): void
    {
        \BccWire::$always = ['code' => 302] + self::owned();

        self::assertSame(['ok' => false, 'reason' => 'unavailable'], Second::owner(self::chain(), self::CONTRACT));
    }

    public function testABatchMayBeAnsweredInAnyOrder(): void
    {
        \BccWire::$always = \BccEvmWire::batch(\BccEvmWire::result(2, \BccEvmWire::word(self::OWNER)), \BccEvmWire::result(1, '0x2105'));

        self::assertSame(['ok' => true, 'owner' => self::OWNER], Second::owner(self::chain(), self::CONTRACT));
    }

    /** @return array<string, array{string, string}> */
    public static function answersThatNameNobody(): array
    {
        $chain = ['jsonrpc' => '2.0', 'id' => 1, 'result' => '0x2105'];
        $word  = '0x' . str_repeat('0', 24) . substr(self::OWNER, 2);
        $owner = static fn (mixed $result): string => (string) json_encode([$chain, ['jsonrpc' => '2.0', 'id' => 2, 'result' => $result]]);

        return [
            'another chain'         => [(string) json_encode([['id' => 1, 'result' => '0x1'], ['id' => 2, 'result' => $word]]), 'unavailable'],
            'no chain id'           => [(string) json_encode([['id' => 2, 'result' => $word]]), 'unavailable'],
            'a revert'              => [(string) json_encode([$chain, ['id' => 2, 'error' => ['code' => 3, 'message' => 'execution reverted']]]), 'unavailable'],
            'an error with a word'  => [(string) json_encode([$chain, ['id' => 2, 'error' => ['code' => 3], 'result' => $word]]), 'unavailable'],
            'the same id twice'     => [(string) json_encode([$chain, ['id' => 2, 'result' => $word], ['id' => 2, 'result' => $word]]), 'unavailable'],
            'one error for all'     => [(string) json_encode(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600]]), 'unavailable'],
            'a number'              => [$owner(7), 'unavailable'],
            'not JSON'              => ['<html>busy</html>', 'unavailable'],
            'the zero address'      => [$owner('0x' . str_repeat('0', 64)), 'no_owner'],
            'empty 0x (no code)'    => [$owner('0x'), 'no_owner'],
            'not an address word'   => [$owner('0x' . str_repeat('f', 64)), 'no_owner'],
            'two words'             => [$owner($word . str_repeat('0', 64)), 'no_owner'],
            'a line break after it' => [$owner($word . "\n"), 'no_owner'],
        ];
    }

    #[DataProvider('answersThatNameNobody')]
    public function testAnythingButAClearOwnerIsAReason(string $body, string $reason): void
    {
        \BccWire::$always = ['code' => 200, 'body' => $body];

        self::assertSame(['ok' => false, 'reason' => $reason], Second::owner(self::chain(), self::CONTRACT));
        self::assertCount(1, \BccEvmWire::$requests, 'the question reached the wire, once');
    }

    /** At most one repeat, inside one short deadline, and never a mark on the chain's breaker. */
    public function testASilentEndpointIsAskedTwiceAtMostAndChargesNoBreaker(): void
    {
        foreach ([['code' => 503, 'body' => 'busy'], ['code' => 429, 'body' => 'slow down'], new \WP_Error('http_request_failed', 'timed out')] as $answer) {
            \BccEvmWire::reset();
            \BccWire::$always = $answer;

            self::assertSame(['ok' => false, 'reason' => 'unavailable'], Second::owner(self::chain(), self::CONTRACT));
            self::assertGreaterThanOrEqual(1, count(\BccEvmWire::$requests));
            self::assertLessThanOrEqual(2, count(\BccEvmWire::$requests));
        }

        self::assertSame([], \BccBreakerStore::$options, 'no breaker counter, open state or success stamp');
        self::assertSame([], \BccBreakerStore::$transients);
        self::assertLessThanOrEqual(10, Second::DEADLINE);
    }

    /** The deadline covers the repeat too: a slow first attempt is the only one. */
    public function testASlowFirstAttemptLeavesNoTimeForARepeat(): void
    {
        require_once __DIR__ . '/../Stubs/evm-owner-clock-stubs.php';

        foreach ([0 => 2, 6 => 1] as $secondsPerRequest => $asked) {
            \BccEvmWire::reset();
            \BccEvmWire::$secondsPerRequest = $secondsPerRequest;
            \BccWire::$always               = ['code' => 503, 'body' => 'busy'];

            self::assertSame(['ok' => false, 'reason' => 'unavailable'], Second::owner(self::chain(), self::CONTRACT));
            self::assertCount($asked, \BccEvmWire::$requests, "{$secondsPerRequest} seconds per request");
        }
    }

    /** @return array<string, array{string}> */
    public static function sameProviderUrls(): array
    {
        return [
            'the very endpoint'    => ['https://base-rpc.publicnode.com'],
            'another of its hosts' => ['https://base.publicnode.com/some/path'],
            'other spelling'       => ['HTTPS://Base-RPC.PublicNode.com.:443/'],
            'its bare domain'      => ['https://publicnode.com'],
        ];
    }

    #[DataProvider('sameProviderUrls')]
    public function testTheSameProviderTwiceIsNoSecondSourceAndIsNotAsked(string $rpcUrl): void
    {
        \BccWire::$always = self::owned();

        self::assertSame(['ok' => false, 'reason' => 'same_provider'], Second::owner(self::chain('0x2105', $rpcUrl), self::CONTRACT));
        self::assertSame([], \BccEvmWire::$requests);
    }

    public function testAHostThatOnlyLooksAlikeIsAnotherProvider(): void
    {
        \BccWire::$always = self::owned();

        self::assertTrue(Second::owner(self::chain('0x2105', 'https://notpublicnode.com'), self::CONTRACT)['ok']);
        self::assertTrue(Second::owner(self::chain('0x2105', 'https://publicnode.com.example.test'), self::CONTRACT)['ok']);
    }

    public function testNothingIsAskedForAnotherChainOrAnAddressThatIsNone(): void
    {
        \BccWire::$always = self::owned();

        foreach ([[self::chain('0x89'), self::CONTRACT], [self::chain(''), self::CONTRACT], [self::chain('0x2105', 'https://base.example.test', 'cosmos'), self::CONTRACT], [self::chain(), 'not-a-contract'], [self::chain(), '']] as [$chain, $contract]) {
            self::assertSame(['ok' => false, 'reason' => 'none'], Second::owner($chain, $contract));
        }
        self::assertSame([], \BccEvmWire::$requests);
    }
}
