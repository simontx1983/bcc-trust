<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Repositories\Tests;

use BCC\Trust\Core\Repositories\PostEngagementRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * F-346 read side — the BATCHED repost reads answer a whole feed page in one
 * statement each, with the SAME definitions as their single-act twins.
 *
 * Asserted on the prepared SQL and its bound arguments (a real $wpdb is
 * replaced by a recorder, as {@see PostEngagementRepostCountSqlTest} does):
 *
 *   - plain = empty `post_content`, quote = non-empty, both on a published
 *     post, exactly as `repostCount()` / `quoteCount()` / `viewerReposts()`;
 *   - one statement and one `%d` per id, never a statement per id;
 *   - a read that failed is null, never an empty map ("nobody reposted");
 *   - more ids than the cap is refused (null), not silently truncated.
 */
#[CoversClass(PostEngagementRepository::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PostEngagementBatchedRepostReadsTest extends TestCase
{
    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/repost-count-stubs.php';

        global $wpdb;
        $wpdb = new class {
            public string $prefix = 'wp_';
            public string $posts  = 'wp_posts';
            /** @var list<string> */
            public array $prepared = [];
            /** @var list<list<mixed>> */
            public array $args = [];
            /** @var list<object> rows the data statement answers with */
            public array $rows = [];
            public bool $fails = false;
            public string $last_error = '';
            /** @var mixed */
            public $last_result = [];

            /** @param mixed ...$args */
            public function prepare(string $sql, ...$args): string
            {
                $this->prepared[] = $sql;
                $this->args[]     = $args;

                return $sql;
            }

            /** @param string $sql @return int|false */
            public function query($sql)
            {
                if (str_contains((string) $sql, 'SHOW TABLES LIKE')) {
                    $this->last_error  = '';
                    $this->last_result = [(object) ['Tables_in_wp' => 'wp_peepso_activities']];

                    return 1;
                }
                if ($this->fails) {
                    return false;
                }
                $this->last_error  = '';
                $this->last_result = $this->rows;

                return count($this->rows);
            }

            /** @param string $sql @return mixed */
            public function get_var($sql)
            {
                return str_contains((string) $sql, 'SHOW TABLES LIKE') ? 'wp_peepso_activities' : null;
            }
        };
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb = null;
    }

    private static function sql(): string
    {
        global $wpdb;
        $data = array_values(array_filter($wpdb->prepared, static fn(string $s): bool => !str_contains($s, 'SHOW TABLES')));

        return (string) preg_replace('/\s+/', ' ', trim((string) end($data)));
    }

    /** @return list<mixed> */
    private static function args(): array
    {
        global $wpdb;

        return (array) end($wpdb->args);
    }

    private static function statements(): int
    {
        global $wpdb;

        return count($wpdb->prepared);
    }

    public function testTheLinkReadIsOneStatementWithOnePlaceholderPerId(): void
    {
        global $wpdb;
        $wpdb->rows = [(object) ['act_id' => '20', 'act_repost_id' => '10', 'is_plain' => '1']];

        $out = PostEngagementRepository::repostLinksFor([20, 21, 22, 20]);

        self::assertSame([20 => ['root' => 10, 'plain' => true]], $out);
        self::assertStringContainsString('a.act_id IN (%d, %d, %d)', self::sql());
        self::assertStringContainsString('a.act_repost_id > 0', self::sql());
        self::assertSame([20, 21, 22], self::args(), 'duplicates collapse, order kept');
        self::assertSame(1, substr_count(implode('|', $wpdb->prepared), 'act_repost_id > 0'));
    }

    public function testAQuoteIsNotPlain(): void
    {
        global $wpdb;
        $wpdb->rows = [(object) ['act_id' => '21', 'act_repost_id' => '10', 'is_plain' => '0']];

        self::assertSame([21 => ['root' => 10, 'plain' => false]], PostEngagementRepository::repostLinksFor([21]));
    }

    public function testThePlainFlagIsTheSameEmptyContentRuleTheCountUses(): void
    {
        PostEngagementRepository::repostLinksFor([20]);

        self::assertStringContainsString("(p.post_content = '') AS is_plain", self::sql());
    }

    public function testRepostCountsAreDistinctMembersOfPlainRepostsPerRoot(): void
    {
        global $wpdb;
        $wpdb->rows = [(object) ['root_id' => '10', 'n' => '3']];

        $out = PostEngagementRepository::repostCountsFor([10, 11]);

        self::assertSame([10 => 3, 11 => 0], $out, 'a root nobody reposted is 0, present');
        $sql = self::sql();
        self::assertStringContainsString('COUNT(DISTINCT a.act_owner_id)', $sql);
        self::assertStringContainsString("p.post_content = ''", $sql);
        self::assertStringContainsString("p.post_status = 'publish'", $sql);
        self::assertStringContainsString('GROUP BY a.act_repost_id', $sql);
        self::assertSame([10, 11], self::args());
    }

    public function testQuoteCountsAreARawTotalOfNonEmptyContent(): void
    {
        global $wpdb;
        $wpdb->rows = [(object) ['root_id' => '10', 'n' => '5']];

        $out = PostEngagementRepository::quoteCountsFor([10]);

        self::assertSame([10 => 5], $out);
        $sql = self::sql();
        self::assertStringContainsString('COUNT(*)', $sql);
        self::assertStringNotContainsString('DISTINCT', $sql);
        self::assertStringContainsString("p.post_content <> ''", $sql);
        self::assertStringContainsString("p.post_status = 'publish'", $sql);
    }

    public function testTheViewerReadFindsPlainRepostsOfTheOwnerOnly(): void
    {
        global $wpdb;
        $wpdb->rows = [(object) ['root_id' => '10']];

        $out = PostEngagementRepository::viewerRepostedRootsFor([10, 11], 7);

        self::assertSame([10 => true], $out);
        $sql = self::sql();
        self::assertStringContainsString('a.act_repost_id IN (%d, %d)', $sql);
        self::assertStringContainsString('a.act_owner_id = %d', $sql);
        self::assertStringContainsString("p.post_content = ''", $sql, 'a member who only quoted is not "reposted"');
        self::assertSame([10, 11, 7], self::args(), 'owner id is bound last, after the ids');
    }

    public function testAFailedReadIsNullNeverAnEmptyAnswer(): void
    {
        global $wpdb;
        $wpdb->fails = true;

        self::assertNull(PostEngagementRepository::repostLinksFor([20]));
        self::assertNull(PostEngagementRepository::repostCountsFor([10]));
        self::assertNull(PostEngagementRepository::quoteCountsFor([10]));
        self::assertNull(PostEngagementRepository::viewerRepostedRootsFor([10], 7));
    }

    public function testNoIdsMeansNoStatement(): void
    {
        self::assertSame([], PostEngagementRepository::repostLinksFor([]));
        self::assertSame([], PostEngagementRepository::repostCountsFor([0, -3]));
        self::assertSame([], PostEngagementRepository::quoteCountsFor([]));
        self::assertSame([], PostEngagementRepository::viewerRepostedRootsFor([], 7));
        self::assertSame(0, self::statements());
    }

    public function testAnAnonymousViewerGetsNullNotAnEmptyAnswer(): void
    {
        self::assertNull(PostEngagementRepository::viewerRepostedRootsFor([10], 0));
    }

    public function testMoreIdsThanTheCapIsRefusedNotTruncated(): void
    {
        $ids = range(1, PostEngagementRepository::BATCH_CAP + 1);

        self::assertNull(PostEngagementRepository::repostLinksFor($ids));
        self::assertNull(PostEngagementRepository::repostCountsFor($ids));
        self::assertSame(0, self::statements());
    }

    // ── the repost AFFORDANCE facts ──────────────────────────────────

    public function testTheAffordanceFactsAreOneStatementOfPublishedTopLevelPosts(): void
    {
        global $wpdb;
        $wpdb->rows = [
            (object) ['act_id' => '20', 'act_external_id' => '5020', 'post_author' => '42', 'act_access' => '20'],
            (object) ['act_id' => '21', 'act_external_id' => '5021', 'post_author' => '43', 'act_access' => '0'],
        ];

        $out = PostEngagementRepository::repostabilityFactsFor([20, 21, 22, 20]);

        self::assertSame([
            20 => ['post_id' => 5020, 'author_id' => 42, 'access' => 20],
            21 => ['post_id' => 5021, 'author_id' => 43, 'access' => 0],
        ], $out, 'an id the statement did not answer is simply absent');
        $sql = self::sql();
        self::assertStringContainsString('a.act_id IN (%d, %d, %d)', $sql);
        self::assertStringContainsString("p.post_status = 'publish'", $sql);
        self::assertStringContainsString('a.act_comment_object_id = 0', $sql, 'a comment has an activity row too, and cannot be reposted');
        self::assertStringContainsString('p.post_author', $sql, 'the author is the post author, as getById() reads it');
        self::assertStringContainsString('a.act_access', $sql);
        self::assertSame([20, 21, 22], self::args());
        self::assertCount(
            1,
            array_filter($wpdb->prepared, static fn(string $s): bool => !str_contains($s, 'SHOW TABLES')),
            'one data statement for the whole page'
        );
    }

    public function testTheAffordanceReadIsNullWhenItFailsNeverAnEmptyMap(): void
    {
        global $wpdb;
        $wpdb->fails = true;

        self::assertNull(PostEngagementRepository::repostabilityFactsFor([20]));
    }

    public function testTheAffordanceReadRefusesMoreIdsThanTheCapAndReadsNothingForNone(): void
    {
        self::assertNull(PostEngagementRepository::repostabilityFactsFor(range(1, PostEngagementRepository::BATCH_CAP + 1)));
        self::assertSame([], PostEngagementRepository::repostabilityFactsFor([]));
        self::assertSame([], PostEngagementRepository::repostabilityFactsFor([0, -1]));
        self::assertSame(0, self::statements());
    }
}
