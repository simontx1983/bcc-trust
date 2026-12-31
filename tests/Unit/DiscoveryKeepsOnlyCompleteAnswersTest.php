<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Services\PageDiscoveryService;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * PageDiscoveryService::query() keeps an answer only when every read of the
 * list ran (F-275). After a failed read the next call asks the database
 * again; a list that is really empty is kept like any other.
 *
 * REAL: the service and every repository it asks.
 * FAKED: $wpdb, the object cache and the plugin's own container.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class DiscoveryKeepsOnlyCompleteAnswersTest extends TestCase
{
    private const ADDRESS = 'MadeUpNodeMadeUpNodeMadeUpNodeMadeUpNode11';

    protected function setUp(): void
    {
        parent::setUp();
        if (!defined('ABSPATH')) {
            define('ABSPATH', sys_get_temp_dir() . '/');
        }
        require_once dirname(__DIR__) . '/Stubs/page-discovery-chain-applied-stubs.php';
        require_once \BCC\Trust\Tests\Support\CoreSibling::require('src/Repositories/ProbesReads.php');
        require_once \BCC\Trust\Tests\Support\CoreSibling::require('src/Repositories/PeepSoPagePrivacy.php');
        require_once \BCC\Trust\Tests\Support\CoreSibling::require('src/Repositories/PeepSoPageRepository.php');
        eval('namespace BCC\Core\Log; final class Logger { /** @var list<string> */ public static array $lines = []; public static function error(string $m, array $c = []): void { self::$lines[] = $m; } }');
        $GLOBALS['__bcc_cache']      = [];
        $GLOBALS['wpdb']             = self::database();
    }

    /** Finds nothing, except a total of 3 when `$total` says so; fails on `$failsOn`. */
    private static function database(): object
    {
        return new class {
            public string $prefix     = 'wp_';
            public string $posts      = 'wp_posts';
            public string $postmeta   = 'wp_postmeta';
            public string $usermeta   = 'wp_usermeta';
            public string $users      = 'wp_users';
            public string $last_error = '';
            public string $failsOn    = '';
            public int $total         = 0;

            /** @var list<object> */
            public array $last_result = [];

            /** @var list<string> */
            public array $ran = [];

            /** @param mixed ...$args */
            public function prepare(string $sql, ...$args): string
            {
                return vsprintf(str_replace(['%s', '%f'], ["'%s'", '%F'], $sql), $args);
            }

            public function esc_like(string $text): string
            {
                return addcslashes($text, '_%\\');
            }

            public function suppress_errors(bool $suppress = true): bool
            {
                return false;
            }

            /** @return int|false */
            public function query(string $sql)
            {
                $this->ran[]       = $sql;
                $this->last_result = [];
                $this->last_error  = '';
                if ($this->failsOn !== '' && str_contains($sql, $this->failsOn)) {
                    $this->last_error = 'made-up failure';

                    return false;
                }
                if (str_contains($sql, 'COUNT(')) {
                    $this->last_result = [(object) ['n' => $this->total]];
                }

                return count($this->last_result);
            }
        };
    }

    /**
     * @param  array<string, mixed> $filter
     * @return array<string, mixed>
     */
    private static function query(bool $readModel, string $search, array $filter = []): array
    {
        $service = (new \ReflectionClass(PageDiscoveryService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(PageDiscoveryService::class, 'useReadModel'))->setValue($service, $readModel);

        return $service->query(['types' => ['validator'], 'limit' => 4, 'search' => $search] + $filter);
    }

    /** @return iterable<string, array{bool, string, string, int}> */
    public static function failedReads(): iterable
    {
        foreach (['read model' => true, 'posts table' => false] as $path => $readModel) {
            yield "{$path}, the total"   => [$readModel, '', 'COUNT(', 0];
            yield "{$path}, the rows"    => [$readModel, '', 'OFFSET', 3];
            yield "{$path}, the address" => [$readModel, self::ADDRESS, 'operator_address', 0];
        }
    }

    #[DataProvider('failedReads')]
    public function testAnAnswerWithAFailedReadIsNotKept(bool $readModel, string $search, string $failsOn, int $total): void
    {
        $db          = $GLOBALS['wpdb'];
        $db->total   = $total;
        $db->failsOn = $failsOn;

        $failed = self::query($readModel, $search);

        self::assertSame(['results' => [], 'total' => $total, 'pages' => $total > 0 ? 1 : 0, 'page' => 1, 'chain_applied' => false], $failed, 'the answer itself is unchanged');
        self::assertCount(1, \BCC\Core\Log\Logger::$lines, 'the failure stays visible');
        self::assertSame([], $GLOBALS['__bcc_cache']['bcc_discovery'] ?? [], 'nothing is kept');

        // The database answers again: read again, and this answer is kept.
        $db->failsOn = '';
        $db->total   = 0;
        $db->ran     = [];
        self::query($readModel, $search);
        self::assertNotSame([], $db->ran, 'the next call reads again');
        self::assertCount(1, $GLOBALS['__bcc_cache']['bcc_discovery'] ?? []);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function listsThatReadTheChains(): iterable
    {
        yield 'a status'     => [['status' => 'active']];
        yield 'active first' => [['quiet_last' => true]];
        yield 'a self-stake' => [['min_self_stake' => 1.0]];
        yield 'by stake'     => [['sort' => 'self_stake']];
    }

    /** @param array<string, mixed> $filter */
    #[DataProvider('listsThatReadTheChains')]
    public function testAnAnswerWithoutTheChainsIsNotKept(array $filter): void
    {
        $GLOBALS['wpdb']->failsOn = 'WHERE is_active = 1';

        self::query(true, '', $filter);
        self::assertSame([], $GLOBALS['__bcc_cache']['bcc_discovery'] ?? []);

        // The failure is remembered for a few seconds: still not kept.
        $GLOBALS['wpdb']->failsOn = '';
        self::query(true, '', $filter);
        self::assertSame([], $GLOBALS['__bcc_cache']['bcc_discovery'] ?? []);

        unset($GLOBALS['__bcc_cache']['bcc_chains']);
        self::query(true, '', $filter);
        self::assertCount(1, $GLOBALS['__bcc_cache']['bcc_discovery'] ?? [], 'read again, and kept');
    }

    /**
     * When nobody can say whether the read model is filled, the older query
     * answers this call, and its answer is not kept.
     */
    public function testAnAnswerFromAGuessedPathIsNotKept(): void
    {
        eval('namespace BCC\Trust\Core; final class Plugin { public static function instance(): self { return new self(); } public function pageReadModelRepository(): Repositories\PageReadModelRepository { return new Repositories\PageReadModelRepository(); } }');
        $db      = $GLOBALS['wpdb'];
        $ask     = static function (): array {
            $service = (new \ReflectionClass(PageDiscoveryService::class))->newInstanceWithoutConstructor();
            // Twice by the same service: the guess is remembered, and stays a guess.
            $service->query(['chain_slug' => 'cosmos']);

            return $service->query(['chain_slug' => 'cosmos']);
        };

        $db->failsOn = 'has_data';
        self::assertFalse($ask()['chain_applied'], 'the older query answered');
        self::assertSame([], $GLOBALS['__bcc_cache']['bcc_discovery'] ?? []);

        $db->failsOn = '';
        $ask();
        self::assertCount(1, $GLOBALS['__bcc_cache']['bcc_discovery'] ?? [], 'really empty: the older query is the right one, and kept');
    }

    /** A list that needs no chain is kept, whether or not they can be read. */
    public function testAListWithoutTheChainsDoesNotReadThem(): void
    {
        $GLOBALS['wpdb']->failsOn = 'WHERE is_active = 1';

        self::query(true, '');

        self::assertCount(1, $GLOBALS['__bcc_cache']['bcc_discovery'] ?? []);
        self::assertSame([], \BCC\Core\Log\Logger::$lines);
    }

    /** Everybody else still gets an empty list of chains. */
    public function testTheOtherCallersOfTheChainsSeeNoDifference(): void
    {
        self::assertSame([], ChainRepository::getActiveIfRead(), 'no chain is an answer');

        unset($GLOBALS['__bcc_cache']['bcc_chains']);
        $GLOBALS['wpdb']->failsOn = 'WHERE is_active = 1';
        self::assertNull(ChainRepository::getActiveIfRead());
        self::assertSame([], ChainRepository::getActive());
    }

    /** @return iterable<string, array{bool, string}> */
    public static function emptyLists(): iterable
    {
        foreach (['read model' => true, 'posts table' => false] as $path => $readModel) {
            yield "{$path}, no search"   => [$readModel, ''];
            yield "{$path}, an address"  => [$readModel, self::ADDRESS];
        }
    }

    #[DataProvider('emptyLists')]
    public function testAListThatIsReallyEmptyIsKept(bool $readModel, string $search): void
    {
        $first = self::query($readModel, $search);
        self::assertSame(0, $first['total']);
        self::assertSame([], \BCC\Core\Log\Logger::$lines);

        $GLOBALS['wpdb']->ran = [];
        self::assertSame($first, self::query($readModel, $search));
        self::assertSame([], $GLOBALS['wpdb']->ran, 'served from the cache');
    }
}
