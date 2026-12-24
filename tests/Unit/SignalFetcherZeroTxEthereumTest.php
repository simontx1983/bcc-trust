<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Services\SignalFetcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * F-42 — a zero-transaction Ethereum wallet is a valid, empty answer.
 *
 * Etherscan reports an address with no history as status "0", message
 * "No transactions found", result []. etherscanRequest() treated every
 * status other than "1" as a failure, so fetchEthereum() returned null,
 * nothing was cached, and the wallet was refetched on every cycle.
 */
#[CoversClass(SignalFetcher::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SignalFetcherZeroTxEthereumTest extends TestCase
{
    private const ADDR = '0x00000000000000000000000000000000000000aa';

    protected function setUp(): void
    {
        parent::setUp();
        if (!defined('ABSPATH')) {
            define('ABSPATH', sys_get_temp_dir() . '/');
        }
        if (!defined('BCC_ETHERSCAN_API_KEY')) {
            define('BCC_ETHERSCAN_API_KEY', 'test-key');
        }
        require_once __DIR__ . '/../Stubs/etherscan-signal-stubs.php';
        \EtherscanWorld::reset();
    }

    /** @return array<string, mixed>|null */
    private static function fetch(): ?array
    {
        $m = new ReflectionMethod(SignalFetcher::class, 'fetchEthereum');
        /** @var array<string, mixed>|null */
        return $m->invoke(null, self::ADDR);
    }

    public function testAWalletWithNoTransactionsIsAnEmptyAnswerNotAFailure(): void
    {
        \EtherscanWorld::respond('0', 'No transactions found', []);

        $r = self::fetch();

        self::assertIsArray($r, 'a zero-tx wallet must produce a cacheable result, not null');
        self::assertSame(0, $r['tx_count']);
        self::assertSame(0, $r['wallet_age_days']);
        self::assertNull($r['first_tx_at']);
        self::assertSame(0, $r['contract_count']);
    }

    /** Every OTHER status "0" is still a failure — never cache a rate limit as "empty". */
    public function testARateLimitOrKeyErrorIsStillAFailure(): void
    {
        \EtherscanWorld::respond('0', 'NOTOK', 'Max rate limit reached');
        self::assertNull(self::fetch());

        \EtherscanWorld::respond('0', 'NOTOK', 'Invalid API Key');
        self::assertNull(self::fetch());
    }

    /** "No transactions found" but a NON-empty result is malformed, not empty. */
    public function testTheEmptyAnswerRequiresAnEmptyResult(): void
    {
        \EtherscanWorld::respond('0', 'No transactions found', [['hash' => '0x1']]);

        self::assertNull(self::fetch());
    }

    public function testANormalHistoryIsUnchanged(): void
    {
        $ts = time() - 10 * DAY_IN_SECONDS;
        \EtherscanWorld::respond('1', 'OK', [
            ['timeStamp' => (string) $ts, 'from' => self::ADDR, 'contractAddress' => '', 'isError' => '0'],
            ['timeStamp' => (string) ($ts + 60), 'from' => self::ADDR, 'contractAddress' => '0xc0ffee', 'isError' => '0'],
        ]);

        $r = self::fetch();

        self::assertIsArray($r);
        self::assertSame(2, $r['tx_count']);
        self::assertSame(10, $r['wallet_age_days']);
        self::assertSame(1, $r['contract_count']);
    }
}
