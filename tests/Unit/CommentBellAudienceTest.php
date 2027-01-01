<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Repositories\PushSubscriptionRepository;
use BCC\Trust\Core\Services\NotificationDispatcher;
use BCC\Trust\Core\Services\PageOwnerResolver;
use BCC\Trust\Core\Services\PushDispatcher;
use BCC\Trust\Core\Support\NotificationType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A comment or reply bell is only sent for a post its receiver can open.
 *
 * Drives onCommentReceived() from the event to the bell and the push, with
 * the permalink's gate as a closure that records who it was asked about. What
 * that gate refuses is FeedPostVisibilityWiringTest's subject; that production
 * passes it is pinned in MentionAudienceTest.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CommentBellAudienceTest extends TestCase
{
    private const COMMENTER = 7;
    private const OWNER     = 11;   // wrote the post
    private const EARLIER   = 12;   // wrote the comment being replied to
    private const POST      = 500;
    private const ACT       = 900;
    private const COMMENT   = 501;

    /** @var list<array{0: int, 1: int}> */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/mention-audience-stubs.php';
        require_once __DIR__ . '/../Stubs/comment-bell-stubs.php';

        $GLOBALS['__bcc_mna'] = ['meta' => [], 'bells' => [], 'pushes' => [], 'logs' => []];
        $GLOBALS['__bcc_cbl'] = [
            'post_author' => self::OWNER,
            'act_status'  => 'publish',
            'reply_to'    => self::EARLIER,
            'hidden'      => false,
        ];
        foreach ([self::COMMENTER, self::OWNER, self::EARLIER] as $id) {
            $GLOBALS['__bcc_mna']['meta'][$id] = [
                'bcc_handle'                                 => 'member' . $id,
                'bcc_notif_pref_push_master'                 => '1',
                'bcc_notif_pref_push_event_comment_received' => '1',
            ];
        }
        $this->asked = [];
    }

    /**
     * @param list<int> $refused the gate says no
     * @param list<int> $broken  the gate cannot say
     */
    private function comment(array $refused = [], array $broken = []): void
    {
        $gate = function (int $actId, int $viewerId) use ($refused, $broken): bool {
            $this->asked[] = [$actId, $viewerId];
            if (in_array($viewerId, $broken, true)) {
                throw new \RuntimeException('read did not run');
            }
            return !in_array($viewerId, $refused, true);
        };
        $bare = static fn(string $class): object => (new \ReflectionClass($class))->newInstanceWithoutConstructor();

        (new NotificationDispatcher(
            $bare(PageOwnerResolver::class),
            new PushDispatcher($bare(PushSubscriptionRepository::class)),
            $bare(CommentRepository::class),
            \Closure::fromCallable($gate)
        ))->onCommentReceived(self::COMMENTER, self::ACT, self::COMMENT);
    }

    /** @return array<int, string> receiver => message */
    private static function bells(): array
    {
        return array_column($GLOBALS['__bcc_mna']['bells'], 'message', 'to');
    }

    /** @return list<int> receivers a push was queued for */
    private static function pushed(): array
    {
        return array_values(array_filter(
            [self::OWNER, self::EARLIER],
            static fn(int $id): bool => in_array('bcc_push_q_' . $id . '_comment_received', $GLOBALS['__bcc_mna']['pushes'], true)
        ));
    }

    public function testBothReceiversWhoCanOpenThePostAreTold(): void
    {
        $this->comment();

        self::assertSame([
            self::EARLIER => '@member7 replied to your comment.',
            self::OWNER   => '@member7 commented on your post.',
        ], self::bells());
        self::assertSame([self::OWNER, self::EARLIER], self::pushed());
        self::assertSame(
            [[self::ACT, self::EARLIER], [self::ACT, self::OWNER]],
            $this->asked,
            'each receiver, once, for the post the bell links to'
        );
        foreach ($GLOBALS['__bcc_mna']['bells'] as $bell) {
            self::assertSame(NotificationType::COMMENT_RECEIVED, $bell['type']);
            self::assertSame(self::ACT, $bell['act_id']);
            self::assertSame(self::POST, $bell['external_id']);
        }
    }

    /** @return iterable<string, array{0: list<int>, 1: list<int>}> refused, still told */
    public static function whoCannotOpenIt(): iterable
    {
        yield 'the earlier commenter'                => [[self::EARLIER], [self::OWNER]];
        yield 'the author, who left the community'   => [[self::OWNER], [self::EARLIER]];
        yield 'neither'                              => [[self::EARLIER, self::OWNER], []];
    }

    /**
     * @param list<int> $refused
     * @param list<int> $told
     */
    #[DataProvider('whoCannotOpenIt')]
    public function testAReceiverWhoCannotOpenThePostHearsNothing(array $refused, array $told): void
    {
        $this->comment($refused);

        self::assertSame($told, array_keys(self::bells()));
        self::assertSame($told, self::pushed(), 'no push either');
        self::assertSame([], $GLOBALS['__bcc_mna']['logs'], 'a refusal is not an error');
    }

    /**
     * @param list<int> $broken
     * @param list<int> $told
     */
    #[DataProvider('whoCannotOpenIt')]
    public function testWhenTheGateCannotSayThereIsNoBell(array $broken, array $told): void
    {
        $this->comment([], $broken);

        self::assertSame($told, array_keys(self::bells()));
        self::assertSame($told, self::pushed());
        self::assertCount(count($broken), $GLOBALS['__bcc_mna']['logs'], 'each failed read is logged');
        self::assertStringContainsString('comment audience check failed', $GLOBALS['__bcc_mna']['logs'][0]);
    }

    public function testATopLevelCommentAsksAboutThePostsAuthorOnly(): void
    {
        $GLOBALS['__bcc_cbl']['reply_to'] = 0;

        $this->comment([self::OWNER]);

        self::assertSame([], self::bells());
        self::assertSame([[self::ACT, self::OWNER]], $this->asked);
    }

    /** A refusal does not use up the five-minute bell window. */
    public function testABellRefusedNowIsNotMissingWhenThePostOpensAgain(): void
    {
        $this->comment([self::EARLIER, self::OWNER]);
        $this->comment();

        self::assertSame([self::EARLIER, self::OWNER], array_keys(self::bells()));
    }

    /** The same two bells under a post on a profile; what they open is that profile. */
    public function testUnderAPostOnAProfileThePushOpensTheProfile(): void
    {
        $GLOBALS['__bcc_cbl']['module'] = '209';
        $GLOBALS['__bcc_mna']['meta'][30]['bcc_handle'] = 'mara';

        $this->comment();

        self::assertSame([self::EARLIER, self::OWNER], array_keys(self::bells()));
        self::assertSame([self::OWNER, self::EARLIER], self::pushed());
        self::assertSame(
            ['/u/mara?tab=activity&profile_post=900'],
            array_values(array_unique(array_column(array_column(array_column($GLOBALS['__bcc_mna']['transients'], 'value'), 'first_payload'), 'link')))
        );
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function postsThatAreGone(): iterable
    {
        yield 'deleted by its author' => [['act_status' => 'trash']];
        yield 'hidden by moderation'  => [['hidden' => true]];
    }

    /** @param array<string, mixed> $post */
    #[DataProvider('postsThatAreGone')]
    public function testAPostThatIsGoneRingsNobodyAndAsksNothing(array $post): void
    {
        $GLOBALS['__bcc_cbl'] = array_replace($GLOBALS['__bcc_cbl'], $post);

        $this->comment();

        self::assertSame([], self::bells());
        self::assertSame([], $this->asked);
    }
}
