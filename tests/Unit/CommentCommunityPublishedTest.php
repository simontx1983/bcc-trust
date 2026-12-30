<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Repositories\HiddenActivityRepository;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Services\CommentService;
use BCC\Trust\Core\Services\FeedItemReportVisibility;
use BCC\Trust\Core\Services\GroupContextResolver;
use BCC\Trust\Core\Services\GroupsService;
use BCC\Trust\Tests\Stubs\CommentDeleteFakes;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The comments of a post follow its community: while the community is not
 * published, nobody reads the thread or writes in it, and the answer is the
 * unknown post's. Published again, each member has what they had.
 *
 * REAL here: CommentService, GroupsService, GroupContextResolver and the
 * post's own rule (FeedItemReportVisibility::canSee()). Doubled: the group
 * post and its kind (halls-gate-stubs), the memberships and the comment rows
 * (comment-delete-stubs).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CommentCommunityPublishedTest extends TestCase
{
    private const GROUP = 4231;
    private const ACT   = 301;
    private const POST  = 3001;

    private const MEMBER     = 10; // the post's author is a member as well
    private const AUTHOR     = 9;
    private const READONLY   = 12;
    private const BANNED     = 13;
    private const NOT_MEMBER = 14;
    private const SIGNED_OUT = 0;

    private const EVERYONE = [self::AUTHOR, self::MEMBER, self::READONLY, self::BANNED, self::NOT_MEMBER, self::SIGNED_OUT];

    private const UNKNOWN_POST = ['error' => 'bcc_not_found', 'message' => 'Post not found.'];

    private const PRIVACY = ['open' => '0', 'closed' => '1', 'secret' => '2'];

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/halls-gate-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/comment-delete-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/comment-permission-stubs.php';
        CommentDeleteFakes::reset();
        \BCC\Core\Repositories\PostMetaRepository::reset();
        $GLOBALS['__bcc_cpr'] = ['perm' => true, 'perm_calls' => [], 'throttle_calls' => []];

        CommentDeleteFakes::$activities[self::ACT] = (object) [
            'act_id'          => self::ACT,
            'act_external_id' => self::POST,
            'act_owner_id'    => self::AUTHOR,
            'act_user_id'     => self::AUTHOR,
            'act_module_id'   => 1,
            'act_status'      => 'publish',
        ];
        CommentDeleteFakes::$postMeta[self::POST] = [
            'peepso_group_id'      => (string) self::GROUP,
            '_bcc_post_visibility' => 'members_only',
        ];
        foreach ([self::AUTHOR => 'member_owner', self::MEMBER => 'member', self::READONLY => 'member_readonly', self::BANNED => 'banned'] as $user => $status) {
            CommentDeleteFakes::$memberships[$user][self::GROUP] = $status;
        }
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string}> status, privacy, kind */
    public static function notPublished(): iterable
    {
        // `unpublish` is the status PeepSo's bulk action writes, `private` an archived Hall's.
        foreach (['unpublish', 'trash', 'private', 'draft'] as $status) {
            foreach (array_keys(self::PRIVACY) as $privacy) {
                yield "{$status}, {$privacy} community" => [$status, $privacy, ''];
            }
            yield "{$status}, Hall" => [$status, 'open', 'hall'];
        }
    }

    #[DataProvider('notPublished')]
    public function testNobodyReadsTheThreadUntilTheCommunityIsPublishedAgain(string $status, string $privacy, string $kind): void
    {
        $this->community($status, $privacy, $kind);
        foreach (self::EVERYONE as $viewer) {
            self::assertSame(self::UNKNOWN_POST, $this->read($viewer), "viewer {$viewer}");
        }
        self::assertSame([], CommentDeleteFakes::$listReads, 'the thread is not even read');

        $this->community('publish', $privacy, $kind);
        foreach ([self::AUTHOR, self::MEMBER, self::READONLY] as $viewer) {
            self::assertArrayHasKey('items', $this->read($viewer), "viewer {$viewer}, published again");
        }
        foreach ([self::BANNED, self::NOT_MEMBER, self::SIGNED_OUT] as $viewer) {
            self::assertSame(self::UNKNOWN_POST, $this->read($viewer), "viewer {$viewer}, a members-only post");
        }
    }

    #[DataProvider('notPublished')]
    public function testNobodyCommentsUntilTheCommunityIsPublishedAgain(string $status, string $privacy, string $kind): void
    {
        $this->community($status, $privacy, $kind);
        foreach ([self::AUTHOR, self::MEMBER, self::READONLY, self::BANNED, self::NOT_MEMBER] as $viewer) {
            self::assertSame(self::UNKNOWN_POST, $this->write($viewer), "viewer {$viewer}");
        }
        self::assertSame([], $GLOBALS['__bcc_cpr']['throttle_calls'], 'refused before anything is spent');

        $this->community('publish', $privacy, $kind);
        foreach ([self::AUTHOR, self::MEMBER] as $viewer) {
            self::assertSame('bcc_rate_limited', $this->write($viewer)['error'], "viewer {$viewer}: past the gate, stopped by the denying throttle double");
        }
        self::assertSame(
            ['error' => 'bcc_forbidden', 'message' => 'You do not have permission to comment here.'],
            $this->write(self::READONLY),
            'a read-only member reads, but does not write'
        );
    }

    /**
     * A post shared with everyone while its community was closed is no
     * exception: its thread is unknown too. Published again, the thread is
     * the members' as before, and an outsider is told so (they see the post).
     */
    #[DataProvider('notPublished')]
    public function testAPostSharedWithEveryoneHasNoThreadUntilTheCommunityIsPublishedAgain(string $status, string $privacy, string $kind): void
    {
        if (!class_exists(\BCC\Core\Feed\GroupSyndicationGate::class, false)) {
            require_once CoreSibling::require('src/Feed/GroupSyndicationGate.php');
        }
        CommentDeleteFakes::$postMeta[self::POST] = [
            'peepso_group_id'                 => (string) self::GROUP,
            '_bcc_post_visibility'            => 'public_all',
            '_bcc_post_group_privacy_at_post' => '1',
        ];

        $this->community($status, $privacy, $kind);
        foreach (self::EVERYONE as $viewer) {
            self::assertSame(self::UNKNOWN_POST, $this->read($viewer), "viewer {$viewer}");
            if ($viewer !== self::SIGNED_OUT) {
                self::assertSame(self::UNKNOWN_POST, $this->write($viewer), "viewer {$viewer} writes");
            }
        }

        $this->community('publish', $privacy, $kind);
        self::assertArrayHasKey('items', $this->read(self::MEMBER));
        self::assertSame('bcc_forbidden', $this->read(self::NOT_MEMBER)['error']);
    }

    /** Every status in which a member reads, and the ones in which they write, in a published community. */
    public function testWhatEachMembershipAllowsIsUnchanged(): void
    {
        $this->community('publish', 'closed');
        foreach ([
            'member'            => [true, true],
            'member_owner'      => [true, true],
            'member_manager'    => [true, true],
            'member_moderator'  => [true, true],
            'member_readonly'   => [true, false],
            'pending_user'      => [false, false],
            'pending_admin'     => [false, false],
            'banned'            => [false, false],
            'block_invites'     => [false, false],
        ] as $status => [$reads, $writes]) {
            CommentDeleteFakes::$memberships[self::MEMBER][self::GROUP] = $status;

            self::assertSame($reads, isset($this->read(self::MEMBER)['items']), "{$status} reads");
            self::assertSame($writes, $this->write(self::MEMBER)['error'] === 'bcc_rate_limited', "{$status} writes");
        }
    }

    /** One's own comment can always be taken back; someone else's is as unknown as the post. */
    #[DataProvider('notPublished')]
    public function testAMemberStillDeletesTheirOwnComment(string $status, string $privacy, string $kind): void
    {
        $this->community($status, $privacy, $kind);
        $repo = new CommentRepository();
        foreach ([901 => self::MEMBER, 902 => self::AUTHOR] as $actId => $author) {
            $repo->metaByActId[$actId] = (object) [
                'act_id' => $actId, 'author_id' => $author, 'parent_post_id' => self::POST,
                'parent_act_id' => self::ACT, 'comment_post_id' => $actId * 10,
            ];
        }
        $service = $this->service($repo);

        self::assertSame(['ok' => true, 'comment_id' => 'comment_901'], $service->deleteComment('feed_' . self::ACT, 'comment_901', self::MEMBER));
        self::assertSame([9010], CommentDeleteFakes::$writerCalls);
        self::assertSame(
            ['error' => 'bcc_not_found', 'message' => 'Comment not found.'],
            $service->deleteComment('feed_' . self::ACT, 'comment_902', self::MEMBER)
        );
        self::assertSame([9010], CommentDeleteFakes::$writerCalls, 'nothing else was deleted');
    }

    /** One membership read per request and community, however long the thread is. */
    public function testTheCommunityIsAskedOncePerList(): void
    {
        $this->community('publish', 'closed');
        $this->read(self::MEMBER);
        self::assertSame([[self::MEMBER, self::GROUP]], CommentDeleteFakes::$membershipReads);

        CommentDeleteFakes::$membershipReads = [];
        $this->write(self::MEMBER);
        self::assertSame([[self::MEMBER, self::GROUP]], CommentDeleteFakes::$membershipReads);

        CommentDeleteFakes::$membershipReads = [];
        $this->read(self::SIGNED_OUT);
        self::assertSame([], CommentDeleteFakes::$membershipReads, 'a signed-out viewer has no membership to read');
    }

    private function community(string $status, string $privacy, string $kind = ''): void
    {
        $GLOBALS['__bcc_halls_gate_fixture'][self::GROUP] = [
            'post_status' => $status,
            'meta'        => ['peepso_group_privacy' => self::PRIVACY[$privacy], '_bcc_group_kind' => $kind],
        ];
        CommentDeleteFakes::$publishedGroups = $status === 'publish' ? [self::GROUP] : [];
    }

    /** @return array<string, mixed> */
    private function read(int $viewer): array
    {
        return $this->service()->listByFeedId('feed_' . self::ACT, $viewer, 'oldest', null, 20);
    }

    /** @return array<string, mixed> */
    private function write(int $viewer): array
    {
        return $this->service()->createComment('feed_' . self::ACT, $viewer, 'hello');
    }

    /** A new request: the resolver and the memberships remember within one. */
    private function service(?CommentRepository $repo = null): CommentService
    {
        $groups = new GroupsService(new ReputationRepository(), new GroupContextResolver());
        CommentDeleteFakes::$groupsService = $groups;

        $hidden     = (new ReflectionClass(HiddenActivityRepository::class))->newInstanceWithoutConstructor();
        $visibility = new class ($groups, $hidden) extends FeedItemReportVisibility {
            public function isLive(object $activity): bool
            {
                return true; // the post itself is published throughout
            }
        };

        $class   = new ReflectionClass(CommentService::class);
        $service = $class->newInstanceWithoutConstructor();
        $class->getProperty('visibility')->setValue($service, $visibility);
        $class->getProperty('commentRepo')->setValue($service, $repo ?? new CommentRepository());

        return $service;
    }
}
