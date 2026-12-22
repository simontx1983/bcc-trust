<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * The has-a-password record on a REAL WordPress core: accounts created through
 * AccountRecoveryService::createAccount() by every route, then a password set
 * every way core offers, and a member made the old way (the doubled record).
 *
 * Runs only when a WordPress core is given (CI has none):
 *   BCC_TEST_WP_ROOT=<a WordPress directory, read only>
 *   BCC_TEST_WP_DB=<a throwaway database name; DROPPED and refilled>
 *   BCC_TEST_DB_HOST / _PORT / _USER / _PASS as for the other integration tests.
 *
 * The sequences run in a child process (tests/Support/real-wordpress-has-password.php)
 * because the suite's bootstrap already owns ABSPATH.
 */
final class WordPressHasPasswordRecordTest extends TestCase
{
    /** @var array<string, mixed>|null */
    private static ?array $result = null;

    /** @return array<string, mixed> */
    private static function outcome(): array
    {
        if (self::$result !== null) {
            return self::$result;
        }
        $root = (string) getenv('BCC_TEST_WP_ROOT');
        $db   = (string) getenv('BCC_TEST_WP_DB');
        if ($root === '' || $db === '' || !is_file(rtrim($root, '/\\') . '/wp-settings.php')) {
            self::markTestSkipped('No WordPress core given (BCC_TEST_WP_ROOT, BCC_TEST_WP_DB).');
        }
        $run = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Support/real-wordpress-has-password.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            null
        );
        self::assertIsResource($run);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        $code   = proc_close($run);
        self::assertSame(0, $code, "the child failed: {$stderr}\n{$stdout}");
        self::assertSame(1, preg_match('/^RESULT:(.*)$/m', $stdout, $m), 'no result line: ' . $stdout);
        $decoded = json_decode($m[1], true);
        self::assertIsArray($decoded);

        return self::$result = $decoded;
    }

    /** @return array<string, array{string, list<string>, bool}> */
    public static function routes(): array
    {
        return [
            'password sign-up'      => ['password', ['1'], true],
            'wallet sign-up'        => ['wallet', ['0'], false],
            'Google or X sign-up'   => ['google_or_x', ['0'], false],
            'GitHub sign-up'        => ['github', ['0'], false],
        ];
    }

    /** @param list<string> $rows */
    #[\PHPUnit\Framework\Attributes\DataProvider('routes')]
    public function testEachRouteLeavesOneRowAndTheRightAnswer(string $key, array $rows, bool $has): void
    {
        $created = self::outcome()['created'][$key];

        self::assertSame($rows, $created['rows'], 'one row');
        self::assertSame($has, $created['has']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routes')]
    public function testSettingAPasswordAfterwardsMakesItYes(string $key): void
    {
        $after = self::outcome()['after_set_password'][$key];

        self::assertSame(['1'], $after['rows']);
        self::assertTrue($after['has']);
    }

    public function testEveryWayCoreSetsAPasswordFlipsTheRecord(): void
    {
        foreach (self::outcome()['later'] as $how => $read) {
            self::assertSame(['1'], $read['rows'], $how);
            self::assertTrue($read['has'], $how);
        }
        self::assertCount(4, self::outcome()['later']);
    }

    /** The member made before the fix: core's '1' then the '0'. Right at once, and right again after a real set. */
    public function testAnExistingMemberWithTheDoubledRowIsRightWithNoDataChange(): void
    {
        $before = self::outcome()['old_member_before'];
        self::assertSame(['1', '0'], $before['rows'], 'what core left behind');
        self::assertFalse($before['has'], 'a "0" row means no password was ever set');

        $after = self::outcome()['old_member_after'];
        self::assertSame(['1', '1'], $after['rows'], 'a real password rewrites every row');
        self::assertTrue($after['has']);
    }
}
