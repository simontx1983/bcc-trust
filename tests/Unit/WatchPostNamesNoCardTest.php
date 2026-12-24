<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\WatchBatchRepository;
use BCC\Trust\Core\Repositories\WatchingRepository;
use BCC\Trust\Core\Repositories\WatchMetaRepository;
use BCC\Trust\Core\Services\Feed\WatchBatchBodyHydrator;
use BCC\Trust\Core\Services\WatchBatchAggregator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A "Started watching N cards" post says how many, never which ones: not in
 * the body a feed serves, and not in the event it is written from.
 */
#[CoversClass(WatchBatchBodyHydrator::class)]
#[CoversClass(WatchBatchAggregator::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WatchPostNamesNoCardTest extends TestCase
{
    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/watch-post-stubs.php';
        $GLOBALS['__bcc_wpn'] = ['open' => [], 'stamped' => [], 'log' => []];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_wpn']);
    }

    public function testTheBodyIsTheTwoNumbers(): void
    {
        $GLOBALS['__bcc_wpn']['batches'] = [
            9 => (object) ['id' => '9', 'user_id' => '41', 'batch_id' => 'batch-a', 'card_count' => '5', 'more_count' => '2'],
        ];

        self::assertSame(
            [9 => ['card_count' => 5, 'more_count' => 2]],
            (new WatchBatchBodyHydrator(new WatchBatchRepository()))->loadWatchBatchBodies([9, 10])
        );
    }

    public function testAClosedBatchIsStampedAndThenAnnouncedWithItsNumbersOnly(): void
    {
        $GLOBALS['__bcc_wpn']['open'] = array_map(
            static fn (int $followId): object => (object) ['follow_id' => (string) $followId, 'watched_at' => '2026-01-02 03:04:05'],
            [11, 12, 13, 14, 15]
        );

        (new WatchBatchAggregator(new WatchingRepository(), new WatchMetaRepository()))->closeForUser(41);

        self::assertSame(['stamp', 'bcc_watch_batch_emitted'], array_column($GLOBALS['__bcc_wpn']['log'], 0));
        [$stamp, $event] = $GLOBALS['__bcc_wpn']['log'];
        self::assertSame([11, 12, 13, 14, 15], $stamp[1]);
        self::assertSame([41, $stamp[2], 5, [], 2], $event[1], 'five arguments, as the listener in Plugin declares');
    }
}
