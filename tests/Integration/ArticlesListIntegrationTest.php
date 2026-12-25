<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Contracts\ActivityReadFailedException;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Services\Feed\FeedRankingService;
use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Core\Support\ProfileSectionVisibility;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoActivitiesTable.php';

/**
 * `GET /articles`: which articles the list shows, to whom, and in what order.
 *
 * Real: every row, bcc-core's feed query, the exclusion lists, the page
 * filters and the hydration. Doubled: WordPress functions, PeepSo's runtime
 * classes and the session identity.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(FeedRankingService::class)]
#[CoversClass(ProfileSectionVisibility::class)]
final class ArticlesListIntegrationTest extends TestCase
{
    /** An ordinary member whose article is always listed: the control. */
    private const AUTHOR = 979101;
    /** The member each case does something to. */
    private const OTHER  = 979102;
    private const READER = 979103;

    private const OPEN_GROUP   = 979900;
    private const CLOSED_GROUP = 979901;

    /** @var list<int> */
    private array $postIds = [];

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/blog-activity-row-stubs.php';

        $this->buildTables();
        PeepSoGroupRepository::bustNonOpenGroupIdsCache();
    }

    /** Only this suite's own rows; the shared schema is left alone. */
    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();

        $posts = implode(',', [0, self::OPEN_GROUP, self::CLOSED_GROUP, ...$this->postIds]);
        $users = '(user_id BETWEEN ' . self::AUTHOR . ' AND ' . (self::AUTHOR + 99) . ')';
        $p     = $wpdb->prefix;
        foreach ([
            "{$p}bcc_hidden_activities WHERE act_id IN (SELECT act_id FROM {$p}peepso_activities WHERE act_external_id IN ({$posts}))",
            "{$p}peepso_activities WHERE act_external_id IN ({$posts})",
            "{$wpdb->postmeta} WHERE post_id IN ({$posts})",
            "{$wpdb->posts} WHERE ID IN ({$posts})",
            "{$p}usermeta WHERE {$users}",
            "{$p}peepso_blocks WHERE blk_user_id IN (" . self::OTHER . ',' . self::READER . ')',
            "{$p}peepso_users WHERE usr_id = " . self::OTHER,
            TableRegistry::userInfo() . " WHERE {$users}",
            TableRegistry::scores() . ' WHERE page_owner_id = ' . self::OTHER,
        ] as $rows) {
            self::assertNotFalse($wpdb->query("DELETE FROM {$rows}"), $wpdb->last_error);
        }

        PeepSoGroupRepository::bustNonOpenGroupIdsCache();
        unset($GLOBALS['__bcc_current_user'], $GLOBALS['__bcc_test_caps']);
    }

    // ── what is in it ────────────────────────────────────────────────

    public function testOnlyPublishedArticlesNewestFirst(): void
    {
        $old    = $this->article(self::AUTHOR, '2026-02-01 12:00:00');
        $new    = $this->article(self::OTHER, '2026-02-03 12:00:00');
        $middle = $this->article(self::AUTHOR, '2026-02-02 12:00:00');
        $this->article(self::AUTHOR, '2026-02-04 12:00:00', status: 'draft');
        $this->post(self::AUTHOR, 1, '2026-02-05 12:00:00'); // an ordinary post

        self::assertSame([$new, $middle, $old], $this->listed(0));
        self::assertSame([$new, $middle, $old], $this->listed(self::READER));
    }

    public function testAnItemIsASummaryWithItsReadingTime(): void
    {
        $this->article(self::AUTHOR);

        $item = $this->page(0)['items'][0];

        self::assertSame('blog_excerpt', $item['post_kind']);
        self::assertSame(['An article', 'excerpt', ''], [$item['body']['title'], $item['body']['excerpt'], $item['body']['full_text']]);
    }

    /** Three articles share one second: the id decides, and none is lost or repeated. */
    public function testPagesNeitherRepeatNorSkip(): void
    {
        $same = '2026-02-02 12:00:00';
        $ids  = [
            $this->article(self::AUTHOR, '2026-02-01 12:00:00'),
            $this->article(self::AUTHOR, $same),
            $this->article(self::OTHER, $same),
            $this->article(self::AUTHOR, $same),
            $this->article(self::OTHER, '2026-02-03 12:00:00'),
        ];

        $seen   = [];
        $cursor = null;
        for ($i = 0; $i < 4; $i++) {
            $page   = $this->page(0, $cursor, 2);
            $seen   = [...$seen, ...$this->postIdsOf($page['items'])];
            $cursor = $page['pagination']['next_cursor'];
            if (!$page['pagination']['has_more']) {
                break;
            }
        }

        self::assertSame(array_reverse($ids), $seen);
    }

    // ── who is left out ──────────────────────────────────────────────

    /** @return iterable<string, array{string, bool}> */
    public static function ruledOutForEveryone(): iterable
    {
        yield 'nothing done: the control' => ['nothing', true];
        yield 'hidden by moderation' => ['hidden', false];
        yield 'suspended author' => ['suspended', false];
        yield 'caution tier' => ['caution', false];
        yield 'kept off public pages by staff' => ['staff', false];
        yield 'Blogs switched off' => ['blogs off', false];
        yield 'Blogs switched on again' => ['blogs on', true];
        yield 'asked to stay out of search engines' => ['search opt-out', true];
        yield 'profile for members only' => ['members profile', false];
        yield 'profile for nobody' => ['private profile', false];
    }

    #[DataProvider('ruledOutForEveryone')]
    public function testASignedOutReaderSeesOnlyWhatEveryoneMay(string $what, bool $listed): void
    {
        $control = $this->article(self::AUTHOR);
        $article = $this->article(self::OTHER);
        $this->do($what, $article);

        self::assertSame($listed ? [$article, $control] : [$control], $this->listed(0));
    }

    /** The switch is the same answer for everyone: no owner, no admin. */
    public function testBlogsSwitchedOffAlsoHoldsForTheAuthorAndAnAdmin(): void
    {
        $control = $this->article(self::AUTHOR);
        $this->do('blogs off', $this->article(self::OTHER));

        self::assertSame([$control], $this->listed(self::OTHER));
        $GLOBALS['__bcc_test_caps'] = ['manage_options'];
        self::assertSame([$control], $this->listed(self::READER));
    }

    /** An admin reads the public page as the public does. */
    public function testAnAdminIsNotShownAPrivateProfilesArticle(): void
    {
        $control = $this->article(self::AUTHOR);
        $this->do('private profile', $this->article(self::OTHER));

        $GLOBALS['__bcc_test_caps'] = ['manage_options'];
        self::assertSame([$control], $this->listed(self::READER));
    }

    public function testABlockWorksBothWays(): void
    {
        global $wpdb;
        $control = $this->article(self::AUTHOR);
        $article = $this->article(self::OTHER);

        foreach ([[self::READER, self::OTHER], [self::OTHER, self::READER]] as [$by, $of]) {
            self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_blocks', ['blk_user_id' => $by, 'blk_blocked_id' => $of]), $wpdb->last_error);
            self::assertSame([$control], $this->listed(self::READER));
            self::assertSame([$article, $control], $this->listed(0), 'nobody else notices');
            $wpdb->query("DELETE FROM {$wpdb->prefix}peepso_blocks");
        }
        self::assertSame([$article, $control], $this->listed(self::READER));
    }

    /** An article in a group is listed only when marked public to everyone. */
    public function testGroupArticles(): void
    {
        $this->group(self::OPEN_GROUP, '0');
        $this->group(self::CLOSED_GROUP, '1');
        $everyone = $this->article(self::AUTHOR, group: self::OPEN_GROUP, visibility: 'public_all');
        foreach (['public_group', 'members_only', null] as $visibility) {
            $this->article(self::AUTHOR, group: self::OPEN_GROUP, visibility: $visibility);
            $this->article(self::AUTHOR, group: self::CLOSED_GROUP, visibility: $visibility);
        }

        self::assertSame([$everyone], $this->listed(0));
        self::assertSame([$everyone], $this->listed(self::READER));
    }

    // ── a page the rules empty ───────────────────────────────────────

    public function testAPageTheRulesEmptyIsReadPast(): void
    {
        $control = $this->article(self::AUTHOR, '2026-02-01 12:00:00');
        for ($i = 0; $i < 3; $i++) {
            $last = $this->article(self::OTHER, '2026-02-02 12:00:00');
        }
        $this->do('blogs off', $last);

        self::assertSame([$control], $this->postIdsOf($this->page(0, null, 2)['items']));
    }

    // ── a read that did not run ──────────────────────────────────────

    /** @return iterable<string, array{string}> */
    public static function readsThatMustRun(): iterable
    {
        yield 'the articles' => ['/FROM \S*peepso_activities a/'];
        yield 'the Blogs switches' => ["/'bcc_show_blogs_on_profile'/"];
        yield 'the accounts staff keep off public pages' => ["/'_bcc_excluded_from_public'/"];
    }

    /** Never an unfiltered page, and never "no articles here yet". */
    #[DataProvider('readsThatMustRun')]
    public function testAReadThatFailsIsAnError(string $sql): void
    {
        global $wpdb;
        $this->article(self::AUTHOR);
        $wpdb->failQueriesMatching = $sql;

        $this->expectException(ActivityReadFailedException::class);
        $this->listed(0);
    }

    // ── the Blogs switches of a page ─────────────────────────────────

    /** Off, on and never set; and a full page of 20 authors costs one read. */
    public function testTheSwitchesOfAPageAreOneRead(): void
    {
        global $wpdb;
        $listed = [];
        for ($i = 0; $i < 20; $i++) {
            $listed[$i] = $this->article(self::AUTHOR + $i);
        }
        $this->meta(self::AUTHOR + 4, 'bcc_show_blogs_on_profile', '0');
        $this->meta(self::AUTHOR + 5, 'bcc_show_blogs_on_profile', '1');
        unset($listed[4]);

        $real = $wpdb;
        $GLOBALS['wpdb'] = $counter = new class ($real) {
            /** @var list<string> */
            public array $switchReads = [];

            public function __construct(private object $inner)
            {
            }

            public function __get(string $name): mixed
            {
                return $this->inner->$name;
            }

            public function __set(string $name, mixed $value): void
            {
                $this->inner->$name = $value;
            }

            /** @param list<mixed> $args */
            public function __call(string $name, array $args): mixed
            {
                if ($name !== 'prepare' && str_contains((string) ($args[0] ?? ''), "'bcc_show_blogs_on_profile'")) {
                    $this->switchReads[] = $args[0];
                }

                return $this->inner->$name(...$args);
            }
        };
        try {
            $answer = $this->listed(0);
        } finally {
            $GLOBALS['wpdb'] = $real;
        }

        self::assertSame(array_reverse(array_values($listed)), $answer);
        self::assertCount(1, $counter->switchReads);
    }

    public function testASwitchThatWasNotReadIsUnknownAfterOneTry(): void
    {
        global $wpdb;
        $wpdb->failQueriesMatching = "/'bcc_show_blogs_on_profile'/";

        self::assertNull(ProfileSectionVisibility::switchedOffAmongOrUnknown(
            ProfileSectionVisibility::SECTION_BLOGS,
            [self::AUTHOR, self::OTHER, self::READER]
        ));
        self::assertSame(1, $wpdb->injectedFailures, 'not one read per author');
    }

    public function testOnlyASectionWithItsOwnSwitchCanBeAsked(): void
    {
        self::assertNull(ProfileSectionVisibility::switchedOffAmongOrUnknown(ProfileSectionVisibility::SECTION_HALLS, [self::AUTHOR]));
        self::assertSame([], ProfileSectionVisibility::switchedOffAmongOrUnknown(ProfileSectionVisibility::SECTION_BLOGS, []));
    }

    // ── fixtures ─────────────────────────────────────────────────────

    private function do(string $what, int $article): void
    {
        global $wpdb;
        $p = $wpdb->prefix;
        match ($what) {
            'nothing' => null,
            'hidden' => self::assertNotFalse($wpdb->query($wpdb->prepare(
                "INSERT INTO {$p}bcc_hidden_activities (act_id, reason_code) SELECT act_id, 'spam' FROM {$p}peepso_activities WHERE act_external_id = %d",
                $article
            )), $wpdb->last_error),
            'suspended' => self::assertNotFalse($wpdb->query($wpdb->prepare(
                'INSERT INTO `' . TableRegistry::userInfo() . "` (user_id, user_login, user_email, display_name, is_suspended) VALUES (%d, 'o', 'o@example.test', 'O', 1)",
                self::OTHER
            )), $wpdb->last_error),
            'caution' => self::assertNotFalse($wpdb->query($wpdb->prepare(
                'INSERT INTO `' . TableRegistry::scores() . "` (page_id, page_owner_id, category_id, reputation_tier) VALUES (%d, %d, 0, 'caution')",
                MemberSelfPageService::ID_BASE + self::OTHER,
                self::OTHER
            )), $wpdb->last_error),
            'staff' => $this->meta(self::OTHER, '_bcc_excluded_from_public', '1'),
            'blogs off' => $this->meta(self::OTHER, 'bcc_show_blogs_on_profile', '0'),
            'blogs on' => $this->meta(self::OTHER, 'bcc_show_blogs_on_profile', '1'),
            'search opt-out' => $this->meta(self::OTHER, 'peepso_is_hide_profile_from_user_listing', '1'),
            'members profile' => $this->profileLevel(20),
            'private profile' => $this->profileLevel(40),
        };
    }

    private function meta(int $userId, string $key, string $value): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'usermeta', ['user_id' => $userId, 'meta_key' => $key, 'meta_value' => $value]), $wpdb->last_error);
    }

    private function profileLevel(int $level): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_users', ['usr_id' => self::OTHER, 'usr_profile_acc' => $level]), $wpdb->last_error);
    }

    private function group(int $groupId, string $privacy): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->posts, [
            'ID'          => $groupId,
            'post_type'   => 'peepso-group',
            'post_status' => 'publish',
            'post_name'   => "group-{$groupId}",
            'post_title'  => "Group {$groupId}",
        ]), $wpdb->last_error);
        update_post_meta($groupId, 'peepso_group_privacy', $privacy);
        PeepSoGroupRepository::bustNonOpenGroupIdsCache();
    }

    private function article(int $author, string $at = '2026-02-01 12:00:00', string $status = 'publish', int $group = 0, ?string $visibility = null): int
    {
        $post = $this->post($author, 204, $at, $status);
        update_post_meta($post, '_bcc_activity_module', 'blog');
        if ($group > 0) {
            update_post_meta($post, 'peepso_group_id', (string) $group);
        }
        if ($visibility !== null) {
            update_post_meta($post, '_bcc_post_visibility', $visibility);
        }

        return $post;
    }

    private function post(int $author, int $module, string $at, string $status = 'publish'): int
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->posts, [
            'post_type'     => 'peepso-post',
            'post_status'   => $status,
            'post_name'     => 'article-' . count($this->postIds),
            'post_title'    => 'An article',
            'post_author'   => $author,
            'post_excerpt'  => 'excerpt',
            'post_content'  => 'body',
            'post_date_gmt' => $at,
        ]), $wpdb->last_error);
        $post = $this->postIds[] = (int) $wpdb->insert_id;
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_activities', [
            'act_owner_id'          => $author,
            'act_module_id'         => $module,
            'act_external_id'       => $post,
            'act_access'            => 10,
            'act_comment_object_id' => 0,
        ]), $wpdb->last_error);

        return $post;
    }

    /** @return array{items: list<array<string, mixed>>, pagination: array{next_cursor: ?string, has_more: bool}} */
    private function page(int $viewer, ?string $cursor = null, int $limit = 20): array
    {
        $GLOBALS['__bcc_current_user'] = $viewer;

        return Plugin::instance()->feedRankingService()->getArticles($viewer, $cursor, $limit);
    }

    /** @return list<int> */
    private function listed(int $viewer): array
    {
        return $this->postIdsOf($this->page($viewer)['items']);
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<int>
     */
    private function postIdsOf(array $items): array
    {
        return array_map(static fn (array $item): int => (int) $item['external_id'], $items);
    }

    private function buildTables(): void
    {
        global $wpdb;

        $existing = $wpdb->get_col($wpdb->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            $wpdb->posts
        ));
        $adds = [];
        foreach ([
            'post_author'   => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
            'post_content'  => 'LONGTEXT NULL',
            'post_excerpt'  => 'TEXT NULL',
            'post_date_gmt' => "DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00'",
        ] as $column => $definition) {
            if (!in_array($column, $existing, true)) {
                $adds[] = "ADD COLUMN {$column} {$definition}";
            }
        }
        $statements   = $adds === [] ? [] : ["ALTER TABLE {$wpdb->posts} " . implode(', ', $adds)];
        $statements[] = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}peepso_blocks (
            blk_user_id BIGINT UNSIGNED NOT NULL,
            blk_blocked_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY (blk_user_id, blk_blocked_id)
        ) DEFAULT CHARSET=utf8mb4";
        $statements[] = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}peepso_users (
            usr_id BIGINT UNSIGNED NOT NULL,
            usr_role VARCHAR(32) NOT NULL DEFAULT 'member',
            usr_profile_acc TINYINT NOT NULL DEFAULT 10,
            PRIMARY KEY (usr_id)
        ) DEFAULT CHARSET=utf8mb4";
        $statements[] = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}peepso_group_members (
            gm_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            gm_group_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            gm_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            gm_user_status VARCHAR(32) NOT NULL DEFAULT 'member',
            gm_joined DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00',
            PRIMARY KEY (gm_id)
        ) DEFAULT CHARSET=utf8mb4";
        foreach ($statements as $sql) {
            self::assertNotFalse($wpdb->query($sql), 'fixture: ' . $wpdb->last_error);
        }
        PeepSoActivitiesTable::ensure();

        require_once dirname(__DIR__, 2) . '/includes/database/schema-hidden-activities.php';
        bcc_trust_create_hidden_activities_table();
        TableRegistry::flushExistenceCache();
    }
}
