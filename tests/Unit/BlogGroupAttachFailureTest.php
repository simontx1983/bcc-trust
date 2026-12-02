<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Core\PeepSo\PeepSoStatusWriter;
use BCC\Trust\Core\Services\PostsService;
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

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__) . '/Stubs/blog-group-attach-stubs.php';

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
        unset($GLOBALS['__bcc_attach_answer'], $GLOBALS['__bcc_hook_reverts'], $GLOBALS['__bcc_revert_fails']);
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

    /** A revert that itself fails cannot be repaired from here, but must be logged. */
    public function testARevertThatFailsIsLoggedAtError(): void
    {
        $GLOBALS['__bcc_attach_answer'] = false;
        $GLOBALS['__bcc_revert_fails']  = true;

        self::createInGroup();

        self::assertNotSame([], self::logged('error'), 'a revert that did not happen is logged at error');
        self::assertSame(0, self::fired(self::PUBLISH_EVENT), 'and still no publish event');
    }

    // ── updateBlog ───────────────────────────────────────────────────

    /**
     * The publish hook put the parked draft back to draft (its attach could
     * not write the group keys). updateBlog must not report it as published.
     */
    public function testAParkedPublishTheHookRevertedIsNotReportedAsPublished(): void
    {
        $GLOBALS['__bcc_hook_reverts'] = true;

        $out = self::publishParkedDraft();

        self::assertSame('bcc_unavailable', $out['error'] ?? null);
        self::assertSame('Could not publish to the group. Your post is still a draft.', $out['message'] ?? null);
        self::assertSame('draft', $GLOBALS['__bcc_blog_posts'][self::DRAFT]->post_status);
    }

    /** Control: the same request, with the publish standing, reports it. */
    public function testAParkedPublishThatStandsIsReportedAsPublished(): void
    {
        $out = self::publishParkedDraft();

        self::assertTrue($out['ok'] ?? false);
        self::assertSame('publish', $out['status'] ?? null);
    }
}
