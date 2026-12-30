<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Services\FeedbackMailer;
use BCC\Trust\Core\Support\FeedbackContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What is kept of the page and the browser. An address that belongs to a
 * person or a conversation keeps only its kind.
 */
#[CoversClass(FeedbackContext::class)]
final class FeedbackContextTest extends TestCase
{
    /** @return iterable<string, array{mixed, string, string|null}> */
    public static function pages(): iterable
    {
        foreach ([
            ['/', 'home', '/'],
            ['', 'other', null],
            ['/?ref=somebody', 'home', '/'],
            ['/v/some-validator', 'validator', '/v/some-validator'],
            ['/v/some-validator/', 'validator', '/v/some-validator'],
            ['/v/some-validator/reviews/12?x=1#y', 'validator', '/v/some-validator'],
            ['/v', 'validator', null],
            ['/v/bad name', 'validator', null],
            ["/v/name\n", 'validator', null],
            ['/v/' . str_repeat('a', 151), 'validator', null],
            ['/p/some-project', 'project', '/p/some-project'],
            ['/c/some-collection/77', 'collection', '/c/some-collection'],
            ['/staking/cosmos', 'guide', '/staking/cosmos'],
            ['/what-is-staking', 'guide', '/what-is-staking'],
            ['/privacy', 'info', '/privacy'],
            ['/explore', 'explore', '/explore'],
            ['/explore/projects?q=words', 'explore', '/explore/projects'],
            ['/explore/unknown', 'other', null],
            ['/u/somebody', 'profile', null],
            ['/u/somebody/wallets', 'profile', null],
            ['/post/12345', 'post', null],
            ['/articles', 'articles', null],
            ['/communities/a-secret-one', 'community', null],
            ['/messages/99', 'messages', null],
            ['/disputes/5', 'disputes', null],
            ['/me/settings', 'own_pages', null],
            ['/search?q=words', 'search', null],
            ['/t/topic', 'topic', null],
            ['/notifications', 'notifications', null],
            ['/members', 'members', null],
            ['/watching', 'watching', null],
            ['/admin/moderation', 'other', null],
            ['/something-new/with-a-name', 'other', null],
            ['https://example.test/v/name', 'other', null],
            [null, 'other', null],
            [['/v/name'], 'other', null],
        ] as $n => $case) {
            yield $n . ' ' . (is_string($case[0]) ? substr($case[0], 0, 40) : 'no text') => $case;
        }
    }

    #[DataProvider('pages')]
    public function testThePage(mixed $path, string $kind, ?string $kept): void
    {
        self::assertSame(['page_kind' => $kind, 'page_path' => $kept], FeedbackContext::page($path));
        self::assertNotSame($kind, FeedbackContext::pageLabel($kind), 'every kind has a staff word');
    }

    public function testKnownValuesAreKept(): void
    {
        self::assertSame([
            'page_kind' => 'home', 'page_path' => '/', 'device' => 'computer', 'browser' => 'edge', 'browser_version' => 143,
            'window_width' => 1920, 'window_height' => 950, 'theme' => 'light', 'site_version' => '51e91abf73b0',
        ], FeedbackContext::clean([
            'path' => '/', 'device' => 'computer', 'browser' => 'edge', 'browser_version' => 143, 'window_width' => 1916,
            'window_height' => 954, 'theme' => 'light', 'site_version' => '51e91abf73b03993778a3f59b47586069c273027', 'ip' => '192.0.2.1',
        ]));
    }

    /** @return iterable<string, array{mixed}> */
    public static function nonsense(): iterable
    {
        yield 'nothing' => [null];
        yield 'text'    => ['x'];
        yield 'unknown' => [['device' => 'watch', 'browser' => 'Mozilla/5.0 (X11)', 'browser_version' => 143, 'window_width' => 0, 'window_height' => 10001, 'theme' => 'pink', 'site_version' => 'not-a-commit']];
        yield 'types'   => [['device' => 1, 'browser' => ['edge'], 'browser_version' => '143', 'window_width' => '1920', 'window_height' => 95.5, 'theme' => true, 'site_version' => 1234567]];
        yield 'close'   => [['device' => 'Phone', 'browser' => 'edge ', 'window_width' => -5, 'site_version' => "51e91ab\n"]];
    }

    #[DataProvider('nonsense')]
    public function testAnythingElseIsUnknown(mixed $sent): void
    {
        self::assertSame(['page_kind' => 'other'], array_filter(FeedbackContext::clean($sent), static fn (mixed $v): bool => $v !== null));
    }

    public function testTheVersionNeedsItsBrowserAndASmallWindowIsNotNothing(): void
    {
        self::assertNull(FeedbackContext::clean(['browser' => 'edge', 'browser_version' => 1000])['browser_version']);
        self::assertSame(10, FeedbackContext::clean(['window_width' => 3])['window_width']);
        self::assertSame(10000, FeedbackContext::clean(['window_width' => 10000])['window_width']);
    }

    public function testTheMailJobIsRegisteredAndCleanedUp(): void
    {
        $root  = dirname(__DIR__, 2);
        $hooks = require $root . '/includes/cron-hooks.php';
        $main  = (string) file_get_contents($root . '/bcc-trust.php');

        self::assertContains(FeedbackMailer::HOOK, $hooks['cleanup_only']);
        self::assertStringContainsString("add_action(\\BCC\\Trust\\Core\\Services\\FeedbackMailer::HOOK, [\\BCC\\Trust\\Core\\Services\\FeedbackMailer::class, 'run']);", $main);
        self::assertStringContainsString("add_action('bcc_trust_daily_cleanup', [\\BCC\\Trust\\Core\\Services\\FeedbackMailer::class, 'runDaily']);", $main);
    }
}
