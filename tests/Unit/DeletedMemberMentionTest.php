<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Repositories\UserMiniRepository;
use BCC\Trust\Core\Services\CommentService;
use BCC\Trust\Core\Services\Feed\FeedHydrationPipeline;
use BCC\Trust\Core\Services\FeedItemReportVisibility;
use BCC\Trust\Core\Services\Mentions\MentionOverlayService;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Tests\Stubs\CommentDeleteFakes;
use BCC\Trust\Tests\Stubs\MentionWorld;
use BCC\Trust\Tests\Stubs\MentionWpdb;
use BCC\Trust\Tests\Support\CoreSibling;
use BCC\Trust\Tests\Support\SuspendedMembers;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * A mention of a member whose account is gone reads "Deleted member" in
 * posts and comments (contract §3.3.12): plain words, no overlay entry. Only
 * a read that ran and did not find the account says so; every other member's
 * mention stays what it was.
 */
#[CoversClass(MentionOverlayService::class)]
#[CoversClass(UserMiniRepository::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class DeletedMemberMentionTest extends TestCase
{
    private const GONE  = 404;
    private const ALICE = 7;

    private MentionWpdb $wpdb;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/mention-overlay-stubs.php';
        $this->wpdb = MentionWorld::reset();
        MentionWorld::account(self::ALICE, 'alice', 'Alice Smith');
        UserMetaRepository::$memoize = true;
    }

    private static function token(int $id, string $name = 'Some Name'): string
    {
        return "@peepso_user_{$id}({$name})";
    }

    /** The code as it is sent: the handle in place of the stored name. */
    private static function sent(int $id, string $handle): string
    {
        return "@peepso_user_{$id}({$handle})";
    }

    /** What the website cuts out with String.prototype.substring(). */
    private static function cut(string $text, array $range): string
    {
        $utf16 = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');

        return mb_convert_encoding(substr($utf16, $range[0] * 2, ($range[1] - $range[0]) * 2), 'UTF-8', 'UTF-16LE');
    }

    // ── the words ──────────────────────────────────────────────────────

    public function testAMentionOfADeletedAccountBecomesPlainWords(): void
    {
        self::assertSame(
            ['text' => 'Thanks Deleted member!', 'mentions' => []],
            (new MentionOverlayService())->forText('Thanks ' . self::token(self::GONE) . '!')
        );
    }

    public function testTheRangesOfTheOtherMentionsFitTheTextThatIsSent(): void
    {
        $stored = self::token(self::ALICE, 'Alice');
        $alice  = self::sent(self::ALICE, 'alice');
        $shown  = (new MentionOverlayService())->forText(
            "🚀 é {$stored}, " . self::token(self::GONE) . " 🎉 {$stored} " . self::token(self::GONE)
        );

        self::assertSame("🚀 é {$alice}, Deleted member 🎉 {$alice} Deleted member", $shown['text']);
        self::assertCount(2, $shown['mentions']);
        self::assertNotSame($shown['mentions'][0]['range'], $shown['mentions'][1]['range']);
        foreach ($shown['mentions'] as $mention) {
            self::assertSame($alice, self::cut($shown['text'], $mention['range']));
        }
    }

    /** One wording, whether the stored text was changed or not. */
    public function testTheWordsAreTheOnesBccCoreStores(): void
    {
        self::assertStringContainsString(
            "DELETED_MEMBER = '" . MentionOverlayService::DELETED_MEMBER . "';",
            (string) file_get_contents(CoreSibling::require('src/PeepSo/PeepSoMemberEraser.php'))
        );
    }

    // ── nobody else ────────────────────────────────────────────────────

    /** @return array<string, array{array<string, string>, string}> */
    public static function livingMembers(): array
    {
        return [
            'nothing special'    => [[], 'Bob Jones'],
            'hidden from search' => [['peepso_is_hide_profile_from_user_listing' => '1'], 'Bob Jones'],
            'real name hidden'   => [['bcc_privacy_real_name_hidden' => '1'], '@bob'],
        ];
    }

    /** @param array<string, string> $meta */
    #[DataProvider('livingMembers')]
    public function testAMemberWithAnAccountKeepsTheMention(array $meta, string $name): void
    {
        MentionWorld::account(8, 'bob', 'Bob Jones', $meta);
        $text = 'Hi ' . self::sent(8, 'bob');

        self::assertSame(
            [
                'text'     => $text,
                'mentions' => [[
                    'user_id'      => 8,
                    'handle'       => 'bob',
                    'display_name' => $name,
                    'avatar_url'   => 'https://cms.test/a8',
                    'range'        => [3, strlen($text)],
                ]],
            ],
            (new MentionOverlayService())->forText('Hi ' . self::token(8))
        );
    }

    /** @return array<string, array{string}> */
    public static function failedReads(): array
    {
        return ['the query fails' => ['error'], 'the query never runs and old rows stay' => ['bail']];
    }

    #[DataProvider('failedReads')]
    public function testAFailedReadNeverSaysDeleted(string $failure): void
    {
        MentionWorld::$primeFails   = true;
        $this->wpdb->existenceRead = $failure;
        $this->wpdb->last_result   = [(object) ['ID' => (string) self::GONE]];
        $text = self::token(self::ALICE) . ' and ' . self::token(self::GONE);

        self::assertSame(
            ['text' => self::sent(self::ALICE, 'member-7') . ' and ' . self::sent(self::GONE, 'member-404'), 'mentions' => []],
            (new MentionOverlayService())->forText($text)
        );
        self::assertCount(1, $this->wpdb->existenceReads);
        self::assertSame([], MentionWorld::$perPersonReads);
    }

    public function testAnAccountTheCacheMissedIsStillAMember(): void
    {
        MentionWorld::$primeFails = true;

        $shown = (new MentionOverlayService())->forText(self::token(self::ALICE) . self::token(self::GONE));

        self::assertSame(self::sent(self::ALICE, 'alice') . 'Deleted member', $shown['text']);
        self::assertSame([self::ALICE], array_column($shown['mentions'], 'user_id'));
    }

    /** "Hide my real name" cannot be read: every mention on the page shows the handle. */
    public function testAFailedPrivacyReadShowsNoRealName(): void
    {
        MentionWorld::account(8, 'bob', 'Bob Jones', ['bcc_privacy_real_name_hidden' => '1']);
        $names = static fn (): array => array_map(
            static fn (array $shown): array => array_column($shown['mentions'], 'display_name'),
            (new MentionOverlayService())->forTexts([self::token(self::ALICE) . self::token(8), self::token(self::ALICE)])
        );

        UserMetaRepository::$unreadable = [self::ALICE => true, 8 => true];
        self::assertSame([['@alice', '@bob'], ['@alice']], $names());

        // Only the page's read failed: a member's own read then decides, and
        // the one it cannot read stays hidden.
        UserMetaRepository::$unreadable = [8 => true];
        self::assertSame([['Alice Smith', '@bob'], ['Alice Smith']], $names());

        UserMetaRepository::$unreadable = [];
        self::assertSame([['Alice Smith', '@bob'], ['Alice Smith']], $names());
    }

    // ── what it costs ──────────────────────────────────────────────────

    public function testAPageOfTextsIsOneLookupHoweverOftenAPersonIsNamed(): void
    {
        MentionWorld::account(8, 'bob', 'Bob Jones');
        $texts = array_fill(0, 50, self::token(self::ALICE) . self::token(8) . self::token(self::GONE) . self::token(405) . self::token(self::GONE));

        $shown = (new MentionOverlayService())->forTexts($texts);

        self::assertCount(50, $shown);
        self::assertSame(self::sent(self::ALICE, 'alice') . self::sent(8, 'bob') . str_repeat('Deleted member', 3), $shown[49]['text']);
        self::assertSame([[self::ALICE, 8, self::GONE, 405]], MentionWorld::$primes);
        self::assertSame(['SELECT ID FROM wp_users WHERE ID IN (404,405) LIMIT 2'], $this->wpdb->existenceReads);
        self::assertSame([], MentionWorld::$perPersonReads);
        self::assertSame([[self::ALICE, 8]], MentionWorld::$avatarReads);
        self::assertSame([[self::ALICE, 8]], array_column(UserMetaRepository::$reads, 'users'));
    }

    public function testANormalPageAsksNothingExtra(): void
    {
        $service = new MentionOverlayService();

        self::assertSame(['a' => ['text' => 'No mention, a@b.test', 'mentions' => []]], $service->forTexts(['a' => 'No mention, a@b.test']));
        self::assertSame([], $service->forTexts([]));
        self::assertSame([], MentionWorld::$primes);

        self::assertCount(1, $service->forText(self::token(self::ALICE))['mentions']);
        self::assertSame([], $this->wpdb->existenceReads);
    }

    public function testMoreIdsThanTheLimitAreRefusedNotCut(): void
    {
        $repository = new UserMiniRepository();
        self::assertSame([], $repository->existingIdsStrict(range(1001, 1000 + UserMiniRepository::EXISTING_IDS_MAX)));
        self::assertSame([], $repository->existingIdsStrict([0, -4]));
        self::assertCount(1, $this->wpdb->existenceReads);

        $this->expectException(RepositoryReadFailure::class);
        $repository->existingIdsStrict(range(1001, 1001 + UserMiniRepository::EXISTING_IDS_MAX));
    }

    // ── where readers see it ───────────────────────────────────────────

    public function testPostsOfAFeedPage(): void
    {
        $gone  = 'By ' . self::token(self::GONE);
        $alice = 'By ' . self::token(self::ALICE);
        $items = [
            ['post_kind' => 'status', 'body' => ['text' => $gone]],
            ['post_kind' => 'photo', 'body' => ['caption' => $gone, 'url' => 'p']],
            ['post_kind' => 'gif', 'body' => ['caption' => $gone]],
            ['post_kind' => 'photo', 'body' => ['caption' => null]],
            ['post_kind' => 'status', 'body' => ['text' => $alice]],
            ['post_kind' => 'blog_excerpt', 'body' => ['text' => $gone]],
        ];

        $class    = new ReflectionClass(FeedHydrationPipeline::class);
        $pipeline = $class->newInstanceWithoutConstructor();
        $class->getProperty('mentionOverlay')->setValue($pipeline, new MentionOverlayService());
        $out = $class->getMethod('applyMentionOverlay')->invoke($pipeline, $items);

        self::assertSame(['text' => 'By Deleted member', 'mentions' => []], $out[0]['body']);
        self::assertSame(['caption' => 'By Deleted member', 'url' => 'p', 'mentions' => []], $out[1]['body']);
        self::assertSame(['caption' => 'By Deleted member', 'mentions' => []], $out[2]['body']);
        self::assertSame(['caption' => null, 'mentions' => []], $out[3]['body']);
        $alice = 'By ' . self::sent(self::ALICE, 'alice');
        self::assertSame($alice, $out[4]['body']['text']);
        self::assertSame([[3, strlen($alice)]], array_column($out[4]['body']['mentions'], 'range'));
        self::assertSame($items[5], $out[5], 'articles are not part of this');
        self::assertCount(1, MentionWorld::$primes, 'one lookup for the page');
    }

    public function testCommentsOfAThread(): void
    {
        $gone    = 'I agree with ' . self::token(self::GONE);
        $service = $this->commentService([
            self::comment(51, $gone),
            self::comment(52, self::token(self::ALICE)),
            self::comment(53, $gone),
        ]);

        // A suspended member still has an account: the mention stays.
        SuspendedMembers::$suspended = [self::ALICE];

        $page = $service->listByFeedId('feed_300', 0, 'new', null, 20);

        self::assertSame(
            ['I agree with Deleted member', self::sent(self::ALICE, 'alice'), 'I agree with Deleted member'],
            array_column($page['items'], 'body')
        );
        self::assertSame([[], [self::ALICE], []], array_map(
            static fn (array $item): array => array_column($item['mentions'], 'user_id'),
            $page['items']
        ));
        self::assertCount(1, MentionWorld::$primes, 'one lookup for the page');
        self::assertCount(1, $this->wpdb->existenceReads);
    }

    /** The answer to posting a comment shapes one row, without the page's lookup. */
    public function testTheOneCommentOfAnAnswer(): void
    {
        $service = $this->commentService([]);
        $shaped  = (new ReflectionClass($service))->getMethod('shapeCommentRow')
            ->invoke($service, self::comment(51, self::token(self::GONE)), 0, 'feed_300');

        self::assertSame('Deleted member', $shaped['body']);
        self::assertSame([], $shaped['mentions']);
    }

    private static function comment(int $actId, string $body): object
    {
        return (object) [
            'act_id'              => $actId,
            'comment_post_id'     => $actId + 1000,
            'author_id'           => 0,
            'author_login'        => '',
            'author_display_name' => 'Someone',
            'body'                => $body,
            'posted_at'           => '2026-12-01 10:00:00',
            'stoke_total'         => 0,
            'parent_act_id'       => null,
        ];
    }

    /**
     * The real CommentService over a thread of `$rows` on an ordinary post.
     *
     * @param list<object> $rows
     */
    private function commentService(array $rows): CommentService
    {
        require_once dirname(__DIR__) . '/Stubs/comment-delete-stubs.php';
        CommentDeleteFakes::reset();
        $GLOBALS['wpdb'] = $this->wpdb;
        CommentDeleteFakes::$activities[300] = (object) [
            'act_id'          => 300,
            'act_external_id' => 3000,
            'act_module_id'   => 1,
            'act_status'      => 'publish',
        ];

        $repository = new class ($rows) extends CommentRepository {
            /** @param list<object> $rows */
            public function __construct(private array $rows)
            {
            }

            public function listByParentPostId(mixed ...$args): array
            {
                return $this->rows;
            }

            public function mediaByCommentPostIds(mixed ...$args): array
            {
                return [];
            }

            public function replyCountsByParentActIds(mixed ...$args): array
            {
                return [];
            }
        };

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
        $class->getProperty('commentRepo')->setValue($service, $repository);
        $class->getProperty('visibility')->setValue($service, $visibility);
        $class->getProperty('mentionOverlay')->setValue($service, new MentionOverlayService());

        return $service;
    }
}
