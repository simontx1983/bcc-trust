<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\REST\CardsListEndpoint;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * `GET /cards?chain=`: a chain is unknown only when the chains were read. A
 * read that failed is a 503 the caller may repeat, never "no such chain".
 *
 * REAL: the handler and ChainRepository. FAKED: $wpdb and the object cache.
 * A request that passes the chain check stops at the next one (a made-up
 * `status`, 400), so no list is read here.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(CardsListEndpoint::class)]
final class CardsListUnreadChainsTest extends TestCase
{
    private const UNKNOWN = 'chain must be a known chain slug.';
    private const PASSED  = 'status must be active, jailed, or inactive.';

    protected function setUp(): void
    {
        parent::setUp();
        defined('ABSPATH') || define('ABSPATH', sys_get_temp_dir() . '/');
        require_once dirname(__DIR__) . '/Stubs/cards-search-throttle-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/page-discovery-chain-applied-stubs.php';
        require_once CoreSibling::require('src/Repositories/ProbesReads.php');
        eval('namespace BCC\Core\Log; final class Logger { /** @var list<string> */ public static array $lines = []; public static function error(string $m, array $c = []): void { self::$lines[] = $m; } }');
        $GLOBALS['__bcc_cache'] = [];
        $GLOBALS['wpdb']        = new class {
            public string $prefix     = 'wp_';
            public string $last_error = '';
            public bool $fails        = false;
            public int $reads         = 0;

            /** @var list<string> the active chains */
            public array $slugs = ['made-up', 'second'];

            /** @var list<object> */
            public array $last_result = [];

            public function suppress_errors(bool $suppress = true): bool
            {
                return false;
            }

            /** @return int|false */
            public function query(string $sql)
            {
                ++$this->reads;
                $this->last_error  = $this->fails ? 'made-up failure' : '';
                $this->last_result = $this->fails ? [] : array_map(
                    static fn (string $slug): object => (object) ['id' => '1', 'slug' => $slug, 'chain_type' => 'cosmos'],
                    $this->slugs
                );

                return $this->fails ? false : count($this->last_result);
            }

            /** @return list<object> */
            public function get_results(string $sql): array
            {
                $this->query($sql);

                return $this->last_result;
            }
        };
    }

    /** @return array{int, string, string, string|null} status, code, message, Cache-Control */
    private static function ask(?string $chain): array
    {
        $response = (new CardsListEndpoint())->handle(new \WP_REST_Request(['chain' => $chain, 'status' => 'made-up']));
        $error    = $response->get_data()['error'];
        self::assertSame($response->get_status(), $error['status']);

        return [$error['status'], $error['code'], $error['message'], $response->get_headers()['Cache-Control'] ?? null];
    }

    /** @return iterable<string, array{string}> */
    public static function slugs(): iterable
    {
        yield 'a chain that exists' => ['made-up'];
        yield 'one that does not'   => ['no-such-chain'];
    }

    #[DataProvider('slugs')]
    public function testWhenTheChainsCannotBeReadTheAnswerIsTryAgain(string $slug): void
    {
        $GLOBALS['wpdb']->fails = true;

        $unread = [503, 'bcc_unavailable', 'The requested information could not be read. Try again.', 'no-store'];
        self::assertSame($unread, self::ask($slug));
        self::assertCount(1, \BCC\Core\Log\Logger::$lines, 'the failure stays visible');

        // The failure is remembered for a few seconds: the same answer, and no second read.
        $GLOBALS['wpdb']->fails = false;
        $reads                  = $GLOBALS['wpdb']->reads;
        self::assertSame($unread, self::ask($slug));
        self::assertSame($reads, $GLOBALS['wpdb']->reads);

        // After that the chains are read, and the answer is the true one.
        $GLOBALS['__bcc_cache'] = [];
        self::assertSame($slug === 'made-up' ? self::PASSED : self::UNKNOWN, self::ask($slug)[2]);
    }

    public function testOnAGoodReadOnlyAnUnknownChainIsRefused(): void
    {
        self::assertSame([400, 'bcc_invalid_request', self::UNKNOWN, null], self::ask('no-such-chain'));
        self::assertSame([400, 'bcc_invalid_request', self::PASSED, null], self::ask('made-up'));
        self::assertSame([400, 'bcc_invalid_request', self::PASSED, null], self::ask('second'));
    }

    public function testAReadThatFindsNoChainIsNotAFailure(): void
    {
        $GLOBALS['wpdb']->slugs = [];

        self::assertSame([400, 'bcc_invalid_request', self::UNKNOWN, null], self::ask('made-up'));
    }

    public function testAListWithoutAChainAsksForNone(): void
    {
        $GLOBALS['wpdb']->fails = true;

        self::assertSame(self::PASSED, self::ask(null)[2]);
        self::assertSame(self::PASSED, self::ask('')[2]);
        self::assertSame(0, $GLOBALS['wpdb']->reads);
    }
}
