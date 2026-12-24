<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Services\CommentService;
use BCC\Trust\Core\Services\FeedItemReportVisibility;
use BCC\Trust\Tests\Stubs\CommentDeleteFakes;
use BCC\Trust\Tests\Support\SuspendedMembers;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * A site administrator can delete any comment in a thread they can read.
 * Nobody else gains anything, and what they can't read answers exactly as a
 * comment that does not exist.
 *
 * The real CommentService runs over the doubles of comment-delete-stubs.php.
 * Blocks are BlockedCommentsTest's; the Delete button in the list is
 * CommentThreadBlocksIntegrationTest's.
 */
#[CoversClass(CommentService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SiteAdminDeletesCommentTest extends TestCase
{
    private const AUTHOR = 9;
    private const POSTER = 20;
    private const OWNER  = 22; // of the community
    private const MEMBER = 23;
    private const ADMIN  = 11;

    private const ACT         = 500;
    private const POST        = 5000;
    private const GROUP_ACT   = 501; // in a community the admin is not in
    private const GROUP_POST  = 5001;
    private const GROUP       = 55;

    private const COMMENT       = 700; // AUTHOR's, under POST
    private const GROUP_COMMENT = 701; // AUTHOR's, under GROUP_POST
    private const ADMIN_COMMENT = 702; // ADMIN's, under POST

    private const NOT_FOUND = ['error' => 'bcc_not_found', 'message' => 'Comment not found.'];
    private const FORBIDDEN = ['error' => 'bcc_forbidden', 'message' => 'You can only delete your own comments.'];

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/comment-delete-stubs.php';
        CommentDeleteFakes::reset();
        SuspendedMembers::$admins = [self::ADMIN];

        foreach ([self::ACT => self::POST, self::GROUP_ACT => self::GROUP_POST] as $act => $post) {
            CommentDeleteFakes::$activities[$act] = (object) [
                'act_id'          => $act,
                'act_external_id' => $post,
                'act_user_id'     => self::POSTER,
                'act_module_id'   => 1,
                'act_status'      => 'publish',
            ];
        }
        CommentDeleteFakes::$postMeta[self::GROUP_POST]['peepso_group_id'] = (string) self::GROUP;
        CommentDeleteFakes::$publishedGroups = [self::GROUP];
        CommentDeleteFakes::$memberships     = [
            self::OWNER  => [self::GROUP => 'member_owner'],
            self::MEMBER => [self::GROUP => 'member'],
        ];
    }

    public function testAnAdminDeletesAnotherMembersComment(): void
    {
        self::assertSame(['ok' => true, 'comment_id' => 'comment_700'], $this->delete(self::ADMIN, self::ACT, self::COMMENT));

        self::assertSame([7000], CommentDeleteFakes::$writerCalls);
        self::assertSame([['bcc_comment_deleted', [self::ADMIN, self::ACT, self::COMMENT, 7000, 'admin']]], CommentDeleteFakes::$actions);
        self::assertSame([[
            'admin_delete_comment',
            self::COMMENT,
            ['comment_post_id' => 7000, 'parent_act_id' => self::ACT, 'author_id' => self::AUTHOR],
            'comment',
            self::ADMIN,
        ]], CommentDeleteFakes::$audit, 'one row, without the text');
    }

    /** @return iterable<string, array{0: int, 1: int}> */
    public static function ownComments(): iterable
    {
        yield 'a member'  => [self::AUTHOR, self::COMMENT];
        yield 'an admin'  => [self::ADMIN, self::ADMIN_COMMENT];
    }

    #[DataProvider('ownComments')]
    public function testDeletingOnesOwnIsTheAuthorsAndLeavesNoAuditRow(int $author, int $comment): void
    {
        self::assertTrue($this->delete($author, self::ACT, $comment)['ok'] ?? false);

        self::assertSame('owner', CommentDeleteFakes::$actions[0][1][4]);
        self::assertSame([], CommentDeleteFakes::$audit);
    }

    /** @return iterable<string, array{0: int, 1: int, 2: int}> */
    public static function everybodyElse(): iterable
    {
        yield 'a member'             => [self::MEMBER, self::ACT, self::COMMENT];
        yield 'the post\'s author'   => [self::POSTER, self::ACT, self::COMMENT];
        yield 'a community\'s owner' => [self::OWNER, self::GROUP_ACT, self::GROUP_COMMENT];
    }

    #[DataProvider('everybodyElse')]
    public function testNobodyElseGainsAnything(int $viewer, int $act, int $comment): void
    {
        self::assertSame(self::FORBIDDEN, $this->delete($viewer, $act, $comment));
        $this->assertNothingHappened();
    }

    // ── what the administrator can't read ────────────────────────────

    public function testACommentInACommunityTheAdminIsNotInAnswersAsAMissingOne(): void
    {
        self::assertSame(self::NOT_FOUND, $this->delete(self::ADMIN, self::GROUP_ACT, 799), 'control: a missing one');
        self::assertSame(self::NOT_FOUND, $this->delete(self::ADMIN, self::GROUP_ACT, self::GROUP_COMMENT));
        $this->assertNothingHappened();

        CommentDeleteFakes::$memberships[self::ADMIN][self::GROUP] = 'member';
        self::assertTrue($this->delete(self::ADMIN, self::GROUP_ACT, self::GROUP_COMMENT)['ok'] ?? false, 'control: once they are in it');
    }

    /** The community's thread is named through a post the admin can read. */
    public function testAnotherPostsFeedIdDoesNotOpenIt(): void
    {
        self::assertSame(self::NOT_FOUND, $this->delete(self::ADMIN, self::ACT, self::GROUP_COMMENT));
        $this->assertNothingHappened();
    }

    public function testACommentUnderARemovedPostAnswersAsAMissingOne(): void
    {
        self::assertSame(self::NOT_FOUND, $this->delete(self::ADMIN, self::ACT, self::COMMENT, live: false));
        self::assertSame(self::NOT_FOUND, $this->delete(self::ADMIN, 999, self::COMMENT), 'and under an unknown post');
        $this->assertNothingHappened();
    }

    public function testAFailedDeleteLeavesNoTrace(): void
    {
        CommentDeleteFakes::$writerResult = false;

        self::assertSame('bcc_internal_error', $this->delete(self::ADMIN, self::ACT, self::COMMENT)['error'] ?? null);
        self::assertSame([], CommentDeleteFakes::$actions);
        self::assertSame([], CommentDeleteFakes::$audit);
    }

    // ── the wiring (a source pin: Plugin.php needs WordPress) ────────

    public function testTheAuthorsCreditIsReversedWithTheRightReason(): void
    {
        $plugin = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Domain/Core/Plugin.php');

        self::assertMatchesRegularExpression(
            '/add_action\(\'bcc_comment_deleted\', function \(\$viewerId, \$parentActId, \$commentActId, \$commentPostId, \$mode\) use \(\$rankIngest\)[^;]+'
            . '\$i->reverse\(\'comment\', \(int\) \$commentPostId, \$mode === \'owner\' \? \'author_self_delete\' : \'admin_removed\'\)\);\s+\}, 20, 5\);/',
            $plugin
        );
    }

    // ── helpers ──────────────────────────────────────────────────────

    private function assertNothingHappened(): void
    {
        self::assertSame([], CommentDeleteFakes::$writerCalls);
        self::assertSame([], CommentDeleteFakes::$actions);
        self::assertSame([], CommentDeleteFakes::$audit);
    }

    /** @return array<string, mixed> */
    private function delete(int $viewerId, int $act, int $comment, bool $live = true): array
    {
        return $this->service($live)->deleteComment('feed_' . $act, 'comment_' . $comment, $viewerId);
    }

    private function service(bool $live = true): CommentService
    {
        $repo = new CommentRepository();
        foreach ([
            self::COMMENT       => [self::POST, self::ACT, self::AUTHOR],
            self::GROUP_COMMENT => [self::GROUP_POST, self::GROUP_ACT, self::AUTHOR],
            self::ADMIN_COMMENT => [self::POST, self::ACT, self::ADMIN],
        ] as $act => [$post, $postAct, $author]) {
            $repo->metaByActId[$act] = (object) [
                'act_id'          => $act,
                'comment_post_id' => $act * 10,
                'parent_post_id'  => $post,
                'parent_act_id'   => $postAct,
                'author_id'       => $author,
            ];
        }

        $visibility = new class ($live) extends FeedItemReportVisibility {
            public function __construct(private bool $live)
            {
            }

            public function canSee(int $viewerId, object $activity): bool
            {
                return true;
            }

            public function isLive(object $activity): bool
            {
                return $this->live;
            }
        };

        $class   = new ReflectionClass(CommentService::class);
        $service = $class->newInstanceWithoutConstructor();
        $class->getProperty('visibility')->setValue($service, $visibility);
        $class->getProperty('commentRepo')->setValue($service, $repo);

        return $service;
    }
}
