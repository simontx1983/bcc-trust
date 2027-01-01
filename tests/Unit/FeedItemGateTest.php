<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Support\FeedItemGate;
use BCC\Trust\Tests\Support\CoreSibling;
use BCC\Trust\Tests\Support\EngagementWriteRoutes;
use BCC\Trust\Tests\Support\GateOrder;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * F-345 review: a review reply's feed_id ("feed_<act_id>", module 206) must
 * not take comments, reactions, stokes, helpful marks, a generic delete, view
 * recording or analytics. One shared rule (FeedItemGate) on bcc-core's
 * public-feed allowlist, the same one the feed, the permalink and the report
 * check enforce.
 *
 * Behaviour runs against the REAL bcc-core FeedItemNormalizer (the sibling
 * checkout), so "206 is off the allowlist" is bcc-core's own answer, not a
 * double's. The caller inventory below is what catches a gate that exists
 * and is not called (or is called and not honoured).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FeedItemGateTest extends TestCase
{
    private const REPLY_ACT  = 9206;
    private const STATUS_ACT = 9001;
    private const REVIEW_ACT = 9202;
    private const POLL_ACT   = 9030;
    private const PROFILE_POST_ACT = 9209;

    /** A COMMENT act: module 1, exactly like a status post. */
    private const COMMENT_ACT = 9777;
    private const NOTICE_ACT  = 9205;
    private const VIEWER      = 5;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/feed-item-gate-stubs.php';
        require_once __DIR__ . '/../Stubs/announcement-page-access-stub.php';
        require_once CoreSibling::require('src/Feed/FeedItemNormalizer.php');
        $GLOBALS['__bcc_apa']       = ['hidden' => [], 'calls' => []];
        $GLOBALS['__bcc_fig_viewer'] = self::VIEWER;

        $GLOBALS['__bcc_fig_comment_acts'] = [];
        $GLOBALS['__bcc_fig_module_by_act'] = [
            self::REPLY_ACT  => '206',
            self::STATUS_ACT => '1',
            self::REVIEW_ACT => '202',
            self::POLL_ACT   => '30',
            self::PROFILE_POST_ACT => '209',
            self::COMMENT_ACT => '1',
            self::NOTICE_ACT  => '205',
        ];
    }

    // ── a SECRET page's announcement ────────────────────────────────

    /**
     * Reactions, stoke and helpful marks run check() first. A secret page's
     * notice used to pass it and reach the "takes no reactions" 403, which
     * told a stranger it exists; now it is the unknown id's 404.
     */
    public function testAHiddenNoticeIsRefusedLikeAnUnknownPostForTheSignedInViewer(): void
    {
        $GLOBALS['__bcc_apa']['hidden'] = [self::NOTICE_ACT];

        $notice  = FeedItemGate::check(self::NOTICE_ACT);
        $unknown = FeedItemGate::check(424242);

        self::assertNotNull($notice);
        self::assertSame($unknown?->get_data(), $notice->get_data(), 'byte-identical to an unknown id');
        self::assertSame([self::NOTICE_ACT . ':' . self::VIEWER], $GLOBALS['__bcc_apa']['calls'], 'asked for the signed-in viewer');
    }

    public function testANoticeTheViewerMaySeePasses(): void
    {
        self::assertNull(FeedItemGate::check(self::NOTICE_ACT));
    }

    public function testAnyOtherModuleNeverAsksAboutAPage(): void
    {
        self::assertNull(FeedItemGate::check(self::STATUS_ACT));
        self::assertSame([], $GLOBALS['__bcc_apa']['calls']);
    }

    // ── behaviour ───────────────────────────────────────────────────────

    public function testAReviewReplyIsNotAFeedItemAndAnswersLikeAnUnknownPost(): void
    {
        $reply   = FeedItemGate::check(self::REPLY_ACT);
        $unknown = FeedItemGate::check(424242);

        self::assertNotNull($reply);
        self::assertSame(404, $reply->get_status());
        self::assertSame('bcc_not_found', $reply->get_data()['error']['code']);
        self::assertSame($unknown?->get_data(), $reply->get_data(), 'byte-identical to an unknown act id');
    }

    public function testOrdinaryFeedItemsPass(): void
    {
        self::assertNull(FeedItemGate::check(self::STATUS_ACT));
        self::assertNull(FeedItemGate::check(self::REVIEW_ACT));
    }

    public function testAnyOtherOffFeedModuleIsRefusedToo(): void
    {
        self::assertNotNull(FeedItemGate::check(self::POLL_ACT), 'an allowlist, not a 206 denylist');
        self::assertEquals(
            FeedItemGate::check(424242)?->get_data(),
            FeedItemGate::check(self::PROFILE_POST_ACT)?->get_data(),
            'a post on another member\'s profile answers like an unknown one'
        );
    }

    public function testAnUnreadableModuleFailsClosed(): void
    {
        self::assertNotNull(FeedItemGate::check(0));
        self::assertNotNull(FeedItemGate::check(31337), 'no module row → refused, never admitted');
    }

    public function testThePredicateMatchesBccCoresAllowlist(): void
    {
        self::assertFalse(FeedItemGate::isFeedModule('206'));
        self::assertFalse(FeedItemGate::isFeedModule(206));
        self::assertFalse(FeedItemGate::isFeedModule(null));
        self::assertFalse(FeedItemGate::isFeedModule(''));
        self::assertFalse(FeedItemGate::isFeedModule('review_reply'));
        foreach (\BCC\Core\Feed\FeedItemNormalizer::publicFeedModuleIds() as $id) {
            self::assertTrue(FeedItemGate::isFeedModule((string) $id), "module {$id} is a feed item");
        }
    }

    /**
     * PeepSo's own NON-POST modules are not feed items — asserted against
     * the REAL allowlist, with no double in the way.
     *
     * ⚠ Module 6 is DIRECT MESSAGES, and it is the one that matters most:
     * every one of these activities lives in the SAME `peepso_activities`
     * table as a status post, so a bare act id says nothing about what it
     * is. A route that acted on an arbitrary act id would reach a private
     * conversation through it. F-346's repost route is the sharpest case —
     * reposting a DM act id would republish a private message as a feed
     * post — and it relies on exactly this property, so the property is
     * pinned here rather than inside that route's doubled suite
     * ({@see RepostEndpointTest::testAMessageActivityIsRefusedBeforeAnythingIsWritten()}).
     *
     * The ids come from `publicFeedModuleIds()`'s own fail-closed contract
     * note, which names them: 6 DMs, 8 group-join stream, 9 page-wall, 30
     * polls, 111 post-backgrounds, 6661 peepso-blog.
     */
    public function testPeepSoNonPostModulesAreNotFeedItems(): void
    {
        foreach ([6, 8, 9, 30, 111, 6661] as $moduleId) {
            self::assertFalse(
                FeedItemGate::isFeedModule($moduleId),
                "module {$moduleId} must never be a feed item"
            );
            self::assertFalse(
                FeedItemGate::isFeedModule((string) $moduleId),
                "module {$moduleId} as a string must never be a feed item either"
            );
        }

        // Anti-vacuity: the predicate is not simply false for everything.
        self::assertTrue(FeedItemGate::isFeedModule(1), 'a status post IS a feed item');
    }

    // ── a COMMENT act is not a feed item either ─────────────────────

    /**
     * ⚠⚠ THE MODULE RULE CANNOT CATCH THIS ONE, which is the whole point.
     *
     * A review reply is caught because module 206 is off the allowlist. A
     * COMMENT carries `act_module_id = 1` — the SAME module a status post
     * uses, because PeepSo puts every comment on the activity module. So
     * `COMMENT_ACT` is seeded at module 1 here deliberately: it passes
     * {@see FeedItemGate::isFeedModule()} and, before this gate learned to
     * ask, passed {@see FeedItemGate::check()} too.
     *
     * ⛔ Why that mattered: a comment's own wp_post carries no
     * `peepso_group_id` (PeepSo's groups add-on walks UP to the parent to
     * find the group), so group rules keyed on the resolved post read "not
     * group-tagged" for a comment and admit it.
     */
    public function testACommentActIsRefusedLikeAnUnknownPost(): void
    {
        $GLOBALS['__bcc_fig_comment_acts'] = [self::COMMENT_ACT];

        $comment = FeedItemGate::check(self::COMMENT_ACT);
        $unknown = FeedItemGate::check(424242);

        self::assertNotNull($comment);
        self::assertSame(404, $comment->get_status());
        self::assertSame($unknown->get_data(), $comment->get_data(), 'byte-identical to an unknown id');
    }

    /**
     * ⭐ The control. The SAME act id at the SAME module, with only the
     * comment row removed, passes. Without this the test above would be
     * satisfied by a gate that refused module 1 outright.
     */
    public function testTheSameActAtTheSameModulePassesWhenItIsNotAComment(): void
    {
        $GLOBALS['__bcc_fig_comment_acts'] = [];

        self::assertNull(FeedItemGate::check(self::COMMENT_ACT));
    }

    public function testTheCommentPredicateAnswersDirectlyAndTakesAnInjectedRepository(): void
    {
        $GLOBALS['__bcc_fig_comment_acts'] = [self::COMMENT_ACT];

        self::assertTrue(FeedItemGate::isCommentAct(self::COMMENT_ACT));
        self::assertFalse(FeedItemGate::isCommentAct(self::STATUS_ACT));
        self::assertFalse(FeedItemGate::isCommentAct(0), 'a non-positive id is not a comment');

        // The injected form: a caller that already holds the repository
        // passes it rather than reaching through the container.
        $repo = new \BCC\Trust\Core\Repositories\CommentRepository();
        $repo->metaByActId[self::STATUS_ACT] = (object) ['act_id' => self::STATUS_ACT];
        self::assertTrue(FeedItemGate::isCommentAct(self::STATUS_ACT, $repo), 'the handed-in repository decides');
    }

    // ── the callers (a gate nothing calls is a defect no behaviour test sees) ──

    public function testEveryFeedEngagementWritePathConsultsTheGateBeforeItWrites(): void
    {
        $checked = 0;
        foreach (EngagementWriteRoutes::HANDLERS as $h) {
            if ($h['file'] === 'CommentStokeEndpoint.php') {
                continue; // a comment target, judged by its own gate
            }
            $label = "{$h['file']}::{$h['method']}()";
            $body  = GateOrder::body(GateOrder::code(EngagementWriteRoutes::REST_DIR . $h['file']), $h['method']);

            GateOrder::assertOrder($body, ['FeedItemGate::check(', 'if ($notFeedItem !== null) {', 'return $notFeedItem;'], $label);
            GateOrder::assertNoWorkBefore($body, 'return $notFeedItem;', $h['writes'], $label);
            $checked++;
        }
        self::assertSame(3, $checked, 'stoke add/remove, helpful mark');
    }

    public function testTheServicePathsReadTheSamePredicate(): void
    {
        $expected = [
            // file => number of FeedItemGate::isFeedModule( call sites
            'CommentService.php'           => 1, // takesComments(), for list + create
            'PostsService.php'             => 1, // DELETE /feed/{feed_id}
            'PostViewRecorder.php'         => 1, // postSeenBy(), for record + recordProfileVisit
            'PostAnalyticsService.php'     => 1, // GET /me/posts/{id}/analytics
            'FeedItemReportVisibility.php' => 1, // the report check: one rule, not a copy
        ];
        foreach ($expected as $file => $want) {
            $src = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Domain/Core/Services/' . $file);
            self::assertStringContainsString('class ', $src, $file);
            self::assertSame($want, substr_count($src, 'FeedItemGate::isFeedModule('), $file);
        }
        $visibility = GateOrder::code('app/Domain/Core/Services/FeedItemReportVisibility.php');
        self::assertStringNotContainsString('publicFeedModuleIds()', $visibility, 'the report check must not keep a second copy of the rule');
    }
}
