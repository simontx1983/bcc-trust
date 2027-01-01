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
                $counts = array_values(array_filter($GLOBALS['wpdb']->results, static fn (string $sql): bool => str_starts_with(ltrim($sql), 'SELECT COUNT(')));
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

        /** The stopped-network exclusion as the shared rule writes it, for an alias. */
        private static function notStopped(string $alias): string
        {
            return 'NOT ' . \BCC\Trust\Onchain\Support\StoppedNetworks::stoppedSql($alias . '.operator_address');
        }

        /**
         * A validator on a stopped network reads `unknown` on its card, so no
         * status value selects it: every value carries the exclusion, in the
         * COUNT and the paged SELECT alike, ahead of the chain terms.
         */
        public function testTheStatusFilterExcludesStoppedNetworksForEveryValue(): void
        {
            foreach (['active', 'inactive', 'jailed'] as $status) {
                $GLOBALS['wpdb']->results = [];
                PageDiscoveryRepository::queryFromReadModel(['validator'], 'trust', false, '', 0.0, false, 0, 12, 1, '', false, '', $status, null, [3, 5]);

                foreach (self::discoveryStatements() as $sql) {
                    self::assertStringContainsString(
                        "v_chain.status = '{$status}' AND " . self::notStopped('v_chain') . ' AND v_chain.chain_id IN (3,5)',
                        $sql,
                        $status
                    );
                }
            }
            // The exclusion has no placeholder, so a literal `%` cannot reach the statement.
            self::assertStringNotContainsString('%', \BCC\Trust\Onchain\Support\StoppedNetworks::stoppedSql('v.operator_address'));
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

        /**
         * Without a status filter, the status filter excludes no chain: no
         * status term, no `1 = 0`, and the only chain allowlist is the one the
         * self-stake axes carry (F-635, below), which is given here as the
         * service gives it.
         */
        public function testWithoutAStatusFilterNoChainIsExcluded(): void
        {
            PageDiscoveryRepository::queryFromReadModel(['validator'], 'self_stake', false, '', 0.0, false, 0, 12, 1, '', false, 'cosmos', '', 1.0, [], [], [3], []);

            foreach (self::discoveryStatements() as $sql) {
                self::assertStringNotContainsString('v_chain.status =', $sql);
                self::assertStringNotContainsString('1 = 0', $sql);
                self::assertSame(
                    substr_count($sql, 'AND (v_chain.chain_id IN (3)) THEN v_chain.self_stake'),
                    substr_count($sql, 'v_chain.chain_id IN'),
                    'every chain allowlist is a self-stake axis, none a status filter'
                );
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

        // ── F-635: the self-stake axes read the self-stake the card shows ──

        /**
         * The self-stake of a `v_chain` row as its card shows it, prepared
         * for chains 3 and 8 without a cutoff and chain 5 with one.
         */
        private static function shownSelfStake358(): string
        {
            return self::shownSelfStake(
                "v_chain.chain_id IN (3,8)"
                . " OR (v_chain.chain_id = 5 AND (v_chain.status <> 'active' OR v_chain.last_indexed_at >= '2026-11-24 08:00:00'))"
            );
        }

        /**
         * A shown self-stake as the repository writes it: a validator on a
         * stopped network has none, then the chain terms.
         */
        private static function shownSelfStake(string $chainTerms): string
        {
            return 'CASE WHEN ' . self::notStopped('v_chain') . ' AND (' . $chainTerms . ') THEN v_chain.self_stake ELSE NULL END';
        }

        /**
         * The `min_self_stake` floor reads the shown self-stake, in the COUNT
         * and the paged SELECT alike, so a hidden row (NULL) never clears it.
         * The chain's own stored status is checked in SQL, so the cutoff is
         * applied whatever `status` was asked for (here: none).
         */
        public function testTheSelfStakeFloorReadsTheShownSelfStake(): void
        {
            PageDiscoveryRepository::queryFromReadModel(['validator'], 'trust', false, '', 0.0, false, 0, 12, 1, '', false, '', '', 1.5, [], [], [3, 5, 8], [5 => '2026-11-24 08:00:00']);

            foreach (self::discoveryStatements() as $sql) {
                self::assertStringContainsString(self::shownSelfStake358() . ' >= 1.500000', $sql);
                self::assertStringNotContainsString('v_chain.self_stake >=', $sql, 'the stored figure is never the floor');
            }
        }

        /**
         * `sort=self_stake` orders by the shown self-stake (DESC, so NULL
         * last), then the tiebreak. Only the paged SELECT carries an ORDER
         * BY, so only it binds the expression's values, after the WHERE's
         * and before LIMIT/OFFSET.
         */
        public function testTheSelfStakeSortOrdersByTheShownSelfStake(): void
        {
            PageDiscoveryRepository::queryFromReadModel(['validator'], 'self_stake', false, 'trusted', 0.0, false, 0, 12, 2, '', false, '', '', null, [], [], [3, 5, 8], [5 => '2026-11-24 08:00:00']);

            [$count, $main] = self::discoveryStatements();
            self::assertStringContainsString('COUNT(', $count);
            self::assertStringNotContainsString('THEN v_chain.self_stake', $count, 'the COUNT has no ORDER BY');
            self::assertStringNotContainsString('self_stake', $count);

            self::assertMatchesRegularExpression(
                '/ORDER BY COALESCE\(.+\), 0\) ASC, ' . preg_quote(self::shownSelfStake358(), '/') . ' DESC, p\.ID DESC\s+LIMIT 12 OFFSET 12$/s',
                trim($main)
            );
            self::assertStringContainsString("rm.reputation_tier = 'trusted'", $main, 'the WHERE values bind first');
            self::assertStringNotContainsString('v_chain.self_stake DESC', $main, 'the stored figure is never the sort key');
        }

        /** Both axes at once, with every other validator axis: each value lands where its placeholder is. */
        public function testBothSelfStakeAxesBindTheirValuesInOrder(): void
        {
            PageDiscoveryRepository::queryFromReadModel(['validator'], 'self_stake', false, '', 0.0, false, 0, 24, 3, 'moniker', false, 'cosmos', 'active', 2.0, [3, 5], [5 => '2026-11-24 08:00:00'], [3, 5], [5 => '2026-11-24 08:00:00']);

            $shown = self::shownSelfStake(
                "v_chain.chain_id IN (3)"
                . " OR (v_chain.chain_id = 5 AND (v_chain.status <> 'active' OR v_chain.last_indexed_at >= '2026-11-24 08:00:00'))"
            );

            [$count, $main] = self::discoveryStatements();
            foreach ([$count, $main] as $sql) {
                self::assertStringContainsString("c_chain.slug = 'cosmos'", $sql);
                self::assertStringContainsString("rm.page_type IN ('validator')", $sql);
                self::assertStringContainsString("v_chain.status = 'active'", $sql);
                self::assertStringContainsString("(v_chain.chain_id IN (3) OR (v_chain.chain_id = 5 AND v_chain.last_indexed_at >= '2026-11-24 08:00:00'))", $sql, 'the status filter is as before');
                self::assertStringContainsString($shown . ' >= 2.000000', $sql);
                self::assertStringContainsString("p.post_title LIKE '%moniker%'", $sql);
            }
            self::assertSame(1, substr_count($count, 'THEN v_chain.self_stake'), 'the COUNT carries the floor only');
            self::assertSame(2, substr_count($main, 'THEN v_chain.self_stake'), 'the paged SELECT carries the floor and the sort');
            self::assertMatchesRegularExpression('/ ' . preg_quote($shown, '/') . ' DESC, p\.ID DESC\s+LIMIT 24 OFFSET 48$/s', trim($main));
        }

        /** No current chain: no row shows a self-stake, so the floor admits none and the sort is a tie. */
        public function testWithNoCurrentChainNoRowHasASelfStake(): void
        {
            PageDiscoveryRepository::queryFromReadModel(['validator'], 'self_stake', false, '', 0.0, false, 0, 12, 1, '', false, '', '', 1.0, [], [], [], []);

            $none = self::shownSelfStake('1 = 0');
            [$count, $main] = self::discoveryStatements();
            self::assertStringContainsString($none . ' >= 1.000000', $count);
            self::assertStringContainsString($none . ' >= 1.000000', $main);
            self::assertStringContainsString($none . ' DESC, p.ID DESC', $main);
        }

        /** The current chains are positive integers, once each; a cutoff for a non-current chain is ignored. */
        public function testTheStakeChainsArePositiveIntegersOnceAndCutoffsNeedACurrentChain(): void
        {
            PageDiscoveryRepository::queryFromReadModel(['validator'], 'trust', false, '', 0.0, false, 0, 12, 1, '', false, '', '', 1.0, [], [], ['3', 0, -1, 3, 8], [9 => '2026-11-24 08:00:00']);

            foreach (self::discoveryStatements() as $sql) {
                self::assertStringContainsString(self::shownSelfStake('v_chain.chain_id IN (3,8)') . ' >= 1.000000', $sql);
                self::assertStringNotContainsString('chain_id = 9', $sql);
            }
        }

        /** Without a self-stake axis, nothing about self-stake enters the SQL. */
        public function testWithoutASelfStakeAxisTheSqlNamesNoSelfStake(): void
        {
            PageDiscoveryRepository::queryFromReadModel(['validator'], 'trust', false, '', 0.0, false, 0, 12, 1, '', false, 'cosmos', 'active', null, [3], [], [3, 5], [5 => '2026-11-24 08:00:00']);

            foreach (self::discoveryStatements() as $sql) {
                self::assertStringNotContainsString('self_stake', $sql);
            }
        }

        /**
         * End to end through PageDiscoveryService: the self-stake axes get
         * the current chains and EVERY current chain's cutoff, whatever
         * `status` was asked for (none, or one the status filter never
         * judges), while the status filter keeps its own rule. A stale chain
         * is not current, so its rows have no self-stake.
         */
        public function testTheServicePassesEveryCurrentChainsCutoffToTheSelfStakeAxes(): void
        {
            require_once __DIR__ . '/../Stubs/breaker-real-stubs.php';
            \BccBreakerStore::reset();
            \BCC\Trust\Onchain\Support\ValidatorStatusProjection::reset();
            \BccBreakerStore::$cache['bcc_chains:active_all'] = [
                (object) ['id' => '3', 'slug' => 'cosmos', 'chain_type' => 'cosmos'],
                (object) ['id' => '5', 'slug' => 'kujira', 'chain_type' => 'cosmos'],
                (object) ['id' => '8', 'slug' => 'solana', 'chain_type' => 'solana'],
            ];
            update_option('bcc_onchain_last_success_3', time() - 60, false);
            update_option('bcc_onchain_last_success_5', time() - (\BCC\Trust\Onchain\Support\ValidatorStatusProjection::STALE_AFTER + 1), false); // stale
            update_option('bcc_onchain_last_success_8', time() - 60, false);
            \BCC\Trust\Onchain\Support\ValidatorIndexCleanRuns::record(3, '2026-11-24 08:00:00');
            \BCC\Trust\Onchain\Support\ValidatorIndexCleanRuns::record(3, '2026-11-24 12:00:00');
            \BCC\Trust\Onchain\Support\ValidatorIndexCleanRuns::record(5, '2026-11-24 08:00:00');
            \BCC\Trust\Onchain\Support\ValidatorIndexCleanRuns::record(5, '2026-11-24 12:00:00');
            \BCC\Trust\Onchain\Support\ValidatorIndexCleanRuns::record(8, '2026-11-24 12:00:00');

            $shown = self::shownSelfStake(
                "v_chain.chain_id IN (8)"
                . " OR (v_chain.chain_id = 3 AND (v_chain.status <> 'active' OR v_chain.last_indexed_at >= '2026-11-24 08:00:00'))"
            );

            $service = (new \ReflectionClass(\BCC\Trust\Core\Services\PageDiscoveryService::class))->newInstanceWithoutConstructor();
            $query   = new \ReflectionMethod($service, 'executeReadModelQuery');
            $query->setAccessible(true);

            // No status filter, a floor: the cutoff is applied all the same.
            $query->invoke($service, ['validator'], 'trust', false, '', 0.0, false, 0, 12, 1, '', false, '', '', 1.0);
            foreach (self::discoveryStatements() as $sql) {
                self::assertStringContainsString($shown . ' >= 1.000000', $sql);
                self::assertStringNotContainsString('v_chain.status = ', $sql, 'no status filter');
                self::assertStringNotContainsString('chain_id = 5', $sql, 'a stale chain is not current');
            }

            // A status the status filter never judges, sorted by self-stake:
            // the status filter keeps the plain allowlist; the sort has the cutoff.
            $GLOBALS['wpdb']->results = [];
            $query->invoke($service, ['validator'], 'self_stake', false, '', 0.0, false, 0, 12, 1, '', false, '', 'jailed', null);
            [$count, $main] = self::discoveryStatements();
            foreach ([$count, $main] as $sql) {
                self::assertStringContainsString("v_chain.status = 'jailed'", $sql);
                self::assertStringContainsString('v_chain.chain_id IN (3,8)', $sql);
            }
            self::assertStringNotContainsString('last_indexed_at', $count, 'the jailed filter has no cutoff');
            [$where, $order] = explode('ORDER BY', $main, 2);
            self::assertStringNotContainsString('last_indexed_at', $where);
            self::assertStringContainsString($shown . ' DESC, p.ID DESC', $order);

            // No validator axis: the service reads no chain at all.
            $GLOBALS['wpdb']->results = [];
            $query->invoke($service, ['validator'], 'trust', false, '', 0.0, false, 0, 12, 1, '', false, '', '', null);
            foreach (self::discoveryStatements() as $sql) {
                self::assertStringNotContainsString('v_chain', $sql);
            }
        }

        // ── Explore active-first: `quiet_last` ───────────────────────────

        private static function quietMain(string $sort, bool $quietLast, string $search = ''): string
        {
            $GLOBALS['wpdb']->results = [];
            PageDiscoveryRepository::queryFromReadModel(['validator'], $sort, false, '', 0.0, false, 0, 12, 2, $search, false, '', '', null, [], [], [], [], $quietLast);

            return self::mainSql();
        }

        /** Without the flag the statement is today's: no quiet tier, for any sort. */
        public function testWithoutTheFlagNoSortHasAQuietTier(): void
        {
            foreach (['trust', '', 'endorsements', 'newest', 'followers', 'self_stake'] as $sort) {
                $sql = self::quietMain($sort, false);
                self::assertStringNotContainsString('cl_quiet', $sql, "sort '{$sort}'");
                self::assertStringNotContainsString('THEN 0 ELSE 1 END', $sql, "sort '{$sort}'");
            }
        }

        /**
         * With the flag, the default ranking is ordered: network-active key,
         * then the quiet tier, THEN the named-first key, ranking, tiebreak
         * (owner ruling: active first wins over named first, only for this list).
         */
        public function testTheQuietTierLeadsAndTheNamedKeyOrdersInsideIt(): void
        {
            foreach (['trust', ''] as $sort) {
                $sql = self::quietMain($sort, true);
                self::assertMatchesRegularExpression(
                    '/ORDER BY CASE WHEN net_active\.post_id IS NULL THEN 1 ELSE 0 END ASC,\s+CASE WHEN \(\s*ABS\(rm\.trust_score - 50\.000000\) > 0\.0001.+?\) THEN 0 ELSE 1 END ASC,\s+COALESCE\(\(.+?\), 0\) ASC,\s+\(\s*rm\.trust_score\s*\* rm\.confidence_score.+, p\.ID DESC\s+LIMIT \d+ OFFSET \d+$/s',
                    trim($sql),
                    "sort '{$sort}'"
                );
            }
        }

        /**
         * End to end through PageDiscoveryService: the active-first list gets the
         * current chains and the `active` cutoffs (a stale chain is left out), and
         * a status filter keeps its order with no key.
         */
        public function testTheServicePassesTheCurrentChainsAndCutoffsToTheNetworkActiveKey(): void
        {
            require_once __DIR__ . '/../Stubs/breaker-real-stubs.php';
            \BccBreakerStore::reset();
            \BCC\Trust\Onchain\Support\ValidatorStatusProjection::reset();
            \BccBreakerStore::$cache['bcc_chains:active_all'] = [
                (object) ['id' => '3', 'slug' => 'cosmos', 'chain_type' => 'cosmos'],
                (object) ['id' => '5', 'slug' => 'kujira', 'chain_type' => 'cosmos'],
                (object) ['id' => '8', 'slug' => 'solana', 'chain_type' => 'solana'],
            ];
            update_option('bcc_onchain_last_success_3', time() - 60, false);
            update_option('bcc_onchain_last_success_5', time() - (\BCC\Trust\Onchain\Support\ValidatorStatusProjection::STALE_AFTER + 1), false); // stale
            update_option('bcc_onchain_last_success_8', time() - 60, false);
            \BCC\Trust\Onchain\Support\ValidatorIndexCleanRuns::record(3, '2026-11-24 08:00:00');
            \BCC\Trust\Onchain\Support\ValidatorIndexCleanRuns::record(3, '2026-11-24 12:00:00');
            \BCC\Trust\Onchain\Support\ValidatorIndexCleanRuns::record(8, '2026-11-24 12:00:00');

            $service = (new \ReflectionClass(\BCC\Trust\Core\Services\PageDiscoveryService::class))->newInstanceWithoutConstructor();
            $query   = new \ReflectionMethod($service, 'executeReadModelQuery');
            $query->setAccessible(true);

            $query->invoke($service, ['validator'], 'trust', false, '', 0.0, false, 0, 12, 1, '', false, '', '', null, true);
            [$count, $main] = self::discoveryStatements();
            self::assertStringContainsString(
                "v_active.status = 'active' AND " . self::notStopped('v_active') . " AND (v_active.chain_id IN (8) OR (v_active.chain_id = 3 AND v_active.last_indexed_at >= '2026-11-24 08:00:00'))",
                $main
            );
            self::assertStringNotContainsString('chain_id = 5', $main, 'a stale chain is not current');
            self::assertStringNotContainsString('v_active', $count);

            // A status filter, with the flag: its own list, no key.
            $GLOBALS['wpdb']->results = [];
            $query->invoke($service, ['validator'], 'trust', false, '', 0.0, false, 0, 12, 1, '', false, '', 'jailed', null, true);
            foreach (self::discoveryStatements() as $sql) {
                self::assertStringNotContainsString('net_active', $sql);
            }

            // Without the flag the service reads no chain at all.
            $GLOBALS['wpdb']->results = [];
            $query->invoke($service, ['validator'], 'trust', false, '', 0.0, false, 0, 12, 1, '', false, '', '', null, false);
            foreach (self::discoveryStatements() as $sql) {
                self::assertStringNotContainsString('net_active', $sql);
                self::assertStringNotContainsString('v_chain', $sql);
            }
        }

        // ── Explore network-active first: `quiet_last` with no `status` ────

        /**
         * @param array<int, int|string> $chains current chains
         * @param array<int, string> $cutoffs unseen cutoffs for `active`
         * @return array{count: string, main: string}
         */
        private static function networkMain(array $chains, array $cutoffs = [], string $chain = '', string $status = '', string $sort = 'trust', bool $quietLast = true): array
        {
            $GLOBALS['wpdb']->results = [];
            PageDiscoveryRepository::queryFromReadModel(['validator'], $sort, false, '', 0.0, false, 0, 12, 2, '', false, $chain, $status, null, $chains, $cutoffs, [], [], $quietLast);
            [$count, $main] = self::discoveryStatements();

            return ['count' => $count, 'main' => $main];
        }

        /** The key is the outermost, and it reads the chain rule the `status` filter reads. */
        public function testTheNetworkActiveKeyIsOutermostAndUsesTheStatusRule(): void
        {
            $sql = self::networkMain([3, 5, 8], [5 => '2026-11-24 08:00:00'])['main'];

            self::assertStringContainsString('ORDER BY CASE WHEN net_active.post_id IS NULL THEN 1 ELSE 0 END ASC,', $sql, 'first in the ORDER BY');
            self::assertMatchesRegularExpression('/\sLEFT JOIN \(\s*SELECT DISTINCT pm_active\.post_id\s+FROM \S+ pm_active\b.+\) net_active ON net_active\.post_id = p\.ID\s+WHERE /s', $sql, 'a LEFT JOIN of the active set, before the WHERE');
            self::assertStringContainsString("v_active.status = 'active' AND " . self::notStopped('v_active') . " AND (v_active.chain_id IN (3,8) OR (v_active.chain_id = 5 AND v_active.last_indexed_at >= '2026-11-24 08:00:00'))", $sql, 'same terms as the status filter, on its own alias, a stopped network excluded');
            self::assertStringContainsString("pm_active.meta_key = '_bcc_onchain_validator_id'", $sql);
            self::assertSame(1, substr_count($sql, 'v_active.status'), 'one key');
            self::assertStringNotContainsString('pm_validator', $sql, 'no INNER JOIN to the validator row: pages with none stay in the list');
        }

        /** No current chain: nothing reads active, so every page is in the second half. */
        public function testWithNoCurrentChainNoPageIsNetworkActive(): void
        {
            $sql = self::networkMain([])['main'];

            self::assertStringContainsString("v_active.status = 'active' AND 1 = 0", $sql);
        }

        /** The COUNT never carries the key. */
        public function testTheCountDoesNotCarryTheKey(): void
        {
            $count = self::networkMain([3])['count'];

            self::assertStringNotContainsString('v_active', $count);
            self::assertStringNotContainsString('net_active', $count);
            self::assertStringNotContainsString('ORDER BY', $count);
        }

        /** With the chain filter the validator row is already joined: the key reads it, no subquery. */
        public function testWithAChainFilterTheKeyReadsTheJoinedRow(): void
        {
            $sql = self::networkMain([3, 5], [], 'cosmos')['main'];

            self::assertMatchesRegularExpression(
                "/ORDER BY CASE WHEN v_chain\\.status = 'active' AND " . preg_quote(self::notStopped('v_chain'), '/') . " AND v_chain\\.chain_id IN \\(3,5\\) THEN 0 ELSE 1 END ASC,\\s+CASE WHEN \\(/",
                $sql
            );
            self::assertStringNotContainsString('v_active', $sql);
            self::assertStringNotContainsString('net_active', $sql);
        }

        /**
         * `ql2` marks the list's new order. A cached page of the old one (`ql1`)
         * is never read again, so no one sees it for up to the TTL after a deploy.
         */
        public function testTheCacheKeyNamesTheNewOrder(): void
        {
            $service = (new \ReflectionClass(\BCC\Trust\Core\Services\PageDiscoveryService::class))->newInstanceWithoutConstructor();
            $build   = new \ReflectionMethod($service, 'buildCacheKey');
            $build->setAccessible(true);

            $with    = (string) $build->invoke($service, ['validator'], 'trust', false, '', 0.0, false, 0, 12, 1, '', false, '', '', null, true);
            $without = (string) $build->invoke($service, ['validator'], 'trust', false, '', 0.0, false, 0, 12, 1, '', false, '', '', null, false);

            self::assertStringEndsWith('_ql2', $with);
            self::assertStringEndsWith('_ql0', $without);
            self::assertNotSame($with, $without);
        }

        /** The status filter, a chosen sort and the absent flag keep today's statement. */
        public function testNothingElseGainsTheKey(): void
        {
            foreach (['endorsements', 'newest', 'followers', 'self_stake'] as $sort) {
                self::assertSame(self::networkMain([3], [], '', '', $sort, false)['main'], self::networkMain([3], [], '', '', $sort, true)['main'], "sort '{$sort}'");
            }
            foreach (['jailed', 'active'] as $status) {
                $sql     = self::networkMain([3], [], '', $status)['main'];
                $orderBy = substr($sql, (int) strpos($sql, 'ORDER BY'));
                self::assertStringNotContainsString('net_active', $sql, "status={$status} keeps its order");
                // That statement takes the joined branch, so the key would read v_chain.
                self::assertStringNotContainsString('v_chain.status', $orderBy, "status={$status}: no active-first term in the ORDER BY");
                self::assertStringNotContainsString('v_chain.', substr($orderBy, 0, (int) strpos($orderBy, 'CASE WHEN (')), "status={$status}: nothing ahead of the quiet key");
            }
            self::assertStringNotContainsString('net_active', self::networkMain([3], [], '', '', 'trust', false)['main'], 'without the flag');
            self::assertStringNotContainsString('net_active', self::networkMain([3], [], '', '', 'newest')['main'], 'a chosen sort');
        }

        /** Without the flag the named-first key is still the FIRST key: F-560 is untouched. */
        public function testWithoutTheFlagTheNamedKeyStillLeads(): void
        {
            foreach (['trust', '', 'newest'] as $sort) {
                self::assertMatchesRegularExpression(
                    '/ORDER BY COALESCE\(\(.+?\), 0\) ASC,\s+\S/s',
                    self::quietMain($sort, false),
                    "sort '{$sort}'"
                );
            }
        }

        /** Every user-chosen sort keeps its meaning: the flag changes nothing for them. */
        public function testAChosenSortIsUnchangedByTheFlag(): void
        {
            foreach (['endorsements', 'newest', 'followers', 'self_stake'] as $sort) {
                self::assertSame(self::quietMain($sort, false), self::quietMain($sort, true), "sort '{$sort}'");
            }
        }

        /** No COUNT carries the tier: the total is exactly as before. */
        public function testNoCountCarriesTheQuietTier(): void
        {
            $GLOBALS['wpdb']->results = [];
            PageDiscoveryRepository::queryFromReadModel(['validator'], 'trust', false, '', 0.0, false, 0, 12, 2, '', false, '', '', null, [], [], [], [], true);
            $counts = array_values(array_filter($GLOBALS['wpdb']->results, static fn (string $sql): bool => str_contains($sql, 'COUNT(')));
            self::assertCount(1, $counts);
            self::assertStringNotContainsString('cl_quiet', $counts[0]);
            self::assertStringNotContainsString('THEN 0 ELSE 1 END', $counts[0]);
        }

        /**
         * The scored half is ScoreState::forReadModel()'s rule: every column that
         * method reads (found by reading its source, so a counter added there
         * fails here) is a `<> 0` term, the score is a deviation from the bound
         * neutral, and nothing else is.
         */
        public function testTheScoredBranchHasExactlyScoreStatesFields(): void
        {
            $method = new \ReflectionMethod(\BCC\Trust\Core\Support\ScoreState::class, 'forReadModel');
            $lines  = array_slice(
                file((string) $method->getFileName(), FILE_IGNORE_NEW_LINES) ?: [],
                $method->getStartLine() - 1,
                $method->getEndLine() - $method->getStartLine() + 1
            );
            $code = implode("\n", array_filter($lines, static fn (string $l): bool => !preg_match('~^\s*(//|\*|/\*)~', $l)));
            preg_match_all('/\$row->(\w+) \?\? null/', $code, $found);
            $fields = array_values(array_unique($found[1]));
            self::assertContains('trust_score', $fields, 'precondition: ScoreState reads the score');
            self::assertGreaterThanOrEqual(8, count($fields), 'precondition: and its counters');

            $sql = self::quietMain('trust', true);
            preg_match('/CASE WHEN \((.+?)\) THEN 0 ELSE 1 END/s', $sql, $m);
            $condition = $m[1] ?? '';
            self::assertNotSame('', $condition);

            $counters = array_values(array_diff($fields, ['trust_score']));
            preg_match_all('/rm\.(\w+) <> 0/', $condition, $terms);
            sort($counters);
            $got = $terms[1];
            sort($got);
            self::assertSame($counters, $got, 'the <> 0 terms are ScoreState\'s counters, no more, no fewer');
            self::assertStringContainsString('ABS(rm.trust_score - 50.000000) > 0.0001', $condition);
        }

        /** The baseline is the writers' accessor, never a literal in the SQL. */
        public function testTheNeutralBaselineComesFromTheAccessor(): void
        {
            // The constant is fixed by the bootstrap, so the value cannot be varied here:
            // the SQL is checked against the accessor, and the method's source for a literal.
            $neutral = sprintf('%F', (float) \BCC\Trust\Core\Services\TrustScoreService::neutral());
            self::assertStringContainsString("ABS(rm.trust_score - {$neutral}) > 0.0001", self::quietMain('trust', true));

            $method = new \ReflectionMethod(PageDiscoveryRepository::class, 'quietSql');
            $source = implode("\n", array_slice(
                file((string) $method->getFileName(), FILE_IGNORE_NEW_LINES) ?: [],
                $method->getStartLine() - 1,
                $method->getEndLine() - $method->getStartLine() + 1
            ));
            self::assertStringContainsString('TrustScoreService::neutral()', $source);
            self::assertDoesNotMatchRegularExpression('/trust_score\s*-\s*\d/', $source, 'no literal baseline');
        }

        /** Claimed = a verified owner claim on the page (the source of `is_claimed`), watched = a follower. */
        public function testClaimedAndWatchedAreTheOtherTwoBranches(): void
        {
            $sql = self::quietMain('trust', true);

            self::assertStringContainsString('OR rm.follower_count > 0', $sql);
            self::assertMatchesRegularExpression(
                "/EXISTS \(\s*SELECT 1 FROM wp_bcc_onchain_claims cl_quiet\s+WHERE cl_quiet\.entity_type = 'page'\s+AND cl_quiet\.entity_id = p\.ID\s+AND cl_quiet\.status = 'verified'\s+AND cl_quiet\.claim_role IN \('operator','creator'\)\s*\)/",
                $sql
            );
            // Not the read model's wallet-link projection, and a follow is not a ScoreState signal.
            self::assertStringNotContainsString('has_verified_claim', $sql);
        }

        /** The tier's placeholders bind after the WHERE's (the search) and before LIMIT/OFFSET. */
        public function testThePlaceholdersBindInOrder(): void
        {
            $sql = self::quietMain('trust', true, 'abc');

            self::assertStringContainsString("p.post_title LIKE '%abc%'", $sql);
            self::assertStringContainsString("claim_role IN ('operator','creator')", $sql);
            self::assertMatchesRegularExpression('/LIMIT 12 OFFSET 12$/', trim($sql));
        }
    }

    /** Records every SELECT; reports 30 matches so the paged query runs. */
    final class PageDiscoverySqlCapturingWpdb
    {
        use \BCC\Trust\Tests\Support\WpdbFailedStatement;

        public string $prefix   = 'wp_';
        public string $posts    = 'wp_posts';
        public string $postmeta = 'wp_postmeta';
        public string $usermeta = 'wp_usermeta';
        public string $users    = 'wp_users';
        public string $last_error = '';

        /** @var list<string> */
        public array $results = [];

        /**
         * Real `wpdb::$last_result`, which `QuietReads::rows()` reads (F-230).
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
         * `QuietReads::rows()`, which calls `query()` explicitly and takes its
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
