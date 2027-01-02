<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Feed\FeedItemNormalizer;
use BCC\Core\Repositories\PeepSoHashtagRepository;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\HiddenActivityRepository;
use BCC\Trust\Core\Repositories\PeepSoActivityWriter;
use BCC\Trust\Core\Repositories\PublicExclusionRepository;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\REST\HashtagsEndpoint;
use BCC\Trust\Core\Services\MemberSelfPageService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/FeedActivityFixture.php';

/**
 * F-168 on REAL ROWS: GET /hashtags/trending counts only posts anyone can
 * see. PeepSo's `ht_count` counts every published post (secret-group,
 * members-only, private), so a tag used only in hidden posts was listed, and
 * a mixed tag's count included the hidden ones.
 *
 * Real MySQL runs bcc-core's recount (PeepSoHashtagRepository::
 * getTrendingPubliclyVisible) against seeded posts, activities, post-meta,
 * PeepSo users and the hashtag table; the assertion is on what comes back.
 *
 * ⚠ Requires bcc-core with getTrendingPubliclyVisible(), resolved from the
 * adjacent checkout the harness autoloads.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PublicTrendingHashtagsIntegrationTest extends TestCase
{
    use FeedActivityFixture;

    private const PUBLIC_AUTHOR  = 968101;
    private const PRIVATE_AUTHOR = 968102;
    private const GROUP          = 968900; // and the two ids after it

    private const HIDDEN = 'f168hiddenonly';
    private const MIXED  = 'f168mixedtag';
    private const PLAIN  = 'f168plaintag';

    private bool $usersWasOurs    = false;
    private bool $hashtagsWasOurs = false;

    /** @var list<int> */
    private array $seededUsers = [];

    /** @var list<string> */
    private array $seededTags = [];

    private int $nextId = 968200;

    protected function setUp(): void
    {
        delete_transient(PeepSoHashtagRepository::PUBLIC_CACHE_KEY);
        delete_transient(PeepSoHashtagRepository::PUBLIC_CACHE_KEY_FEEDS);
        $this->ensureTables();

        $this->seedUser(self::PUBLIC_AUTHOR, 10);
        $this->seedUser(self::PRIVATE_AUTHOR, 40);

        // PeepSo's counters say all three are hot; HIDDEN is the hottest.
        $this->seedTag(self::HIDDEN, 900003);
        $this->seedTag(self::MIXED, 900002);
        $this->seedTag(self::PLAIN, 900001);

        // Published and open, so what hides a post below is its own marker.
        foreach ([self::GROUP, self::GROUP + 1, self::GROUP + 2] as $groupId) {
            $this->seedGroup('0', $groupId);
        }

        // HIDDEN: every post hidden from an anonymous viewer, one way each.
        $this->post('#' . self::HIDDEN . ' for the members of a group', group: self::GROUP, visibility: 'members_only');
        $this->post('#' . self::HIDDEN . ' group post, no visibility meta', group: self::GROUP);
        $this->post('#' . self::HIDDEN . ' members only', access: 20);
        $this->post('#' . self::HIDDEN . ' written on somebody\'s profile', access: PeepSoActivityWriter::ACCESS_MEMBERS, module: FeedItemNormalizer::PROFILE_POST_MODULE_ID);
        $this->post('#' . self::HIDDEN . ' private post', access: 40);
        $this->post('#' . self::HIDDEN . ' by a private profile', author: self::PRIVATE_AUTHOR);
        $this->post('#' . self::HIDDEN . ' a draft', status: 'draft');

        // MIXED: three public posts, three hidden.
        $this->post('plain public #' . self::MIXED);
        $this->post("tab-led\t#" . self::MIXED . "\nsyndicated from a group", group: self::GROUP, visibility: 'public_all');
        $this->post('#' . self::MIXED . ' written with act_access 0', access: 0);
        $this->post('#' . self::MIXED . ' in the group only', group: self::GROUP, visibility: 'public_group');
        $this->post('#' . self::MIXED . ' private', access: 40);
        $this->post('#' . self::MIXED . ' private profile', author: self::PRIVATE_AUTHOR);

        // PLAIN: one public post (after a NBSP), plus near-misses that are not the tag.
        $this->post("hello\u{00A0}#" . self::PLAIN);
        $this->post('#' . self::PLAIN . 'x is another tag');
        $this->post('no-space#' . self::PLAIN . ' is not a hashtag');
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        delete_transient(PeepSoHashtagRepository::PUBLIC_CACHE_KEY);
        delete_transient(PeepSoHashtagRepository::PUBLIC_CACHE_KEY_FEEDS);
        if ($this->feedsLoaded) {
            $ours = implode(',', [0, ...array_column($this->seededActivities, 0)]);
            $wpdb->query("DELETE FROM {$wpdb->prefix}bcc_hidden_activities WHERE act_id IN ({$ours})");
            foreach ($this->seededUsers as $userId) {
                $wpdb->delete(TableRegistry::userInfo(), ['user_id' => $userId]);
                $wpdb->delete($wpdb->usermeta, ['user_id' => $userId]);
                $wpdb->delete(TableRegistry::scores(), ['page_owner_id' => $userId]);
            }
        }
        $this->removeFeedActivities();
        foreach ($this->seededGroups as $groupId) {
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE post_id = %d", $groupId));
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->posts} WHERE ID = %d", $groupId));
        }
        foreach ($this->seededTags as $tag) {
            $wpdb->delete($wpdb->prefix . 'peepso_hashtags', ['ht_name' => $tag]);
        }
        foreach ($this->seededUsers as $userId) {
            $wpdb->delete($wpdb->prefix . 'peepso_users', ['usr_id' => $userId]);
        }
        if ($this->hashtagsWasOurs) {
            $wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'peepso_hashtags');
        }
        if ($this->usersWasOurs) {
            $wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'peepso_users');
        }
    }

    /** @return array<string, int> ours only: the shared harness may hold other tags */
    private static function ourTrending(): array
    {
        $out = [];
        foreach (PeepSoHashtagRepository::getTrendingPubliclyVisible(20) as $row) {
            if (in_array($row->ht_name, [self::HIDDEN, self::MIXED, self::PLAIN], true)) {
                $out[$row->ht_name] = $row->ht_count;
            }
        }
        return $out;
    }

    public function testATagUsedOnlyInHiddenPostsIsNotTrending(): void
    {
        self::assertArrayNotHasKey(self::HIDDEN, self::ourTrending());
    }

    public function testAMixedTagCountsOnlyItsPublicPosts(): void
    {
        $trending = self::ourTrending();

        self::assertSame(3, $trending[self::MIXED] ?? null, 'plain + public_all group post + act_access 0; the three hidden ones are not counted');
        self::assertSame(1, $trending[self::PLAIN] ?? null, "PeepSo's match: NBSP is a space, '#tagx' and 'x#tag' are not the tag");
        self::assertSame([self::MIXED, self::PLAIN], array_keys($trending), 'ranked by the public count, not ht_count');
    }

    public function testOneHiddenActivityRowHidesThePost(): void
    {
        global $wpdb;

        $postId = $this->post('#' . self::PLAIN . ' backed by a public AND a private activity row');
        self::assertSame(2, self::ourTrending()[self::PLAIN] ?? null, 'anti-vacuity: with only its public row the post counts');

        // A second activity row for the SAME post, private. seedFeedActivity()
        // refuses an existing post id, so this row is inserted directly and
        // registered for teardown under a post id the fixture already owns.
        $actId = $this->nextId++;
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_activities', [
            'act_id' => $actId, 'act_module_id' => '1', 'act_external_id' => $postId, 'act_owner_id' => self::PUBLIC_AUTHOR, 'act_access' => 40,
        ]), $wpdb->last_error);
        $this->seededActivities[] = [$actId, $postId];
        delete_transient(PeepSoHashtagRepository::PUBLIC_CACHE_KEY);

        self::assertSame(1,self::ourTrending()[self::PLAIN] ?? null, 'a post with any non-public activity row is not counted');
    }

    /** A post carrying its group and visibility meta TWICE is still one post (no join fan-out inside the SUM). */
    public function testDuplicateGroupAndVisibilityMetaCountThePostOnce(): void
    {
        global $wpdb;

        $postId = $this->post('#' . self::PLAIN . ' with duplicated meta', group: self::GROUP + 1, visibility: 'public_all');
        foreach ([['peepso_group_id', (string) (self::GROUP + 2)], ['_bcc_post_visibility', 'public_all']] as [$key, $value]) {
            self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $postId, 'meta_key' => $key, 'meta_value' => $value]), $wpdb->last_error);
        }

        self::assertSame(2, self::ourTrending()[self::PLAIN] ?? null, 'the NBSP post + this one, once: not 1 + 2×2 join rows');
    }

    /**
     * F-23 / Gate 12 (the narrow rule, GroupSyndicationGate): in a group that
     * is NOW secret, a public_all post made while it was open is not counted,
     * nor is one with no record; one made public_all while the group was
     * ALREADY non-open still counts.
     */
    public function testANowSecretGroupDropsItsOldPostsButKeepsDeliberateSyndication(): void
    {
        $group = $this->seedGroup('2');

        $this->post('#' . self::PLAIN . ' made while the group was open', group: $group, visibility: 'public_all', privacyAtPost: '0');
        $this->post('#' . self::PLAIN . ' written before the record existed', group: $group, visibility: 'public_all');
        $this->post('#' . self::PLAIN . ' made public_all while already secret', group: $group, visibility: 'public_all', privacyAtPost: '2');

        self::assertSame(2, self::ourTrending()[self::PLAIN] ?? null, 'the NBSP post + the deliberate one; the other two are not counted');
    }

    /**
     * The feed's range ladder: an effective level below 10 is public. Both
     * the post's act_access AND the author's profile level must be below 10
     * for the stricter-of-the-two to land there; `= 10` dropped this post.
     */
    public function testAnEffectiveLevelBelowTenIsPublic(): void
    {
        $author = $this->nextId++;
        $this->seedUser($author, 5);
        $this->post('#' . self::PLAIN . ' stray levels below 10', author: $author, access: 5);

        self::assertSame(2, self::ourTrending()[self::PLAIN] ?? null);
    }

    // ── the count follows the feeds ────────────────────────────────────

    /** @return iterable<string, array{0: string, 1: bool}> */
    public static function whatTheFeedsLeaveOut(): iterable
    {
        yield 'nothing done: the control' => ['nothing', true];
        yield 'a hidden post'             => ['hidden', false];
        yield 'a suspended author'        => ['suspended', false];
        yield 'a caution-tier author'     => ['caution', false];
        yield 'an author banned in PeepSo' => ['banned', false];
        yield 'an author whose ban is over' => ['ban over', true];
    }

    /**
     * Through the REAL route, the real exclusion lists and the real tag
     * feed: for a signed-out reader the tag's count and its feed agree.
     */
    #[DataProvider('whatTheFeedsLeaveOut')]
    public function testTheCountAndTheTagFeedAgree(string $what, bool $counted): void
    {
        $this->loadTheFeeds();
        $author = $this->nextId++;
        $this->seedUser($author, 10);
        $this->seedTag('trendagree', 900004);
        $this->post('one of two #trendagree');
        $post = $this->post('the other #trendagree', author: $author);
        $this->do($what, $post, $author);

        self::assertSame($counted ? 2 : 1, self::routeTrending()['trendagree'] ?? null);
        $feed = array_map(static fn (array $item): int => (int) $item['external_id'], Plugin::instance()->feedRankingService()->getTagFeed(0, 'trendagree')['items']);
        self::assertSame($counted, in_array($post, $feed, true), 'the tag feed');
        self::assertCount($counted ? 2 : 1, $feed);
    }

    /** A tag with no post left in the feeds is not listed. */
    #[DataProvider('whatTheFeedsLeaveOut')]
    public function testATagWithNothingLeftToSeeIsNotTrending(string $what, bool $counted): void
    {
        $this->loadTheFeeds();
        $author = $this->nextId++;
        $this->seedUser($author, 10);
        $this->seedTag('trendonly', 900004);
        $this->do($what, $this->post('the only #trendonly', author: $author), $author);

        self::assertSame($counted ? 1 : null, self::routeTrending()['trendonly'] ?? null);
    }

    /** The feeds read the hidden list earlier in this request, then another request hid the post. */
    public function testAHideSinceTheFeedsReadTheirListIsNotCounted(): void
    {
        $this->loadTheFeeds();
        $this->seedTag('trendlate', 900004);
        $this->post('one of two #trendlate');
        $post = $this->post('the other #trendlate');
        $act  = $this->seededActivities[count($this->seededActivities) - 1][0];
        $before = Plugin::instance()->feedRankingService()->viewerExclusions(0)->hiddenActivityIds();
        self::assertNotContains($act, $before);
        $this->do('hidden', $post, self::PUBLIC_AUTHOR);
        self::assertSame($before, Plugin::instance()->feedRankingService()->viewerExclusions(0)->hiddenActivityIds(), 'the cached list, from before the hide');

        self::assertSame(1, self::routeTrending()['trendlate'] ?? null);
    }

    /** An account staff keep off public surfaces is not counted, as the signed-out home feed leaves it out. */
    public function testAnAccountKeptOffPublicSurfacesIsNotCounted(): void
    {
        global $wpdb;
        $this->loadTheFeeds();
        $author = $this->nextId++;
        $this->seedUser($author, 10);
        $this->seedTag('trendstaff', 900004);
        $this->post('one of two #trendstaff');
        $this->post('the other #trendstaff', author: $author);
        self::assertNotFalse($wpdb->insert($wpdb->usermeta, ['user_id' => $author, 'meta_key' => PublicExclusionRepository::META_KEY, 'meta_value' => PublicExclusionRepository::META_ON]), $wpdb->last_error);

        self::assertSame(1, self::routeTrending()['trendstaff'] ?? null);
    }

    /** @return iterable<string, array{0: string}> */
    public static function readsThatFail(): iterable
    {
        yield 'the suspended members'                => ['/WHERE is_suspended = 1/'];
        yield 'the members banned in PeepSo'         => ["/usr_role = 'ban'/"];
        yield 'the limited-reach authors'            => ["/reputation_tier IN \\('caution', 'risky'\\)/"];
        yield 'the hidden posts'                     => ['/bcc_hidden_activities WHERE act_id </'];
        yield 'the accounts kept off public surfaces' => ['/_bcc_excluded_from_public/'];
    }

    /**
     * One list can't be read: nothing is counted and nothing is stored, even
     * though the feeds have an older hidden and limited-reach list to serve.
     */
    #[DataProvider('readsThatFail')]
    public function testAnUnreadableListIsNotCountedAsNobody(string $read): void
    {
        global $wpdb;
        $this->loadTheFeeds();

        foreach ([HiddenActivityRepository::LAST_GOOD_OPTION, ReputationRepository::CAUTION_LAST_GOOD_OPTION] as $option) {
            update_option($option, ['ids' => [], 'read_at' => microtime(true), 'hash' => md5('')], false);
        }

        $wpdb->failQueriesMatching = $read;
        self::assertSame(503, (new HashtagsEndpoint())->trending(new \WP_REST_Request(['limit' => 20]))->get_status(), 'not an empty list');
        self::assertGreaterThan(0, $wpdb->injectedFailures, 'the fault really hit the read');
        self::assertFalse(get_transient(PeepSoHashtagRepository::PUBLIC_CACHE_KEY_FEEDS));

        $wpdb->clearFaultInjection();
        self::assertSame(3, self::routeTrending()[self::MIXED] ?? null, 'the next try counts');
    }

    /** @return array<string, int> what the route answers, by tag */
    private static function routeTrending(): array
    {
        $answer = (new HashtagsEndpoint())->trending(new \WP_REST_Request(['limit' => 20]))->get_data();

        return array_column($answer['data']['items'], 'count', 'tag');
    }

    private function do(string $what, int $postId, int $author): void
    {
        global $wpdb;
        if ($what === 'ban over') {
            self::assertNotFalse($wpdb->insert($wpdb->usermeta, ['user_id' => $author, 'meta_key' => 'peepso_ban_user_date', 'meta_value' => (string) (time() - 60)]), $wpdb->last_error);
        }
        $sql = match ($what) {
            'nothing' => null,
            'banned', 'ban over' => $wpdb->prepare("UPDATE {$wpdb->prefix}peepso_users SET usr_role = 'ban' WHERE usr_id = %d", $author),
            'hidden' => $wpdb->prepare(
                "INSERT INTO {$wpdb->prefix}bcc_hidden_activities (act_id, reason_code) SELECT act_id, 'spam' FROM {$wpdb->prefix}peepso_activities WHERE act_external_id = %d",
                $postId
            ),
            'suspended' => $wpdb->prepare(
                'INSERT INTO `' . TableRegistry::userInfo() . "` (user_id, user_login, user_email, display_name, is_suspended) VALUES (%d, 'o', 'o@example.test', 'O', 1)",
                $author
            ),
            'caution' => $wpdb->prepare(
                'INSERT INTO `' . TableRegistry::scores() . "` (page_id, page_owner_id, category_id, reputation_tier) VALUES (%d, %d, 0, 'caution')",
                MemberSelfPageService::ID_BASE + $author,
                $author
            ),
        };
        if ($sql !== null) {
            self::assertSame(1, $wpdb->query($sql), $wpdb->last_error);
        }
    }

    /** What the feeds need beyond this suite's own tables, as ArticlesListIntegrationTest builds it. */
    private function loadTheFeeds(): void
    {
        global $wpdb;
        require_once dirname(__DIR__) . '/Stubs/blog-activity-row-stubs.php';
        require_once dirname(__DIR__, 2) . '/includes/database/schema-hidden-activities.php';
        bcc_trust_create_hidden_activities_table();
        TableRegistry::flushExistenceCache();
        $this->feedsLoaded = true;
        self::assertNotFalse($wpdb->query(
            "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}peepso_blocks (
                blk_user_id BIGINT UNSIGNED NOT NULL,
                blk_blocked_id BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (blk_user_id, blk_blocked_id)
            ) DEFAULT CHARSET=utf8mb4"
        ), $wpdb->last_error);
    }

    // ── fixtures ───────────────────────────────────────────────────────

    private bool $feedsLoaded = false;

    /** @var list<int> */
    private array $seededGroups = [];

    /** A `peepso-group` post with the given `peepso_group_privacy` (what the strict non-open lookup reads). */
    private function seedGroup(string $privacy, ?int $groupId = null): int
    {
        global $wpdb;

        $groupId ??= $this->nextId++;
        if ((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID = %d", $groupId)) > 0) {
            self::markTestSkipped("{$wpdb->posts}.ID={$groupId} already exists; refusing to overwrite a real row");
        }
        self::assertNotFalse($wpdb->insert($wpdb->posts, ['ID' => $groupId, 'post_type' => 'peepso-group', 'post_status' => 'publish']), $wpdb->last_error);
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $groupId, 'meta_key' => 'peepso_group_privacy', 'meta_value' => $privacy]), $wpdb->last_error);
        $this->seededGroups[] = $groupId;
        return $groupId;
    }

    private function post(
        string $content,
        int $author = self::PUBLIC_AUTHOR,
        int $access = 10,
        int $group = 0,
        ?string $visibility = null,
        string $status = 'publish',
        ?string $privacyAtPost = null,
        int $module = 1
    ): int {
        global $wpdb;

        $postId = $this->nextId++;
        $this->seedFeedActivity($this->nextId++, $postId, (string) $module, $author);
        self::assertNotFalse($wpdb->update($wpdb->posts, ['post_content' => $content, 'post_status' => $status], ['ID' => $postId]), $wpdb->last_error);
        $this->setAccessOfLastActivity($access);

        if ($group > 0) {
            self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $postId, 'meta_key' => 'peepso_group_id', 'meta_value' => (string) $group]), $wpdb->last_error);
        }
        if ($privacyAtPost !== null) {
            self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $postId, 'meta_key' => '_bcc_post_group_privacy_at_post', 'meta_value' => $privacyAtPost]), $wpdb->last_error);
        }
        if ($visibility !== null) {
            self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $postId, 'meta_key' => '_bcc_post_visibility', 'meta_value' => $visibility]), $wpdb->last_error);
        }
        return $postId;
    }

    private function setAccessOfLastActivity(int $access): void
    {
        global $wpdb;
        $last = $this->seededActivities[count($this->seededActivities) - 1];
        self::assertNotFalse($wpdb->update($wpdb->prefix . 'peepso_activities', ['act_access' => $access], ['act_id' => $last[0]]), $wpdb->last_error);
    }

    private function seedUser(int $userId, int $profileAccess): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'peepso_users';
        if ((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE usr_id = %d", $userId)) > 0) {
            self::markTestSkipped("{$table}.usr_id={$userId} already exists; refusing to overwrite a real row");
        }
        self::assertNotFalse($wpdb->insert($table, ['usr_id' => $userId, 'usr_profile_acc' => $profileAccess]), $wpdb->last_error);
        $this->seededUsers[] = $userId;
    }

    private function seedTag(string $name, int $count): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'peepso_hashtags';
        if ((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE ht_name = %s", $name)) > 0) {
            self::markTestSkipped("{$table}.ht_name={$name} already exists");
        }
        self::assertNotFalse($wpdb->insert($table, ['ht_name' => $name, 'ht_count' => $count]), $wpdb->last_error);
        $this->seededTags[] = $name;
    }

    private function ensureTables(): void
    {
        global $wpdb;

        $users = $wpdb->prefix . 'peepso_users';
        if ((string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $users)) !== $users) {
            self::assertNotFalse($wpdb->query(
                "CREATE TABLE {$users} (
                    usr_id BIGINT UNSIGNED NOT NULL,
                    usr_role VARCHAR(32) NOT NULL DEFAULT 'member',
                    usr_profile_acc TINYINT NOT NULL DEFAULT 10,
                    PRIMARY KEY (usr_id)
                ) DEFAULT CHARSET=utf8mb4"
            ), $wpdb->last_error);
            $this->usersWasOurs = true;
        }

        $tags = $wpdb->prefix . 'peepso_hashtags';
        if ((string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $tags)) !== $tags) {
            self::assertNotFalse($wpdb->query(
                "CREATE TABLE {$tags} (
                    ht_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    ht_name VARCHAR(64) NOT NULL,
                    ht_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
                    PRIMARY KEY (ht_id)
                ) DEFAULT CHARSET=utf8mb4"
            ), $wpdb->last_error);
            $this->hashtagsWasOurs = true;
        }

        // The shared wp_posts may predate post_content; widen only if missing.
        $has = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s',
            $wpdb->posts,
            'post_content'
        ));
        if ($has === 0) {
            self::assertNotFalse($wpdb->query("ALTER TABLE {$wpdb->posts} ADD COLUMN post_content LONGTEXT NULL"), $wpdb->last_error);
        }
    }
}
