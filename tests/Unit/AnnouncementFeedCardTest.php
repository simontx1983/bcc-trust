<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Announcements\AnnouncementVisibility;
use BCC\Trust\Core\Services\Feed\FeedHydrationPipeline;
use BCC\Trust\Core\Support\PlainTextFields;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * An announcement's card in the feed (§4.32.8): its title, its summary, the
 * day it was published and a link to its own page.
 *
 * REAL: FeedHydrationPipeline's body and link stages, the per-kind body
 * loaders (asked for nothing here, so they read nothing) and
 * AnnouncementViewService. The WordPress reads are doubled. The whole feed over
 * real tables is PagePostsIntegrationTest's.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AnnouncementFeedCardTest extends TestCase
{
    private const PAGE   = 700;
    private const NOTICE = 5001;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/announcement-feed-card-stubs.php';

        $GLOBALS['__bcc_afc'] = [
            'posts'  => [
                self::PAGE   => self::wpPost(['ID' => self::PAGE, 'post_type' => 'peepso-page', 'post_name' => 'page-seven']),
                self::NOTICE => self::notice(self::NOTICE),
            ],
            'meta'   => [],
            'primed' => [],
        ];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_afc']);
    }

    // ── the body ────────────────────────────────────────────────────────

    public function testTheCardCarriesTitleSummaryAndDateAndNeverTheText(): void
    {
        self::assertSame(
            [
                'title'        => 'Fees & <uptime>',
                'summary'      => 'What changes on "Monday"',
                'published_at' => '2026-12-01T09:30:00Z',
            ],
            $this->bodies([self::card(self::NOTICE)])[0]['body']
        );
    }

    public function testACardWithoutASummaryHasAnEmptyOne(): void
    {
        $GLOBALS['__bcc_afc']['posts'][self::NOTICE]->post_excerpt = '';

        self::assertSame('', $this->bodies([self::card(self::NOTICE)])[0]['body']['summary']);
    }

    /** @return iterable<string, array{0: int, 1: ?string, 2: int|string}> post id, what changes, its new value */
    public static function noLongerPublic(): iterable
    {
        yield 'archived' => [self::NOTICE, AnnouncementVisibility::META_ARCHIVED_AT, '2026-12-02 10:00:00'];
        yield 'hidden by a moderator' => [self::NOTICE, AnnouncementVisibility::META_MODERATION_HIDDEN_AT, '2026-12-02 10:00:00'];
        yield 'back to a draft' => [self::NOTICE, 'post_status', 'draft'];
        yield 'gone' => [self::NOTICE, null, ''];
        yield 'another kind of post' => [self::NOTICE, 'post_type', 'peepso-post'];
    }

    #[DataProvider('noLongerPublic')]
    public function testACardWhoseAnnouncementIsNotPublicLeavesTheFeedAndTheRestStays(int $postId, ?string $field, int|string $value): void
    {
        self::change($postId, $field, $value);
        $other = ['id' => 'feed_9', 'post_kind' => 'dispute_signed', 'external_id' => 9];

        self::assertSame(['feed_9'], array_column($this->bodies([self::card(self::NOTICE), $other]), 'id'));
    }

    // ── the link ────────────────────────────────────────────────────────

    public function testTheCardLinksToTheAnnouncementsOwnPage(): void
    {
        $out = $this->links([self::card(self::NOTICE, ['links' => ['author' => '/u/op']])]);

        self::assertSame(['author' => '/u/op', 'self' => '/v/page-seven/a/' . self::NOTICE], $out[0]['links']);
    }

    /** No post code is made for them: this pipeline has no code repository, so asking for one is an error. */
    public function testManyAnnouncementsCostOneReadForTheirPages(): void
    {
        $cards = [];
        for ($id = self::NOTICE; $id < self::NOTICE + 20; ++$id) {
            $GLOBALS['__bcc_afc']['posts'][$id] = self::notice($id);
            $cards[] = self::card($id);
        }

        $out = $this->links($cards);

        self::assertSame('/v/page-seven/a/' . (self::NOTICE + 19), $out[19]['links']['self']);
        self::assertSame([[self::PAGE]], $GLOBALS['__bcc_afc']['primed']);
    }

    public function testAFeedWithoutAnnouncementsReadsNoPage(): void
    {
        $m = new ReflectionMethod(FeedHydrationPipeline::class, 'announcementLinks');

        self::assertSame([], $m->invoke(null, [['id' => 'feed_9', 'post_kind' => 'status', 'external_id' => self::NOTICE]]));
        self::assertSame([], $GLOBALS['__bcc_afc']['primed']);
    }

    /** @return iterable<string, array{0: int, 1: ?string, 2: int|string}> post id, what changes, its new value */
    public static function pagesWithoutAnAddress(): iterable
    {
        yield 'the page is gone' => [self::PAGE, null, ''];
        yield 'the page is not published' => [self::PAGE, 'post_status', 'draft'];
        yield 'the page has no slug' => [self::PAGE, 'post_name', ''];
        yield 'the announcement names no page' => [self::NOTICE, 'post_parent', 0];
    }

    #[DataProvider('pagesWithoutAnAddress')]
    public function testNoLinkIsMadeUpForAPageThatHasNone(int $postId, ?string $field, int|string $value): void
    {
        self::change($postId, $field, $value);
        $m = new ReflectionMethod(FeedHydrationPipeline::class, 'announcementLinks');

        self::assertSame([], $m->invoke(null, [self::card(self::NOTICE)]));
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** A post field, a meta key, or (null) the whole post taken away. */
    private static function change(int $postId, ?string $field, int|string $value): void
    {
        if ($field === null) {
            unset($GLOBALS['__bcc_afc']['posts'][$postId]);
        } elseif (property_exists(\WP_Post::class, $field)) {
            $GLOBALS['__bcc_afc']['posts'][$postId]->{$field} = $value;
        } else {
            $GLOBALS['__bcc_afc']['meta'][$postId][$field] = (string) $value;
        }
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function bodies(array $items): array
    {
        return $this->stage('hydrateBodies', $items);
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function links(array $items): array
    {
        return $this->stage('hydrateLinks', $items);
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function stage(string $method, array $items): array
    {
        $class    = new ReflectionClass(FeedHydrationPipeline::class);
        $pipeline = $class->newInstanceWithoutConstructor();
        foreach ([
            'gifRepo', 'mentionOverlay', 'watchBatchBodyHydrator', 'reviewBodyHydrator',
            'photoBodyHydrator', 'gifBodyHydrator', 'pageClaimBodyHydrator',
        ] as $name) {
            $property = $class->getProperty($name);
            /** @var class-string $type */
            $type = (string) $property->getType();
            $property->setValue($pipeline, (new ReflectionClass($type))->newInstanceWithoutConstructor());
        }

        /** @var list<array<string, mixed>> $out */
        $out = (new ReflectionMethod($pipeline, $method))->invoke($pipeline, $items);

        return $out;
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function card(int $noticeId, array $extra = []): array
    {
        return $extra + ['id' => 'feed_' . (2000 + $noticeId), 'post_kind' => 'announcement', 'external_id' => $noticeId];
    }

    /** Title and summary as AnnouncementWriteService stores them. */
    private static function notice(int $id): \WP_Post
    {
        return self::wpPost([
            'ID'            => $id,
            'post_type'     => 'bcc_announcement',
            'post_title'    => PlainTextFields::titleToStore('Fees & <uptime>'),
            'post_excerpt'  => PlainTextFields::textToStore('What changes on "Monday"'),
            'post_content'  => 'The long text',
            'post_date_gmt' => '2026-12-01 09:30:00',
            'post_parent'   => self::PAGE,
        ]);
    }

    /** @param array<string, int|string> $fields */
    private static function wpPost(array $fields): \WP_Post
    {
        $post              = new \WP_Post();
        $post->post_status = 'publish';
        foreach ($fields as $name => $value) {
            $post->{$name} = $value;
        }

        return $post;
    }
}
