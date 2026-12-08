<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Core\PeepSo\PeepSoStatusWriter;
use BCC\Trust\Core\Services\PostsService;
use BCC\Trust\Tests\Support\PostGroupFactsWpdb;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * A blog published into a group whose attach could not write the group keys
 * goes back to draft: bcc-core's attachToGroup() answers false, the key that
 * failed may be `peepso_group_id` itself, and a group blog is published only
 * together with its group keys.
 *
 * This suite drives the REAL createBlog() and updateBlog(), with the REAL
 * group gate (as WriterVisibilityParityTest does) and attachToGroup() as a
 * spy whose answer each test chooses. It pins what the caller is told and
 * what is fired. The publish hook itself (attachParkedBlogGroup, through
 * BlogStatusTransitionHandler, against the real attachToGroup and a failing
 * write) is BlogTabGroupVisibilityIntegrationTest's.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class BlogGroupAttachFailureTest extends TestCase
{
    private const AUTHOR = 7;
    private const GROUP  = 700;
    private const DRAFT  = 3201;
    private const CLOSED = 1;

    // ≥ 80 and ≤ 500 characters.
    private const EXCERPT =
        'This is a sufficiently long blog excerpt written purely to clear the eighty-character minimum-length gate.';
    private const BODY = 'The blog body.';

    private const PUBLISH_EVENT = 'bcc_blog_post_created';

    /** The one test that runs against a bcc-core from before #205. */
    private const OLDER_CORE_TEST = 'testOnAnOlderCoreAFailedRevertIsOnlyLoggedAndStillAnswered';

    protected function setUp(): void
    {
        parent::setUp();
        if ($this->name() === self::OLDER_CORE_TEST) {
            // Before the spy below can define the newer repair.
            require_once dirname(__DIR__) . '/Stubs/orphan-repair-older-core-stub.php';
        }
        require_once dirname(__DIR__) . '/Stubs/blog-group-attach-stubs.php';
        $GLOBALS['__bcc_repair_calls'] = [];

        $GLOBALS['__bcc_puball_fixture'] = [
            'groups' => [
                self::GROUP => [
                    'post_type'  => 'peepso-group',
                    'meta'       => ['peepso_group_privacy' => (string) self::CLOSED],
                    'membership' => [self::AUTHOR => 'member'],
                ],
            ],
            'admins' => [],
        ];
        $GLOBALS['__bcc_blog_posts']   = [];
        $GLOBALS['__bcc_blog_meta']    = [];
        $GLOBALS['__bcc_attach_calls'] = [];
        $GLOBALS['__bcc_post_updates'] = [];
        $GLOBALS['__bcc_actions']      = [];
        $GLOBALS['__bcc_logs']         = [];
        unset(
            $GLOBALS['__bcc_attach_answer'],
            $GLOBALS['__bcc_hook_outcome'],
            $GLOBALS['__bcc_revert_fails'],
            $GLOBALS['__bcc_meta_write_fails']
        );

        // The read-backs go through the trusted reads: bcc-core's
        // PostMetaRepository (the unit double, answering from this world's
        // get_post_meta) and PostGroupFactsRepository (over this $wpdb,
        // answering from the same meta).
        \BCC\Core\Repositories\PostMetaRepository::reset();
        $GLOBALS['wpdb'] = new PostGroupFactsWpdb(
            static fn (int $postId, string $key): mixed => $GLOBALS['__bcc_blog_meta'][$postId][$key] ?? ''
        );
    }

    private static function service(): PostsService
    {
        return (new ReflectionClass(PostsService::class))->newInstanceWithoutConstructor();
    }

    /** @return array<string, mixed> */
    private static function createInGroup(string $status = 'publish'): array
    {
        return self::service()->createBlog(
            self::AUTHOR,
            self::EXCERPT,
            self::BODY,
            null,
            null,
            [],
            [],
            null,
            null,
            $status,
            [],
            self::GROUP,
            'members_only'
        );
    }

    /** A parked draft, then a request that only publishes it. @return array<string, mixed> */
    private static function publishParkedDraft(): array
    {
        $post              = new \WP_Post();
        $post->ID          = self::DRAFT;
        $post->post_type   = 'peepso-post';
        $post->post_status = 'draft';
        $post->post_author = (string) self::AUTHOR;
        $GLOBALS['__bcc_blog_posts'][self::DRAFT] = $post;
        $GLOBALS['__bcc_blog_meta'][self::DRAFT]  = [
            '_bcc_activity_module'                => 'blog',
            PostsService::BLOG_PENDING_GROUP_META      => (string) self::GROUP,
            PostsService::BLOG_PENDING_VISIBILITY_META => 'members_only',
        ];

        return self::service()->updateBlog(
            self::DRAFT,
            self::AUTHOR,
            null,
            null,
            null,
            null,
            null,
            null,
            ['__noop__' => true], // disclosure left unchanged, as REST sends it
            null,
            'publish'
        );
    }

    private static function fired(string $hook): int
    {
        return count(array_keys($GLOBALS['__bcc_actions'], $hook, true));
    }

    /** @return list<string> */
    private static function logged(string $level): array
    {
        $out = [];
        foreach ($GLOBALS['__bcc_logs'] as [$lvl, $msg]) {
            if ($lvl === $level) {
                $out[] = $msg;
            }
        }

        return $out;
    }

    // ── createBlog ───────────────────────────────────────────────────

    public function testACreateWhoseAttachFailsIsSavedAsADraftWithItsTargetParked(): void
    {
        $GLOBALS['__bcc_attach_answer'] = false;

        $out = self::createInGroup();

        self::assertTrue($out['ok'] ?? false, 'the post exists: answered ok, so a retry does not duplicate it');
        self::assertSame('draft', $out['status'], 'and the caller is told it is a draft');

        $id = PeepSoStatusWriter::FAKE_POST_ID;
        self::assertSame('draft', $GLOBALS['__bcc_blog_posts'][$id]->post_status, 'it was put back to draft');
        self::assertSame(
            (string) self::GROUP,
            $GLOBALS['__bcc_blog_meta'][$id][PostsService::BLOG_PENDING_GROUP_META] ?? null,
            'the target is parked, so the next publish attaches and re-gates'
        );
        self::assertSame('members_only', $GLOBALS['__bcc_blog_meta'][$id][PostsService::BLOG_PENDING_VISIBILITY_META] ?? null);
        self::assertSame(0, self::fired(self::PUBLISH_EVENT), 'no publish event for a post that is not published');
        self::assertNotSame([], self::logged('warning'), 'the failed attach is logged');

        // The revert asks for a WP_Error, so a revert that fails is visible.
        self::assertCount(1, $GLOBALS['__bcc_post_updates']);
        self::assertSame(['ID' => $id, 'post_status' => 'draft'], $GLOBALS['__bcc_post_updates'][0]['postarr']);
        self::assertTrue($GLOBALS['__bcc_post_updates'][0]['wp_error']);
    }

    /** Control: the same create with the attach succeeding publishes. */
    public function testACreateWhoseAttachSucceedsIsPublished(): void
    {
        $GLOBALS['__bcc_attach_answer'] = true;

        $out = self::createInGroup();

        self::assertTrue($out['ok'] ?? false);
        self::assertSame('publish', $out['status']);
        self::assertSame([[PeepSoStatusWriter::FAKE_POST_ID, self::GROUP, 'members_only']], $GLOBALS['__bcc_attach_calls']);
        self::assertSame([], $GLOBALS['__bcc_post_updates'], 'nothing reverted');
        self::assertArrayNotHasKey(
            PostsService::BLOG_PENDING_GROUP_META,
            $GLOBALS['__bcc_blog_meta'][PeepSoStatusWriter::FAKE_POST_ID] ?? [],
            'nothing parked'
        );
        self::assertSame(1, self::fired(self::PUBLISH_EVENT), 'the publish event fires once');
    }

    /**
     * ⚠ A bcc-core from before attachToGroup() returned bool answers null.
     * That is not a failure: the post stays published, as it always was.
     * Reading the answer with `!` instead of `=== false` would revert every
     * group blog against such a core.
     */
    public function testAnOlderCoreThatAnswersNothingIsNotTakenForAFailure(): void
    {
        $GLOBALS['__bcc_attach_answer'] = null;

        $out = self::createInGroup();

        self::assertSame('publish', $out['status'] ?? null);
        self::assertSame([], $GLOBALS['__bcc_post_updates'], 'nothing reverted');
        self::assertSame(1, self::fired(self::PUBLISH_EVENT));
    }

    /** Control: a draft create parks its target and never attaches. */
    public function testADraftCreateParksWithoutAttaching(): void
    {
        $GLOBALS['__bcc_attach_answer'] = false;

        $out = self::createInGroup('draft');

        self::assertSame('draft', $out['status'] ?? null);
        self::assertSame([], $GLOBALS['__bcc_attach_calls'], 'a draft does not attach');
        self::assertSame([], $GLOBALS['__bcc_post_updates']);
        self::assertSame(
            (string) self::GROUP,
            $GLOBALS['__bcc_blog_meta'][PeepSoStatusWriter::FAKE_POST_ID][PostsService::BLOG_PENDING_GROUP_META] ?? null
        );
        self::assertSame(0, self::fired(self::PUBLISH_EVENT));
    }

    /**
     * ⚠ THE REVERT CAN FAIL TOO, on the same connection as the attach. Then
     * the post is still published, and must not be reported as a draft: the
     * answer is a failure, logged at error, and nothing is published as an
     * event.
     */
    public function testACreateWhoseRevertFailsIsAnsweredUnavailableNeverDraft(): void
    {
        $GLOBALS['__bcc_attach_answer'] = false;
        $GLOBALS['__bcc_revert_fails']  = true;

        $out = self::createInGroup();

        self::assertSame('bcc_unavailable', $out['error'] ?? null, 'a post still published is never answered "draft"');
        self::assertSame('Could not publish to the group. Try again in a moment.', $out['message'] ?? null);
        self::assertArrayNotHasKey('ok', $out);
        self::assertSame('publish', $GLOBALS['__bcc_blog_posts'][PeepSoStatusWriter::FAKE_POST_ID]->post_status, 'control: the revert did fail');
        self::assertCount(2, self::logged('error'), 'the failed revert and the unconfirmed draft are both logged at error');
        self::assertSame(0, self::fired(self::PUBLISH_EVENT), 'and still no publish event');
    }

    /** @return array<string, mixed> the context of the failed-revert error line */
    private static function failedRevertLine(): array
    {
        foreach ($GLOBALS['__bcc_logs'] as $line) {
            if ($line[0] === 'error' && str_contains($line[1], 'could not put a group blog back to draft')) {
                return $line[2] ?? [];
            }
        }
        self::fail('no failed-revert line was logged');
    }

    /**
     * F-615 follow-up. The attach failed AND the revert failed, so the post
     * is still published outside its group. It is handed to bcc-core's
     * repair, which puts it back to draft (owner decision 2026-12-02), and
     * it is handed over while the reverting flag is still set, so the
     * repair's own draft write cannot re-enter the publish gate.
     */
    public function testAFailedRevertIsHandedToTheDraftRepairInsideTheRevertingFlag(): void
    {
        $GLOBALS['__bcc_attach_answer'] = false;
        $GLOBALS['__bcc_revert_fails']  = true;

        $out = self::createInGroup();

        self::assertSame([[PeepSoStatusWriter::FAKE_POST_ID, true]], $GLOBALS['__bcc_repair_calls'], 'once, for this post, inside the flag');
        self::assertSame('handed to bcc-core', self::failedRevertLine()['repair'] ?? null, 'and the log says so');
        self::assertSame('bcc_unavailable', $out['error'] ?? null, 'the answer is unchanged');
    }

    /** A revert that worked needs no repair. */
    public function testARevertThatWorkedIsNotHandedToTheRepair(): void
    {
        $GLOBALS['__bcc_attach_answer'] = false;

        $out = self::createInGroup();

        self::assertSame('draft', $out['status'] ?? null, 'control: the revert worked');
        self::assertSame([], $GLOBALS['__bcc_repair_calls']);
    }

    /** Nothing failed, nothing to repair. */
    public function testAnAttachThatWorkedIsNotHandedToTheRepair(): void
    {
        $out = self::createInGroup();

        self::assertSame('publish', $out['status'] ?? null, 'control: published in its group');
        self::assertSame([], $GLOBALS['__bcc_repair_calls']);
    }

    /**
     * ⚠ Production bcc-core before #205 has no afterFailedRevert(). A trust
     * release ahead of core must not call a missing method: the failure is
     * logged as before, says no repair was available, and the caller gets
     * the same answer.
     */
    public function testOnAnOlderCoreAFailedRevertIsOnlyLoggedAndStillAnswered(): void
    {
        $GLOBALS['__bcc_attach_answer'] = false;
        $GLOBALS['__bcc_revert_fails']  = true;

        $out = self::createInGroup();

        self::assertFalse(method_exists(\BCC\Core\PeepSo\OrphanedPostRepair::class, 'afterFailedRevert'), 'precondition: the older core');
        self::assertSame('unavailable on this bcc-core', self::failedRevertLine()['repair'] ?? null);
        self::assertSame('bcc_unavailable', $out['error'] ?? null);
        self::assertSame([], $GLOBALS['__bcc_repair_destroy_calls'] ?? [], 'and the older repair is not reached for');
    }

    /** The parking is a write too: a draft whose target was not parked is not the draft the caller would be told about. */
    public function testACreateWhoseTargetCouldNotBeParkedIsAnsweredUnavailable(): void
    {
        $GLOBALS['__bcc_attach_answer']     = false;
        $GLOBALS['__bcc_meta_write_fails']  = [PostsService::BLOG_PENDING_GROUP_META];

        $out = self::createInGroup();

        self::assertSame('draft', $GLOBALS['__bcc_blog_posts'][PeepSoStatusWriter::FAKE_POST_ID]->post_status, 'control: the revert worked');
        self::assertSame('bcc_unavailable', $out['error'] ?? null, 'a draft without its target is not answered "draft"');
        self::assertSame(0, self::fired(self::PUBLISH_EVENT));
    }

    /** A read of the parked target that cannot be trusted confirms nothing. */
    public function testACreateWhoseParkedTargetCannotBeReadIsAnsweredUnavailable(): void
    {
        $GLOBALS['__bcc_attach_answer'] = false;
        // Only the blog post's read fails: the group gate reads the GROUP
        // through the same repository and must still pass.
        \BCC\Core\Repositories\PostMetaRepository::$answers[PeepSoStatusWriter::FAKE_POST_ID] = null;

        $out = self::createInGroup();

        self::assertSame('draft', $GLOBALS['__bcc_blog_posts'][PeepSoStatusWriter::FAKE_POST_ID]->post_status, 'control: the post was created and reverted');
        self::assertSame('bcc_unavailable', $out['error'] ?? null);
    }

    // ── updateBlog ───────────────────────────────────────────────────

    /**
     * The publish hook put the parked draft back to draft (its attach could
     * not write the group keys). updateBlog must not report it as published.
     */
    public function testAParkedPublishTheHookRevertedIsNotReportedAsPublished(): void
    {
        $GLOBALS['__bcc_hook_outcome'] = 'reverted';

        $out = self::publishParkedDraft();

        self::assertSame('bcc_unavailable', $out['error'] ?? null);
        self::assertSame('Could not publish to the group. Your post is still a draft.', $out['message'] ?? null);
        self::assertSame('draft', $GLOBALS['__bcc_blog_posts'][self::DRAFT]->post_status);
    }

    /**
     * ⚠ The attach failed AND the revert failed: the post stays published
     * with no group marker. updateBlog must not report that as published.
     */
    public function testAParkedPublishLeftOutsideItsGroupIsNotReportedAsPublished(): void
    {
        $GLOBALS['__bcc_hook_outcome'] = 'unattached';

        $out = self::publishParkedDraft();

        self::assertSame('publish', $GLOBALS['__bcc_blog_posts'][self::DRAFT]->post_status, 'control: still published');
        self::assertSame('bcc_unavailable', $out['error'] ?? null);
        self::assertSame('Could not publish to the group. Try again in a moment.', $out['message'] ?? null);
        self::assertNotSame([], self::logged('error'));
    }

    /** A group read that cannot be trusted confirms nothing (F-520). */
    public function testAParkedPublishWhoseGroupCannotBeReadIsNotReportedAsPublished(): void
    {
        $GLOBALS['wpdb']->failRead = true;

        $out = self::publishParkedDraft();

        self::assertSame('bcc_unavailable', $out['error'] ?? null);
    }

    /** Control: the same request, with the publish standing in its group, reports it. */
    public function testAParkedPublishThatStandsIsReportedAsPublished(): void
    {
        $out = self::publishParkedDraft();

        self::assertTrue($out['ok'] ?? false);
        self::assertSame('publish', $out['status'] ?? null);
        self::assertSame((string) self::GROUP, $GLOBALS['__bcc_blog_meta'][self::DRAFT]['peepso_group_id'] ?? null, 'control: in its group');
        self::assertSame([], self::logged('error'));
    }
}
