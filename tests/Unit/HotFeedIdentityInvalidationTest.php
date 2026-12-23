<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\Feed\FeedRankingService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * F-294 (item 13): an account deletion, a handle change, or "Hide my real
 * name" switched on/off dropped the cached anon hot-feed first page at once,
 * instead of leaving the old identity on a shared, publicly cacheable page
 * for up to HOT_CACHE_TTL.
 *
 * Scores and votes still never invalidate this cache (the audit-confirmed
 * F-277 decision); only these identity/privacy events do, and a community
 * that is published or taken offline.
 *
 * The events are wired through FeedRankingService::registerIdentityHooks(),
 * run here against a recording add_action(), and fired.
 */
#[CoversClass(FeedRankingService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class HotFeedIdentityInvalidationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/blocked-sender-stubs.php';
        require_once __DIR__ . '/../Stubs/hot-feed-cache-stubs.php';
        if (!\function_exists('add_action')) {
            eval('function add_action(string $hook, callable $cb, int $priority = 10, int $args = 1): bool { $GLOBALS["__bcc_hooks"][$hook][] = $cb; return true; }');
        }
        $GLOBALS['__bcc_hooks'] = [];
        \BccHotFeedCacheStore::reset();
    }

    /** @return list<string> store ids of the seeded pages */
    private static function seedPages(): array
    {
        $r     = new ReflectionClass(FeedRankingService::class);
        $keyFn = $r->getMethod('hotFeedCacheKey');
        /** @var string $group */
        $group = $r->getConstant('HOT_CACHE_GROUP');
        $ids   = [];
        foreach ([1, 7, FeedRankingService::HOT_WARM_LIMIT, FeedRankingService::HOT_CACHE_MAX_LIMIT] as $limit) {
            /** @var string $key */
            $key = $keyFn->invoke(null, $limit);
            wp_cache_set($key, [
                'items'      => [['id' => 'feed_1', 'author' => ['kind' => 'user', 'id' => 70, 'handle' => 'old-handle', 'display_name' => 'Real Name']]],
                'pagination' => ['next_cursor' => null, 'has_more' => false],
            ], $group);
            $ids[] = \BccHotFeedCacheStore::id($key, $group);
        }
        return $ids;
    }

    private static function service(): FeedRankingService
    {
        return (new ReflectionClass(FeedRankingService::class))->newInstanceWithoutConstructor();
    }

    /** Register the hooks with a forget() that really drops the pages, and record why. */
    private static function wire(): void
    {
        $GLOBALS['__bcc_forgot'] = [];
        FeedRankingService::registerIdentityHooks(static function (string $why, int $userId): void {
            $GLOBALS['__bcc_forgot'][] = [$why, $userId];
            self::service()->forgetHotFeed();
        });
    }

    /** @param mixed ...$args */
    private static function fire(string $hook, ...$args): void
    {
        foreach ($GLOBALS['__bcc_hooks'][$hook] ?? [] as $cb) {
            $cb(...$args);
        }
    }

    public function testForgetHotFeedDropsEveryCachedPageSize(): void
    {
        $ids = self::seedPages();

        self::service()->forgetHotFeed();

        foreach ($ids as $id) {
            self::assertArrayNotHasKey($id, \BccHotFeedCacheStore::$store);
        }
    }

    /** @return iterable<string, array{string, list<mixed>, string}> */
    public static function identityEvents(): iterable
    {
        yield 'account deleted'   => ['deleted_user', [70], 'account_deleted'];
        yield 'handle changed'    => ['bcc_handle_changed', [70, 'old-handle', 'new-handle'], 'handle_changed'];
        yield 'real name hidden'  => ['bcc_privacy_settings_changed', [70, ['real_name_hidden']], 'real_name_hidden'];
        yield 'profile made private' => ['bcc_profile_visibility_changed', [70, 40], 'profile_visibility_changed'];
        yield 'suspended'            => ['bcc_user_suspension_changed', [70], 'suspension_changed'];
        // An account marked (or un-marked) as not-for-public-surfaces. Same
        // class of event as the five above, and the one with the sharpest
        // consequence if it did not sweep: the flagged account's posts are
        // already IN the cached shared page, and the warm cron would keep
        // writing them back, so "hidden" would mean "hidden in about five
        // minutes, most of the time".
        yield 'kept off public surfaces' => ['bcc_public_exclusion_changed', [70], 'public_exclusion_changed'];
    }

    /** @param list<mixed> $args */
    #[\PHPUnit\Framework\Attributes\DataProvider('identityEvents')]
    public function testEachIdentityEventDropsThePages(string $hook, array $args, string $why): void
    {
        $ids = self::seedPages();
        self::wire();

        self::fire($hook, ...$args);

        self::assertSame([[$why, 70]], $GLOBALS['__bcc_forgot']);
        foreach ($ids as $id) {
            self::assertArrayNotHasKey($id, \BccHotFeedCacheStore::$store);
        }
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string, 3: bool}> new status, old status, post type, dropped */
    public static function statusMoves(): iterable
    {
        // `unpublish` is the status PeepSo's bulk action writes, `private` an archived Hall's.
        foreach (['unpublish', 'trash', 'private', 'draft'] as $status) {
            yield "a community goes from publish to {$status}" => [$status, 'publish', 'peepso-group', true];
            yield "a community goes from {$status} to publish" => ['publish', $status, 'peepso-group', true];
        }
        yield 'an edit of a published community'    => ['publish', 'publish', 'peepso-group', false];
        yield 'an offline community is trashed'     => ['trash', 'unpublish', 'peepso-group', false];
        yield 'a post is published'                 => ['publish', 'draft', 'peepso-post', false];
        yield 'a validator page is taken offline'   => ['draft', 'publish', 'peepso-page', false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('statusMoves')]
    public function testACommunityTakenOfflineOrBroughtBackDropsThePages(string $new, string $old, string $type, bool $dropped): void
    {
        $ids = self::seedPages();
        self::wire();
        $post = new \WP_Post();
        $post->ID = 5001;
        $post->post_type = $type;
        $post->post_status = $new;

        self::fire('transition_post_status', $new, $old, $post);

        self::assertSame($dropped ? [['community_status_changed', 0]] : [], $GLOBALS['__bcc_forgot']);
        foreach ($ids as $id) {
            self::assertSame(!$dropped, isset(\BccHotFeedCacheStore::$store[$id]));
        }
    }

    public function testAnUnrelatedPrivacyWriteKeepsThePages(): void
    {
        $ids = self::seedPages();
        self::wire();

        self::fire('bcc_privacy_settings_changed', 70, ['reviews_hidden', 'email_hidden']);

        self::assertSame([], $GLOBALS['__bcc_forgot']);
        foreach ($ids as $id) {
            self::assertArrayHasKey($id, \BccHotFeedCacheStore::$store);
        }
    }
}
