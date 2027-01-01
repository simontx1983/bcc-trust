<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Contracts\ActivityReadFailedException;
use BCC\Core\Log\Logger;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Services\Feed\FeedRankingService;
use BCC\Trust\Core\Services\FeedColdStartService;
use BCC\Trust\Core\Services\MemberSelfPageService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoActivitiesTable.php';

/**
 * The line under a recently active member on an empty feed follows the same
 * viewer rules as that member's own activity list, on real rows. With nothing
 * to show it is the neutral line; a read that failed is reported, never shown
 * as the neutral line.
 *
 * Real: posts, activities, groups, memberships, blocks, profile levels, the
 * hidden list and bcc-core's queries. Doubled: PeepSo's runtime classes and
 * the session (album-photo-audience-stubs.php).
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(FeedColdStartService::class)]
#[CoversClass(FeedRankingService::class)]
final class RecentLineFollowsViewerRulesIntegrationTest extends TestCase
{
    private const AUTHOR   = 5401;
    private const OTHER    = 5402;
    private const MEMBER   = 5403; // in both groups
    private const OUTSIDER = 5404; // signed in, in no group
    private const BLOCKER  = 5405; // blocks the author
    private const GUEST    = 0;
    private const USERS    = [self::AUTHOR, self::OTHER, self::MEMBER, self::OUTSIDER, self::BLOCKER];

    private const G_CLOSED = 95401;
    private const G_SECRET = 95402;

    /** A stored record (review, claim) that is not there. */
    private const NO_RECORD = 99999999;

    private const NEUTRAL = 'Recently on the floor.';
    private const STATUS  = 'POSTED a status';
    private const PHOTO   = 'POSTED a photo';

    /** The activity query (bcc-core getActivities()). */
    private const ACTIVITY_READ = '/SELECT DISTINCT a\.act_id/';

    private int $clock = 0;

    /** @var list<int> */
    private array $hiddenActIds = [];

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/album-photo-audience-stubs.php';

        $GLOBALS['__bcc_actions']   = [];
        $GLOBALS['__bcc_test_caps'] = [];
        Logger::reset();

        $this->buildTables();
        $this->removeFixtures();

        foreach ([self::G_CLOSED => '1', self::G_SECRET => '2'] as $groupId => $privacy) {
            $this->insert('posts', [
                'ID' => $groupId, 'post_type' => 'peepso-group', 'post_status' => 'publish',
                'post_name' => 'g-' . $groupId, 'post_title' => 'Group ' . $groupId, 'post_author' => 0,
            ]);
            $this->insert('postmeta', ['post_id' => $groupId, 'meta_key' => 'peepso_group_privacy', 'meta_value' => $privacy]);
            $this->insert('peepso_group_members', ['gm_group_id' => $groupId, 'gm_user_id' => self::MEMBER, 'gm_user_status' => 'member']);
        }
        $this->insert('peepso_blocks', ['blk_user_id' => self::BLOCKER, 'blk_blocked_id' => self::AUTHOR]);
        PeepSoGroupRepository::bustNonOpenGroupIdsCache();
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $this->removeFixtures();
        delete_option(ReputationRepository::CAUTION_LAST_GOOD_OPTION);
        PeepSoGroupRepository::bustNonOpenGroupIdsCache();
        unset($GLOBALS['__bcc_current_user'], $GLOBALS['__bcc_test_caps']);
    }

    // ── one post, by who may see it ─────────────────────────────────────

    /** @return array<string, array{0: array<string, mixed>, 1: list<int>}> the post, and who gets its line */
    public static function posts(): array
    {
        $everyone = [self::GUEST, self::OUTSIDER, self::MEMBER, self::AUTHOR];

        return [
            'for everybody'                       => [[], $everyone],
            'for signed-in members'               => [['access' => 20], [self::OUTSIDER, self::MEMBER, self::AUTHOR]],
            'for "only me"'                       => [['access' => 40], [self::AUTHOR]],
            'in a closed community'               => [['group' => self::G_CLOSED, 'visibility' => 'members_only'], []],
            'in a secret community'               => [['group' => self::G_SECRET, 'visibility' => 'members_only'], []],
            'in a closed one, no level stored'    => [['group' => self::G_CLOSED], []],
            'shared with all before it was closed' => [['group' => self::G_CLOSED, 'visibility' => 'public_all', 'privacyAtPost' => '0'], []],
            'shared with all from a closed one'   => [['group' => self::G_CLOSED, 'visibility' => 'public_all', 'privacyAtPost' => '1'], $everyone],
            'hidden by staff'                     => [['hidden' => true], []],
            'a draft'                             => [['status' => 'draft'], []],
        ];
    }

    /**
     * @param array<string, mixed> $post
     * @param list<int> $shownTo
     */
    #[DataProvider('posts')]
    public function testTheLineComesOnlyFromAPostTheViewerMaySee(array $post, array $shownTo): void
    {
        $this->post($post);

        foreach ([self::GUEST, self::OUTSIDER, self::MEMBER, self::AUTHOR, self::BLOCKER] as $viewer) {
            $expected = in_array($viewer, $shownTo, true) ? self::PHOTO : self::NEUTRAL;
            self::assertSame($expected, $this->line($viewer), "viewer {$viewer}");
            self::assertSame($expected === self::PHOTO, $this->listHasPosts($viewer), "the activity list agrees, viewer {$viewer}");
        }
    }

    /** The profile's own level narrows its posts, as on the activity list. */
    public function testAPostOnAMembersOnlyProfileGivesAGuestNoLine(): void
    {
        $this->post([]);
        $this->insert('peepso_users', ['usr_id' => self::AUTHOR, 'usr_profile_acc' => 20]);

        self::assertSame(self::NEUTRAL, $this->line(self::GUEST));
        self::assertSame(self::PHOTO, $this->line(self::OUTSIDER));
    }

    public function testASuspendedMemberHasNoLine(): void
    {
        $this->post([]);
        self::assertSame(self::PHOTO, $this->line(self::GUEST), 'control');

        $this->suspend(self::AUTHOR);

        self::assertSame(self::NEUTRAL, $this->line(self::GUEST));
        self::assertSame(self::NEUTRAL, $this->line(self::OUTSIDER));
        self::assertFalse($this->listHasPosts(self::GUEST), 'the activity list agrees');
    }

    /** A member on the caution list is left out of other members' lists, not of their own. */
    public function testAMemberOnTheCautionListHasNoLineForOthers(): void
    {
        $this->post([]);
        $this->insert('bcc_trust_page_scores', [
            'page_id' => MemberSelfPageService::ID_BASE + self::AUTHOR, 'category_id' => 0, 'page_owner_id' => self::AUTHOR,
            'total_score' => 10.0, 'reputation_tier' => 'risky', 'last_calculated_at' => '2020-01-01 00:00:00',
        ]);

        foreach ([self::GUEST, self::OUTSIDER] as $viewer) {
            self::assertSame(self::NEUTRAL, $this->line($viewer), "viewer {$viewer}");
            self::assertFalse($this->listHasPosts($viewer), "the activity list agrees, viewer {$viewer}");
        }
        $this->assertLineAndListGive(self::PHOTO, 'photo', [self::AUTHOR]);
    }

    /** Articles are left out where the member hides them, so the older post gives the line. */
    public function testAHiddenArticleIsPassedOver(): void
    {
        $this->post(['module' => 1]);
        $this->post(['module' => 204]);
        $this->insert('usermeta', ['user_id' => self::AUTHOR, 'meta_key' => 'bcc_show_blogs_on_profile', 'meta_value' => '0']);

        $this->assertLineAndListGive(self::STATUS, 'status', [self::GUEST, self::OUTSIDER]);
        $this->assertLineAndListGive(self::NEUTRAL, 'blog_excerpt', [self::AUTHOR]);
    }

    // ── which post ──────────────────────────────────────────────────────

    public function testTheNewestVisiblePostGivesTheLine(): void
    {
        $this->post(['module' => 1]);
        self::assertSame(self::STATUS, $this->line(self::GUEST), 'control');

        $this->post(['access' => 40]);
        self::assertSame(self::STATUS, $this->line(self::GUEST), 'the newer one is not for a guest');
        self::assertSame(self::PHOTO, $this->line(self::AUTHOR));

        $this->post([]);
        self::assertSame(self::PHOTO, $this->line(self::GUEST));
    }

    /** Reviews and articles have no line of their own; they are not skipped for an older post. */
    public function testANewestPostWithoutALineOfItsOwnGivesTheNeutralLine(): void
    {
        $this->post(['module' => 1]);
        $this->post(['module' => 204]);

        self::assertSame(self::NEUTRAL, $this->line(self::GUEST));
    }

    // ── one test per kind of post the list leaves out: with nothing older
    //    the line is neutral, else the next visible post gives it ─────────

    /** The activity read itself (bcc-core getActivities()) leaves these out, before any page filter. */
    public function testAPostInACommunityIsPassedOver(): void
    {
        $this->post(['module' => 1, 'group' => self::G_CLOSED, 'visibility' => 'members_only']);
        $this->post(['module' => 1, 'group' => self::G_SECRET, 'visibility' => 'members_only']);

        $this->assertPassedOver([self::GUEST, self::OUTSIDER, self::MEMBER]);
    }

    public function testARemovedReviewIsPassedOver(): void
    {
        $this->post(['module' => 202, 'record' => self::NO_RECORD]);

        $this->assertPassedOver([self::GUEST, self::OUTSIDER, self::AUTHOR]);
    }

    public function testAPageClaimThatEndedIsPassedOver(): void
    {
        $this->post(['module' => 201, 'record' => self::NO_RECORD]);

        $this->assertPassedOver([self::GUEST, self::OUTSIDER, self::AUTHOR]);
    }

    public function testAPageClaimIsPassedOverForEverybodyButTheMember(): void
    {
        $this->post(['module' => 201, 'record' => $this->verifiedClaim()]);

        $this->assertPassedOver([self::GUEST, self::OUTSIDER]);
        $this->assertLineAndListGive(self::NEUTRAL, 'page_claim', [self::AUTHOR]);
    }

    public function testAWatchPostFollowsTheMembersWatchlistSwitch(): void
    {
        $this->post(['module' => 200]);
        $this->assertLineAndListGive(self::NEUTRAL, 'watch_batch', [self::GUEST]);

        $this->insert('usermeta', ['user_id' => self::AUTHOR, 'meta_key' => 'bcc_privacy_watching_hidden', 'meta_value' => '1']);
        UserMetaRepository::forget(self::AUTHOR);

        $this->assertPassedOver([self::GUEST, self::OUTSIDER]);
        $this->assertLineAndListGive(self::NEUTRAL, 'watch_batch', [self::AUTHOR]);
    }

    public function testAPlainRepostCountsOnlyWhereItsOriginalMayBeSeen(): void
    {
        $this->post(['module' => 1, 'repostOf' => $this->post(['author' => self::OTHER, 'access' => 20]), 'text' => '']);

        $this->assertPassedOver([self::GUEST]);
        $this->assertLineAndListGive(self::STATUS, 'status', [self::OUTSIDER, self::AUTHOR]);
    }

    /** With the member's own words it is a post of its own, whatever became of the original. */
    public function testARepostWithOwnWordsCountsAlsoWhereItsOriginalMayNotBeSeen(): void
    {
        $this->post(['module' => 1, 'repostOf' => $this->post(['author' => self::OTHER, 'access' => 20]), 'text' => 'My own words']);

        $this->assertLineAndListGive(self::STATUS, 'status', [self::GUEST, self::OUTSIDER, self::AUTHOR]);
    }

    public function testARepostOfAMemberTheViewerBlocksIsPassedOver(): void
    {
        $this->post(['module' => 1, 'repostOf' => $this->post(['author' => self::OTHER]), 'text' => '']);
        $this->insert('peepso_blocks', ['blk_user_id' => self::OUTSIDER, 'blk_blocked_id' => self::OTHER]);

        $this->assertPassedOver([self::OUTSIDER]);
        $this->assertLineAndListGive(self::STATUS, 'status', [self::GUEST]);
    }

    public function testARepostOfASuspendedMembersPostIsPassedOver(): void
    {
        $this->post(['module' => 1, 'repostOf' => $this->post(['author' => self::OTHER]), 'text' => '']);
        $this->assertLineAndListGive(self::STATUS, 'status', [self::GUEST, self::OUTSIDER]);

        $this->suspend(self::OTHER);
        $this->assertPassedOver([self::GUEST, self::OUTSIDER]);
    }

    /** The list calls it a GIF; the line keeps the word of the stored post. */
    public function testAGifKeepsTheLineOfAStatus(): void
    {
        $this->post(['module' => 1, 'gif' => 'https://media.giphy.com/media/abc/giphy.gif']);

        $this->assertLineAndListGive(self::STATUS, 'gif', [self::GUEST, self::OUTSIDER, self::AUTHOR]);
    }

    public function testAMemberWithoutPostsHasTheNeutralLine(): void
    {
        self::assertSame(self::NEUTRAL, $this->line(self::OUTSIDER));
    }

    // ── several members, and the cost ───────────────────────────────────

    public function testEveryMemberGetsTheirOwnLine(): void
    {
        $this->post(['access' => 40]);
        $this->post(['module' => 1, 'author' => self::OTHER]);
        $this->post([]);

        $GLOBALS['__bcc_current_user'] = self::OUTSIDER;
        $lines = $this->lines([self::AUTHOR, self::OTHER], self::OUTSIDER);

        self::assertSame([self::AUTHOR => self::PHOTO, self::OTHER => self::STATUS], $lines);
    }

    /** What one more member adds: that member's posts. Never the settings, the viewer's lists or a page filter once more. */
    public function testOneMoreMemberAddsOnlyThatMembersPosts(): void
    {
        global $wpdb;
        foreach ([self::AUTHOR, self::OTHER, self::MEMBER, self::OUTSIDER] as $member) {
            $this->post(['author' => $member]);
        }

        $GLOBALS['__bcc_current_user'] = self::GUEST;
        $this->lines([self::AUTHOR], self::GUEST); // the viewer's lists are now remembered
        $cost = [];
        // Members nobody has asked about yet, so nothing of theirs is remembered.
        foreach ([[self::OTHER], [self::MEMBER, self::OUTSIDER]] as $members) {
            $wpdb->resetQueryCount();
            $this->lines($members, self::GUEST);
            $cost[] = $wpdb->queryCount;
        }

        // One activity read, and one read of the post's meta: this suite's
        // get_post_meta() asks per post, WordPress once for all posts.
        self::assertSame(2, $cost[1] - $cost[0], json_encode($cost));
    }

    // ── a read that failed ──────────────────────────────────────────────

    /** The exact block check over the posts found, after the viewer's own lists were read. */
    public function testAPageFilterThatCouldNotBeReadIsReported(): void
    {
        global $wpdb;
        $this->post([]);
        self::assertSame(self::PHOTO, $this->line(self::OUTSIDER), 'control');
        $wpdb->failQueriesMatching = '/^\s*SELECT blk_user_id, blk_blocked_id/';

        $this->expectException(ActivityReadFailedException::class);
        $this->line(self::OUTSIDER);
    }

    public function testAFailedActivityReadIsReported(): void
    {
        global $wpdb;
        $this->post([]);
        $wpdb->failQueriesMatching = self::ACTIVITY_READ;

        $this->expectException(ActivityReadFailedException::class);
        $this->line(self::GUEST);
    }

    /** The viewer's own list of blocks, read before any post. */
    public function testABlockListThatCouldNotBeReadIsReported(): void
    {
        global $wpdb;
        $this->post([]);
        $wpdb->failQueriesMatching = '/peepso_blocks/';

        $this->expectException(ActivityReadFailedException::class);
        $this->line(self::OUTSIDER);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function line(int $viewer): string
    {
        $GLOBALS['__bcc_current_user'] = $viewer;

        return $this->lines([self::AUTHOR], $viewer)[self::AUTHOR];
    }

    /**
     * @param list<int> $members
     * @return array<int, string>
     */
    private function lines(array $members, int $viewer): array
    {
        return (new \ReflectionMethod(FeedColdStartService::class, 'recentActions'))
            ->invoke(Plugin::instance()->feedColdStartService(), $members, $viewer);
    }

    /** @param list<int> $viewers */
    private function assertLineAndListGive(string $line, string $kindOnTop, array $viewers): void
    {
        foreach ($viewers as $viewer) {
            $GLOBALS['__bcc_current_user'] = $viewer;
            $list = Plugin::instance()->feedRankingService()->getActivityForAuthor(self::AUTHOR, $viewer)['items'];
            self::assertSame($kindOnTop, $list[0]['post_kind'] ?? null, "precondition: the list, viewer {$viewer}");
            self::assertSame($line, $this->line($viewer), "viewer {$viewer}");
        }
    }

    /**
     * Nothing is left to show, then an older photo is.
     *
     * @param list<int> $viewers
     */
    private function assertPassedOver(array $viewers): void
    {
        foreach ($viewers as $viewer) {
            self::assertFalse($this->listHasPosts($viewer), "precondition: the list, viewer {$viewer}");
            self::assertSame(self::NEUTRAL, $this->line($viewer), "nothing older, viewer {$viewer}");
        }
        $this->post(['older' => true]);
        $this->assertLineAndListGive(self::PHOTO, 'photo', $viewers);
    }

    private function suspend(int $member): void
    {
        $this->statement(
            'INSERT INTO `' . TableRegistry::userInfo() . "` (user_id, user_login, user_email, display_name, is_suspended)
             VALUES ({$member}, 'recent-line', 'recent-line@example.test', 'Recent Line', 1)"
        );
    }

    private function verifiedClaim(): int
    {
        return $this->insert('bcc_onchain_claims', [
            'user_id' => self::AUTHOR, 'entity_type' => 'page', 'entity_id' => 95499,
            'wallet_address' => 'cosmos1recentline', 'chain_id' => 1, 'claim_role' => 'operator', 'status' => 'verified',
        ]);
    }

    private function listHasPosts(int $viewer): bool
    {
        $GLOBALS['__bcc_current_user'] = $viewer;

        return Plugin::instance()->feedRankingService()->getActivityForAuthor(self::AUTHOR, $viewer)['items'] !== [];
    }

    /**
     * @param array<string, mixed> $post
     * @return int the activity id
     */
    private function post(array $post): int
    {
        $this->clock++;
        $author = $post['author'] ?? self::AUTHOR;
        $postId = $this->insert('posts', [
            'post_type'     => 'peepso-post',
            'post_status'   => $post['status'] ?? 'publish',
            'post_name'     => 'p-' . $this->clock,
            'post_title'    => '',
            'post_author'   => $author,
            'post_excerpt'  => '',
            'post_content'  => $post['text'] ?? 'text ' . $this->clock,
            'post_date_gmt' => gmdate('Y-m-d H:i:s', strtotime('2026-03-01 00:00:00') + ($post['older'] ?? false ? -1 : 1) * $this->clock * 60),
        ]);
        foreach ([
            'peepso_group_id'                => $post['group'] ?? null,
            '_bcc_post_visibility'           => $post['visibility'] ?? null,
            '_bcc_post_group_privacy_at_post' => $post['privacyAtPost'] ?? null,
            '_bcc_activity_sidecar_id'       => $post['record'] ?? null,
            'peepso_giphy'                   => $post['gif'] ?? null,
        ] as $key => $value) {
            if ($value !== null) {
                $this->insert('postmeta', ['post_id' => $postId, 'meta_key' => $key, 'meta_value' => (string) $value]);
            }
        }
        $actId = $this->insert('peepso_activities', [
            'act_owner_id'          => $author,
            'act_module_id'         => $post['module'] ?? 4,
            'act_external_id'       => $postId,
            'act_access'            => $post['access'] ?? 10,
            'act_comment_object_id' => 0,
            'act_repost_id'         => $post['repostOf'] ?? 0,
        ]);
        if ($post['hidden'] ?? false) {
            self::assertTrue(Plugin::instance()->hiddenActivityRepository()->add($actId, self::OUTSIDER, 'spam'));
            $this->hiddenActIds[] = $actId;
        }

        return $actId;
    }

    /** @param array<string, scalar> $row */
    private function insert(string $table, array $row): int
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->prefix . $table, $row), "{$table} fixture: {$wpdb->last_error}");

        return (int) $wpdb->insert_id;
    }

    private function statement(string $sql): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->query($sql), 'fixture: ' . $wpdb->last_error);
    }

    /** Only this suite's rows, by their own ids; the shared schema is left alone. */
    private function removeFixtures(): void
    {
        global $wpdb;
        foreach ($this->hiddenActIds as $actId) {
            Plugin::instance()->hiddenActivityRepository()->remove($actId);
        }
        $this->hiddenActIds = [];

        $p      = $wpdb->prefix;
        $users  = implode(',', self::USERS);
        $groups = self::G_CLOSED . ',' . self::G_SECRET;
        foreach ([
            "DELETE FROM {$wpdb->postmeta} WHERE post_id IN (SELECT ID FROM {$wpdb->posts} WHERE post_author IN ({$users}) OR ID IN ({$groups}))",
            "DELETE FROM {$p}peepso_activities WHERE act_owner_id IN ({$users})",
            "DELETE FROM {$wpdb->posts} WHERE post_author IN ({$users}) OR ID IN ({$groups})",
            "DELETE FROM {$p}peepso_group_members WHERE gm_user_id IN ({$users})",
            "DELETE FROM {$p}peepso_blocks WHERE blk_user_id IN ({$users})",
            "DELETE FROM {$p}peepso_users WHERE usr_id IN ({$users})",
            "DELETE FROM {$p}bcc_onchain_claims WHERE user_id IN ({$users})",
            "DELETE FROM {$p}bcc_trust_page_scores WHERE page_owner_id IN ({$users})",
            "DELETE FROM {$wpdb->usermeta} WHERE user_id IN ({$users})",
            'DELETE FROM `' . TableRegistry::userInfo() . "` WHERE user_id IN ({$users})",
        ] as $sql) {
            $this->statement($sql);
        }
    }

    private function buildTables(): void
    {
        global $wpdb;

        $this->addMissingColumns($wpdb->posts, [
            'post_author'   => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
            'post_content'  => 'LONGTEXT NULL',
            'post_excerpt'  => 'TEXT NULL',
            'post_date_gmt' => "DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00'",
        ]);

        $p = $wpdb->prefix;
        foreach ([
            "{$p}peepso_blocks (
                blk_user_id BIGINT UNSIGNED NOT NULL,
                blk_blocked_id BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (blk_user_id, blk_blocked_id))",
            "{$p}peepso_users (
                usr_id BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (usr_id))",
            "{$p}peepso_group_members (
                gm_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                gm_group_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                gm_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                gm_user_status VARCHAR(32) NOT NULL DEFAULT 'member',
                gm_joined DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00',
                PRIMARY KEY (gm_id))",
        ] as $table) {
            $this->statement("CREATE TABLE IF NOT EXISTS {$table} DEFAULT CHARSET=utf8mb4");
        }
        // Another suite may have left this table in its own shorter form.
        $this->addMissingColumns($p . 'peepso_users', [
            'usr_role'        => "VARCHAR(32) NOT NULL DEFAULT 'member'",
            'usr_profile_acc' => 'TINYINT NOT NULL DEFAULT 10',
        ]);
        PeepSoActivitiesTable::ensure();

        require_once dirname(__DIR__, 2) . '/includes/database/schema-hidden-activities.php';
        bcc_trust_create_hidden_activities_table();
    }

    /** @param array<string, string> $columns name => definition */
    private function addMissingColumns(string $table, array $columns): void
    {
        global $wpdb;

        $existing = $wpdb->get_col($wpdb->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            $table
        ));
        foreach (array_diff_key($columns, array_flip($existing)) as $column => $definition) {
            $this->statement("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
        }
    }
}
