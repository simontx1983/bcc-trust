<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\PeepSoActivityWriter;
use BCC\Trust\Core\Repositories\PublicIndexRepository;
use BCC\Trust\Core\Repositories\UserInfoRepository;
use BCC\Trust\Core\Services\GroupContextResolver;
use BCC\Trust\Core\Services\PublicProfileIndex;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoActivitiesTable.php';

/**
 * F-680 on REAL ROWS: the blogs section of the public sitemap index.
 *
 * Real MySQL runs PublicIndexRepository::blogsAfter()'s prefilter (the
 * shortcode, the blog module, the post type and status, bcc-core's audience
 * predicate and the shared member clauses), bcc-core's UserMetaRepository
 * for the handle check and the Blogs switch, and the REAL permalink gate,
 * FeedRankingService::canViewEach() for viewer 0, reached through the wiring
 * in Plugin::publicProfileIndex(). Doubled: PeepSo's runtime classes and the
 * session identity only (page-posts-stubs.php).
 *
 * Every rule has its own seeded blog and its own assertion: no shortcode
 * yet, a non-public audience, an author hidden from listings, an author
 * with no public handle, a moderation-hidden post (the permalink gate), an
 * author who hides Blogs on their profile, a status post, a comment, and a
 * draft. Two blogs are listed.
 *
 * The last case counts what the permalink gate costs for a page: the
 * viewer's lists once, then a fixed cost per row. A change that reads the
 * lists per row again, or makes a row dearer, fails there.
 *
 * Fixture ids live in 9680xx (users), 9681xx (posts) and 9682xx (activities)
 * and are cleaned up by id; shared tables are only ever WIDENED.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(PublicProfileIndex::class)]
#[CoversClass(PublicIndexRepository::class)]
final class PublicSitemapBlogsIntegrationTest extends TestCase
{
    /** Every fixture activity id is above this. */
    private const AFTER = 968200;

    /** ProfileSectionVisibility's Blogs key; its map is private. */
    private const BLOGS_SHOW_KEY = 'bcc_show_blogs_on_profile';

    /**
     * id => [handle, extra usermeta rows]
     *
     * @return array<int, array{0: string, 1: list<array{0: string, 1: string}>}>
     */
    private static function authors(): array
    {
        return [
            968001 => ['f680-author', []],
            968002 => ['f680-blogs-hidden', [[self::BLOGS_SHOW_KEY, '0']]],
            968003 => ['f680-unlisted', [['peepso_is_hide_profile_from_user_listing', '1']]],
            // The member-{id} fallback is not a public handle.
            968004 => ['member-968004', []],
        ];
    }

    /**
     * act id => [post id, author, module, post_type, post_status, act_access,
     *            shortcode|null, moderation-hidden?, post_date_gmt,
     *            post_modified_gmt, expected item|null, why]
     *
     * @return array<int, array{0: int, 1: int, 2: string, 3: string, 4: string, 5: int, 6: ?string, 7: bool, 8: string, 9: string, 10: ?array{path: string, updated_at: string}, 11: string}>
     */
    private static function blogs(): array
    {
        $blog   = (string) PeepSoActivityWriter::getNumericId('blog');
        $post   = 'peepso-post';
        $date   = '2026-01-10 00:00:00';

        return [
            968201 => [968101, 968001, $blog, $post, 'publish', 0, 'fxblogaa', false, '2026-02-05 00:00:00', '2026-02-02 00:00:00',
                ['path' => '/u/f680-author/post/fxblogaa', 'updated_at' => '2026-02-05T00:00:00Z'], 'public blog, access 0 as BCC writes it; the date is later'],
            968202 => [968102, 968001, $blog, $post, 'publish', 0, null, false, $date, $date, null, 'no shortcode yet'],
            968203 => [968103, 968001, $blog, $post, 'publish', 20, 'fxblogac', false, $date, $date, null, 'members-only audience'],
            968204 => [968104, 968003, $blog, $post, 'publish', 0, 'fxblogad', false, $date, $date, null, 'author hidden from listings'],
            968205 => [968105, 968004, $blog, $post, 'publish', 0, 'fxblogae', false, $date, $date, null, 'author has no public handle'],
            968206 => [968106, 968001, $blog, $post, 'publish', 0, 'fxblogaf', true, $date, $date, null, 'moderation-hidden: the permalink gate refuses it'],
            968207 => [968107, 968002, $blog, $post, 'publish', 0, 'fxblogag', false, $date, $date, null, 'author hides Blogs on their profile'],
            968208 => [968108, 968001, '1', $post, 'publish', 0, 'fxblogah', false, $date, $date, null, 'a status post, not a blog'],
            968209 => [968109, 968001, $blog, $post, 'draft', 0, 'fxblogai', false, $date, $date, null, 'draft'],
            968210 => [968110, 968001, $blog, $post, 'publish', 10, 'fxblogaj', false, '2026-02-01 00:00:00', '2026-02-03 04:05:06',
                ['path' => '/u/f680-author/post/fxblogaj', 'updated_at' => '2026-02-03T04:05:06Z'], 'public blog; modified is later'],
            968211 => [968111, 968001, $blog, 'peepso-comment', 'publish', 0, 'fxblogak', false, $date, $date, null, 'a comment, which carries its parent module'],
        ];
    }

    private bool $peepsoUsersWasOurs = false;

    private bool $activitiesWasOurs = false;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/page-posts-stubs.php';

        $GLOBALS['__bcc_current_user'] = 0;
        $GLOBALS['__bcc_test_caps']    = [];

        $this->ensureSchema();
        $this->removeFixtures();
        $this->seed();
    }

    protected function tearDown(): void
    {
        global $wpdb;

        $this->removeFixtures();
        if ($this->activitiesWasOurs) {
            $wpdb->query('DROP TABLE IF EXISTS ' . PeepSoActivitiesTable::name());
        }
        if ($this->peepsoUsersWasOurs) {
            $wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'peepso_users');
        }
        unset($GLOBALS['__bcc_current_user'], $GLOBALS['__bcc_test_caps']);
    }

    // -- which blogs are listed ---------------------------------------------

    public function testEachBlogIsListedExactlyWhenEveryRuleAllowsIt(): void
    {
        // The plugin's own wiring, so the real permalink gate is the one used.
        $page = Plugin::instance()->publicProfileIndex()->blogsAfter(self::AFTER, PublicIndexRepository::BLOGS_PAGE_MAX);
        self::assertNotNull($page);

        $expected = [];
        foreach (self::blogs() as [, , , , , , , , , , $item]) {
            if ($item !== null) {
                $expected[] = $item;
            }
        }
        self::assertSame($expected, self::ownItems($page['items']));

        $paths = array_column($page['items'], 'path');
        foreach (self::blogs() as [, , , , , , $code, , , , $item, $why]) {
            if ($item !== null || $code === null) {
                continue;
            }
            foreach ($paths as $path) {
                self::assertFalse(str_ends_with($path, '/post/' . $code), "excluded: {$why}");
            }
        }
    }

    public function testBlogsWalkInKeysetPagesAndNextAfterIsTheLastScannedId(): void
    {
        $index = Plugin::instance()->publicProfileIndex();

        // The prefilter keeps 201, 205, 206, 207 and 210: the handle check,
        // the Blogs switch and the permalink gate run after it. The first
        // page of 2 scans 201 and 205; 205's author has no public handle.
        $first = $index->blogsAfter(self::AFTER, 2);
        self::assertNotNull($first);
        self::assertSame(['/u/f680-author/post/fxblogaa'], array_column($first['items'], 'path'));
        self::assertSame(968205, $first['next_after'], 'the last SCANNED id, not the last listed one');

        // An empty page is not the end: 206 is moderation-hidden and 207's
        // author hides Blogs, so nothing is listed and the cursor still moves.
        $second = $index->blogsAfter(968205, 2);
        self::assertNotNull($second);
        self::assertSame([], $second['items']);
        self::assertSame(968207, $second['next_after']);

        // Short and non-empty: one scanned of a limit of 2, so the walk ends.
        $third = $index->blogsAfter(968207, 2);
        self::assertNotNull($third);
        self::assertSame(['/u/f680-author/post/fxblogaj'], array_column($third['items'], 'path'));
        self::assertNull($third['next_after'], 'fewer ids scanned than the limit = the end');

        // One at a time collects exactly the listed set, once each.
        $walked = [];
        $after  = self::AFTER;
        for ($guard = 0; $guard < 50; ++$guard) {
            $one = $index->blogsAfter($after, 1);
            self::assertNotNull($one);
            foreach (self::ownItems($one['items']) as $item) {
                $walked[] = $item['path'];
            }
            if ($one['next_after'] === null) {
                break;
            }
            self::assertGreaterThan($after, $one['next_after'], 'the cursor always advances');
            $after = $one['next_after'];
        }
        self::assertSame(['/u/f680-author/post/fxblogaa', '/u/f680-author/post/fxblogaj'], $walked);
    }

    // -- what the permalink gate costs per row ------------------------------

    public function testThePermalinkGateIsAskedOncePerPageAndReadsTheViewersListsOnce(): void
    {
        global $wpdb;

        $gate        = Plugin::instance()->feedRankingService();
        $batches     = [];
        $answers     = [];
        $gateQueries = 0;
        $index = new PublicProfileIndex(
            new PublicIndexRepository(new UserInfoRepository()),
            new GroupContextResolver(),
            static function (array $actIds, int $viewerId) use ($gate, $wpdb, &$batches, &$answers, &$gateQueries): array {
                $batches[]    = $actIds;
                $before       = $wpdb->queryCount;
                $answers      = $gate->canViewEach($actIds, $viewerId);
                $gateQueries += $wpdb->queryCount - $before;

                return $answers;
            }
        );

        $wpdb->resetQueryCount();
        $page  = $index->blogsAfter(self::AFTER, PublicIndexRepository::BLOGS_PAGE_MAX);
        $total = $wpdb->queryCount;
        self::assertNotNull($page);

        // The handle check and the Blogs switch run first, from one read
        // each for the whole page, so 205 and 207 never reach the gate, and
        // the gate is asked once for the rest.
        $blogs = self::blogs();
        self::assertCount(1, $batches, 'one gate call per page, not one per row');
        self::assertSame([968201, 968206, 968210], array_values(array_filter(
            $batches[0],
            static fn (int $actId): bool => isset($blogs[$actId])
        )));
        self::assertSame([968201 => true, 968206 => false, 968210 => true], array_intersect_key($answers, $blogs));

        // 2 once per page (the caution and moderation-hidden lists), then 1
        // per visible row (the activity read), 2 per refused row (the read
        // and the permalink's second look), and 1 per distinct author with
        // a visible row (bcc-core's memoized author read). 201 and 210 share
        // an author, so that last term is 1 here, not 2.
        $visible = array_keys(array_filter($answers));
        $authors = [];
        foreach ($visible as $actId) {
            $authors[isset($blogs[$actId]) ? $blogs[$actId][1] : -$actId] = true;
        }
        $bound = 2 + count($visible) + 2 * (count($answers) - count($visible)) + count($authors);

        $summary = (string) json_encode(['gate' => $gateQueries, 'bound' => $bound, 'page_total' => $total]);
        self::assertLessThanOrEqual($bound, $gateQueries, 'the viewer\'s lists are read once per page: ' . $summary);
        self::assertLessThanOrEqual(3 + $bound, $total, 'plus the prefilter, the handle read and the Blogs-switch read: ' . $summary);
    }

    // -- helpers ------------------------------------------------------------

    /**
     * This suite's items only: the shared database may hold other blogs.
     *
     * @param list<array{path: string, updated_at?: string}> $items
     * @return list<array{path: string, updated_at?: string}>
     */
    private static function ownItems(array $items): array
    {
        return array_values(array_filter(
            $items,
            static fn (array $item): bool => str_starts_with($item['path'], '/u/f680-')
        ));
    }

    private function seed(): void
    {
        global $wpdb;
        $p = $wpdb->prefix;

        foreach (self::authors() as $id => [$handle, $meta]) {
            self::assertNotFalse($wpdb->insert($wpdb->users, [
                'ID' => $id, 'user_login' => 'f680_' . $id, 'user_email' => $id . '@example.test', 'display_name' => 'F680 ' . $id,
            ]), $wpdb->last_error);
            self::assertNotFalse($wpdb->insert($wpdb->usermeta, ['user_id' => $id, 'meta_key' => 'bcc_handle', 'meta_value' => $handle]), $wpdb->last_error);
            foreach ($meta as [$key, $value]) {
                self::assertNotFalse($wpdb->insert($wpdb->usermeta, ['user_id' => $id, 'meta_key' => $key, 'meta_value' => $value]), $wpdb->last_error);
            }
            self::assertNotFalse($wpdb->insert($p . 'peepso_users', [
                'usr_id' => $id, 'usr_role' => 'member', 'usr_profile_acc' => 10,
            ]), $wpdb->last_error);
        }

        $codes = $p . 'bcc_post_shortcodes';
        foreach (self::blogs() as $actId => [$postId, $author, $module, $type, $status, $access, $code, $hidden, $dateGmt, $modifiedGmt]) {
            self::assertNotFalse($wpdb->insert($wpdb->posts, [
                'ID' => $postId, 'post_type' => $type, 'post_status' => $status, 'post_author' => $author,
                'post_name' => 'f680-' . $postId, 'post_title' => 'F680 ' . $postId,
                'post_date_gmt' => $dateGmt, 'post_modified_gmt' => $modifiedGmt,
            ]), $wpdb->last_error);
            self::assertNotFalse($wpdb->insert(PeepSoActivitiesTable::name(), [
                'act_id' => $actId, 'act_owner_id' => $author, 'act_module_id' => $module,
                'act_external_id' => $postId, 'act_access' => $access,
            ]), $wpdb->last_error);
            if ($code !== null) {
                self::assertNotFalse($wpdb->insert($codes, ['act_id' => $actId, 'short_id' => $code, 'created_at' => $dateGmt]), $wpdb->last_error);
            }
            if ($hidden) {
                self::assertTrue(Plugin::instance()->hiddenActivityRepository()->add($actId, $author, 'spam'));
            }
        }
    }

    private function removeFixtures(): void
    {
        global $wpdb;
        $p = $wpdb->prefix;

        foreach (array_keys(self::authors()) as $id) {
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->usermeta} WHERE user_id = %d", $id));
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->users} WHERE ID = %d", $id));
            $wpdb->query($wpdb->prepare("DELETE FROM {$p}peepso_users WHERE usr_id = %d", $id));
        }
        foreach (self::blogs() as $actId => [$postId, , , , , , , $hidden]) {
            if ($hidden) {
                Plugin::instance()->hiddenActivityRepository()->remove($actId);
            }
            $wpdb->query($wpdb->prepare("DELETE FROM {$p}bcc_post_shortcodes WHERE act_id = %d", $actId));
            $wpdb->query($wpdb->prepare('DELETE FROM ' . PeepSoActivitiesTable::name() . ' WHERE act_id = %d', $actId));
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE post_id = %d", $postId));
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->posts} WHERE ID = %d", $postId));
        }
    }

    /**
     * PeepSo's user and activity tables, the shortcode and moderation-hidden
     * tables, and the post columns this path reads. Created or WIDENED, never
     * narrowed: other suites share these tables.
     */
    private function ensureSchema(): void
    {
        global $wpdb;

        $users = $wpdb->prefix . 'peepso_users';
        if ((string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $users)) !== $users) {
            self::assertNotFalse($wpdb->query(
                "CREATE TABLE {$users} (
                    usr_id BIGINT UNSIGNED NOT NULL,
                    usr_role VARCHAR(20) NOT NULL DEFAULT 'member',
                    usr_profile_acc TINYINT NOT NULL DEFAULT 10,
                    PRIMARY KEY (usr_id)
                ) DEFAULT CHARSET=utf8mb4"
            ), $wpdb->last_error);
            $this->peepsoUsersWasOurs = true;
        } else {
            $this->addMissingColumns($users, ['usr_role' => "VARCHAR(20) NOT NULL DEFAULT 'member'"]);
        }

        foreach ([
            "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}peepso_blocks (
                blk_user_id BIGINT UNSIGNED NOT NULL,
                blk_blocked_id BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (blk_user_id, blk_blocked_id)
            ) DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}peepso_group_members (
                gm_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                gm_group_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                gm_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                gm_user_status VARCHAR(32) NOT NULL DEFAULT 'member',
                gm_joined DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00',
                PRIMARY KEY (gm_id)
            ) DEFAULT CHARSET=utf8mb4",
        ] as $sql) {
            self::assertNotFalse($wpdb->query($sql), 'fixture: ' . $wpdb->last_error);
        }

        if (PeepSoActivitiesTable::ensure()) {
            $this->activitiesWasOurs = true;
        }

        require_once dirname(__DIR__, 2) . '/includes/database/schema-post-shortcodes.php';
        bcc_trust_create_post_shortcodes_table();
        require_once dirname(__DIR__, 2) . '/includes/database/schema-hidden-activities.php';
        bcc_trust_create_hidden_activities_table();

        $this->addMissingColumns($wpdb->posts, [
            'post_author'       => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
            'post_content'      => 'LONGTEXT NULL',
            'post_excerpt'      => 'TEXT NULL',
            'post_date_gmt'     => "DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00'",
            'post_modified_gmt' => "DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00'",
        ]);
    }

    /** @param array<string, string> $wanted column => definition */
    private function addMissingColumns(string $table, array $wanted): void
    {
        global $wpdb;

        $existing = $wpdb->get_col($wpdb->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            $table
        ));
        self::assertSame('', (string) $wpdb->last_error, 'read columns: ' . $wpdb->last_error);
        $adds = [];
        foreach ($wanted as $column => $definition) {
            if (!in_array($column, $existing, true)) {
                $adds[] = "ADD COLUMN {$column} {$definition}";
            }
        }
        if ($adds !== []) {
            self::assertNotFalse($wpdb->query("ALTER TABLE {$table} " . implode(', ', $adds)), $wpdb->last_error);
        }
    }
}
