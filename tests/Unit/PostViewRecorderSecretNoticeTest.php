<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\PostViewRecorder;
use BCC\Trust\Tests\Support\CoreSibling;
use BCC\Trust\Tests\Support\PostGroupFactsWpdb;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The view beacon counts only what a feed can show: not a SECRET page's
 * announcement, and not a post that is unpublished or hidden.
 *
 * The beacon answers 204 whatever happens, so it was never an existence
 * oracle; but a stranger's view of a notice they may not see still counted
 * toward its reach. Now it is ignored exactly as an unknown post is, before
 * anything is written. The page rule is AnnouncementPageAccessTest's; this
 * pins its wiring, on both entry points.
 *
 * The real PostViewRecorder, FeedItemGate and bcc-core FeedItemNormalizer;
 * the activity read (tests/Stubs/feed-item-gate-stubs.php) and the page rule
 * (tests/Stubs/announcement-page-access-stub.php) are doubled.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PostViewRecorderSecretNoticeTest extends TestCase
{
    private const NOTICE_ACT = 9205;
    private const VIEWER     = 5;

    private PostGroupFactsWpdb $facts;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/feed-item-gate-stubs.php';
        require_once __DIR__ . '/../Stubs/announcement-page-access-stub.php';
        require_once CoreSibling::require('src/Feed/FeedItemNormalizer.php');

        $GLOBALS['__bcc_fig_comment_acts']  = [];
        $GLOBALS['__bcc_fig_module_by_act'] = [self::NOTICE_ACT => '205'];
        // The viewer is the notice's author, so a view that gets PAST the
        // page check stops at the author rule, before any write.
        $GLOBALS['__bcc_fig_author'] = self::VIEWER;
        $GLOBALS['__bcc_apa']        = ['hidden' => [], 'calls' => []];
        unset($GLOBALS['__bcc_fig_status'], $GLOBALS['__bcc_fig_hidden_acts']);

        // No post here is in a community; the check reads that from the database.
        $this->facts     = new PostGroupFactsWpdb(static fn (int $id, string $key): string => '');
        $GLOBALS['wpdb'] = $this->facts;
    }

    /** A check that could not run counts nothing, and is not an error the reader could meet. */
    public function testAViewIsNotCountedWhenTheCheckCouldNotRun(): void
    {
        self::assertSame('ignored_author', PostViewRecorder::record(self::NOTICE_ACT, 'feed', self::VIEWER), 'the control');

        $this->facts->failRead = true;

        self::assertSame('ignored_unknown_post', PostViewRecorder::record(self::NOTICE_ACT, 'feed', self::VIEWER));
        self::assertSame('ignored_unknown_post', PostViewRecorder::recordProfileVisit(self::NOTICE_ACT, 'profile', self::VIEWER));
    }

    public function testAHiddenNoticesViewIsIgnoredLikeAnUnknownPost(): void
    {
        $GLOBALS['__bcc_apa']['hidden'] = [self::NOTICE_ACT];

        self::assertSame('ignored_unknown_post', PostViewRecorder::record(self::NOTICE_ACT, 'feed', self::VIEWER));
        self::assertSame('ignored_unknown_post', PostViewRecorder::recordProfileVisit(self::NOTICE_ACT, 'profile', self::VIEWER));
        self::assertSame(
            [self::NOTICE_ACT . ':' . self::VIEWER, self::NOTICE_ACT . ':' . self::VIEWER],
            $GLOBALS['__bcc_apa']['calls'],
            'asked for the beacon viewer, on both entry points'
        );
    }

    public function testANoticeTheViewerMaySeeGetsPastThePageCheck(): void
    {
        self::assertSame('ignored_author', PostViewRecorder::record(self::NOTICE_ACT, 'feed', self::VIEWER));
        self::assertSame('ignored_author', PostViewRecorder::recordProfileVisit(self::NOTICE_ACT, 'profile', self::VIEWER));
    }

    /** @return array<string, array{string, bool}> */
    public static function postsNoFeedShows(): array
    {
        return [
            'a draft'                     => ['draft', false],
            'in the trash'                => ['trash', false],
            'pending'                     => ['pending', false],
            'private'                     => ['private', false],
            'published, but hidden'       => ['publish', true],
        ];
    }

    #[DataProvider('postsNoFeedShows')]
    public function testAPostNoFeedShowsIsIgnoredLikeAnUnknownPost(string $status, bool $hidden): void
    {
        $post = 4001;
        $GLOBALS['__bcc_fig_module_by_act'] = [$post => '1'];
        self::assertSame('ignored_author', PostViewRecorder::record($post, 'feed', self::VIEWER), 'the control: published and visible');

        $GLOBALS['__bcc_fig_status']      = $status;
        $GLOBALS['__bcc_fig_hidden_acts'] = $hidden ? [$post] : [];

        self::assertSame('ignored_unknown_post', PostViewRecorder::record($post, 'feed', self::VIEWER));
        self::assertSame('ignored_unknown_post', PostViewRecorder::recordProfileVisit($post, 'profile', self::VIEWER));
    }
}
