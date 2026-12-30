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
            eval('function add_action(string $hook, callable $cb, int $priority = 10, int $args = 1): bool { $GLOBALS["__bcc_hooks"][$hook][$priority][] = [$cb, $args]; return true; }');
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

    /**
     * As WordPress does: by priority, then in the order they were added, each
     * with no more arguments than it asked for.
     *
     * @param mixed ...$args
     */
    private static function fire(string $hook, ...$args): void
    {
        $byPriority = $GLOBALS['__bcc_hooks'][$hook] ?? [];
        ksort($byPriority);
        foreach ($byPriority as $callbacks) {
            foreach ($callbacks as [$cb, $accepted]) {
                $cb(...array_slice($args, 0, $accepted));
            }
        }
    }

    private static function community(string $status, string $type = 'peepso-group'): \WP_Post
    {
        $post = new \WP_Post();
        $post->ID = 5001;
        $post->post_type = $type;
        $post->post_status = $status;

        return $post;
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
        yield 'picture removed'   => ['bcc_avatar_removed', [70], 'avatar_removed'];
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

    private static function named(string $name): \WP_User
    {
        $user = new \WP_User();
        $user->ID = 70;
        $user->display_name = $name;

        return $user;
    }

    /** `profile_update` comes with every save of a member; only a new name counts. */
    public function testANewDisplayNameDropsThePagesAndAnyOtherSaveKeepsThem(): void
    {
        eval('class WP_User { public int $ID = 0; public string $display_name = ""; } function get_userdata($id) { return $GLOBALS["__bcc_saved"]; }');
        $ids = self::seedPages();
        self::wire();

        $GLOBALS['__bcc_saved'] = self::named('Old Name');
        self::fire('profile_update', 70, self::named('Old Name'), []);
        self::assertSame([], $GLOBALS['__bcc_forgot'], 'a bio, an email address');

        $GLOBALS['__bcc_saved'] = self::named('New Name');
        self::fire('profile_update', 70, self::named('Old Name'), []);
        self::assertSame([['display_name_changed', 70]], $GLOBALS['__bcc_forgot']);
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

        self::fire('transition_post_status', $new, $old, self::community($new, $type));

        self::assertSame($dropped ? [['community_status_changed', 0]] : [], $GLOBALS['__bcc_forgot']);
        foreach ($ids as $id) {
            self::assertSame(!$dropped, isset(\BccHotFeedCacheStore::$store[$id]));
        }
    }

    /** @return iterable<string, array{0: string, 1: string, 2: bool}> status when deleted, post type, dropped */
    public static function deletions(): iterable
    {
        yield 'a published community'          => ['publish', 'peepso-group', true];
        yield 'a community already offline'    => ['unpublish', 'peepso-group', false];
        yield 'a community already in the trash' => ['trash', 'peepso-group', false];
        yield 'a validator page'               => ['publish', 'peepso-page', false];
    }

    /** Deleted outright, a community has no status change to listen for. */
    #[\PHPUnit\Framework\Attributes\DataProvider('deletions')]
    public function testAPublishedCommunityDeletedOutrightDropsThePages(string $status, string $type, bool $dropped): void
    {
        $ids = self::seedPages();
        self::wire();

        self::fire('after_delete_post', 5001, self::community($status, $type));

        self::assertSame($dropped ? [['community_deleted', 0]] : [], $GLOBALS['__bcc_forgot']);
        foreach ($ids as $id) {
            self::assertSame(!$dropped, isset(\BccHotFeedCacheStore::$store[$id]));
        }
    }

    /**
     * The page is dropped AFTER bcc-core's own listener (the default priority)
     * dropped the list of communities a rebuild asks, whichever was added first.
     */
    public function testThePagesAreDroppedAfterTheListOfCommunities(): void
    {
        self::wire();
        add_action('transition_post_status', static function (): void {
            $GLOBALS['__bcc_forgot'][] = ['list_dropped', 0];
        }, 10, 3);

        self::fire('transition_post_status', 'unpublish', 'publish', self::community('unpublish'));

        self::assertSame([['list_dropped', 0], ['community_status_changed', 0]], $GLOBALS['__bcc_forgot']);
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
