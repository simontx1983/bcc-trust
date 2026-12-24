<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Services\CommentService;
use BCC\Trust\Core\Services\FeedItemReportVisibility;
use BCC\Trust\Core\Support\ProfileAccess;
use BCC\Trust\Tests\Stubs\CommentDeleteFakes;
use BCC\Trust\Tests\Support\SuspendedMembers;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * While a member is suspended their posts' comment threads are closed: not
 * read, and no new comments. The member and site admins are excepted, and
 * everything is back when the suspension ends.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SuspendedPostCommentsTest extends TestCase
{
    private const READER = 10;
    private const ADMIN  = 11;
    private const POSTER = 20;
    private const OWNER  = 22; // whose stream the post is on: not its author

    private const ACT        = 500;
    private const POST       = 5000;
    private const GROUP_ACT  = 501;
    private const GROUP_POST = 5001;
    private const UNKNOWN    = 999;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/comment-delete-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/comment-permission-stubs.php';
        CommentDeleteFakes::reset();
        \BCC\Core\Repositories\PostMetaRepository::reset();
        $GLOBALS['__bcc_cpr'] = ['perm' => true, 'perm_calls' => [], 'throttle_calls' => []];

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

        SuspendedMembers::$suspended = [self::POSTER];
        SuspendedMembers::$admins    = [self::ADMIN];
    }

    public function testTheThreadAnswersAsAnUnknownPost(): void
    {
        foreach ([self::READER, 0] as $viewer) {
            self::assertSame($this->read($viewer, self::UNKNOWN), $this->read($viewer));
        }
        self::assertSame([], CommentDeleteFakes::$listReads, 'and it was never read');
        self::assertSame([[self::POSTER], [self::POSTER]], SuspendedMembers::$reads, 'one suspension read per request');
    }

    public function testANewCommentAnswersAsAnUnknownPost(): void
    {
        self::assertSame($this->comment(self::READER, self::UNKNOWN), $this->comment(self::READER));
        self::assertSame([], $GLOBALS['__bcc_cpr']['throttle_calls'], 'refused before the write path');
        self::assertCount(1, SuspendedMembers::$reads);
    }

    /** A reader outside the group is not told to join it either. */
    public function testAGroupPostAnswersAsAnUnknownPostToo(): void
    {
        self::assertSame($this->read(self::READER, self::UNKNOWN), $this->read(self::READER, self::GROUP_ACT));
        self::assertSame($this->comment(self::READER, self::UNKNOWN), $this->comment(self::READER, self::GROUP_ACT));
    }

    public function testTheMemberAndAnAdminStillReadTheThread(): void
    {
        foreach ([self::POSTER, self::ADMIN] as $viewer) {
            self::assertArrayHasKey('items', $this->read($viewer));
        }
        self::assertSame([self::POST, self::POST], CommentDeleteFakes::$listReads);
    }

    public function testAnAdminMayStillComment(): void
    {
        self::assertSame('bcc_rate_limited', $this->comment(self::ADMIN)['error'], 'past the check, stopped by the denying throttle double');
    }

    /** The exception is the asked viewer's own, not the request user's. */
    public function testTheRequestUsersAdminRightsDoNotCount(): void
    {
        CommentDeleteFakes::$isAdmin = true;

        self::assertSame($this->read(self::READER, self::UNKNOWN), $this->read(self::READER));
    }

    public function testEverythingIsBackWhenTheSuspensionEnds(): void
    {
        $this->read(self::READER);
        SuspendedMembers::$suspended = [];

        self::assertArrayHasKey('items', $this->read(self::READER));
        self::assertSame('bcc_rate_limited', $this->comment(self::READER)['error']);
    }

    /** As in the feeds: a suspension that cannot be read withholds nothing. */
    public function testAnUnreadableSuspensionLeavesTheThreadOpen(): void
    {
        SuspendedMembers::$unreadable = true;

        self::assertArrayHasKey('items', $this->read(self::READER));
        self::assertSame('bcc_rate_limited', $this->comment(self::READER)['error']);
    }

    /** Deleting one's own comment asks nothing about the post it is under. */
    public function testOnesOwnCommentCanStillBeDeleted(): void
    {
        $repo = new CommentRepository();
        $repo->metaByActId[700] = (object) [
            'act_id'          => 700,
            'comment_post_id' => 7000,
            'parent_post_id'  => self::POST,
            'parent_act_id'   => self::ACT,
            'author_id'       => self::READER,
        ];

        self::assertSame(
            ['ok' => true, 'comment_id' => 'comment_700'],
            $this->service($repo)->deleteComment('feed_' . self::ACT, 'comment_700', self::READER)
        );
        self::assertSame([7000], CommentDeleteFakes::$writerCalls);
    }

    public function testTheHelperAsksOnceForAListAndNotAboutTheViewer(): void
    {
        self::assertSame([self::POSTER], ProfileAccess::suspendedAuthorsHiddenFrom([self::READER, self::POSTER, 21, 0], self::READER));
        self::assertSame([[self::POSTER, 21]], SuspendedMembers::$reads);

        self::assertSame([], ProfileAccess::suspendedAuthorsHiddenFrom([self::POSTER, 0], self::POSTER));
        self::assertCount(1, SuspendedMembers::$reads, 'nobody else to ask about');
    }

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

    private function service(?CommentRepository $repo = null): CommentService
    {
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
        $class->getProperty('commentRepo')->setValue($service, $repo ?? new CommentRepository());

        return $service;
    }
}
