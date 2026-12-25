<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Services\AuthorBadgeResolver;
use BCC\Trust\Core\Services\CommentService;
use BCC\Trust\Core\Services\CommentStoredException;
use BCC\Trust\Core\Services\FeedItemReportVisibility;
use BCC\Trust\Tests\Stubs\CommentDeleteFakes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * A comment's picture is stored as JSON in post meta, and saving post meta
 * removes one level of backslashes. What is stored must read back as the
 * address that was sent.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CommentMediaStorageTest extends TestCase
{
    private const PARENT_ACT   = 400;
    private const PARENT_POST  = 4000;
    private const COMMENT_POST = 4001;

    protected function setUp(): void
    {
        $stubs = dirname(__DIR__) . '/Stubs/';
        require_once $stubs . 'comment-delete-stubs.php';
        require_once $stubs . 'comment-permission-stubs.php';
        require_once $stubs . 'comment-media-store-stubs.php';
        $core = getenv('BCC_CORE_SRC') ?: dirname(__DIR__, 3) . '/bcc-core/src';
        require_once rtrim((string) $core, '/\\') . '/Security/GiphyUrl.php';

        CommentDeleteFakes::reset();
        CommentDeleteFakes::$newCommentPostId = self::COMMENT_POST;
        \BCC\Core\Repositories\PostMetaRepository::reset();
        $GLOBALS['__bcc_cpr']       = ['perm' => true, 'throttle' => true, 'perm_calls' => [], 'throttle_calls' => []];
        $GLOBALS['__bcc_post_meta'] = [];

        CommentDeleteFakes::$activities[self::PARENT_ACT] = (object) [
            'act_id'          => self::PARENT_ACT,
            'act_external_id' => self::PARENT_POST,
            'act_owner_id'    => 22, // whose stream it is on: not its author
            'act_user_id'     => 20,
            'act_module_id'   => 1,
            'act_status'      => 'publish',
        ];
    }

    /** @return iterable<string, array{string}> */
    public static function addresses(): iterable
    {
        yield 'an ordinary address' => ['https://media0.giphy.com/media/abc123/giphy.gif?cid=1&ep=v1'];
        yield 'a double quote'      => ['https://media0.giphy.com/media/a"b/giphy.gif'];
        yield 'a backslash'         => ['https://media0.giphy.com/media/a\\b/giphy.gif'];
    }

    #[DataProvider('addresses')]
    public function testTheStoredPictureReadsBackAsItWasSent(string $url): void
    {
        try {
            $result = self::service()->createComment('feed_' . self::PARENT_ACT, 10, 'look', null, $url);
            self::fail('stopped before the save: ' . json_encode($result));
        } catch (CommentStoredException) {
        }

        $stored = $GLOBALS['__bcc_post_meta'][self::COMMENT_POST][CommentRepository::MEDIA_META_KEY] ?? null;
        self::assertIsString($stored);
        self::assertSame(['kind' => 'gif', 'url' => $url], json_decode($stored, true));
    }

    private static function service(): CommentService
    {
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
        $class->getProperty('commentRepo')->setValue($service, new CommentRepository());
        $class->getProperty('authorBadgeResolver')->setValue($service, new AuthorBadgeResolver());

        return $service;
    }
}
