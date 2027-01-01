<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\REST\PostViewBeaconEndpoint;
use BCC\Trust\Core\Repositories\HiddenActivityRepository;
use BCC\Trust\Core\Repositories\PostReachRepository;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Security\RateLimiter;
use BCC\Trust\Core\Services\FeedItemReportVisibility;
use BCC\Trust\Core\Services\GroupContextResolver;
use BCC\Trust\Core\Services\GroupsService;
use BCC\Trust\Core\Services\PostViewRecorder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/FeedActivityFixture.php';

/**
 * A view counts only when this viewer may see the post: the recorder, the
 * visibility check and every read behind it against real SQL.
 *
 * Only the WordPress reads of the COMMUNITY's own post come from the
 * halls-gate fixture stubs (the harness has no `get_post`), hence the
 * separate processes. What a request costs, and that it leaves nothing of the
 * reader behind, is pinned on the endpoint itself, throttle included.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(PostViewRecorder::class)]
#[CoversClass(FeedItemReportVisibility::class)]
final class PostViewAudienceIntegrationTest extends TestCase
{
    use FeedActivityFixture;

    private const ACT_ID   = 2400000201;
    private const POST_ID  = 2400000201;
    private const GROUP_ID = 2400000301;
    private const AUTHOR   = 970201;
    private const MEMBER   = 970202;
    private const STRANGER = 970203;

    /** The first of the ids a request with several posts uses; post ids are the same numbers. */
    private const MANY = 2400001000;

    /** @var list<string> PeepSo tables this test created */
    private array $ours = [];

    protected function setUp(): void
    {
        global $wpdb;
        require_once dirname(__DIR__) . '/Stubs/halls-gate-stubs.php';
        require_once __DIR__ . '/posts-views-integration-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/moderation-integration-stubs.php';
        $GLOBALS['__bcc_halls_gate_fixture'] = [];
        $GLOBALS['__bcc_test_actions']       = [];
        $GLOBALS['__bcc_test_viewer']        = 0;
        $GLOBALS['__bcc_test_options']       = ['bcc_post_views_enabled' => '1'];

        $base = dirname(__DIR__, 2) . '/includes/database/';
        // The hidden-activities table comes from the moderation stubs above.
        require_once $base . 'schema-post-reach-daily.php';
        require_once $base . 'schema-post-view-dedupe.php';
        bcc_trust_create_post_reach_daily_table();
        bcc_trust_create_post_view_dedupe_table();
        $wpdb->query("DELETE FROM {$wpdb->prefix}bcc_trust_post_reach_daily WHERE post_id >= " . self::ACT_ID);

        $this->ensure('peepso_users', 'usr_id BIGINT UNSIGNED NOT NULL, usr_profile_acc TINYINT NOT NULL DEFAULT 10, PRIMARY KEY (usr_id)');
        $this->ensure('peepso_group_members', "gm_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, gm_user_id BIGINT UNSIGNED NOT NULL, gm_group_id BIGINT UNSIGNED NOT NULL, gm_user_status VARCHAR(32) NOT NULL DEFAULT 'member', PRIMARY KEY (gm_id)");
        $this->seedFeedActivity(self::ACT_ID, self::POST_ID, '1', self::AUTHOR);
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->prefix}bcc_trust_post_reach_daily WHERE post_id >= " . self::ACT_ID);
        $wpdb->query("DELETE FROM {$wpdb->prefix}peepso_users WHERE usr_id = " . self::AUTHOR);
        $wpdb->query("DELETE FROM {$wpdb->prefix}peepso_group_members WHERE gm_group_id >= " . self::GROUP_ID);
        $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE post_id >= " . self::GROUP_ID);
        foreach ($this->ours as $table) {
            $wpdb->query("DROP TABLE IF EXISTS {$table}");
        }
        $this->removeFeedActivities();
    }

    public function testAnOrdinaryPostCountsForEverybody(): void
    {
        self::assertTrue($this->view(self::STRANGER));
        self::assertTrue($this->view(0));
        self::assertSame(2, $this->views());
    }

    public function testAMembersOnlyPostCountsForAMemberAndNotSignedOut(): void
    {
        $this->audience(20);

        self::assertFalse($this->view(0));
        self::assertTrue($this->view(self::STRANGER));
        self::assertSame(1, $this->views());
    }

    public function testAPostOnlyItsAuthorSeesCountsForNobody(): void
    {
        $this->audience(40);

        self::assertFalse($this->view(self::STRANGER));
        self::assertFalse($this->view(0));
        self::assertFalse($this->view(self::AUTHOR));
        self::assertSame(0, $this->views());
    }

    public function testAClosedCommunitysPostCountsForItsMembersOnly(): void
    {
        $this->community(privacy: 1);

        self::assertFalse($this->view(self::STRANGER));
        self::assertTrue($this->view(self::MEMBER));
        self::assertSame(1, $this->views());
    }

    /** In a community the community decides, not the author's own profile level. */
    public function testAFellowMembersViewCountsWhenTheAuthorsProfileIsPrivate(): void
    {
        global $wpdb;
        $this->community(privacy: 1);
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_users', ['usr_id' => self::AUTHOR, 'usr_profile_acc' => 40]), $wpdb->last_error);

        self::assertFalse($this->view(self::STRANGER));
        self::assertTrue($this->view(self::MEMBER));
    }

    public function testAnOfflineCommunitysPostCountsForNobody(): void
    {
        $this->community(privacy: 0, status: 'unpublish');

        self::assertFalse($this->view(self::STRANGER));
        self::assertFalse($this->view(self::MEMBER));
        self::assertSame(0, $this->views());
    }

    public function testACommentsActIsNotAPost(): void
    {
        global $wpdb;
        $wpdb->update(PeepSoActivitiesTable::name(), ['act_comment_object_id' => 77, 'act_comment_module_id' => 1], ['act_id' => self::ACT_ID]);

        self::assertFalse($this->view(self::STRANGER));
    }

    /** One request, every kind of post: each is decided on its own. */
    public function testOfSeveralPostsExactlyThoseTheReaderMaySeeCount(): void
    {
        global $wpdb;
        $this->community(privacy: 1);                                  // ACT_ID: members only, in a closed community
        [$public, $members, $nobody, $trash, $hidden, $own] = $this->seedMany(6);
        $acts = PeepSoActivitiesTable::name();
        $wpdb->update($acts, ['act_access' => 20], ['act_id' => $members]);
        $wpdb->update($acts, ['act_access' => 40], ['act_id' => $nobody]);
        $wpdb->update($wpdb->posts, ['post_status' => 'trash'], ['ID' => $trash]);
        $wpdb->update($acts, ['act_owner_id' => self::MEMBER], ['act_id' => $own]);
        $wpdb->update($wpdb->posts, ['post_author' => self::MEMBER], ['ID' => $own]);
        self::assertTrue((new HiddenActivityRepository())->add($hidden, self::AUTHOR, 'spam'));
        $missing = self::MANY + 900;

        $ask = ['feed' => [$nobody, $public, $missing, self::ACT_ID], 'tag' => [$own, $trash, $members, $hidden]];
        try {
            self::assertEqualsCanonicalizing([$public, self::ACT_ID, $members], PostViewRecorder::record($ask, self::MEMBER));
            self::assertEqualsCanonicalizing([$public, $members, $own], PostViewRecorder::record($ask, self::STRANGER));
            self::assertEqualsCanonicalizing([$public, $own], PostViewRecorder::record($ask, 0));
        } finally {
            (new HiddenActivityRepository())->remove($hidden);
        }

        self::assertSame(
            [self::ACT_ID => 1, $public => 3, $members => 2, $nobody => 0, $trash => 0, $hidden => 0, $own => 2, $missing => 0],
            array_map(
                static fn (int $id): int => PostReachRepository::reachForPost($id)['views'] ?? -1,
                array_combine($all = [self::ACT_ID, $public, $members, $nobody, $trash, $hidden, $own, $missing], $all)
            )
        );
        self::assertSame(['tag' => ['views' => 2]], PostReachRepository::reachForPost($members)['by_source'] ?? null, 'each with its own place');
    }

    /**
     * The whole request, throttle included, asks the database the same number
     * of times for 1, 10 and 50 posts: in the feed, for a signed-in and a
     * signed-out reader; in one community; over several of them.
     */
    public function testARequestReadsTheSameForOneAndForFiftyPosts(): void
    {
        $ids = $this->seedMany(50);
        foreach ([self::STRANGER, 0] as $viewer) {
            foreach ([1, 10, 50] as $posts) {
                self::assertSame(3, $this->readsOfTheCheck(array_slice($ids, 0, $posts), $viewer), 'the posts, the hidden list, their communities');
                self::assertSame(6, $this->cost(array_slice($ids, 0, $posts), $viewer), "and 2 for the throttle, 1 for the count: {$posts} ordinary posts, reader {$viewer}");
            }
        }

        // Each tenth post in the same one of ten closed communities; the reader belongs to all of them.
        $this->inCommunities($ids, 10);
        $costs = [];
        foreach ([1, 10, 50] as $posts) {
            $costs[$posts] = $this->cost(array_slice($ids, 0, $posts), self::MEMBER);
        }
        self::assertSame([1 => 9, 10 => 9, 50 => 9], $costs, 'posts of 1, 10 and 10 communities: three more for their privacy, their kind and the memberships');
    }

    /** No code, no hash, no key: after a request there is only the total, and the throttle's own counter, which names no post. */
    public function testNothingOfTheReaderIsKept(): void
    {
        global $wpdb;
        $ids = $this->seedMany(3);
        $this->send($ids, self::STRANGER); // the tables' existence is cached now
        self::assertSame(0, PostReachRepository::countDedupeRows());
        $cached = $GLOBALS['__bcc_test_object_cache'];

        foreach ([self::STRANGER, self::MEMBER, 0] as $viewer) {
            $this->send($ids, $viewer);
        }

        self::assertSame(0, PostReachRepository::countDedupeRows(), 'no row in the retired table');
        self::assertSame($cached, $GLOBALS['__bcc_test_object_cache'], 'nothing new in the cache');
        $columns = array_keys((array) $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . TableRegistry::postReachDaily() . ' WHERE post_id = %d',
            $ids[0]
        )));
        self::assertSame(['post_id', 'day', 'source', 'views', 'unique_viewers', 'profile_visits', 'created_at'], $columns);
        self::assertSame(4, PostReachRepository::reachForPost($ids[0])['views'] ?? null);

        // The same throttle counter whichever posts are named.
        $before = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options}");
        $this->send(array_slice($ids, 1, 1), self::STRANGER);
        self::assertSame($before, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options}"));
    }

    /** Switched off, which is the default: not one statement, not even the throttle's. */
    public function testSwitchedOffARequestCostsNothing(): void
    {
        $GLOBALS['__bcc_test_options'] = [];

        self::assertSame(0, $this->cost([self::ACT_ID], self::STRANGER));
        self::assertSame(0, $this->views());
    }

    /**
     * A member's 12th request in five minutes counts and the 13th doesn't; a
     * network's 30th counts and the 31st doesn't. Each answers 204 (send()).
     * All come from one address, and no counter is shared: not by two
     * members, and not by a member and the network.
     */
    public function testOverTheThrottlesLimitNothingIsCounted(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        $now = time();
        RateLimiter::setClockForTesting(static fn (): int => $now - $now % 300 + 30);

        try {
            $counted = 0;
            foreach ([[self::STRANGER, 12], [0, 30], [self::MEMBER, 12]] as [$viewer, $limit]) {
                for ($i = 1; $i <= $limit; $i++) {
                    $this->send([self::ACT_ID], $viewer);
                    self::assertSame(++$counted, $this->views(), "request {$i} of reader {$viewer} counts");
                }
                $this->send([self::ACT_ID], $viewer);
                self::assertSame($counted, $this->views(), "and the next one of reader {$viewer} doesn't");
            }
        } finally {
            RateLimiter::setClockForTesting(null);
        }
    }

    /** @return bool whether the view was counted */
    private function view(int $viewer): bool
    {
        return PostViewRecorder::record(['feed' => [self::ACT_ID]], $viewer) === [self::ACT_ID];
    }

    /** @param list<int> $actIds */
    private function send(array $actIds, int $viewer): void
    {
        $GLOBALS['__bcc_test_viewer'] = $viewer;
        $response = (new PostViewBeaconEndpoint())->handle(new \WP_REST_Request(['views' => ['feed' => $actIds]]));
        self::assertSame(204, $response->status);
    }

    /**
     * How often a request asks the database. What one request remembers
     * (which communities are published) is forgotten first, as it is before
     * the next one.
     *
     * @param list<int> $actIds
     */
    private function cost(array $actIds, int $viewer): int
    {
        global $wpdb;
        TableRegistry::exists(TableRegistry::postReachDaily()); // cached on a site for an hour
        (new \ReflectionProperty(\BCC\Core\Repositories\PeepSoGroupRepository::class, 'publishedMemo'))->setValue(null, []);
        (new \ReflectionProperty(Plugin::class, 'instance'))->setValue(null, null);
        $before = array_map(static fn (int $id): int => PostReachRepository::reachForPost($id)['views'] ?? -1, $actIds);

        $wpdb->resetQueryCount();
        $this->send($actIds, $viewer);
        $cost = $wpdb->queryCount;

        if (PostViewRecorder::enabled()) {
            self::assertSame(
                array_map(static fn (int $views): int => $views + 1, $before),
                array_map(static fn (int $id): int => PostReachRepository::reachForPost($id)['views'] ?? -1, $actIds),
                'every post was counted once'
            );
        }

        return $cost;
    }

    private function views(): int
    {
        $reach = PostReachRepository::reachForPost(self::ACT_ID);
        self::assertNotNull($reach);

        return $reach['views'];
    }

    /** @param list<int> $actIds */
    private function readsOfTheCheck(array $actIds, int $viewer): int
    {
        global $wpdb;
        $check = new FeedItemReportVisibility(
            new GroupsService(new ReputationRepository(), new GroupContextResolver()),
            new HiddenActivityRepository()
        );
        $wpdb->resetQueryCount();
        self::assertEqualsCanonicalizing($actIds, array_keys($check->visibleRows($viewer, $actIds)));

        return $wpdb->queryCount;
    }

    /** @return list<int> the ids of this many ordinary public posts */
    private function seedMany(int $posts): array
    {
        $ids = range(self::MANY, self::MANY + $posts - 1);
        foreach ($ids as $id) {
            $this->seedFeedActivity($id, $id, '1', self::AUTHOR);
        }

        return $ids;
    }

    /**
     * The posts become members-only posts of this many closed communities,
     * in turn. MEMBER belongs to all of them.
     *
     * @param list<int> $ids
     */
    private function inCommunities(array $ids, int $communities): void
    {
        global $wpdb;
        $meta = [];
        for ($i = 0; $i < $communities; $i++) {
            $group = self::GROUP_ID + 1 + $i;
            $GLOBALS['__bcc_halls_gate_fixture'][$group] = [
                'post_type' => 'peepso-group', 'post_status' => 'publish',
                'meta'      => ['_bcc_group_kind' => '', 'peepso_group_privacy' => '1'],
            ];
            $meta[] = [$group, 'peepso_group_privacy', '1'];
            self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_group_members', [
                'gm_user_id' => self::MEMBER, 'gm_group_id' => $group, 'gm_user_status' => 'member',
            ]), $wpdb->last_error);
        }
        foreach ($ids as $i => $id) {
            $meta[] = [$id, 'peepso_group_id', (string) (self::GROUP_ID + 1 + $i % $communities)];
            $meta[] = [$id, '_bcc_post_visibility', 'members_only'];
        }
        foreach ($meta as [$post, $key, $value]) {
            self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $post, 'meta_key' => $key, 'meta_value' => $value]), $wpdb->last_error);
        }
    }

    private function audience(int $level): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->update(PeepSoActivitiesTable::name(), ['act_access' => $level], ['act_id' => self::ACT_ID]), $wpdb->last_error);
    }

    /** The post becomes a members-only post of a community MEMBER belongs to. */
    private function community(int $privacy, string $status = 'publish'): void
    {
        global $wpdb;
        $GLOBALS['__bcc_halls_gate_fixture'][self::GROUP_ID] = [
            'post_type'   => 'peepso-group',
            'post_status' => $status,
            'meta'        => ['_bcc_group_kind' => '', 'peepso_group_privacy' => (string) $privacy],
        ];
        foreach ([
            [self::GROUP_ID, 'peepso_group_privacy', (string) $privacy],
            [self::POST_ID, 'peepso_group_id', (string) self::GROUP_ID],
            [self::POST_ID, '_bcc_post_visibility', 'members_only'],
        ] as [$post, $key, $value]) {
            self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $post, 'meta_key' => $key, 'meta_value' => $value]), $wpdb->last_error);
        }
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_group_members', [
            'gm_user_id' => self::MEMBER, 'gm_group_id' => self::GROUP_ID, 'gm_user_status' => 'member',
        ]), $wpdb->last_error);
    }

    /** A PeepSo-owned table, created only where no other suite built it. */
    private function ensure(string $name, string $columns): void
    {
        global $wpdb;
        $table = $wpdb->prefix . $name;
        if ((string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table) {
            return;
        }
        self::assertNotFalse($wpdb->query("CREATE TABLE IF NOT EXISTS `{$table}` ({$columns})"), $wpdb->last_error);
        $this->ours[] = $table;
    }
}
