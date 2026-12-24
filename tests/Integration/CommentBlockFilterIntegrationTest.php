<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoActivitiesTable.php';
require_once __DIR__ . '/PeepSoBlocksTableFixture.php';

/**
 * Which comments and replies a reader's blocks leave out, against real SQL on
 * both engines. Both directions, in all three orders, and inside the
 * statement: a page is full while there is more, and its cursor continues
 * where it ended.
 *
 * The post's comment count is the number of comments its reader is shown. A
 * reply to a comment that is left out stays.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(CommentRepository::class)]
final class CommentBlockFilterIntegrationTest extends TestCase
{
    use PeepSoBlocksTableFixture;

    private const VIEWER   = 979001;
    private const BLOCKED  = 979002; // VIEWER blocked them
    private const BLOCKER  = 979003; // they blocked VIEWER
    private const OTHER    = 979004;
    private const STRANGER = 979005; // someone else's blocks

    private const PARENT = 979100;
    private const FIRST  = 979200; // comment n: act and post id FIRST + n

    /** Comment n's author, oldest first. */
    private const AUTHORS = [
        self::OTHER, self::BLOCKED, self::OTHER, self::BLOCKER, self::BLOCKED, self::OTHER,
        self::VIEWER, self::BLOCKER, self::BLOCKED, self::OTHER, self::OTHER, self::BLOCKER,
    ];

    private CommentRepository $repo;
    private int $newest = 0;

    protected function setUp(): void
    {
        global $wpdb;

        PeepSoActivitiesTable::ensure();
        $this->ensurePeepSoBlocksTable();
        $this->widenPosts();
        $this->clean();

        foreach ([self::VIEWER, self::BLOCKED, self::BLOCKER, self::OTHER] as $user) {
            self::assertNotFalse($wpdb->insert($wpdb->users, ['ID' => $user, 'user_login' => 'u' . $user, 'display_name' => 'U' . $user]), $wpdb->last_error);
        }
        // Half an hour off the full hour, so no score changes during a test.
        $this->newest = time() - 86400 - 1800;
        foreach (self::AUTHORS as $n => $author) {
            $this->comment($n, $author);
        }
        // Stokes that order Top and Relevant differently from New, with ties.
        foreach ([1 => 3, 2 => 3, 3 => 5, 5 => 1, 9 => 2] as $n => $stokes) {
            for ($i = 1; $i <= $stokes; $i++) {
                self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_trust_stokes', ['act_id' => self::FIRST + $n, 'user_id' => 979900 + $i]), $wpdb->last_error);
            }
        }

        $this->seedBlock(self::VIEWER, self::BLOCKED);
        $this->seedBlock(self::BLOCKER, self::VIEWER);
        $this->seedBlock(self::STRANGER, self::OTHER); // not the reader's

        $this->repo = new CommentRepository();
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->clean();
        $this->removePeepSoBlocksTable();
    }

    /** @return iterable<string, array{string}> */
    public static function sorts(): iterable
    {
        yield 'new' => [CommentRepository::SORT_NEW];
        yield 'top' => [CommentRepository::SORT_TOP];
        yield 'relevant' => [CommentRepository::SORT_RELEVANT];
    }

    #[DataProvider('sorts')]
    public function testBothDirectionsAreLeftOutAndTheOrderIsKept(string $sort): void
    {
        $everything = $this->ids($this->page($sort, 0, 50));
        self::assertCount(count(self::AUTHORS), $everything, 'control: 0 leaves nothing out');
        self::assertSame($everything, $this->ids($this->page($sort, self::OTHER, 50)), 'nor does a reader with no blocks of their own');

        $kept = array_values(array_filter(
            $everything,
            static fn (int $act): bool => !in_array(self::AUTHORS[$act - self::FIRST], [self::BLOCKED, self::BLOCKER], true)
        ));
        self::assertCount(6, $kept, 'the reader\'s own comment among them');

        self::assertSame($kept, $this->ids($this->page($sort, self::VIEWER, 50)));
    }

    #[DataProvider('sorts')]
    public function testPagesStayFullAndTheCursorContinues(string $sort): void
    {
        $all   = $this->ids($this->page($sort, self::VIEWER, 50));
        $sizes = [];
        $seen  = [];
        $last  = null;
        do {
            $rows    = $this->page($sort, self::VIEWER, 4, $last);
            $sizes[] = count($rows);
            $seen    = array_merge($seen, $this->ids($rows));
            $last    = $rows === [] ? null : $rows[count($rows) - 1];
        } while ($last !== null && count($sizes) < 10);

        self::assertSame([4, 2, 0], $sizes, 'full while there is more');
        self::assertSame($all, $seen, 'nothing twice, nothing missing');
    }

    public function testReplyCountsCountWhatTheThreadShows(): void
    {
        $parent = self::FIRST;       // OTHER's
        $hidden = self::FIRST + 1;   // BLOCKED's
        foreach ([2 => $parent, 3 => $parent, 4 => $parent, 5 => $hidden] as $n => $to) {
            update_post_meta(self::FIRST + $n, CommentRepository::PARENT_META_KEY, (string) $to);
        }

        self::assertSame([$parent => 3, $hidden => 1], $this->counts([$parent, $hidden], 0));
        self::assertSame([$parent => 1, $hidden => 1], $this->counts([$parent, $hidden], self::VIEWER));

        $reply = array_values(array_filter(
            $this->page(CommentRepository::SORT_NEW, self::VIEWER, 50),
            static fn (object $row): bool => (int) $row->act_id === self::FIRST + 5
        ));
        self::assertCount(1, $reply, 'a reply to a comment that is left out stays');
        self::assertSame($hidden, (int) $reply[0]->parent_act_id);
    }

    /** Whatever is stored, a comment's reply count is the number of rows of its thread that answer it. */
    public function testAReplyCountIsTheNumberOfRowsThatAnswerIt(): void
    {
        global $wpdb;
        [$first, $second] = [self::FIRST, self::FIRST + 1];
        $key = CommentRepository::PARENT_META_KEY;

        foreach ([2, 3, 4, 5, 6, 7, 10] as $n) { // 3, 7: BLOCKER's; 4: BLOCKED's
            update_post_meta(self::FIRST + $n, $key, (string) $first);
        }
        update_post_meta(self::FIRST + 8, $key, (string) $second);
        update_post_meta(self::FIRST + 9, '_bcc_other', (string) $first); // not a reply
        // 5 answers two comments, 6 the same one twice.
        foreach ([5 => $second, 6 => $first] as $n => $to) {
            self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => self::FIRST + $n, 'meta_key' => $key, 'meta_value' => (string) $to]), $wpdb->last_error);
        }
        self::assertNotFalse($wpdb->update($wpdb->posts, ['post_status' => 'trash'], ['ID' => self::FIRST + 2]), $wpdb->last_error);
        // Without its activity row a comment is in no thread.
        self::assertSame(1, $wpdb->delete(PeepSoActivitiesTable::name(), ['act_id' => self::FIRST + 10]), $wpdb->last_error);

        $expected = [
            0             => [$first => 6, $second => 2], // 3, 4, 5, 6 twice, 7; 5, 8
            self::OTHER   => [$first => 6, $second => 2],
            self::VIEWER  => [$first => 3, $second => 1], // 5, 6 twice; 5
            self::BLOCKED => [$first => 4, $second => 2], // without 6, the viewer's
        ];
        foreach ($expected as $viewer => $counts) {
            $shown = array_count_values(array_filter(array_map(
                static fn (object $row): int => (int) $row->parent_act_id,
                $this->page(CommentRepository::SORT_NEW, $viewer, 50)
            )));
            ksort($shown);
            self::assertSame($counts, $shown, "the thread, viewer {$viewer}");
            self::assertSame($counts, $this->counts([$first, $second, self::FIRST + 11], $viewer), "the counts, viewer {$viewer}");
        }
        self::assertSame([$second => 2], $this->counts([$second], 0), 'only the comments asked about');
    }

    public function testRepliesAreCountedInTheirOwnThread(): void
    {
        global $wpdb;
        update_post_meta(self::FIRST + 2, CommentRepository::PARENT_META_KEY, (string) self::FIRST);
        update_post_meta(self::FIRST + 5, CommentRepository::PARENT_META_KEY, (string) self::FIRST);
        self::assertSame([self::FIRST => 2], $this->counts([self::FIRST], 0), 'control');

        self::assertNotFalse($wpdb->update(PeepSoActivitiesTable::name(), ['act_comment_object_id' => self::PARENT + 1], ['act_id' => self::FIRST + 5]), $wpdb->last_error);

        self::assertSame([self::FIRST => 1], $this->counts([self::FIRST], 0));
        self::assertSame([], $this->repo->replyCountsByParentActIds(0, [self::FIRST], 0), 'no post, no thread');
    }

    public function testAPostsCountIsWhatItsThreadShows(): void
    {
        global $wpdb;

        foreach ([0 => 12, self::OTHER => 12, self::VIEWER => 6, self::BLOCKED => 11, self::BLOCKER => 11] as $viewer => $expected) {
            self::assertCount($expected, $this->page(CommentRepository::SORT_NEW, $viewer, 50), "the thread, viewer {$viewer}");
            $wpdb->resetQueryCount();
            self::assertSame([self::PARENT => $expected], $this->repo->countsByParentPostIds([self::PARENT, self::PARENT + 1], $viewer), "the count, viewer {$viewer}");
            self::assertSame(1, $wpdb->queryCount);
        }
        self::assertSame([self::PARENT => 12], $this->repo->countsByParentPostIds([self::PARENT]), 'nobody\'s blocks unless asked for');
    }

    /** A comment whose author's account is gone is not listed, so no count has it either. */
    public function testACommentWithoutAnAccountIsNeitherListedNorCounted(): void
    {
        global $wpdb;
        foreach ([2, 4, 5] as $n) { // OTHER's, BLOCKED's, OTHER's
            update_post_meta(self::FIRST + $n, CommentRepository::PARENT_META_KEY, (string) self::FIRST);
        }
        self::assertSame([self::FIRST => 3], $this->counts([self::FIRST], 0), 'control');
        self::assertSame([self::PARENT => 12], $this->repo->countsByParentPostIds([self::PARENT]), 'control');

        self::assertSame(1, $wpdb->delete($wpdb->users, ['ID' => self::BLOCKED]), $wpdb->last_error); // wrote 3 comments

        // [comments shown, replies to the first one]
        foreach ([0 => [9, 2], self::OTHER => [9, 2], self::VIEWER => [6, 2]] as $viewer => [$comments, $replies]) {
            self::assertCount($comments, $this->page(CommentRepository::SORT_NEW, $viewer, 50), "the thread, viewer {$viewer}");
            self::assertSame([self::PARENT => $comments], $this->repo->countsByParentPostIds([self::PARENT], $viewer), "the count, viewer {$viewer}");
            self::assertSame([self::FIRST => $replies], $this->counts([self::FIRST], $viewer), "the replies, viewer {$viewer}");
        }

        self::assertNotFalse($wpdb->query("DELETE FROM {$wpdb->users} WHERE ID BETWEEN 979001 AND 979099"), $wpdb->last_error);
        self::assertSame([], $this->page(CommentRepository::SORT_NEW, 0, 50));
        self::assertSame([], $this->repo->countsByParentPostIds([self::PARENT]));
        self::assertSame([], $this->counts([self::FIRST], 0));
    }

    /** Blocks that cannot be read: no number, never one the thread would not show. */
    public function testACountThatCannotBeReadIsNoCount(): void
    {
        global $wpdb;
        $wpdb->failQueriesMatching = '/peepso_blocks/';

        self::assertSame([], $this->repo->countsByParentPostIds([self::PARENT], self::VIEWER));
        self::assertSame([self::PARENT => 12], $this->repo->countsByParentPostIds([self::PARENT], 0), 'control: only the blocks failed');
    }

    public function testTheFilterIsNoStatementOfItsOwn(): void
    {
        global $wpdb;

        foreach ([1, 50] as $limit) {
            $wpdb->resetQueryCount();
            $this->page(CommentRepository::SORT_NEW, self::VIEWER, $limit);
            self::assertSame(1, $wpdb->queryCount, "a page of {$limit}");
        }
    }

    /** @return iterable<string, array{string}> */
    public static function failures(): iterable
    {
        yield 'the database reports it' => ['failQueriesMatching'];
        yield 'the read never ran' => ['failSilentlyMatching'];
    }

    #[DataProvider('failures')]
    public function testAReadThatDidNotRunThrows(string $fault): void
    {
        global $wpdb;
        $this->page(CommentRepository::SORT_NEW, 0, 50); // rows a silent failure would leave behind
        $wpdb->{$fault} = '/act_comment_object_id/';

        $this->expectException(RepositoryReadFailure::class);
        $this->page(CommentRepository::SORT_NEW, self::VIEWER, 50);
    }

    // ── fixture ──────────────────────────────────────────────────────

    /** @return list<object> */
    private function page(string $sort, int $hideBlockedFor, int $limit, ?object $after = null): array
    {
        $key = $after === null ? null : (string) match ($sort) {
            CommentRepository::SORT_NEW => $after->posted_at,
            CommentRepository::SORT_TOP => $after->stoke_total,
            default                     => $after->relevance_score,
        };

        return $this->repo->listByParentPostId(self::PARENT, $sort, $key, $after === null ? null : (int) $after->act_id, $limit, $hideBlockedFor);
    }

    /**
     * @param list<object> $rows
     * @return list<int>
     */
    private function ids(array $rows): array
    {
        return array_map(static fn (object $row): int => (int) $row->act_id, $rows);
    }

    /**
     * @param list<int> $acts
     * @return array<int, int>
     */
    private function counts(array $acts, int $hideBlockedFor): array
    {
        $counts = $this->repo->replyCountsByParentActIds(self::PARENT, $acts, $hideBlockedFor);
        ksort($counts);

        return $counts;
    }

    private function comment(int $n, int $author): void
    {
        global $wpdb;
        $id = self::FIRST + $n;
        self::assertNotFalse($wpdb->insert($wpdb->posts, [
            'ID' => $id, 'post_type' => 'peepso-comment', 'post_status' => 'publish', 'post_author' => $author,
            'post_excerpt' => 'comment ' . $n, 'post_date_gmt' => gmdate('Y-m-d H:i:s', $this->newest - count(self::AUTHORS) + $n),
        ]), $wpdb->last_error);
        self::assertNotFalse($wpdb->insert(PeepSoActivitiesTable::name(), [
            // The row's owner is someone else: the author is the post's.
            'act_id' => $id, 'act_external_id' => $id, 'act_module_id' => '1', 'act_owner_id' => self::STRANGER,
            'act_comment_object_id' => self::PARENT, 'act_comment_module_id' => 1,
        ]), $wpdb->last_error);
    }

    /** The shared wp_posts, with the columns this statement reads. */
    private function widenPosts(): void
    {
        global $wpdb;
        $existing = $wpdb->get_col($wpdb->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            $wpdb->posts
        ));
        foreach (['post_excerpt' => 'TEXT NULL', 'post_date_gmt' => "DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00'"] as $column => $definition) {
            if (!in_array($column, $existing, true)) {
                self::assertNotFalse($wpdb->query("ALTER TABLE {$wpdb->posts} ADD COLUMN {$column} {$definition}"), $wpdb->last_error);
            }
        }
    }

    /** Only this suite's own rows. */
    private function clean(): void
    {
        global $wpdb;
        $acts = PeepSoActivitiesTable::name();
        foreach ([
            "{$wpdb->users} WHERE ID BETWEEN 979001 AND 979099",
            "{$wpdb->posts} WHERE ID BETWEEN 979100 AND 979299",
            "{$wpdb->postmeta} WHERE post_id BETWEEN 979100 AND 979299",
            "{$acts} WHERE act_id BETWEEN 979100 AND 979299",
            "{$wpdb->prefix}bcc_trust_stokes WHERE act_id BETWEEN 979100 AND 979299",
        ] as $rows) {
            self::assertNotFalse($wpdb->query("DELETE FROM {$rows}"), $wpdb->last_error);
        }
    }
}
