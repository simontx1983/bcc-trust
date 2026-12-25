<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Services\AuthorBadgeResolver;
use BCC\Trust\Core\Services\CommentService;
use BCC\Trust\Core\Services\CommentStoredException;
use BCC\Trust\Core\Services\FeedItemReportVisibility;
use BCC\Trust\Tests\Stubs\CommentDeleteFakes;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * A reply is stored on the post of the comment it answers.
 *
 * CommentRepository::replyCountsByParentActIds() counts replies among one
 * post's comments and relies on it.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ReplyStorageTest extends TestCase
{
    private const ACT        = 400;
    private const POST       = 4000;
    private const OTHER_POST = 4100;
    private const REPLY_POST = 4001;

    private const COMMENT           = 410; // on POST
    private const COMMENT_ELSEWHERE = 411; // on OTHER_POST

    protected function setUp(): void
    {
        $stubs = dirname(__DIR__) . '/Stubs/';
        require_once $stubs . 'comment-delete-stubs.php';
        require_once $stubs . 'comment-permission-stubs.php';
        require_once $stubs . 'comment-media-store-stubs.php';

        CommentDeleteFakes::reset();
        CommentDeleteFakes::$newCommentPostId = self::REPLY_POST;
        \BCC\Core\Repositories\PostMetaRepository::reset();
        $GLOBALS['__bcc_cpr']       = ['perm' => true, 'throttle' => true, 'perm_calls' => [], 'throttle_calls' => []];
        $GLOBALS['__bcc_post_meta'] = [];

        CommentDeleteFakes::$activities[self::ACT] = (object) [
            'act_id'          => self::ACT,
            'act_external_id' => self::POST,
            'act_owner_id'    => 22,
            'act_user_id'     => 20,
            'act_module_id'   => 1,
            'act_status'      => 'publish',
        ];
    }

    public function testAReplyIsStoredOnThePostOfTheCommentItAnswers(): void
    {
        try {
            $result = $this->replyTo(self::COMMENT);
            self::fail('stopped before the save: ' . json_encode($result));
        } catch (CommentStoredException) {
        }

        self::assertSame([self::POST], CommentDeleteFakes::$commentedOn);
        self::assertSame(self::COMMENT, $GLOBALS['__bcc_post_meta'][self::REPLY_POST][CommentRepository::PARENT_META_KEY] ?? null);
    }

    public function testAReplyToACommentOnAnotherPostIsNotStored(): void
    {
        self::assertSame('You can only reply within the same discussion.', $this->replyTo(self::COMMENT_ELSEWHERE)['message'] ?? null);
        self::assertSame([], CommentDeleteFakes::$commentedOn);
        self::assertSame([], $GLOBALS['__bcc_post_meta']);
    }

    /** @return array<string, mixed> */
    private function replyTo(int $commentActId): array
    {
        $repo = new CommentRepository();
        foreach ([self::COMMENT => self::POST, self::COMMENT_ELSEWHERE => self::OTHER_POST] as $act => $post) {
            $repo->metaByActId[$act] = (object) ['act_id' => $act, 'comment_post_id' => $act * 10, 'parent_post_id' => $post, 'parent_act_id' => self::ACT, 'author_id' => 21];
        }

        $visibility = new class () extends FeedItemReportVisibility {
            public function __construct()
            {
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
        $class->getProperty('authorBadgeResolver')->setValue($service, new AuthorBadgeResolver());

        return $service->createComment('feed_' . self::ACT, 10, 'an answer', null, null, 'comment_' . $commentActId);
    }
}
