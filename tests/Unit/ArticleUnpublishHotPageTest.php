<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\PeepSoActivityWriter;
use BCC\Trust\Core\Services\Feed\BlogStatusTransitionHandler;
use BCC\Trust\Core\Services\Feed\FeedRankingService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * An article its author takes offline leaves the cached signed-out Hot page at
 * once, as a deleted post does, not when the cache expires.
 *
 * Real: the status handler and FeedRankingService::forgetDeletedPost() with its
 * cache keys. Doubled: the cache store, the container and the activity lookup.
 */
#[CoversClass(BlogStatusTransitionHandler::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ArticleUnpublishHotPageTest extends TestCase
{
    private const ARTICLE     = 41;
    private const ARTICLE_ACT = 501;
    private const OTHER_ACT   = 502;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/blocked-sender-stubs.php';
        require_once __DIR__ . '/../Stubs/hot-feed-cache-stubs.php';
        require_once __DIR__ . '/../Stubs/article-unpublish-hot-page-stubs.php';
        require_once dirname(__DIR__) . '/Support/SuspensionWpdb.php';
        \BccHotFeedCacheStore::reset();
        \BCC\Trust\Tests\Support\SuspensionWpdb::install();
        $GLOBALS['__bcc_unpublish'] = [
            'module'     => [self::ARTICLE => 'blog'],
            'acts'       => [self::ARTICLE => self::ARTICLE_ACT],
            'warnings'   => [],
            'feed_fails' => false,
        ];
    }

    /** @return array<string, array{string}> */
    public static function waysToLeavePublish(): array
    {
        return ['draft' => ['draft'], 'trash' => ['trash'], 'private' => ['private'], 'pending' => ['pending']];
    }

    #[DataProvider('waysToLeavePublish')]
    public function testAnUnpublishedArticleLeavesEveryCachedHotPage(string $status): void
    {
        $pages = [];
        foreach ([1, FeedRankingService::HOT_WARM_LIMIT, FeedRankingService::HOT_CACHE_MAX_LIMIT] as $limit) {
            foreach ([false, true] as $authoredOnly) {
                $pages[] = $this->seedPage($limit, $authoredOnly);
            }
        }
        self::assertCount(6, array_unique($pages), 'six different cached pages');

        $this->move('publish', $status);

        foreach ($pages as $page) {
            self::assertSame(['feed_' . self::OTHER_ACT], $this->idsOn($page));
        }
        self::assertSame([], $GLOBALS['__bcc_unpublish']['warnings']);
    }

    /** @return array<string, array{string, string}> */
    public static function movesThatKeepThePage(): array
    {
        return [
            'an edit of a published article' => ['publish', 'publish'],
            'a draft saved again'            => ['draft', 'draft'],
            'a draft put in the trash'       => ['draft', 'trash'],
        ];
    }

    #[DataProvider('movesThatKeepThePage')]
    public function testAnyOtherMoveLeavesTheCachedPageAlone(string $from, string $to): void
    {
        $page = $this->seedPage(FeedRankingService::HOT_WARM_LIMIT, false);

        $this->move($from, $to);

        self::assertSame(['feed_' . self::ARTICLE_ACT, 'feed_' . self::OTHER_ACT], $this->idsOn($page));
    }

    public function testAFailedCleanUpNeverStopsTheUnpublish(): void
    {
        $page = $this->seedPage(FeedRankingService::HOT_WARM_LIMIT, false);
        $GLOBALS['__bcc_unpublish']['feed_fails'] = true;

        $this->move('publish', 'draft');

        self::assertCount(2, $this->idsOn($page));
        self::assertCount(1, $GLOBALS['__bcc_unpublish']['warnings'], 'and it is logged');
    }

    // ── helpers ──────────────────────────────────────────────────────

    private function move(string $from, string $to): void
    {
        $post              = new \WP_Post();
        $post->ID          = self::ARTICLE;
        $post->post_type   = 'peepso-post';
        $post->post_status = $to;
        $post->post_author = 70;

        (new BlogStatusTransitionHandler(new PeepSoActivityWriter()))->handle($to, $from, $post);
    }

    private function seedPage(int $limit, bool $authoredOnly): string
    {
        $class = new ReflectionClass(FeedRankingService::class);
        /** @var string $key */
        $key = $class->getMethod('hotFeedCacheKey')->invoke(null, $limit, $authoredOnly);
        /** @var string $group */
        $group = $class->getConstant('HOT_CACHE_GROUP');
        wp_cache_set($key, [
            'items'      => [['id' => 'feed_' . self::ARTICLE_ACT], ['id' => 'feed_' . self::OTHER_ACT]],
            'pagination' => ['next_cursor' => null, 'has_more' => false],
        ], $group);

        return \BccHotFeedCacheStore::id($key, $group);
    }

    /** @return list<mixed> */
    private function idsOn(string $page): array
    {
        /** @var array{items: list<array<string, mixed>>} $cached */
        $cached = \BccHotFeedCacheStore::$store[$page];

        return array_column($cached['items'], 'id');
    }
}
