<?php

declare(strict_types=1);

namespace BCC\Core\DB {
    // bcc-core is not autoloaded in the unit context; stub the resolver.
    if (!class_exists(__NAMESPACE__ . '\\DB', false)) {
        final class DB
        {
            public static function table(string $name): string
            {
                return 'wp_bcc_' . $name;
            }
        }
    }
}

namespace BCC\Trust\Core\Tests\Unit {

    use BCC\Trust\Core\Repositories\PageDiscoveryRepository;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;

    /**
     * F-143 — PageDiscoveryRepository pages by LIMIT/OFFSET over sort keys
     * that tie (counts, post_date, stake, the ranking expression). Tied rows
     * have no fixed order in MySQL, so pages skipped or repeated pages. Every
     * sort mode of BOTH discovery queries must end in the unique `p.ID DESC`.
     *
     * The live-server proof of the mechanism (MySQL 8 repeating rows across
     * pages without a tiebreak) is CollectionGalleryPagingIntegrationTest;
     * the shared harness wp_posts lacks the discovery columns, so this pins
     * the ORDER BY of every mode instead.
     */
    #[RunTestsInSeparateProcesses]
    #[PreserveGlobalState(false)]
    final class PageDiscoveryTiebreakSqlTest extends TestCase
    {
        protected function setUp(): void
        {
            parent::setUp();
            if (!defined('ABSPATH')) {
                define('ABSPATH', sys_get_temp_dir() . '/');
            }
            // Both queries put bcc-core's shared secret-page rule in their WHERE.
            require_once \BCC\Trust\Tests\Support\CoreSibling::require('src/Repositories/ProbesReads.php');
            require_once \BCC\Trust\Tests\Support\CoreSibling::require('src/Repositories/PeepSoPagePrivacy.php');
            $GLOBALS['wpdb'] = new PageDiscoverySqlCapturingWpdb();
        }

        private static function mainSql(): string
        {
            $selects = array_values(array_filter(
                $GLOBALS['wpdb']->results,
                static fn (string $sql): bool => str_contains($sql, 'LIMIT') && str_contains($sql, 'OFFSET')
            ));
            self::assertCount(1, $selects, 'exactly one paged SELECT');
            return $selects[0];
        }

        private static function assertEndsInIdTiebreak(string $sql, string $mode): void
        {
            self::assertMatchesRegularExpression(
                '/ORDER BY .+, p\.ID DESC\s+LIMIT \d+ OFFSET \d+$/s',
                trim($sql),
                "sort '{$mode}' must end in the unique p.ID tiebreak"
            );
        }

        public function testEveryReadModelSortEndsInTheIdTiebreak(): void
        {
            foreach (['trust', '', 'endorsements', 'newest', 'followers', 'self_stake'] as $sort) {
                $GLOBALS['wpdb']->results = [];
                PageDiscoveryRepository::queryFromReadModel([], $sort, false, '', 0.0, false, 0, 12, 2, '');
                self::assertEndsInIdTiebreak(self::mainSql(), $sort);
            }
        }

        public function testEveryPostsTableSortEndsInTheIdTiebreak(): void
        {
            foreach (['trust', '', 'endorsements', 'newest', 'followers'] as $sort) {
                $GLOBALS['wpdb']->results = [];
                PageDiscoveryRepository::queryFromPostsTable([], $sort, false, '', 0.0, false, 0, 12, 2, '');
                self::assertEndsInIdTiebreak(self::mainSql(), $sort);
            }
        }

        /**
         * F-560: the read model orders named validators FIRST under every
         * sort: the unnamed key (a scalar subquery on the page's validator
         * row), then the chosen sort, then the tiebreak.
         */
        public function testEveryReadModelSortPutsNamedValidatorsFirst(): void
        {
            foreach (['trust', '', 'endorsements', 'newest', 'followers', 'self_stake'] as $sort) {
                $GLOBALS['wpdb']->results = [];
                PageDiscoveryRepository::queryFromReadModel([], $sort, false, '', 0.0, false, 0, 12, 2, '');
                self::assertMatchesRegularExpression(
                    "/ORDER BY COALESCE\(\(\s*SELECT CASE WHEN .+FROM wp_postmeta pm_named\s+INNER JOIN wp_bcc_onchain_validators v_named.+'_bcc_onchain_validator_id'\s+LIMIT 1\s*\), 0\) ASC, /s",
                    self::mainSql(),
                    "sort '{$sort}': the unnamed key comes first"
                );
            }
        }

        /**
         * F-560, the posts-table fallback: its statement is DISTINCT, so the
         * key is SELECTED as `is_unnamed` and the ORDER BY leads with it.
         */
        public function testEveryPostsTableSortPutsNamedValidatorsFirst(): void
        {
            foreach (['trust', '', 'endorsements', 'newest', 'followers'] as $sort) {
                $GLOBALS['wpdb']->results = [];
                PageDiscoveryRepository::queryFromPostsTable([], $sort, false, '', 0.0, false, 0, 12, 2, '');
                $sql = self::mainSql();
                self::assertMatchesRegularExpression('/\), 0\) AS is_unnamed\s/', $sql, "sort '{$sort}': the key is selected");
                self::assertMatchesRegularExpression('/ORDER BY is_unnamed ASC, /', $sql, "sort '{$sort}': and leads the ORDER BY");
            }
        }

        /** F-560: no COUNT carries the key, so the total is exactly as before. */
        public function testNoCountCarriesTheUnnamedKey(): void
        {
            $runs = [
                'read model'               => static fn () => PageDiscoveryRepository::queryFromReadModel([], 'trust', false, '', 0.0, false, 0, 12, 2, ''),
                'read model, chain filter' => static fn () => PageDiscoveryRepository::queryFromReadModel(['validator'], 'self_stake', false, '', 0.0, false, 0, 12, 2, '', false, 'solana', 'active', 1.0),
                'posts table'              => static fn () => PageDiscoveryRepository::queryFromPostsTable(['validator'], 'trust', true, '', 0.0, false, 0, 12, 2, 'x'),
            ];
            foreach ($runs as $label => $run) {
                $GLOBALS['wpdb']->results = [];
                $run();
                $counts = array_values(array_filter($GLOBALS['wpdb']->results, static fn (string $sql): bool => str_contains($sql, 'COUNT(')));
                self::assertCount(1, $counts, $label);
                self::assertStringNotContainsString('pm_named', $counts[0], "{$label}: the COUNT is untouched");
                self::assertStringNotContainsString('is_unnamed', $counts[0], $label);
            }
        }

        /**
         * SECRET pages: the COUNT and the paged SELECT of BOTH discovery
         * queries carry bcc-core's shared rule on the posts alias, for every
         * sort and with the validator and verified-only joins in play.
         * `/cards` and `/onboarding/suggestions` both read through these.
         * The SQL itself runs on a real server in
         * SecretPageVisibilityIntegrationTest.
         */
        public function testEveryDiscoveryStatementCarriesTheSecretPageRule(): void
        {
            $rule = \BCC\Core\Repositories\PeepSoPagePrivacy::notSecretSql('p.ID');

            $runs = [];
            foreach (['trust', '', 'endorsements', 'newest', 'followers', 'self_stake'] as $sort) {
                $runs["read model, {$sort}"] = static fn () => PageDiscoveryRepository::queryFromReadModel([], $sort, false, '', 0.0, false, 0, 12, 2, '');
            }
            $runs['read model, chain + status'] = static fn () => PageDiscoveryRepository::queryFromReadModel(['validator'], 'trust', true, '', 0.0, false, 0, 12, 2, 'x', false, 'cosmos', 'active', 1.0);
            foreach (['trust', '', 'endorsements', 'newest', 'followers'] as $sort) {
                $runs["posts table, {$sort}"] = static fn () => PageDiscoveryRepository::queryFromPostsTable([], $sort, false, '', 0.0, false, 0, 12, 2, '');
            }
            $runs['posts table, verified only + type'] = static fn () => PageDiscoveryRepository::queryFromPostsTable(['validator'], 'trust', true, '', 0.0, false, 0, 12, 2, 'x');

            foreach ($runs as $label => $run) {
                $GLOBALS['wpdb']->results = [];
                $run();

                $statements = array_values(array_filter(
                    $GLOBALS['wpdb']->results,
                    static fn (string $sql): bool => str_contains($sql, 'peepso-page')
                ));
                self::assertCount(2, $statements, "{$label}: the COUNT and the paged SELECT");
                foreach ($statements as $sql) {
                    self::assertSame(1, substr_count($sql, $rule), "{$label}: the shared rule, once");
                }
            }
        }

        // ── F-584: the status filter matches current chains only ─────────

        /** @return list<string> the COUNT and the paged SELECT of the last run */
        private static function discoveryStatements(): array
        {
            $statements = array_values(array_filter(
                $GLOBALS['wpdb']->results,
                static fn (string $sql): bool => str_contains($sql, 'peepso-page')
            ));
            self::assertCount(2, $statements, 'the COUNT and the paged SELECT');

            return $statements;
        }

        /**
         * A stored status counts only on a chain still answering: the COUNT
         * and the paged SELECT both carry the allowlist next to the status.
         */
        public function testTheStatusFilterMatchesOnlyCurrentChains(): void
        {
            PageDiscoveryRepository::queryFromReadModel(['validator'], 'trust', false, '', 0.0, false, 0, 12, 1, '', false, '', 'active', null, [3, 5]);

            foreach (self::discoveryStatements() as $sql) {
                self::assertStringContainsString("v_chain.status = 'active'", $sql);
                self::assertStringContainsString('v_chain.chain_id IN (3,5)', $sql);
                self::assertStringNotContainsString('1 = 0', $sql);
            }
        }

        /** No current chain (or none passed): the status filter matches nothing. */
        public function testWithNoCurrentChainTheStatusFilterMatchesNothing(): void
        {
            PageDiscoveryRepository::queryFromReadModel(['validator'], 'trust', false, '', 0.0, false, 0, 12, 1, '', false, '', 'jailed', null, []);

            foreach (self::discoveryStatements() as $sql) {
                self::assertStringContainsString('1 = 0', $sql);
                self::assertStringNotContainsString('v_chain.chain_id IN', $sql);
            }
        }

        /** The allowlist is integers, positive, once each. */
        public function testTheAllowlistIsPositiveIntegersOnce(): void
        {
            PageDiscoveryRepository::queryFromReadModel(['validator'], 'trust', false, '', 0.0, false, 0, 12, 1, '', false, '', 'inactive', null, ['3', 0, -1, 3, 8]);

            foreach (self::discoveryStatements() as $sql) {
                self::assertStringContainsString('v_chain.chain_id IN (3,8)', $sql);
            }
        }

        /**
         * A chain with an unseen cutoff matches only the validators its clean
         * index runs still list; the other current chains match as before.
         * The placeholders bind in order (the IN list, then each pair).
         */
        public function testOnAChainWithACutoffOnlyListedValidatorsMatch(): void
        {
            PageDiscoveryRepository::queryFromReadModel(['validator'], 'trust', false, '', 0.0, false, 0, 12, 1, '', false, '', 'active', null, [3, 5, 8], [5 => '2026-11-24 08:00:00']);

            foreach (self::discoveryStatements() as $sql) {
                self::assertStringContainsString(
                    "(v_chain.chain_id IN (3,8) OR (v_chain.chain_id = 5 AND v_chain.last_indexed_at >= '2026-11-24 08:00:00'))",
                    $sql
                );
            }
        }

        /** Every current chain has a cutoff: pairs only, no IN list. */
        public function testWhenEveryChainHasACutoffThereIsNoInList(): void
        {
            PageDiscoveryRepository::queryFromReadModel(['validator'], 'trust', false, '', 0.0, false, 0, 12, 1, '', false, '', 'jailed', null, [3, 5], [3 => '2026-11-24 04:00:00', 5 => '2026-11-24 08:00:00']);

            foreach (self::discoveryStatements() as $sql) {
                self::assertStringContainsString(
                    "((v_chain.chain_id = 3 AND v_chain.last_indexed_at >= '2026-11-24 04:00:00') OR (v_chain.chain_id = 5 AND v_chain.last_indexed_at >= '2026-11-24 08:00:00'))",
                    $sql
                );
                self::assertStringNotContainsString('v_chain.chain_id IN', $sql);
            }
        }

        /** A cutoff for a chain that is not current never readmits it. */
        public function testACutoffForANonCurrentChainIsIgnored(): void
        {
            PageDiscoveryRepository::queryFromReadModel(['validator'], 'trust', false, '', 0.0, false, 0, 12, 1, '', false, '', 'active', null, [3], [9 => '2026-11-24 08:00:00']);

            foreach (self::discoveryStatements() as $sql) {
                self::assertStringContainsString('v_chain.chain_id IN (3)', $sql);
                self::assertStringNotContainsString('chain_id = 9', $sql);
            }
        }

        /** Without a status filter, no chain is excluded (the other axes are unchanged). */
        public function testWithoutAStatusFilterNoChainIsExcluded(): void
        {
            PageDiscoveryRepository::queryFromReadModel(['validator'], 'self_stake', false, '', 0.0, false, 0, 12, 1, '', false, 'cosmos', '', 1.0, []);

            foreach (self::discoveryStatements() as $sql) {
                self::assertStringNotContainsString('v_chain.chain_id IN', $sql);
                self::assertStringNotContainsString('1 = 0', $sql);
            }
        }

        /**
         * End to end through PageDiscoveryService: the allowlist is the ACTIVE
         * chains the real breaker has heard from within 72 hours.
         */
        public function testTheServiceAllowsOnlyActiveChainsStillAnswering(): void
        {
            require_once __DIR__ . '/../Stubs/breaker-real-stubs.php';
            \BccBreakerStore::reset();
            \BCC\Trust\Onchain\Support\ValidatorStatusProjection::reset();
            \BccBreakerStore::$cache['bcc_chains:active_all'] = [
                (object) ['id' => '3', 'slug' => 'cosmos', 'chain_type' => 'cosmos'],
                (object) ['id' => '5', 'slug' => 'kujira', 'chain_type' => 'cosmos'],
                (object) ['id' => '8', 'slug' => 'solana', 'chain_type' => 'solana'],
                (object) ['id' => '9', 'slug' => 'osmosis', 'chain_type' => 'cosmos'],
            ];
            $window = \BCC\Trust\Onchain\Support\ValidatorStatusProjection::STALE_AFTER;
            update_option('bcc_onchain_last_success_3', time() - 60, false);
            update_option('bcc_onchain_last_success_5', time() - ($window + 1), false); // stale
            update_option('bcc_onchain_last_success_8', time() - ($window - 1), false);
            // 9: never heard from.
            update_option('bcc_onchain_last_success_12', time() - 60, false); // answering, but not an active chain

            $service = (new \ReflectionClass(\BCC\Trust\Core\Services\PageDiscoveryService::class))->newInstanceWithoutConstructor();
            $query   = new \ReflectionMethod($service, 'executeReadModelQuery');
            $query->setAccessible(true);
            $query->invoke($service, ['validator'], 'trust', false, '', 0.0, false, 0, 12, 1, '', false, '', 'active', null);

            foreach (self::discoveryStatements() as $sql) {
                self::assertStringContainsString("v_chain.status = 'active'", $sql);
                self::assertStringContainsString('v_chain.chain_id IN (3,8)', $sql);
            }

            // No status filter: the service passes no allowlist and nothing is excluded.
            $GLOBALS['wpdb']->results = [];
            $query->invoke($service, ['validator'], 'trust', false, '', 0.0, false, 0, 12, 1, '', false, 'cosmos', '', null);
            foreach (self::discoveryStatements() as $sql) {
                self::assertStringNotContainsString('v_chain.chain_id IN', $sql);
            }
        }

        /**
         * End to end: a current chain with two recorded clean runs filters on
         * its unseen cutoff (the second most recent run); a chain with fewer
         * runs is matched as before.
         */
        public function testTheServicePassesEachChainsUnseenCutoff(): void
        {
            require_once __DIR__ . '/../Stubs/breaker-real-stubs.php';
            \BccBreakerStore::reset();
            \BCC\Trust\Onchain\Support\ValidatorStatusProjection::reset();
            \BccBreakerStore::$cache['bcc_chains:active_all'] = [
                (object) ['id' => '3', 'slug' => 'cosmos', 'chain_type' => 'cosmos'],
                (object) ['id' => '8', 'slug' => 'solana', 'chain_type' => 'solana'],
            ];
            update_option('bcc_onchain_last_success_3', time() - 60, false);
            update_option('bcc_onchain_last_success_8', time() - 60, false);
            \BCC\Trust\Onchain\Support\ValidatorIndexCleanRuns::record(3, '2026-11-24 08:00:00');
            \BCC\Trust\Onchain\Support\ValidatorIndexCleanRuns::record(3, '2026-11-24 12:00:00');
            \BCC\Trust\Onchain\Support\ValidatorIndexCleanRuns::record(8, '2026-11-24 12:00:00');

            $service = (new \ReflectionClass(\BCC\Trust\Core\Services\PageDiscoveryService::class))->newInstanceWithoutConstructor();
            $query   = new \ReflectionMethod($service, 'executeReadModelQuery');
            $query->setAccessible(true);
            $query->invoke($service, ['validator'], 'trust', false, '', 0.0, false, 0, 12, 1, '', false, '', 'active', null);

            foreach (self::discoveryStatements() as $sql) {
                self::assertStringContainsString(
                    "(v_chain.chain_id IN (8) OR (v_chain.chain_id = 3 AND v_chain.last_indexed_at >= '2026-11-24 08:00:00'))",
                    $sql
                );
            }

            // Only a stored `active` is judged: on chains whose index lists
            // only the active set, every correct `inactive` row is one no run
            // returns. `inactive` and `jailed` keep the plain allowlist.
            foreach (['inactive', 'jailed'] as $status) {
                $GLOBALS['wpdb']->results = [];
                $query->invoke($service, ['validator'], 'trust', false, '', 0.0, false, 0, 12, 1, '', false, '', $status, null);
                foreach (self::discoveryStatements() as $sql) {
                    self::assertStringContainsString("v_chain.status = '{$status}'", $sql);
                    self::assertStringContainsString('v_chain.chain_id IN (3,8)', $sql, $status);
                    self::assertStringNotContainsString('last_indexed_at', $sql, $status);
                }
            }
        }
    }

    /** Records every SELECT; reports 30 matches so the paged query runs. */
    final class PageDiscoverySqlCapturingWpdb
    {
        public string $prefix   = 'wp_';
        public string $posts    = 'wp_posts';
        public string $postmeta = 'wp_postmeta';
        public string $usermeta = 'wp_usermeta';
        public string $users    = 'wp_users';
        public string $last_error = '';

        /** @var list<string> */
        public array $results = [];

        /**
         * Real `wpdb::$last_result`, which `trustedRows()` reads (F-230).
         *
         * ⚠ DECLARED, not left to PHP: an undeclared property assigned in
         * `query()` is created dynamically, which PHP 8.2 deprecates and
         * PHP 9 makes a FATAL.
         *
         * @var list<object>
         */
        public array $last_result = [];

        /** @param mixed ...$args */
        public function prepare(string $sql, ...$args): string
        {
            $sql = str_replace(['%d', '%s', '%f'], ['%d', "'%s'", '%F'], $sql);
            return vsprintf($sql, $args);
        }

        public function esc_like(string $text): string
        {
            return addcslashes($text, '_%\\');
        }

        public function get_var(string $sql): string
        {
            return '30';
        }

        /** @return list<object> */
        public function get_results(string $sql, string $output = 'OBJECT'): array
        {
            $this->results[] = $sql;
            return [];
        }

        /**
         * ⚠ ADDED FOR F-230. The repository now reads through
         * `trustedRows()`, which calls `query()` explicitly and takes its
         * rows from `last_result`, because `wpdb::query()` can fail without
         * setting `last_error` and `get_results()` discards its return.
         *
         * Every statement is still recorded, which is what this double is
         * for; the COUNT now lands in `$results` too, and
         * {@see PageDiscoveryTiebreakSqlTest::mainSql()} already selects
         * only the statement carrying LIMIT/OFFSET, so the assertions are
         * unaffected.
         *
         * The 30 that `get_var()` used to report moves into `last_result`
         * under the `n` alias — without it the total reads as 0 and the
         * paged SELECT this test exists to inspect is never built.
         */
        public function query(string $sql): int
        {
            $this->results[]   = $sql;
            $this->last_error  = '';
            $this->last_result = str_contains($sql, 'COUNT(') ? [(object) ['n' => 30]] : [];

            return count($this->last_result);
        }
    }
}
