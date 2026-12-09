<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\REST\GroupsDiscoveryEndpoint;
use BCC\Trust\Core\Repositories\HiddenActivityRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/FeedActivityFixture.php';

/**
 * Communities "All" ranks by activity, end to end (the project owner's
 * decision, 2026-12-08): getList() over real rows, through the real
 * activity and member reads, not just the comparator.
 *
 * The unit suite (GroupsDiscoveryActivityOrderTest) pins activityOrder()
 * and that getList() sorts through it with a key named posts / members /
 * id. It cannot see where those values come from: reading `posts` from
 * `active_members_7d` would pass it. This suite can, because the fixture
 * is built so each wrong source gives a different order:
 *
 *   group   posts in 7 days       members   verified
 *   A       6 (one author)        1         no
 *   B       3 (three authors)     3         no
 *   D       0 (10 posts, 8 days   5         no
 *             old: outside the window)
 *   C       0                     1         yes (an auto-managed holder group)
 *
 *   Right:                       A, B, D, C
 *   posts read as active members  B, A, D, C
 *   verified first                C, A, B, D
 *   members before posts          D, B, A, C
 *   posts counted without window  D, A, B, C
 *
 * The ids are chosen so that neither id order gives the right answer.
 *
 * ⚠ The activity read fails CLOSED: if it can't be trusted every group
 * reads null, sorted as 0, and the list falls back to members. So the test
 * first asserts each group's emitted activity and member count, proving the
 * reads ran on these rows, before it asserts the order.
 *
 * Process-isolated for the same reason as CommunityCoverProducersIntegrationTest,
 * whose shims it reuses: rival file-level stubs win in the shared process.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(GroupsDiscoveryEndpoint::class)]
final class CommunityDiscoveryActivityOrderIntegrationTest extends TestCase
{
    use FeedActivityFixture;

    private const A = 997302;
    private const B = 997304;
    private const C = 997301;
    private const D = 997303;

    /** @var array<int, array{string, string, string}> id => [title, slug, _bcc_group_kind] */
    private const GROUPS = [
        self::A => ['Busy Room', 'busy-room', ''],
        self::B => ['Chatty Room', 'chatty-room', ''],
        self::C => ['Holder Group', 'holder-group', 'holders'],
        self::D => ['Big Quiet Room', 'big-quiet-room', ''],
    ];

    private int $nextPostId = 997401;
    private int $nextActId  = 997501;

    protected function setUp(): void
    {
        require_once __DIR__ . '/community-cover-integration-stubs.php';
        // The REAL bcc_hidden_activities table, as GroupActivityHeatIntegrationTest
        // and the moderation suites build it. The activity read first reads the
        // hidden set (moderated posts are left out of every count) and FAILS
        // CLOSED when that table is missing: a fresh process has no
        // last-known-good list, so every group's activity reads null and the
        // precondition below fails before the order is ever tested. Loaded
        // AFTER the cover shims, so their get_current_user_id (the one that
        // reads $GLOBALS['__bcc_current_user']) keeps the guard.
        require_once dirname(__DIR__) . '/Stubs/moderation-integration-stubs.php';
        // The hidden set is read from the table this process built, not from
        // a cached or remembered list (the heat suite's own hygiene).
        $GLOBALS['__bcc_test_object_cache'] = [];
        unset($GLOBALS['__bcc_test_options'][HiddenActivityRepository::LAST_GOOD_OPTION]);

        global $wpdb;
        $wpdb->query(
            "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}peepso_group_members` (
                gm_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                gm_user_id BIGINT UNSIGNED NOT NULL,
                gm_group_id BIGINT UNSIGNED NOT NULL,
                gm_user_status VARCHAR(32) NOT NULL DEFAULT 'member',
                gm_joined DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (gm_id)
            )"
        );
        $GLOBALS['__bcc_current_user'] = 0;
        $this->purge();
        $this->seed();
    }

    protected function tearDown(): void
    {
        $this->removeFeedActivities();
        $this->purge();
        $GLOBALS['__bcc_current_user'] = 0;
    }

    public function testTheListRanksByRecentPostsThenMembersAndVerifiedIsNotAKey(): void
    {
        $response = (new GroupsDiscoveryEndpoint())->getList(new \WP_REST_Request());
        self::assertSame(200, $response->get_status());

        /** @var list<array<string, mixed>> $items */
        $items = $response->get_data()['data']['items'];
        $byId  = [];
        foreach ($items as $item) {
            $byId[(int) $item['group_id']] = $item;
        }
        self::assertSame(
            [self::A, self::B, self::C, self::D],
            array_values(array_intersect([self::A, self::B, self::C, self::D], array_keys($byId))),
            'every fixture group is listed: nothing is hidden, the one-member holder group included'
        );

        // Preconditions: the reads ran on these rows (the activity read fails
        // closed to null, which would make the order below prove nothing).
        $facts = [];
        foreach ([self::A, self::B, self::C, self::D] as $id) {
            $activity = $byId[$id]['activity'];
            $facts[$id] = [
                'posts'   => $activity['posts_last_7d'],
                'actives' => $activity['active_members_7d'],
                'members' => $byId[$id]['member_count'],
            ];
        }
        self::assertSame([
            self::A => ['posts' => 6, 'actives' => 1, 'members' => 1],
            self::B => ['posts' => 3, 'actives' => 3, 'members' => 3],
            self::C => ['posts' => 0, 'actives' => 0, 'members' => 1],
            self::D => ['posts' => 0, 'actives' => 0, 'members' => 5],
        ], $facts, 'the activity and member reads saw the fixture');
        self::assertSame('on_chain', $byId[self::C]['verification']['kind'] ?? null, 'C is a verified holder group');
        self::assertNull($byId[self::A]['verification'], 'A is a plain group');

        self::assertSame(
            [self::A, self::B, self::D, self::C],
            array_column($items, 'group_id'),
            'posts in the last 7 days, then members; being verified is not a sort key'
        );
    }

    // ── fixture ─────────────────────────────────────────────────────────

    private function seed(): void
    {
        global $wpdb;

        foreach (self::GROUPS as $id => [$title, $slug, $kind]) {
            self::assertNotFalse($wpdb->insert($wpdb->posts, [
                'ID'          => $id,
                'post_title'  => $title,
                'post_name'   => $slug,
                'post_type'   => 'peepso-group',
                'post_status' => 'publish',
            ]), $wpdb->last_error);
            self::assertNotFalse($wpdb->insert($wpdb->postmeta, [
                'post_id' => $id, 'meta_key' => 'peepso_group_privacy', 'meta_value' => '0',
            ]), $wpdb->last_error);
            if ($kind !== '') {
                self::assertNotFalse($wpdb->insert($wpdb->postmeta, [
                    'post_id' => $id, 'meta_key' => '_bcc_group_kind', 'meta_value' => $kind,
                ]), $wpdb->last_error);
            }
        }

        $this->members(self::A, 1, 962001);
        $this->members(self::B, 3, 962101);
        $this->members(self::C, 1, 962201);
        $this->members(self::D, 5, 962301);

        $recent = gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS);
        $old    = gmdate('Y-m-d H:i:s', time() - 8 * DAY_IN_SECONDS);
        $this->posts(self::A, [961001, 961001, 961001, 961001, 961001, 961001], $recent);
        $this->posts(self::B, [961101, 961102, 961103], $recent);
        $this->posts(self::D, array_fill(0, 10, 961301), $old);
    }

    private function members(int $groupId, int $count, int $firstUser): void
    {
        global $wpdb;
        for ($i = 0; $i < $count; $i++) {
            self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_group_members', [
                'gm_user_id' => $firstUser + $i, 'gm_group_id' => $groupId, 'gm_user_status' => 'member',
            ]), $wpdb->last_error);
        }
    }

    /** @param list<int> $authors one post per entry, by that author */
    private function posts(int $groupId, array $authors, string $dateGmt): void
    {
        global $wpdb;
        foreach ($authors as $author) {
            $postId = $this->nextPostId++;
            $this->seedFeedActivity($this->nextActId++, $postId, '1', $author);
            self::assertNotFalse($wpdb->update($wpdb->posts, ['post_date_gmt' => $dateGmt], ['ID' => $postId]), $wpdb->last_error);
            self::assertNotFalse($wpdb->insert($wpdb->postmeta, [
                'post_id' => $postId, 'meta_key' => 'peepso_group_id', 'meta_value' => (string) $groupId,
            ]), $wpdb->last_error);
        }
    }

    /**
     * wp_posts and wp_postmeta are emptied WHOLESALE, as the other discovery
     * suites do: another suite's leftover published `peepso-group` is a real
     * candidate for the list and would change the order. Member rows are
     * removed for the fixture groups only.
     */
    private function purge(): void
    {
        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->postmeta}");
        $wpdb->query("DELETE FROM {$wpdb->posts}");
        $ids = implode(',', array_keys(self::GROUPS));
        $wpdb->query("DELETE FROM {$wpdb->prefix}peepso_group_members WHERE gm_group_id IN ({$ids})");
    }
}
