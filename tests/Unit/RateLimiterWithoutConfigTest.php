<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Without a usable encryption key bcc-trust.php stops after the autoloader, so
 * includes/config.php is never read. bcc-core's Throttle still finds
 * RateLimiter then and counts with it; bcc-search's routes rely on that.
 */
final class RateLimiterWithoutConfigTest extends TestCase
{
    public function testTheDoorsBccCoreUsesWorkWithoutTheConfig(): void
    {
        // A process of its own: the config is loaded in this one.
        $code = <<<'PHP'
            <?php
            namespace BCC\Trust\Core\Repositories {
                final class RateLimitRepository
                {
                    private static int $count = 0;
                    public static function incrementBucket(string $key, string $fresh): int { return ++self::$count; }
                    public static function getBucketCount(string $key): int { return 0; }
                }
            }
            namespace {
                error_reporting(E_ALL);
                define('ABSPATH', __DIR__);
                require getenv('BCC_TEST_AUTOLOAD');
                $limiter = \BCC\Trust\Core\Security\RateLimiter::class;
                echo json_encode([
                    defined('BCC_TRUST_RATE_LIMIT_DEFAULT'),
                    $limiter::allowByKey('search', 2, 60),
                    $limiter::allowByKey('search', 2, 60),
                    $limiter::allowByKey('search', 2, 60),
                    $limiter::lastDenial(),
                ]);
            }
            PHP;

        $env     = ['BCC_TEST_AUTOLOAD' => dirname(__DIR__, 2) . '/vendor/autoload.php'] + getenv();
        $process = proc_open([PHP_BINARY], [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, null, $env);
        self::assertIsResource($process);
        fwrite($pipes[0], $code);
        fclose($pipes[0]);
        $answer = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);

        self::assertSame('[false,true,true,false,null]', $answer);
    }
}
