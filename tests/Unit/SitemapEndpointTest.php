<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit\SitemapEndpoint {

    use BCC\Trust\Core\REST\SitemapEndpoint;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;

    /**
     * A `$wpdb` that models what ProbesReads relies on: `query()` returns the
     * row count or FALSE, sets `last_error` on failure, and leaves the rows in
     * `last_result`. Every statement is recorded.
     */
    final class SitemapWpdb
    {
        public string $prefix   = 'wp_';
        public string $users    = 'wp_users';
        public string $usermeta = 'wp_usermeta';
        public string $posts    = 'wp_posts';
        public string $postmeta = 'wp_postmeta';
        public string $last_error = '';
        /** @var list<object> */
        public array $last_result = [];
        /** @var list<object> */
        public array $rows = [];
        public bool $fail = false;
        /** @var list<string> */
        public array $queries = [];

        /** @param mixed ...$args */
        public function prepare(string $query, ...$args): string
        {
            $next = 0;

            return (string) preg_replace_callback(
                '/%[ds]/',
                static function (array $m) use (&$next, $args): string {
                    $value = $args[$next++] ?? '';

                    return $m[0] === '%d' ? (string) (int) $value : "'" . addslashes((string) $value) . "'";
                },
                $query
            );
        }

        /** @return int|false */
        public function query(string $sql)
        {
            $this->queries[]   = (string) preg_replace('/\s+/', ' ', $sql);
            $this->last_error  = '';
            $this->last_result = [];
            if ($this->fail) {
                $this->last_error = 'Lost connection to MySQL server during query';

                return false;
            }
            $this->last_result = $this->rows;

            return count($this->rows);
        }
    }

    /**
     * F-518: the HTTP contract of the public index.
     *
     *   - five literal routes (announcements: F-678, blogs: F-680), anonymous, with the documented defaults;
     *   - `after` / `limit` out of range → 400 `bcc_invalid_request`, and
     *     nothing is read (refused, never clamped);
     *   - throttled → 429, nothing read;
     *   - a read that cannot be trusted → 503 `bcc_unavailable`, no items,
     *     `no-store`, never a partial list;
     *   - success → `{items, next_after}`, `public, max-age=300`,
     *     `Vary: Authorization, Cookie`;
     *   - VIEWER-INDEPENDENT: a signed-in admin gets the same statements and
     *     the same answer as an anonymous caller.
     *
     * Which members, pages and groups are listed is proven on a real engine
     * in PublicSitemapIndexIntegrationTest.
     */
    #[RunTestsInSeparateProcesses]
    #[PreserveGlobalState(false)]
    final class SitemapEndpointTest extends TestCase
    {
        private SitemapWpdb $wpdb;

        protected function setUp(): void
        {
            parent::setUp();
            if (!defined('ABSPATH')) {
                define('ABSPATH', sys_get_temp_dir() . '/');
            }
            if (!defined('BCC_TRUST_FRAUD_HIGH')) {
                define('BCC_TRUST_FRAUD_HIGH', 80);
            }
            require_once dirname(__DIR__) . '/Stubs/cards-search-throttle-stubs.php';
            require_once dirname(__DIR__) . '/Stubs/sitemap-endpoint-stubs.php';
            $GLOBALS['__bcc_sitemap_meta']    = [];
            $GLOBALS['__bcc_sitemap_options'] = [\BCC\Trust\Core\Announcements\AnnouncementFeature::OPTION => '1'];
            \BCC\Core\Repositories\UserMetaRepository::$unreadable = [];
            // core's REAL privacy rules and open-groups read, before first use
            // (the suite would otherwise autoload the group-privacy double).
            require_once \BCC\Trust\Tests\Support\CoreSibling::require('src/Repositories/PeepSoPagePrivacy.php');
            require_once \BCC\Trust\Tests\Support\CoreSibling::require('src/Repositories/PeepSoPageRepository.php');
            require_once \BCC\Trust\Tests\Support\CoreSibling::require('src/Repositories/PeepSoGroupPrivacy.php');
            require_once \BCC\Trust\Tests\Support\CoreSibling::require('src/Repositories/PeepSoGroupRepository.php');
            // F-680: the blogs section's audience rung and its permalink-read failure.
            require_once \BCC\Trust\Tests\Support\CoreSibling::require('src/Feed/PostVisibilityLevel.php');
            require_once \BCC\Trust\Tests\Support\CoreSibling::require('src/Contracts/ActivityReadFailedException.php');
            $GLOBALS['__bcc_cst'] = ['user_id' => 0, 'throttle_allow' => true, 'throttle_calls' => [], 'routes' => []];
            $this->wpdb      = new SitemapWpdb();
            $GLOBALS['wpdb'] = $this->wpdb;
            SitemapEndpoint::register();
        }

        private const PATHS = ['/sitemap/members', '/sitemap/pages', '/sitemap/groups', '/sitemap/announcements', '/sitemap/blogs'];

        /** @return array<string, mixed> the route args registered for $path */
        private static function route(string $path): array
        {
            foreach ($GLOBALS['__bcc_cst']['routes'] as [$namespace, $route, $args]) {
                if ($namespace === 'bcc/v1' && $route === $path) {
                    return $args;
                }
            }
            self::fail("route {$path} not registered");
        }

        /** @param array<string, mixed> $params */
        private static function call(string $path, array $params = ['after' => '0', 'limit' => '500']): \WP_REST_Response
        {
            $callback = self::route($path)['callback'];
            self::assertIsCallable($callback);

            return $callback(new \WP_REST_Request($params));
        }

        public function testFiveAnonymousRoutesWithTheDocumentedDefaults(): void
        {
            foreach (self::PATHS as $path) {
                $args = self::route($path);
                self::assertSame('GET', $args['methods']);
                self::assertSame('__return_true', $args['permission_callback']);
                self::assertSame(0, $args['args']['after']['default']);
                self::assertSame(500, $args['args']['limit']['default']);
                self::assertSame(1000, $args['args']['limit']['maximum']);
            }
            self::assertCount(5, $GLOBALS['__bcc_cst']['routes']);
        }

        /** @return iterable<string, array{0: array<string, mixed>}> */
        public static function refusedParams(): iterable
        {
            yield 'limit 0'          => [['after' => '0', 'limit' => '0']];
            yield 'limit over 1000'  => [['after' => '0', 'limit' => '1001']];
            yield 'negative after'   => [['after' => '-1', 'limit' => '10']];
            yield 'non-numeric'      => [['after' => 'x', 'limit' => '10']];
            yield 'fractional limit' => [['after' => '0', 'limit' => '2.5']];
            // A JSON body hands the handler INTEGERS, which skip the digit check.
            yield 'integer negative after'  => [['after' => -1, 'limit' => 10]];
            yield 'integer limit 0'         => [['after' => 0, 'limit' => 0]];
            yield 'integer limit over 1000' => [['after' => 0, 'limit' => 1001]];
        }

        #[\PHPUnit\Framework\Attributes\DataProvider('refusedParams')]
        public function testOutOfRangeParamsAre400AndReadNothing(array $params): void
        {
            foreach (self::PATHS as $path) {
                $resp = self::call($path, $params);
                self::assertSame(400, $resp->get_status(), $path);
                self::assertSame('bcc_invalid_request', $resp->get_data()['error']['code'] ?? null);
            }
            self::assertSame([], $this->wpdb->queries, 'refused, never clamped');
        }

        public function testThrottledIs429AndReadsNothing(): void
        {
            $GLOBALS['__bcc_cst']['throttle_allow'] = false;

            $resp = self::call('/sitemap/members');

            self::assertSame(429, $resp->get_status());
            self::assertSame('bcc_rate_limited', $resp->get_data()['error']['code'] ?? null);
            self::assertSame([], $this->wpdb->queries);
            self::assertSame('sitemap_index', $GLOBALS['__bcc_cst']['throttle_calls'][0][0] ?? null);
        }

        public function testAFailedReadIs503WithNoItemsOnEveryRoute(): void
        {
            $this->wpdb->fail = true;

            foreach (self::PATHS as $path) {
                $resp = self::call($path);
                self::assertSame(503, $resp->get_status(), $path);
                self::assertSame('bcc_unavailable', $resp->get_data()['error']['code'] ?? null, $path);
                self::assertArrayNotHasKey('items', $resp->get_data()['data'] ?? [], $path);
                self::assertSame('no-store', $resp->get_headers()['Cache-Control'] ?? null, $path);
            }
        }

        public function testAnEmptyAnswerIsAPublicCacheableEnvelope(): void
        {
            foreach (self::PATHS as $path) {
                $resp = self::call($path);
                self::assertSame(200, $resp->get_status(), $path);
                self::assertSame(['items' => [], 'next_after' => null], $resp->get_data()['data'] ?? null, $path);
                self::assertSame('public, max-age=300', $resp->get_headers()['Cache-Control'] ?? null, $path);
                self::assertSame('Authorization, Cookie', $resp->get_headers()['Vary'] ?? null, $path);
            }
        }

        public function testTheCursorAndLimitReachTheSql(): void
        {
            self::call('/sitemap/members', ['after' => '42', 'limit' => '7']);
            self::call('/sitemap/pages', ['after' => '43', 'limit' => '8']);
            self::call('/sitemap/announcements', ['after' => '44', 'limit' => '9']);
            self::call('/sitemap/blogs', ['after' => '45', 'limit' => '10']);

            self::assertStringContainsString('wp_users.ID > 42', $this->wpdb->queries[0]);
            self::assertStringContainsString('LIMIT 7', $this->wpdb->queries[0]);
            self::assertStringContainsString('p.ID > 43', $this->wpdb->queries[1]);
            self::assertStringContainsString('LIMIT 8', $this->wpdb->queries[1]);
            self::assertStringContainsString('a.ID > 44', $this->wpdb->queries[2]);
            self::assertStringContainsString('LIMIT 9', $this->wpdb->queries[2]);
            self::assertStringContainsString('sc.act_id > 45', $this->wpdb->queries[3]);
            self::assertStringContainsString('LIMIT 10', $this->wpdb->queries[3]);
        }

        /**
         * The member SQL is the ANONYMOUS rule whoever asks: public access
         * only, the three unlisted roles, the suspension clause for viewer 0,
         * and the shared listing opt-out fragment.
         */
        public function testTheMemberSqlIsTheAnonymousRule(): void
        {
            self::call('/sitemap/members');
            $sql = $this->wpdb->queries[0];

            self::assertStringContainsString("bcc_pub_acc.usr_role NOT IN ('register', 'verified', 'ban')", $sql);
            self::assertStringContainsString('bcc_pub_acc.usr_profile_acc <= 10', $sql);
            self::assertStringContainsString('INNER JOIN wp_peepso_users bcc_pub_acc', $sql);
            self::assertStringContainsString('bcc_f182.is_suspended IS NULL OR bcc_f182.is_suspended = 0 OR wp_users.ID = 0', $sql);
            // get_option() answers its default in this harness, so the fold
            // reads as not done and the legacy key is still honoured. The
            // fold-done side is proven on real engines
            // (PublicSitemapIndexIntegrationTest).
            self::assertStringContainsString(
                \BCC\Trust\Core\Repositories\UserSyncRepository::listingOptOutSql('wp_users.ID', true),
                $sql,
                'the shared listing opt-out fragment (F-519), legacy key included'
            );
        }

        public function testMembersCarryTheirCanonicalPathAndAShortScanEnds(): void
        {
            $this->wpdb->rows = [(object) ['id' => '5'], (object) ['id' => '6']];
            $GLOBALS['__bcc_sitemap_meta'] = [
                5 => ['bcc_handle' => 'good-one'],
                6 => ['bcc_handle' => 'someone@example.test'],
            ];

            $full = self::call('/sitemap/members', ['after' => '0', 'limit' => '10'])->get_data()['data'] ?? null;
            self::assertSame(['items' => [['path' => '/u/good-one']], 'next_after' => null], $full, 'the scan came back short: the end');

            $page = self::call('/sitemap/members', ['after' => '0', 'limit' => '2'])->get_data()['data'] ?? null;
            self::assertSame(6, $page['next_after'] ?? null, 'a full scan: next_after is the last id SCANNED, even when dropped');
        }

        /** ⚠ The usermeta read failing must fail the whole page, never list a member half-checked. */
        public function testAFailedMetaReadIs503NotAPartialList(): void
        {
            $this->wpdb->rows = [(object) ['id' => '5'], (object) ['id' => '6']];
            $GLOBALS['__bcc_sitemap_meta'] = [5 => ['bcc_handle' => 'good-one'], 6 => ['bcc_handle' => 'good-two']];
            \BCC\Core\Repositories\UserMetaRepository::$unreadable = [6 => true];

            $resp = self::call('/sitemap/members');

            self::assertSame(503, $resp->get_status());
            self::assertSame('bcc_unavailable', $resp->get_data()['error']['code'] ?? null);
        }

        /** P1: an unreadable SQL check is "not indexable", whatever the usermeta says. */
        public function testAProfileIsNotIndexableWhenItsCheckCannotBeRead(): void
        {
            $GLOBALS['__bcc_sitemap_meta'] = [5 => ['bcc_handle' => 'good-one']];
            $index = \BCC\Trust\Core\Plugin::instance()->publicProfileIndex();

            $this->wpdb->rows = [(object) ['id' => '5']];
            self::assertTrue($index->isIndexable(5), 'control: readable and eligible');

            $this->wpdb->fail = true;
            self::assertFalse($index->isIndexable(5));
        }

        public function testPagesMapTheirTypeAndEndWhenTheScanIsShort(): void
        {
            $this->wpdb->rows = [
                (object) ['id' => '7', 'slug' => 'val-page', 'page_type' => 'validator'],
                (object) ['id' => '8', 'slug' => 'proj-page', 'page_type' => ''],
                (object) ['id' => '9', 'slug' => 'odd-page', 'page_type' => 'mystery'],
            ];

            $full = self::call('/sitemap/pages', ['after' => '0', 'limit' => '10'])->get_data()['data'] ?? null;
            self::assertSame(
                ['items' => [['path' => '/v/val-page'], ['path' => '/p/proj-page']], 'next_after' => null],
                $full
            );

            $page = self::call('/sitemap/pages', ['after' => '0', 'limit' => '3'])->get_data()['data'] ?? null;
            self::assertSame(9, $page['next_after'] ?? null);
        }

        // ── F-678: announcements and updated_at ─────────────────────────

        /**
         * The announcement SQL reuses the ONE public predicate, byte for byte,
         * and the pages section's own listable clause on the parent page,
         * plus the validator page type: an announcement is listed exactly
         * when its page is listed at /v/{slug}.
         */
        public function testTheAnnouncementSqlReusesThePublicPredicateAndThePageListableClause(): void
        {
            self::call('/sitemap/pages');
            self::call('/sitemap/announcements');
            [$pagesSql, $annSql] = $this->wpdb->queries;

            self::assertStringContainsString(
                (string) preg_replace('/\s+/', ' ', \BCC\Trust\Core\Announcements\AnnouncementVisibility::publicPredicateSql('wp_postmeta', 'a')),
                $annSql,
                'the announcement public predicate, not a parallel one'
            );
            self::assertStringContainsString('INNER JOIN wp_posts pg ON pg.ID = a.post_parent', $annSql);

            $listable = static fn (string $alias): string => (string) preg_replace('/\s+/', ' ', "{$alias}.post_type = 'peepso-page'"
                . " AND {$alias}.post_status = 'publish'"
                . " AND {$alias}.post_name <> ''"
                . ' AND ' . \BCC\Core\Repositories\PeepSoPageRepository::listablePageSql($alias . '.ID'));
            self::assertStringContainsString($listable('p'), $pagesSql, 'the pages section lists by the clause');
            self::assertStringContainsString($listable('pg'), $annSql, 'and the parent page must pass the same clause');
            self::assertMatchesRegularExpression("/pt\\.post_id = pg\\.ID .*LIMIT 1\\) = 'validator'/", $annSql, 'a validator page');
        }

        public function testWithTheFeatureOffTheAnnouncementSectionIsEmptyAndReadsNothing(): void
        {
            $GLOBALS['__bcc_sitemap_options'] = [];
            $this->wpdb->rows = [(object) ['id' => '11', 'page_slug' => 'val-page', 'updated_gmt' => '2026-03-04 05:06:07']];

            $resp = self::call('/sitemap/announcements');

            self::assertSame(200, $resp->get_status());
            self::assertSame(['items' => [], 'next_after' => null], $resp->get_data()['data'] ?? null);
            self::assertSame([], $this->wpdb->queries);
        }

        public function testAnnouncementsCarryTheirPermalinkAndUpdatedAt(): void
        {
            $this->wpdb->rows = [
                (object) ['id' => '11', 'page_slug' => 'val-page', 'updated_gmt' => '2026-03-04 05:06:07'],
                (object) ['id' => '12', 'page_slug' => 'val-page', 'updated_gmt' => '0000-00-00 00:00:00'],
            ];

            $full = self::call('/sitemap/announcements', ['after' => '0', 'limit' => '10'])->get_data()['data'] ?? null;
            self::assertSame(
                [
                    'items' => [
                        ['path' => '/v/val-page/a/11', 'updated_at' => '2026-03-04T05:06:07Z'],
                        ['path' => '/v/val-page/a/12'],
                    ],
                    'next_after' => null,
                ],
                $full,
                'a zero timestamp carries no key rather than an invented date'
            );

            $page = self::call('/sitemap/announcements', ['after' => '0', 'limit' => '2'])->get_data()['data'] ?? null;
            self::assertSame(12, $page['next_after'] ?? null);
        }

        public function testAFailedAnnouncementReadIs503(): void
        {
            $this->wpdb->fail = true;

            $resp = self::call('/sitemap/announcements');

            self::assertSame(503, $resp->get_status());
            self::assertSame('no-store', $resp->get_headers()['Cache-Control'] ?? null);
        }

        public function testPagesCarryUpdatedAtAndMembersNone(): void
        {
            $this->wpdb->rows = [
                (object) ['id' => '7', 'slug' => 'val-page', 'page_type' => 'validator', 'updated_gmt' => '2026-01-02 03:04:05'],
            ];
            self::assertSame(
                [['path' => '/v/val-page', 'updated_at' => '2026-01-02T03:04:05Z']],
                self::call('/sitemap/pages')->get_data()['data']['items'] ?? null
            );

            $this->wpdb->rows = [(object) ['id' => '5', 'updated_gmt' => '2026-01-02 03:04:05']];
            $GLOBALS['__bcc_sitemap_meta'] = [5 => ['bcc_handle' => 'good-one']];
            self::assertSame(
                [['path' => '/u/good-one']],
                self::call('/sitemap/members')->get_data()['data']['items'] ?? null,
                'members carry no updated_at: no trustworthy profile-change time exists'
            );
        }

        /** The groups timestamp is a second read; its failure fails the page. */
        public function testTheGroupsTimestampReadIsBoundedAndFailsClosed(): void
        {
            self::call('/sitemap/groups');
            self::assertSame([], array_values(array_filter(
                $this->wpdb->queries,
                static fn (string $q): bool => str_contains($q, 'WHERE p.ID IN (')
            )), 'no groups scanned: no timestamp read');

            $repo = new \BCC\Trust\Core\Repositories\PublicIndexRepository(new \BCC\Trust\Core\Repositories\UserInfoRepository());
            self::assertNull($repo->updatedGmtFor(range(1, 1001)), 'more ids than a page: refused');
            self::assertSame([], $repo->updatedGmtFor([0, -3]));

            $this->wpdb->rows = [(object) ['id' => '4', 'updated_gmt' => '2026-01-02 03:04:05']];
            self::assertSame([4 => '2026-01-02 03:04:05'], $repo->updatedGmtFor([4, 4]));
            self::assertStringContainsString('WHERE p.ID IN (4) LIMIT 1', end($this->wpdb->queries));

            $this->wpdb->fail = true;
            self::assertNull($repo->updatedGmtFor([4]));
        }

        // ── F-680: blogs ────────────────────────────────────────────────

        /**
         * The blog SQL: the short-code table drives it (a post without a code
         * is never read), a blog activity on a published post, the PUBLIC rung
         * of the audience ladder byte for byte, and the members section's own
         * predicate on the author, byte for byte.
         */
        public function testTheBlogSqlCarriesEveryPrefilterPredicate(): void
        {
            self::call('/sitemap/members');
            self::call('/sitemap/blogs');
            [$membersSql, $blogSql] = $this->wpdb->queries;

            self::assertStringContainsString(
                'FROM wp_bcc_post_shortcodes sc INNER JOIN wp_peepso_activities act ON act.act_id = sc.act_id',
                $blogSql,
                'only posts that already have a short code'
            );
            self::assertStringContainsString('INNER JOIN wp_posts bp ON bp.ID = act.act_external_id', $blogSql);
            self::assertStringContainsString('act.act_module_id = 204', $blogSql, 'the blog module');
            self::assertStringContainsString("bp.post_type = 'peepso-post' AND bp.post_status = 'publish'", $blogSql);
            self::assertStringContainsString(
                \BCC\Core\Feed\PostVisibilityLevel::sqlEffective('act.act_access', 'bcc_pub_acc.usr_profile_acc') . ' <= 10',
                $blogSql,
                'the public rung of the audience ladder, not a parallel one'
            );

            // The members section's FROM additions and WHERE, as its own query carries them.
            self::assertSame(1, preg_match('/FROM wp_users(.*?) WHERE (.*) AND wp_users\.ID > 0 ORDER BY/', $membersSql, $m));
            self::assertStringContainsString('INNER JOIN wp_users ON wp_users.ID = bp.post_author' . $m[1] . ' WHERE', $blogSql);
            self::assertStringContainsString('AND ' . $m[2] . ' ORDER BY sc.act_id ASC LIMIT 200', $blogSql, 'the member predicate, verbatim');
        }

        /**
         * One post per rule, through the index with a recording permalink
         * gate. Rows that no rule drops are listed; the gate runs only for
         * posts the author checks keep, and always for viewer 0.
         */
        public function testABlogIsListedOnlyWhenItsAuthorItsSwitchAndItsPermalinkAllow(): void
        {
            $this->wpdb->rows = [
                self::blogRow(21, 'abcdefgh', 5),
                self::blogRow(22, 'bcdefghi', 6),
                self::blogRow(23, 'cdefghij', 7),
                self::blogRow(24, 'defghijk', 5),
                self::blogRow(25, 'efghijkl', 8, '0000-00-00 00:00:00'),
            ];
            $GLOBALS['__bcc_sitemap_meta'] = [
                5 => ['bcc_handle' => 'good-one'],
                6 => ['bcc_handle' => 'someone@example.test'],
                7 => ['bcc_handle' => 'blog-hider', 'bcc_show_blogs_on_profile' => '0'],
                8 => ['bcc_handle' => 'shows-blogs', 'bcc_show_blogs_on_profile' => '1'],
            ];
            $calls = [];

            $page = $this->blogIndex($calls, notVisible: [24])->blogsAfter(0, 10);

            self::assertSame(
                [
                    'items' => [
                        ['path' => '/u/good-one/post/abcdefgh', 'updated_at' => '2026-03-04T05:06:07Z'],
                        ['path' => '/u/shows-blogs/post/efghijkl'],
                    ],
                    'next_after' => null,
                ],
                $page,
                '22: not a listable handle; 23: Blogs hidden; 24: the permalink refuses a signed-out viewer'
            );
            self::assertSame([[[21, 24, 25], 0]], $calls, 'the permalink gate, asked once for the page, for viewer 0, on what the author checks keep');
        }

        public function testTheBlogsSectionScansAtMost200AndNextAfterFollowsTheClamp(): void
        {
            $GLOBALS['__bcc_sitemap_meta'] = [5 => ['bcc_handle' => 'good-one']];
            $calls = [];
            $index = $this->blogIndex($calls);

            $this->wpdb->rows = [];
            for ($id = 1; $id <= 200; ++$id) {
                $this->wpdb->rows[] = self::blogRow($id, 'code' . $id, 5);
            }
            $full = $index->blogsAfter(0, 1000);
            self::assertNotNull($full);
            self::assertStringContainsString('LIMIT 200', (string) end($this->wpdb->queries), 'asked for 1000, scans 200');
            self::assertCount(200, $full['items']);
            self::assertSame(200, $full['next_after'], 'a full clamped page: more may follow');
            self::assertCount(1, $calls, 'one permalink-gate call for the page, not one per row');
            self::assertCount(200, $calls[0][0]);

            $this->wpdb->rows = array_slice($this->wpdb->rows, 0, 150);
            $short = $index->blogsAfter(0, 1000);
            self::assertNotNull($short);
            self::assertNull($short['next_after'], 'a short scan: the end');

            $index->blogsAfter(0, 7);
            self::assertStringContainsString('LIMIT 7', (string) end($this->wpdb->queries), 'a smaller ask is kept');

            self::assertNull($index->blogsAfter(0, 1001), 'over the route bound: refused');
            self::assertNull($index->blogsAfter(-1, 10));
            $repo = new \BCC\Trust\Core\Repositories\PublicIndexRepository(new \BCC\Trust\Core\Repositories\UserInfoRepository());
            self::assertNull($repo->blogsAfter(0, 201, false), 'the repository refuses more than its page');
        }

        /** "Unknown" is not "no": a permalink check whose read did not run fails the page. */
        public function testAPermalinkCheckThatCannotRunFailsTheWholePage(): void
        {
            $this->wpdb->rows = [self::blogRow(21, 'abcdefgh', 5), self::blogRow(22, 'bcdefghi', 5)];
            $GLOBALS['__bcc_sitemap_meta'] = [5 => ['bcc_handle' => 'good-one']];
            $calls = [];

            self::assertNull($this->blogIndex($calls, throws: true)->blogsAfter(0, 10));
            self::assertSame([[[21, 22], 0]], $calls, 'asked once; an unknown answer lists nothing');
        }

        /**
         * A row the gate gives no answer for is not listed, and a page with
         * no row left after the author checks does not ask the gate at all.
         */
        public function testARowTheGateDoesNotAnswerIsNotListedAndAnEmptyBatchIsNotAsked(): void
        {
            $GLOBALS['__bcc_sitemap_meta'] = [
                5 => ['bcc_handle' => 'good-one'],
                7 => ['bcc_handle' => 'blog-hider', 'bcc_show_blogs_on_profile' => '0'],
            ];
            $this->wpdb->rows = [self::blogRow(21, 'abcdefgh', 5), self::blogRow(22, 'bcdefghi', 5)];
            $calls = [];

            $page = $this->blogIndex($calls, unanswered: [22])->blogsAfter(0, 10);
            self::assertNotNull($page);
            self::assertSame(['/u/good-one/post/abcdefgh'], array_column($page['items'], 'path'));

            $this->wpdb->rows = [self::blogRow(23, 'cdefghij', 7)];
            $calls = [];
            self::assertSame(['items' => [], 'next_after' => null], $this->blogIndex($calls)->blogsAfter(0, 10));
            self::assertSame([], $calls, 'nothing left to ask about');
        }

        public function testAFailedBlogOrHandleReadFailsThePageBeforeAnyPermalinkCheck(): void
        {
            $GLOBALS['__bcc_sitemap_meta'] = [5 => ['bcc_handle' => 'good-one'], 6 => ['bcc_handle' => 'good-two']];
            $this->wpdb->rows = [self::blogRow(21, 'abcdefgh', 5), self::blogRow(22, 'bcdefghi', 6)];
            $calls = [];
            $index = $this->blogIndex($calls);

            \BCC\Core\Repositories\UserMetaRepository::$unreadable = [6 => true];
            self::assertNull($index->blogsAfter(0, 10), 'an author handle that cannot be read');

            \BCC\Core\Repositories\UserMetaRepository::$unreadable = [];
            $this->wpdb->fail = true;
            self::assertNull($index->blogsAfter(0, 10), 'the SQL');
            self::assertSame([], $calls);
        }

        /**
         * The index with a recording permalink gate in place of
         * FeedRankingService::canViewEach(), which the integration suite runs
         * for real.
         *
         * @param list<array{0: list<int>, 1: int}> $calls
         * @param list<int> $notVisible
         * @param list<int> $unanswered ids the gate leaves out of its answer
         */
        private function blogIndex(array &$calls, array $notVisible = [], bool $throws = false, array $unanswered = []): \BCC\Trust\Core\Services\PublicProfileIndex
        {
            return new \BCC\Trust\Core\Services\PublicProfileIndex(
                new \BCC\Trust\Core\Repositories\PublicIndexRepository(new \BCC\Trust\Core\Repositories\UserInfoRepository()),
                new \BCC\Trust\Core\Services\GroupContextResolver(),
                static function (array $actIds, int $viewerId) use (&$calls, $notVisible, $throws, $unanswered): array {
                    $calls[] = [$actIds, $viewerId];
                    if ($throws) {
                        throw new \BCC\Core\Contracts\ActivityReadFailedException('the permalink read did not run');
                    }

                    $answers = [];
                    foreach ($actIds as $actId) {
                        if (!in_array($actId, $unanswered, true)) {
                            $answers[$actId] = !in_array($actId, $notVisible, true);
                        }
                    }

                    return $answers;
                }
            );
        }

        private static function blogRow(int $id, string $code, int $author, string $updated = '2026-03-04 05:06:07'): object
        {
            return (object) ['id' => (string) $id, 'code' => $code, 'author_id' => (string) $author, 'updated_gmt' => $updated];
        }

        public function testASignedInAdminGetsExactlyTheAnonymousAnswer(): void
        {
            foreach (self::PATHS as $path) {
                $this->wpdb->queries = [];
                $GLOBALS['__bcc_cst']['user_id'] = 0;
                $anon        = self::call($path)->get_data();
                $anonQueries = $this->wpdb->queries;

                $this->wpdb->queries = [];
                $GLOBALS['__bcc_cst']['user_id'] = 1; // the site admin
                $admin        = self::call($path)->get_data();
                $adminQueries = $this->wpdb->queries;

                self::assertSame($anonQueries, $adminQueries, "{$path}: same statements");
                self::assertSame($anon['data'] ?? null, $admin['data'] ?? null, "{$path}: same answer");
            }
        }
    }
}
