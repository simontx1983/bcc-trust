<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Checks the tests, not the plugin: a class whose tests run in separate
 * processes loads its stand-ins in setUp(), never in setUpBeforeClass().
 *
 * PHPUnit runs setUpBeforeClass() in the parent process as well. A stand-in
 * class loaded there stays for every later test of the run, which then gets
 * it instead of the real class and fails far away from the cause.
 */
#[CoversNothing]
final class StandInsStayInTheirProcessTest extends TestCase
{
    public function testNoSeparateProcessClassLoadsStandInsBeforeTheClass(): void
    {
        $separate = 0;
        $wrong    = [];
        $tests    = dirname(__DIR__);
        foreach (['Unit', 'Integration'] as $dir) {
            foreach (glob($tests . '/' . $dir . '/*Test.php') ?: [] as $file) {
                $source    = (string) file_get_contents($file);
                $separate += self::runsInSeparateProcesses($source) ? 1 : 0;
                if (self::leaksStandIns($source)) {
                    $wrong[] = $dir . '/' . basename($file);
                }
            }
        }

        self::assertGreaterThan(500, $separate, 'the scan must find the classes it is about');
        self::assertSame(
            [],
            $wrong,
            'These classes load stand-ins in setUpBeforeClass(). PHPUnit runs that in the parent process too, '
            . 'so the stand-ins stay there and break later tests. Move the require_once lines into setUp().'
        );
    }

    /** The scan sees the mistake, and only the mistake. */
    public function testTheScanTellsTheMistakeFromWhatIsFine(): void
    {
        $class = static fn (string $attribute, string $hook, string $line): string => $attribute . "\r\n"
            . "final class X extends TestCase\r\n{\r\n    " . $hook . "(): void\r\n    {\r\n        " . $line . "\r\n    }\r\n\r\n"
            . "    public function testA(): void\r\n    {\r\n        require_once __DIR__ . '/../Stubs/other-stubs.php';\r\n    }\r\n}\r\n";
        $own    = '#[RunTestsInSeparateProcesses]';
        $before = 'public static function setUpBeforeClass';
        $load   = "require_once __DIR__ . '/../Stubs/x-stubs.php';";

        self::assertTrue(self::leaksStandIns($class($own, $before, $load)));

        self::assertFalse(self::leaksStandIns($class($own, 'protected function setUp', $load)), 'the right place');
        self::assertFalse(self::leaksStandIns($class('', $before, $load)), 'one shared process: loading there is on purpose');
        self::assertFalse(self::leaksStandIns($class($own, $before, "self::\$tables = ['a'];")), 'no stand-in');
    }

    private static function runsInSeparateProcesses(string $source): bool
    {
        return preg_match('/^\s*#\[RunTestsInSeparateProcesses\]/m', $source) === 1;
    }

    private static function leaksStandIns(string $source): bool
    {
        return self::runsInSeparateProcesses($source)
            && preg_match('/function setUpBeforeClass\(\)[^{]*\{(.*?)\n    \}/s', $source, $body) === 1
            && str_contains($body[1], 'Stubs/');
    }
}
