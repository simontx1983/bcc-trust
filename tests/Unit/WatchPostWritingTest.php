<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\Repositories\PeepSoActivityWriter;
use BCC\Trust\Core\Repositories\WatchBatchRepository;
use BCC\Trust\Core\Services\Feed\ActivityStreamWriter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * No "Started watching N cards" post is written while the member hides their
 * watchlist. On ActivityReplayGuardTest's harness; the switch is the real
 * PrivacySettings.
 */
#[CoversClass(ActivityStreamWriter::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WatchPostWritingTest extends TestCase
{
    private const MEMBER = 41;

    protected function setUp(): void
    {
        $GLOBALS['__bcc_replay'] = [
            'posts'       => [],
            'next_post'   => 7001,
            'inserts'     => [],
            'acts'        => [],
            'next_act'    => 501,
            'act_inserts' => [],
            'act_lookups' => [],
            'claims'      => [],
            'logs'        => [],
            'batches'     => [],
        ];
        require_once dirname(__DIR__) . '/Stubs/activity-replay-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/peepso-add-post-guard-real.php';
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_replay']);
    }

    public function testAPostIsWrittenWhileTheWatchlistIsShown(): void
    {
        $this->emit();

        self::assertSame([[self::MEMBER, 'batch-a', 5, 2]], $GLOBALS['__bcc_replay']['batches']);
        self::assertCount(1, $GLOBALS['__bcc_replay']['inserts']);
        self::assertCount(1, $GLOBALS['__bcc_replay']['act_inserts']);
        self::assertSame('watch_batch', $GLOBALS['__bcc_replay']['act_inserts'][0]['module']);
    }

    public function testNothingIsWrittenWhileItIsHidden(): void
    {
        UserMetaRepository::$rows = [self::MEMBER => ['bcc_privacy_watching_hidden' => ['1']]];

        $this->emit();

        $this->assertNothingWritten();
    }

    public function testNothingIsWrittenWhenTheSwitchCannotBeRead(): void
    {
        UserMetaRepository::$unreadable = [self::MEMBER => true];

        $this->emit();

        $this->assertNothingWritten();
    }

    private function emit(): void
    {
        (new ActivityStreamWriter(new WatchBatchRepository(), new PeepSoActivityWriter()))
            ->handleWatchBatchEmitted(self::MEMBER, 'batch-a', 5, [], 2);
    }

    private function assertNothingWritten(): void
    {
        self::assertSame([], $GLOBALS['__bcc_replay']['batches'], 'no snapshot');
        self::assertSame([], $GLOBALS['__bcc_replay']['inserts'], 'no post');
        self::assertSame([], $GLOBALS['__bcc_replay']['act_inserts'], 'no activity');
    }
}
