<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Repositories\UserInfoRepository;
use BCC\Trust\Core\Services\PageDiscoveryService;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * PageDiscoveryService::query() does not keep an answer when one of these
 * reads failed (F-275): the total, the rows, the address lookup of a search,
 * the active chains, whether the read model is filled. The next call asks the
 * database again; a list that is really empty is kept like any other.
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

            /** @var list<object> what the list's own SELECT finds */
            public array $rows = [];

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

            /** @return list<object> */
            public function get_results(string $sql): array
            {
                $this->query($sql);

                return $this->last_result;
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
                // The older list query holds a COUNT( of its own.
                if (str_contains($sql, 'OFFSET')) {
                    $this->last_result = $this->rows;
                } elseif (str_contains($sql, 'COUNT(')) {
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
        if (defined('BCC_TRUST_FRAUD_HIGH')) {
            (new \ReflectionProperty(PageDiscoveryService::class, 'users'))->setValue($service, new UserInfoRepository());
        }

        return $service->query(['types' => ['validator'], 'limit' => 4, 'search' => $search] + $filter);
    }

    private static function fakeContainer(): void
    {
        eval('namespace BCC\Trust\Core; final class Plugin {
            public static function instance(): self { return new self(); }
            public function pageReadModelRepository(): Repositories\PageReadModelRepository { return new Repositories\PageReadModelRepository(); }
            public function pageOwnerResolver(): object { return new class {
                /** @param list<int> $ids */
                public function primeOwnerCache(array $ids): void {}
                public function getPageOwner(int $id): int { return 9; }
            }; }
        }');
    }

    /** @return iterable<string, array{bool, string, array<string, mixed>, string}> */
    public static function failuresBesideRows(): iterable
    {
        yield 'read model, the chains'   => [true, '', ['quiet_last' => true], 'WHERE is_active = 1'];
        yield 'read model, the address'  => [true, self::ADDRESS, [], 'AS address'];
        yield 'posts table, the address' => [false, self::ADDRESS, [], 'AS address'];
    }

    /**
     * The list has a page on it, and something behind it could not be read.
     *
     * @param array<string, mixed> $filter
     */
    #[DataProvider('failuresBesideRows')]
    public function testAListWithRowsIsNotKeptEither(bool $readModel, string $search, array $filter, string $failsOn): void
    {
        require_once dirname(__DIR__) . '/Stubs/page-media-stubs.php';
        eval('function _prime_post_caches(array $ids, bool $terms = true, bool $meta = true): void {} function cache_users(array $ids): void {}');
        defined('BCC_TRUST_FRAUD_HIGH') || define('BCC_TRUST_FRAUD_HIGH', 60);
        defined('BCC_TRUST_CACHE_USER') || define('BCC_TRUST_CACHE_USER', 300);
        self::fakeContainer();

        $db          = $GLOBALS['wpdb'];
        $db->total   = 1;
        $db->rows    = [(object) [
            'ID' => '70', 'post_title' => 'Made-up Node', 'post_author' => '9', 'owner_id' => '9', 'page_type' => 'validator',
            'trust_score' => '50', 'reputation_tier' => 'neutral', 'endorsement_count' => '0', 'endorsements' => '0',
            'is_verified' => '0', 'follower_count' => '0',
        ]];
        $db->failsOn = $failsOn;

        $answer = self::query($readModel, $search, $filter);
        self::assertSame([70], array_column($answer['results'], 'page_id'), 'the page is served');
        self::assertArrayNotHasKey('complete', $answer);
        self::assertSame([], $GLOBALS['__bcc_cache']['bcc_discovery'] ?? [], 'and not kept');

        $db->failsOn = '';
        unset($GLOBALS['__bcc_cache']['bcc_chains']);
        self::assertSame($answer, self::query($readModel, $search, $filter));
        self::assertCount(1, $GLOBALS['__bcc_cache']['bcc_discovery'] ?? [], 'with everything read it is kept');
    }

    /** @return iterable<string, array{bool, string, string, int}> */
    public static function failedReads(): iterable
    {
        foreach (['read model' => true, 'posts table' => false] as $path => $readModel) {
            yield "{$path}, the total"   => [$readModel, '', 'COUNT(', 0];
            yield "{$path}, the rows"    => [$readModel, '', 'OFFSET', 3];
            yield "{$path}, the address" => [$readModel, self::ADDRESS, 'AS address', 0];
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
        self::fakeContainer();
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
