<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Services\PageDiscoveryService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * PageDiscoveryService::query() keeps an answer only when every read of the
 * list ran (F-275). After a failed read the next call asks the database
 * again; a list that is really empty is kept like any other.
 *
 * REAL: the service, PageDiscoveryRepository, ValidatorAddressRepository.
 * FAKED: $wpdb and the object cache.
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

    /** @return array<string, mixed> */
    private static function query(bool $readModel, string $search): array
    {
        $service = (new \ReflectionClass(PageDiscoveryService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(PageDiscoveryService::class, 'useReadModel'))->setValue($service, $readModel);

        return $service->query(['types' => ['validator'], 'limit' => 4, 'search' => $search]);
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
