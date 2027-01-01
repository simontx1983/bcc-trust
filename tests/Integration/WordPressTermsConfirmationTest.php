<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * The "18 or older, and the Terms" record on a REAL WordPress core: written
 * with the account, by the one answer route, and by nothing else; gone with
 * the account; and the hold on writing through WordPress's own REST server.
 *
 * Runs only when a WordPress core is given, like WordPressHasPasswordRecordTest
 * (see there for the environment), with bcc-core checked out next to bcc-trust.
 */
final class WordPressTermsConfirmationTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function outcome(): array
    {
        $root = (string) getenv('BCC_TEST_WP_ROOT');
        if ($root === '' || (string) getenv('BCC_TEST_WP_DB') === '' || !is_file(rtrim($root, '/\\') . '/wp-settings.php')) {
            self::markTestSkipped('No WordPress core given (BCC_TEST_WP_ROOT, BCC_TEST_WP_DB).');
        }
        $run = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Support/real-wordpress-terms-confirmation.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($run);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($run), "the child failed: {$stderr}\n{$stdout}");
        self::assertSame(1, preg_match('/^RESULT:(.*)$/m', $stdout, $m), 'no result line: ' . $stdout);
        $decoded = json_decode($m[1], true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    public function testTheRecordOnARealWordPress(): void
    {
        $saw = self::outcome();

        self::assertSame($saw['sign_up_without'][1] + 1, $saw['sign_up_with'][1], 'one more write per sign-up');
        self::assertSame($saw['sign_up_without'][0] + 2, $saw['sign_up_with'][0], "WordPress's own look for an older one, and the look whether it was saved");
        self::assertSame(['bcc_age_not_confirmed', 0], $saw['refused'], 'no account was made');

        self::assertSame(1, $saw['record'][0]);
        self::assertSame(['age_18_or_older', 'terms_version', 'privacy_version', 'confirmed_at'], array_keys($saw['record'][1]));
        self::assertTrue($saw['record'][1]['age_18_or_older']);
        self::assertTrue($saw['after_other_code'], 'no other code changed it');

        self::assertTrue($saw['asked_before']);
        self::assertSame([403, 'bcc_forbidden'], $saw['held']);
        self::assertSame([403, 'bcc_forbidden'], $saw['held_in_other_letters']);
        self::assertSame(403, $saw['held_in_a_batch']);
        self::assertSame([200, ''], $saw['delete_open']);
        foreach ($saw['not_a_tick'] as $what => $answer) {
            self::assertSame([400, 'bcc_age_not_confirmed'], $answer, $what);
        }
        self::assertTrue($saw['nothing_saved']);
        self::assertSame([200, ''], $saw['answered']);
        self::assertSame([200, ''], $saw['answered_again']);
        self::assertTrue($saw['one_record'], 'the first one, unchanged');
        self::assertSame([200, ''], $saw['free']);

        self::assertSame([true, [200, ''], false, 1], array_slice($saw['many'], 0, 4), 'many earlier answers, one entry');
        self::assertCount(8, $saw['many'][4]);

        self::assertNull($saw['unreadable'], 'not known');
        self::assertFalse($saw['readable_again']);
        self::assertSame([true, []], $saw['deleted'], 'gone with the account');
    }
}
