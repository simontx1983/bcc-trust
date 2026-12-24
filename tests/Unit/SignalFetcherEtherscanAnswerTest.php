<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Services\SignalFetcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The Ethereum read uses Etherscan's V2 address, counts only what the wallet
 * did itself, and every way of getting no answer leaves one clear warning that
 * names neither the key nor the wallet.
 *
 * Answer bodies follow https://docs.etherscan.io (txlist, common error
 * messages, V2 migration), read December 2026.
 */
#[CoversClass(SignalFetcher::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SignalFetcherEtherscanAnswerTest extends TestCase
{
    private const ADDR  = '0x00000000000000000000000000000000000000aa';
    private const OTHER = '0x00000000000000000000000000000000000000bb';
    private const KEY   = 'unit-test-key-0123456789';

    protected function setUp(): void
    {
        parent::setUp();
        if (!defined('ABSPATH')) {
            define('ABSPATH', sys_get_temp_dir() . '/');
        }
        require_once __DIR__ . '/../Stubs/etherscan-signal-stubs.php';
        \EtherscanWorld::reset();
    }

    private static function withKey(): void
    {
        define('BCC_ETHERSCAN_API_KEY', self::KEY);
    }

    /** @return array<string, string> the query of the only request made */
    private static function onlyRequest(): array
    {
        self::assertCount(1, \EtherscanWorld::$urls);
        $parts = parse_url(\EtherscanWorld::$urls[0]);
        self::assertIsArray($parts);
        self::assertSame(
            'https://api.etherscan.io/v2/api',
            ($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? '') . ($parts['path'] ?? '')
        );
        parse_str($parts['query'] ?? '', $query);

        /** @var array<string, string> */
        return $query;
    }

    /** Exactly one line, a warning, containing $words and nothing private. */
    private static function assertOneWarning(string $words): void
    {
        self::assertCount(1, \EtherscanWorld::$log, (string) json_encode(\EtherscanWorld::$log));
        self::assertSame('warning', \EtherscanWorld::$log[0]['level']);
        self::assertStringContainsString($words, \EtherscanWorld::$log[0]['line']);
        self::assertNothingPrivateLogged();
    }

    private static function assertNothingPrivateLogged(): void
    {
        foreach (\EtherscanWorld::$log as $entry) {
            self::assertStringNotContainsStringIgnoringCase(self::KEY, $entry['line']);
            self::assertStringNotContainsStringIgnoringCase('0x0000', $entry['line']);
        }
    }

    public function testTheReadAsksTheV2AddressForEthereumMainnet(): void
    {
        self::withKey();
        \EtherscanWorld::respond('0', 'No transactions found', []);

        SignalFetcher::fetch(self::ADDR, 'ethereum');

        $query = self::onlyRequest();
        self::assertSame('1', $query['chainid'] ?? null);
        self::assertSame('account', $query['module'] ?? null);
        self::assertSame('txlist', $query['action'] ?? null);
        self::assertSame(self::ADDR, $query['address'] ?? null);
        self::assertSame('asc', $query['sort'] ?? null);
        self::assertSame('1000', $query['offset'] ?? null);
        self::assertSame(self::KEY, $query['apikey'] ?? null);
    }

    public function testADocumentedV2AnswerIsRead(): void
    {
        self::withKey();
        $first = time() - 400 * DAY_IN_SECONDS;
        \EtherscanWorld::respond('1', 'OK', [
            self::transaction($first, self::OTHER, self::ADDR, ''),
            self::transaction($first + 60, self::ADDR, self::OTHER, ''),
            self::transaction($first + 120, self::ADDR, '', '0x00000000000000000000000000000000000000cc'),
        ]);

        $signals = SignalFetcher::fetch(self::ADDR, 'ethereum');

        self::assertIsArray($signals);
        self::assertSame(2, $signals['tx_count'], 'the received one is not counted');
        self::assertSame(400, $signals['wallet_age_days']);
        self::assertSame(1, $signals['contract_count']);
        self::assertSame(gmdate('Y-m-d H:i:s', $first), $signals['first_tx_at']);
        self::assertSame([], \EtherscanWorld::$log);
    }

    public function testOnlyWhatTheWalletSentAndWhatWorkedIsCounted(): void
    {
        self::withKey();
        $at = time() - 100 * DAY_IN_SECONDS;
        // Etherscan lists either letter case for the same address.
        $own = strtoupper(substr(self::ADDR, 2));
        \EtherscanWorld::respond('1', 'OK', [
            self::transaction($at, self::OTHER, self::ADDR, ''),
            self::transaction($at + 60, '0x' . $own, self::OTHER, ''),
            ['isError' => '1'] + self::transaction($at + 120, self::ADDR, self::OTHER, ''),
            ['txreceipt_status' => '0'] + self::transaction($at + 180, self::ADDR, self::OTHER, ''),
            // The same two as numbers, and rows that don't say how it ended.
            ['isError' => 1] + self::transaction($at + 190, self::ADDR, self::OTHER, ''),
            ['txreceipt_status' => 0] + self::transaction($at + 200, self::ADDR, self::OTHER, ''),
            ['isError' => null] + self::transaction($at + 210, self::ADDR, self::OTHER, ''),
            ['isError' => ['code' => 1]] + self::transaction($at + 220, self::ADDR, self::OTHER, ''),
            ['from' => ['x' => self::ADDR]] + self::transaction($at + 230, self::ADDR, self::OTHER, ''),
            // Before the Byzantium upgrade there is no receipt status.
            ['txreceipt_status' => ''] + self::transaction($at + 240, self::ADDR, self::OTHER, ''),
            ['isError' => 0] + self::transaction($at + 260, self::ADDR, self::OTHER, ''),
            self::transaction($at + 300, self::OTHER, self::ADDR, ''),
        ]);

        $signals = SignalFetcher::fetch(self::ADDR, 'ethereum');

        self::assertIsArray($signals);
        self::assertSame(3, $signals['tx_count']);
        self::assertSame(3, $signals['raw_data']['tx_count'] ?? null);
        self::assertSame(100, $signals['wallet_age_days'], 'the age still starts at the first transaction of any kind');
    }

    public function testAWalletThatOnlyReceivedHasNoTransactionsOfItsOwn(): void
    {
        self::withKey();
        $rows = [];
        for ($i = 0; $i < 1000; $i++) {
            $rows[] = self::transaction(time() - 50 * DAY_IN_SECONDS + $i, self::OTHER, self::ADDR, '');
        }
        \EtherscanWorld::respond('1', 'OK', $rows);

        $signals = SignalFetcher::fetch(self::ADDR, 'ethereum');

        self::assertIsArray($signals);
        self::assertSame(0, $signals['tx_count']);
        self::assertSame(50, $signals['wallet_age_days']);
    }

    /** @return array<string, array{list<int>, int}> days on which a contract was made, and what counts */
    public static function contractDays(): array
    {
        return [
            'one'                             => [[0], 1],
            'twenty on one day'               => [array_fill(0, 20, 0), 1],
            'one day short of 30'             => [[0, 29], 1],
            'exactly 30 days apart'           => [[0, 30], 2],
            'measured from the counted one'   => [[0, 20, 40, 60, 80], 3],
            'every 30 days for ten months'    => [range(0, 270, 30), 10],
            'a burst, then a long quiet time' => [[0, 0, 0, 0, 0, 400], 2],
        ];
    }

    /** @param list<int> $days */
    #[DataProvider('contractDays')]
    public function testAtMostOneContractPerThirtyDaysCounts(array $days, int $expected): void
    {
        self::withKey();
        $start = time() - 500 * DAY_IN_SECONDS;
        \EtherscanWorld::respond('1', 'OK', array_map(
            static fn (int $day): array => self::transaction($start + $day * DAY_IN_SECONDS, self::ADDR, '', self::OTHER),
            $days
        ));

        $signals = SignalFetcher::fetch(self::ADDR, 'ethereum');

        self::assertIsArray($signals);
        self::assertSame($expected, $signals['contract_count']);
        self::assertSame($expected, $signals['raw_data']['contract_count'] ?? null);
        self::assertSame(count($days), $signals['tx_count'], 'each one is still a transaction of the wallet');
    }

    public function testOrdinaryTransactionsAreNotContracts(): void
    {
        self::withKey();
        $start = time() - 100 * DAY_IN_SECONDS;
        \EtherscanWorld::respond('1', 'OK', array_map(
            static fn (int $day): array => self::transaction($start + $day * DAY_IN_SECONDS, self::ADDR, self::OTHER, ''),
            [0, 40, 80]
        ));

        $signals = SignalFetcher::fetch(self::ADDR, 'ethereum');

        self::assertIsArray($signals);
        self::assertSame(3, $signals['tx_count']);
        self::assertSame(0, $signals['contract_count']);
    }

    public function testAFailedOrForeignContractNeitherCountsNorBlocksTheNextOne(): void
    {
        self::withKey();
        $start = time() - 100 * DAY_IN_SECONDS;
        \EtherscanWorld::respond('1', 'OK', [
            ['isError' => '1'] + self::transaction($start, self::ADDR, '', self::OTHER),
            self::transaction($start + 60, self::OTHER, '', self::OTHER),
            self::transaction($start + 120, self::ADDR, '', self::OTHER),
        ]);

        $signals = SignalFetcher::fetch(self::ADDR, 'ethereum');

        self::assertIsArray($signals);
        self::assertSame(1, $signals['contract_count']);
    }

    public function testAnUnusedWalletIsAnAnswerWithoutAWarning(): void
    {
        self::withKey();
        \EtherscanWorld::respond('0', 'No transactions found', []);

        $signals = SignalFetcher::fetch(self::ADDR, 'ethereum');

        self::assertIsArray($signals);
        self::assertSame(0, $signals['tx_count']);
        self::assertSame([], \EtherscanWorld::$log);
    }

    /** An empty list alone isn't an unused wallet: the message has to say so. */
    public function testAnEmptyListWithAnotherMessageIsARefusal(): void
    {
        self::withKey();
        \EtherscanWorld::respond('0', 'NOTOK', []);

        self::assertNull(SignalFetcher::fetch(self::ADDR, 'ethereum'));

        self::assertOneWarning('refused (other reason)');
    }

    public function testAMissingKeyMakesNoCallAndLeavesOneWarning(): void
    {
        self::assertNull(SignalFetcher::fetch(self::ADDR, 'ethereum'));
        self::assertNull(SignalFetcher::fetch(self::OTHER, 'ethereum'));

        self::assertSame([], \EtherscanWorld::$urls);
        self::assertOneWarning('BCC_ETHERSCAN_API_KEY is not set');
    }

    /** @return array<string, array{string, string}> */
    public static function refusals(): array
    {
        return [
            'old address'   => ['You are using a deprecated V1 endpoint, switch to Etherscan API V2 using https://docs.etherscan.io/v2-migration', 'old address'],
            'rate limit'    => ['Max rate limit reached, please use API Key for higher rate limit', 'limit reached'],
            'no key'        => ['Missing/Invalid API Key', 'key not accepted'],
            'wrong key'     => ['Invalid API Key (#err2)|' . self::KEY, 'key not accepted'],
            'key throttled' => ['Too many invalid api key attempts, please try again later', 'key not accepted'],
            'chain'         => ['Free API access is not supported for this chain. Please upgrade your api plan for full chain coverage.', 'chain not in the plan'],
            'anything else' => ['Error! Invalid address format ' . self::ADDR, 'other reason'],
        ];
    }

    /** The provider's own text can repeat what was sent, so only our words are logged. */
    #[DataProvider('refusals')]
    public function testARefusalIsNoAnswerAndLeavesOneWarning(string $result, string $words): void
    {
        self::withKey();
        \EtherscanWorld::respond('0', 'NOTOK', $result);
        \EtherscanWorld::respond('0', 'NOTOK', $result);

        self::assertNull(SignalFetcher::fetch(self::ADDR, 'ethereum'));
        self::assertNull(SignalFetcher::fetch(self::OTHER, 'ethereum'));

        self::assertCount(2, \EtherscanWorld::$urls);
        self::assertOneWarning('refused (' . $words . ')');
    }

    public function testNoConnectionLeavesOneWarningWithoutTheRequest(): void
    {
        self::withKey();
        $text = 'cURL error 28: https://api.etherscan.io/v2/api?address=' . self::ADDR . '&apikey=' . self::KEY;
        \EtherscanWorld::$responses = [
            new \WP_Error('http_request_failed', $text),
            new \WP_Error('http_request_failed', $text),
        ];

        self::assertNull(SignalFetcher::fetch(self::ADDR, 'ethereum'));
        self::assertNull(SignalFetcher::fetch(self::OTHER, 'ethereum'));

        self::assertOneWarning('no answer (http_request_failed)');
    }

    /** @return array<string, array{string}> */
    public static function unreadableBodies(): array
    {
        return [
            'a web page'      => ['<html>' . self::ADDR . '</html>'],
            'nothing'         => [''],
            'a bare list'     => ['[]'],
            'a bare word'     => ['"NOTOK"'],
            'no status'       => ['{"jsonrpc":"2.0","result":"0x1"}'],
            'rows as text'    => ['{"status":"1","message":"OK","result":["' . self::ADDR . '"]}'],
            'OK without rows' => ['{"status":"1","message":"OK","result":"' . self::ADDR . '"}'],
        ];
    }

    #[DataProvider('unreadableBodies')]
    public function testAnUnreadableAnswerLeavesOneWarning(string $body): void
    {
        self::withKey();
        \EtherscanWorld::$responses = [$body];

        self::assertNull(SignalFetcher::fetch(self::ADDR, 'ethereum'));

        self::assertOneWarning('no answer (unreadable)');
    }

    /** @return array<string, array{string, string}> */
    public static function chainsThatAreNotRead(): array
    {
        return [
            'cosmos'    => ['cosmos', 'cosmos1qqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqq'],
            'osmosis'   => ['osmosis', 'osmo1qqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqq'],
            'thorchain' => ['thorchain', 'thor1qqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqq'],
            'polygon'   => ['polygon', self::ADDR],
        ];
    }

    #[DataProvider('chainsThatAreNotRead')]
    public function testAChainThatIsNotReadIsLeftQuietly(string $chain, string $address): void
    {
        self::withKey();

        self::assertNull(SignalFetcher::fetch($address, $chain));

        self::assertSame([], \EtherscanWorld::$urls);
        self::assertSame([], \EtherscanWorld::$log);
    }

    public function testAMalformedAddressIsReportedWithoutTheAddress(): void
    {
        self::withKey();

        self::assertNull(SignalFetcher::fetch('0x0000nothex', 'ethereum'));

        self::assertSame([], \EtherscanWorld::$urls);
        self::assertCount(1, \EtherscanWorld::$log);
        self::assertStringContainsString('ethereum', \EtherscanWorld::$log[0]['line']);
        self::assertNothingPrivateLogged();
    }

    /** @return array<string, string> one row with every field of the documented sample, all strings */
    private static function transaction(int $at, string $from, string $to, string $contract): array
    {
        return [
            'blockNumber'       => '23467872',
            'blockHash'         => '0x' . str_repeat('1', 64),
            'timeStamp'         => (string) $at,
            'hash'              => '0x' . str_repeat('2', 64),
            'nonce'             => '7',
            'transactionIndex'  => '12',
            'from'              => $from,
            'to'                => $to,
            'value'             => '1000000000000000',
            'gas'               => '21000',
            'gasPrice'          => '1000000000',
            'input'             => '0x',
            'methodId'          => '0x',
            'functionName'      => '',
            'contractAddress'   => $contract,
            'cumulativeGasUsed' => '2100000',
            'txreceipt_status'  => '1',
            'gasUsed'           => '21000',
            'confirmations'     => '100',
            'isError'           => '0',
        ];
    }
}
