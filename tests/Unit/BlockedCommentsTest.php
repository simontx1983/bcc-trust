<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Services\CommentService;
use BCC\Trust\Core\Services\FeedItemReportVisibility;
use BCC\Trust\Tests\Stubs\CommentDeleteFakes;
use BCC\Trust\Tests\Support\BlockedPairs;
use BCC\Trust\Tests\Support\SuspendedMembers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

require_once dirname(__DIR__) . '/Support/BlockedPairs.php'; // the data providers need it

/**
 * A block counts in both directions in a comment thread. The thread of a post
 * by a blocked member answers as an unknown post does; under anyone else's
 * post a blocked member's comments are left out, except for a site admin.
 *
 * Blocks are asked last. When they cannot be read the answer is a retryable
 * 503, but never in place of a refusal that would have come anyway.
 *
 * Which rows the list leaves out is CommentBlockFilterIntegrationTest's; what
 * is pinned here is whose blocks the service asks for, and every answer.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class BlockedCommentsTest extends TestCase
{
    private const VIEWER    = 10;
    private const ADMIN     = 11;
    private const POSTER    = 20;
    private const COMMENTER = 21;
    private const OWNER     = 22; // whose stream the post is on: not its author

    private const ACT        = 500;
    private const POST       = 5000;
    private const GROUP_ACT  = 501;
    private const GROUP_POST = 5001;
    private const UNKNOWN    = 999;

    private const COMMENT       = 700; // COMMENTER's, under POST
    private const OTHER_COMMENT = 701; // COMMENTER's, under GROUP_POST
    private const OWN_COMMENT   = 702; // VIEWER's, under POST
    private const NO_COMMENT    = 799;

    private const UNAVAILABLE = ['error' => 'bcc_unavailable', 'message' => 'Comments are temporarily unavailable. Please try again.'];
    /** What PeepSo's writer double leads to: the request got as far as the write. */
    private const REACHED_THE_WRITE = ['error' => 'bcc_unavailable', 'message' => 'Could not post comment. Try again.'];

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/comment-delete-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/comment-permission-stubs.php';
        CommentDeleteFakes::reset();
        \BCC\Core\Repositories\PostMetaRepository::reset();
        $GLOBALS['__bcc_cpr'] = ['perm' => true, 'throttle' => true, 'perm_calls' => [], 'throttle_calls' => []];
        SuspendedMembers::$admins = [self::ADMIN];

        foreach ([self::ACT => self::POST, self::GROUP_ACT => self::GROUP_POST] as $act => $post) {
            CommentDeleteFakes::$activities[$act] = (object) [
                'act_id'          => $act,
                'act_external_id' => $post,
                'act_owner_id'    => self::OWNER,
                'act_user_id'     => self::POSTER,
                'act_module_id'   => 1,
                'act_status'      => 'publish',
            ];
        }
        CommentDeleteFakes::$postMeta[self::GROUP_POST]['peepso_group_id'] = '55';
        CommentDeleteFakes::$publishedGroups = [55];
    }

    /** @return iterable<string, array{0: array{0: int, 1: int}}> */
    public static function blocksWithThePoster(): iterable
    {
        yield from BlockedPairs::directions(self::VIEWER, self::POSTER);
    }

    /** @return iterable<string, array{0: array{0: int, 1: int}}> */
    public static function blocksWithTheCommenter(): iterable
    {
        yield from BlockedPairs::directions(self::VIEWER, self::COMMENTER);
    }

    // ── a post by a blocked member ───────────────────────────────────

    /** @param array{0: int, 1: int} $block */
    #[DataProvider('blocksWithThePoster')]
    public function testTheThreadAnswersAsAnUnknownPost(array $block): void
    {
        BlockedPairs::$pairs = [$block];

        self::assertSame($this->read(self::VIEWER, self::UNKNOWN), $this->read(self::VIEWER));
        self::assertSame([], CommentDeleteFakes::$listReads, 'and it was never read');
        self::assertSame([[self::VIEWER, [self::POSTER]]], BlockedPairs::$reads, 'one read, about the author');
    }

    /** @param array{0: int, 1: int} $block */
    #[DataProvider('blocksWithThePoster')]
    public function testANewCommentAnswersAsAnUnknownPost(array $block): void
    {
        BlockedPairs::$pairs = [$block];

        self::assertSame($this->comment(self::VIEWER, self::UNKNOWN), $this->comment(self::VIEWER));
        self::assertSame([], $GLOBALS['__bcc_cpr']['throttle_calls'], 'refused before the write path');

        CommentDeleteFakes::$postMeta[self::POST]['peepso_disable_comments'] = '1';
        self::assertSame($this->comment(self::VIEWER, self::UNKNOWN), $this->comment(self::VIEWER), 'and before the post\'s own settings');
    }

    /** @param array{0: int, 1: int} $block */
    #[DataProvider('blocksWithThePoster')]
    public function testOutsideTheGroupTheyAreNotToldToJoinIt(array $block): void
    {
        self::assertSame('bcc_forbidden', $this->read(self::VIEWER, self::GROUP_ACT)['error'], 'control: without a block');
        self::assertSame('bcc_forbidden', $this->comment(self::VIEWER, self::GROUP_ACT)['error']);

        BlockedPairs::$pairs = [$block];

        self::assertSame($this->read(self::VIEWER, self::UNKNOWN), $this->read(self::VIEWER, self::GROUP_ACT));
        self::assertSame($this->comment(self::VIEWER, self::UNKNOWN), $this->comment(self::VIEWER, self::GROUP_ACT));
    }

    /** The post's own page has no exception for an admin, so neither has its thread. */
    public function testAnAdminsPersonalBlockClosesTheThreadToo(): void
    {
        BlockedPairs::$pairs = [[self::ADMIN, self::POSTER]];

        self::assertSame($this->read(self::ADMIN, self::UNKNOWN), $this->read(self::ADMIN));
        self::assertSame($this->comment(self::ADMIN, self::UNKNOWN), $this->comment(self::ADMIN));
    }

    /** Whose stream a post is on is not who wrote it. */
    public function testABlockWithTheStreamsOwnerDoesNotCloseTheThread(): void
    {
        BlockedPairs::$pairs = [[self::VIEWER, self::OWNER]];

        self::assertArrayHasKey('items', $this->read(self::VIEWER));
    }

    public function testTheirOwnThreadAsksNothing(): void
    {
        self::assertArrayHasKey('items', $this->read(self::POSTER));
        self::assertSame([], BlockedPairs::$reads);
    }

    // ── comments by blocked members ──────────────────────────────────

    public function testTheListLeavesOutByTheReadersBlocks(): void
    {
        $this->read(self::VIEWER);
        $this->read(self::ADMIN);
        $this->read(0);

        self::assertSame([self::VIEWER, 0, 0], CommentDeleteFakes::$listHidesFor, 'a member\'s own; nothing for an admin, nor signed out');
        self::assertSame([[self::VIEWER, [self::POSTER]], [self::ADMIN, [self::POSTER]]], BlockedPairs::$reads, 'signed out asks nothing');
    }

    /** @param array{0: int, 1: int} $block */
    #[DataProvider('blocksWithTheCommenter')]
    public function testAReplyToALeftOutCommentAnswersAsToADeletedOne(array $block): void
    {
        self::assertSame(self::REACHED_THE_WRITE, $this->reply(self::VIEWER, self::COMMENT), 'control: without a block');

        BlockedPairs::$pairs = [$block];

        $deleted = $this->reply(self::VIEWER, self::NO_COMMENT);
        self::assertSame('bcc_invalid_request', $deleted['error']);
        self::assertSame($deleted, $this->reply(self::VIEWER, self::COMMENT));
        self::assertSame($deleted, $this->reply(self::VIEWER, self::OTHER_COMMENT), 'whatever post it is under');
    }

    // ── comments hidden by moderation ────────────────────────────────

    /** Nobody sees it any more, so nobody can answer it: not its writer, not an admin. */
    public function testAReplyToACommentModerationHidAnswersAsToADeletedOne(): void
    {
        foreach ([self::VIEWER, self::COMMENTER, self::ADMIN] as $member) {
            CommentDeleteFakes::$hiddenByModeration = [];
            self::assertSame(self::REACHED_THE_WRITE, $this->reply($member, self::COMMENT), "control: member {$member}");

            CommentDeleteFakes::$hiddenByModeration = [self::COMMENT];
            CommentDeleteFakes::$commentedOn        = [];
            self::assertSame($this->reply($member, self::NO_COMMENT), $this->reply($member, self::COMMENT), "member {$member}");
            self::assertSame([], CommentDeleteFakes::$commentedOn, 'nothing is written');
        }
        self::assertSame(self::REACHED_THE_WRITE, $this->reply(self::VIEWER, self::OWN_COMMENT), 'the rest of the thread stays open');
    }

    public function testAReplyWaitsWhenItIsUnknownWhetherTheCommentIsHidden(): void
    {
        CommentDeleteFakes::$hiddenByModeration = null;

        self::assertSame(self::UNAVAILABLE, $this->reply(self::VIEWER, self::COMMENT));
        self::assertSame([], CommentDeleteFakes::$commentedOn);
        self::assertSame(self::REACHED_THE_WRITE, $this->comment(self::VIEWER), 'a comment on the post itself asks nothing');
    }

    /** As with a hidden post: its writer and an admin may still delete it, for anybody else it does not exist. */
    public function testDeletingACommentModerationHid(): void
    {
        foreach ([[self::COMMENT], null] as $hidden) {
            CommentDeleteFakes::$hiddenByModeration = $hidden;
            CommentDeleteFakes::$writerCalls        = [];

            self::assertSame($this->delete(self::VIEWER, self::NO_COMMENT), $this->delete(self::VIEWER, self::COMMENT));
            self::assertSame([], CommentDeleteFakes::$writerCalls);
            self::assertTrue($this->delete(self::COMMENTER, self::COMMENT)['ok'] ?? false);
            self::assertTrue($this->delete(self::ADMIN, self::COMMENT)['ok'] ?? false);
        }
    }

    public function testAnAdminMayReplyToAnyCommentTheyRead(): void
    {
        BlockedPairs::$pairs = [[self::ADMIN, self::COMMENTER]];

        self::assertSame(self::REACHED_THE_WRITE, $this->reply(self::ADMIN, self::COMMENT));
    }

    // ── deleting by id ───────────────────────────────────────────────

    /** @param array{0: int, 1: int} $block */
    #[DataProvider('blocksWithTheCommenter')]
    public function testDeletingALeftOutCommentAnswersAsAnUnknownOne(array $block): void
    {
        self::assertSame('bcc_forbidden', $this->delete(self::VIEWER, self::COMMENT)['error'], 'control: without a block');

        BlockedPairs::$pairs = [$block];

        self::assertSame($this->delete(self::VIEWER, self::NO_COMMENT), $this->delete(self::VIEWER, self::COMMENT));
        self::assertSame([], CommentDeleteFakes::$writerCalls);
    }

    public function testDeletingAnyoneElsesCommentUnderABlockedMembersPostAnswersAsAnUnknownOne(): void
    {
        BlockedPairs::$pairs = [[self::POSTER, self::VIEWER]];

        self::assertSame($this->delete(self::VIEWER, self::NO_COMMENT), $this->delete(self::VIEWER, self::COMMENT));
    }

    /** An admin reads a comment by somebody they blocked, so they can delete it. */
    public function testAnAdminDeletesACommentTheyReadDespiteABlockWithItsAuthor(): void
    {
        BlockedPairs::$pairs = [[self::ADMIN, self::COMMENTER]];

        self::assertTrue($this->delete(self::ADMIN, self::COMMENT)['ok'] ?? false);
        self::assertSame([7000], CommentDeleteFakes::$writerCalls);
    }

    /** The thread of a post by somebody they blocked is closed to them, so nothing in it can be deleted. */
    public function testAnAdminCannotDeleteInAThreadTheirBlockCloses(): void
    {
        BlockedPairs::$pairs = [[self::ADMIN, self::POSTER]];

        self::assertSame($this->delete(self::ADMIN, self::NO_COMMENT), $this->delete(self::ADMIN, self::COMMENT));
        self::assertSame([], CommentDeleteFakes::$writerCalls);
    }

    public function testAnAdminsDeleteWaitsForBlocksThatCannotBeRead(): void
    {
        BlockedPairs::$unreadable = true;

        self::assertSame(self::UNAVAILABLE, $this->delete(self::ADMIN, self::COMMENT));
        self::assertSame([], CommentDeleteFakes::$writerCalls);
    }

    /** @param array{0: int, 1: int} $block */
    #[DataProvider('blocksWithThePoster')]
    public function testOnesOwnCommentCanStillBeDeleted(array $block): void
    {
        BlockedPairs::$pairs      = [$block];
        BlockedPairs::$unreadable = true;

        self::assertSame(['ok' => true, 'comment_id' => 'comment_' . self::OWN_COMMENT], $this->delete(self::VIEWER, self::OWN_COMMENT));
        self::assertSame([7020], CommentDeleteFakes::$writerCalls);
        self::assertSame([], BlockedPairs::$reads, 'blocks are not asked about');
    }

    // ── reporting ────────────────────────────────────────────────────

    /** As with a post: a block hides a comment, and doesn't stop a report. */
    public function testACommentIsReportedDespiteABlock(): void
    {
        BlockedPairs::$pairs      = [[self::VIEWER, self::COMMENTER], [self::POSTER, self::VIEWER]];
        BlockedPairs::$unreadable = true;

        self::assertSame(self::COMMENTER, $this->reportable(self::VIEWER, self::COMMENT));
        self::assertSame([], BlockedPairs::$reads, 'blocks are not asked about');
    }

    public function testACommentIsReportedOnlyByWhoMayReadItsThread(): void
    {
        self::assertNull($this->reportable(self::VIEWER, self::OTHER_COMMENT), 'outside the group');

        foreach (CommentService::READ_ALLOWED_STATUSES as $status) {
            CommentDeleteFakes::$memberships[self::VIEWER][55] = $status;
            self::assertSame(self::COMMENTER, $this->reportable(self::VIEWER, self::OTHER_COMMENT), "a member: {$status}");
        }
    }

    public function testWhatIsNoLongerThereIsNotReported(): void
    {
        self::assertNull($this->reportable(self::VIEWER, self::NO_COMMENT));

        foreach ([[self::COMMENT], null] as $hidden) {
            CommentDeleteFakes::$hiddenByModeration = $hidden;
            self::assertNull($this->reportable(self::VIEWER, self::COMMENT), 'hidden by moderation, or not known to be shown');
        }

        CommentDeleteFakes::$hiddenByModeration = [];
        unset(CommentDeleteFakes::$activities[self::ACT]);
        self::assertNull($this->reportable(self::VIEWER, self::COMMENT), 'its post is gone');
    }

    // ── reads that do not run ────────────────────────────────────────

    public function testUnreadableBlocksAreARetryable503(): void
    {
        BlockedPairs::$unreadable = true;

        self::assertSame(self::UNAVAILABLE, $this->read(self::VIEWER));
        self::assertSame([], CommentDeleteFakes::$listReads);

        self::assertSame(self::UNAVAILABLE, $this->comment(self::VIEWER), 'and nothing is written');
        self::assertSame(self::UNAVAILABLE, $this->reply(self::VIEWER, self::COMMENT));
        // The post's author is the replier, so only the comment's is asked about.
        self::assertSame(self::UNAVAILABLE, $this->reply(self::POSTER, self::COMMENT));

        self::assertArrayHasKey('items', $this->read(0), 'signed out: nothing to read');
    }

    public function testTheyNeverReplaceARefusal(): void
    {
        BlockedPairs::$unreadable = true;

        self::assertSame('bcc_not_found', $this->read(self::VIEWER, self::UNKNOWN)['error']);
        self::assertSame('bcc_forbidden', $this->read(self::VIEWER, self::GROUP_ACT)['error'], 'outside the group');
        self::assertSame('bcc_forbidden', $this->comment(self::VIEWER, self::GROUP_ACT)['error']);
        self::assertSame('bcc_forbidden', $this->delete(self::VIEWER, self::COMMENT)['error']);

        self::assertSame('The comment you are replying to no longer exists.', $this->reply(self::VIEWER, self::NO_COMMENT)['message']);
        self::assertSame('You can only reply within the same discussion.', $this->reply(self::VIEWER, self::OTHER_COMMENT)['message']);
        self::assertSame('Invalid parent comment.', $this->service()->createComment('feed_' . self::ACT, self::VIEWER, 'hi', null, null, 'nonsense')['message']);

        $GLOBALS['__bcc_cpr']['throttle'] = false;
        self::assertSame('bcc_rate_limited', $this->comment(self::VIEWER)['error']);
        $GLOBALS['__bcc_cpr']['perm'] = false;
        self::assertSame("You can't comment on this post.", $this->comment(self::VIEWER)['message']);
        CommentDeleteFakes::$postMeta[self::POST]['peepso_disable_comments'] = '1';
        self::assertSame('Comments are turned off for this post.', $this->comment(self::VIEWER)['message']);
    }

    public function testAListThatCannotBeReadIsNotAnEmptyThread(): void
    {
        CommentDeleteFakes::$listUnreadable = true;

        self::assertSame(self::UNAVAILABLE, $this->read(self::VIEWER));
        self::assertSame(self::UNAVAILABLE, $this->read(0));
    }

    // ── helpers ──────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function read(int $viewerId, int $actId = self::ACT): array
    {
        return $this->service()->listByFeedId('feed_' . $actId, $viewerId, 'new', null, 20);
    }

    /** @return array<string, mixed> */
    private function comment(int $authorId, int $actId = self::ACT): array
    {
        return $this->service()->createComment('feed_' . $actId, $authorId, 'hello there');
    }

    /** @return array<string, mixed> */
    private function reply(int $authorId, int $toComment): array
    {
        return $this->service()->createComment('feed_' . self::ACT, $authorId, 'hello there', null, null, 'comment_' . $toComment);
    }

    /** @return array<string, mixed> */
    private function delete(int $viewerId, int $comment): array
    {
        return $this->service()->deleteComment('feed_' . self::ACT, 'comment_' . $comment, $viewerId);
    }

    private function reportable(int $viewerId, int $comment): ?int
    {
        return $this->service()->reportableAuthorId($comment, $viewerId);
    }

    /** The real service; whether the viewer may see the post at all is not what is under test. */
    private function service(): CommentService
    {
        $repo = new CommentRepository();
        foreach ([
            self::COMMENT       => [self::POST, self::ACT, self::COMMENTER],
            self::OTHER_COMMENT => [self::GROUP_POST, self::GROUP_ACT, self::COMMENTER],
            self::OWN_COMMENT   => [self::POST, self::ACT, self::VIEWER],
        ] as $act => [$post, $postAct, $author]) {
            $repo->metaByActId[$act] = (object) [
                'act_id'          => $act,
                'comment_post_id' => $act * 10,
                'parent_post_id'  => $post,
                'parent_act_id'   => $postAct,
                'author_id'       => $author,
            ];
        }

        $visibility = new class () extends FeedItemReportVisibility {
            public function __construct()
            {
            }

            public function canSee(int $viewerId, object $activity): bool
            {
                return true;
            }

            public function isLive(object $activity): bool
            {
                return true;
            }
        };

        $class   = new ReflectionClass(CommentService::class);
        $service = $class->newInstanceWithoutConstructor();
        $class->getProperty('visibility')->setValue($service, $visibility);
        $class->getProperty('commentRepo')->setValue($service, $repo);

        return $service;
    }
}
