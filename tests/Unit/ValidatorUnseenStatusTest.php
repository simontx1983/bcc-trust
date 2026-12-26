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

namespace BCC\Trust\Onchain\Tests\Unit {

    use BCC\Trust\Core\Services\CardViewService;
    use BCC\Trust\Onchain\Repositories\ValidatorRepository;
    use BCC\Trust\Onchain\REST\ValidatorGroupsEndpoint;
    use BCC\Trust\Onchain\Support\ValidatorIndexCleanRuns;
    use BCC\Trust\Onchain\Support\ValidatorStatusProjection;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;

    /**
     * A validator its chain no longer lists reads `unknown`.
     *
     * A clean index run stamps `last_indexed_at` on every row it returned and
     * records its own instant as that chain's clean run. A row that the last
     * UNSEEN_RUNS (2) clean runs left out has `last_indexed_at` older than the
     * second most recent clean run, and reads `unknown` in every member-facing
     * reader, the same way F-584 treats a chain that stopped answering. Nothing
     * is written to `status`, and a run that returns the row again restores it.
     */
    #[RunTestsInSeparateProcesses]
    #[PreserveGlobalState(false)]
    final class ValidatorUnseenStatusTest extends TestCase
    {
        private const CHAIN = 5;
        private const R0 = '2026-11-24 16:00:00'; // newest
        private const R1 = '2026-11-24 12:00:00';
        private const R2 = '2026-11-24 08:00:00';

        protected function setUp(): void
        {
            parent::setUp();
            require_once __DIR__ . '/../Stubs/breaker-real-stubs.php';
            \BccBreakerStore::reset();
            ValidatorStatusProjection::reset();
        }

        private static function heardFrom(int $chainId, int $secondsAgo): void
        {
            update_option('bcc_onchain_last_success_' . $chainId, time() - $secondsAgo, false);
        }

        private static function threeCleanRuns(int $chainId = self::CHAIN): void
        {
            ValidatorIndexCleanRuns::record($chainId, self::R2);
            ValidatorIndexCleanRuns::record($chainId, self::R1);
            ValidatorIndexCleanRuns::record($chainId, self::R0);
        }

        // ── The clean-run history ───────────────────────────────────────

        public function testItKeepsTheNewestRunsNewestFirst(): void
        {
            $older = [];
            for ($i = ValidatorIndexCleanRuns::KEEP - 2; $i > 0; $i--) {
                $older[] = sprintf('2026-11-20 %02d:00:00', $i);
            }
            // Two more than are kept: the two oldest drop off.
            ValidatorIndexCleanRuns::record(self::CHAIN, '2026-11-19 04:00:00');
            ValidatorIndexCleanRuns::record(self::CHAIN, '2026-11-19 08:00:00');
            foreach ($older as $run) {
                ValidatorIndexCleanRuns::record(self::CHAIN, $run);
            }
            self::threeCleanRuns();

            self::assertSame(
                array_slice(array_merge([self::R0, self::R1, self::R2], $older), 0, ValidatorIndexCleanRuns::KEEP),
                ValidatorIndexCleanRuns::forChain(self::CHAIN)
            );
            self::assertSame([], ValidatorIndexCleanRuns::forChain(6), 'per chain');
        }

        public function testTheSameRunRecordedTwiceIsOneEntry(): void
        {
            self::assertTrue(ValidatorIndexCleanRuns::record(self::CHAIN, self::R0));
            self::assertTrue(ValidatorIndexCleanRuns::record(self::CHAIN, self::R0));

            self::assertSame([self::R0], ValidatorIndexCleanRuns::forChain(self::CHAIN));
        }

        public function testAMalformedHistoryIsIgnoredNotTrusted(): void
        {
            update_option(ValidatorIndexCleanRuns::OPTION, [self::CHAIN => ['garbage', 123, null, '2026-11-24 25:99', self::R1]], false);
            self::assertSame([self::R1], ValidatorIndexCleanRuns::forChain(self::CHAIN));

            update_option(ValidatorIndexCleanRuns::OPTION, 'not an array', false);
            self::assertSame([], ValidatorIndexCleanRuns::forChain(self::CHAIN));
            self::assertTrue(ValidatorIndexCleanRuns::record(self::CHAIN, self::R0), 'a bad store is replaced, not crashed on');
            self::assertSame([self::R0], ValidatorIndexCleanRuns::forChain(self::CHAIN));
        }

        public function testABadInstantOrChainIsNotRecorded(): void
        {
            self::assertFalse(ValidatorIndexCleanRuns::record(self::CHAIN, '2026-11-24T16:00:00Z'));
            self::assertFalse(ValidatorIndexCleanRuns::record(0, self::R0));
            self::assertSame([], ValidatorIndexCleanRuns::forChain(self::CHAIN));
        }

        public function testTheJudgementFitsInWhatIsKept(): void
        {
            self::assertSame(2, ValidatorStatusProjection::UNSEEN_RUNS);
            self::assertLessThanOrEqual(ValidatorIndexCleanRuns::KEEP, ValidatorStatusProjection::UNSEEN_RUNS);
            self::assertLessThanOrEqual(ValidatorIndexCleanRuns::KEEP, \BCC\Trust\Onchain\Services\ChainRefreshService::RETIRE_RUNS);
        }

        // ── The projection ──────────────────────────────────────────────

        public function testWithFewerThanTwoCleanRunsNoRowIsJudged(): void
        {
            self::heardFrom(self::CHAIN, 60);
            ValidatorIndexCleanRuns::record(self::CHAIN, self::R0);

            self::assertNull(ValidatorStatusProjection::unseenCutoff(self::CHAIN));
            self::assertFalse(ValidatorStatusProjection::isUnseen(self::CHAIN, null));
            self::assertSame('active', ValidatorStatusProjection::effective('active', self::CHAIN, null));
        }

        /** @return iterable<string, array{0: ?string, 1: string}> */
        public static function rows(): iterable
        {
            yield 'returned by the newest run'              => [self::R0, 'active'];
            yield 'returned by the run before, not the newest' => ['2026-11-24 14:00:00', 'active'];
            yield 'returned exactly at the second run'      => [self::R1, 'active'];
            yield 'one second before the second run'        => ['2026-11-24 11:59:59', 'unknown'];
            yield 'last returned by the third run'          => [self::R2, 'unknown'];
            yield 'never stamped'                           => [null, 'unknown'];
        }

        #[\PHPUnit\Framework\Attributes\DataProvider('rows')]
        public function testARowTheLastTwoCleanRunsLeftOutReadsUnknown(?string $lastIndexedAt, string $expected): void
        {
            self::heardFrom(self::CHAIN, 60);
            self::threeCleanRuns();

            self::assertSame(self::R1, ValidatorStatusProjection::unseenCutoff(self::CHAIN));
            self::assertSame($expected, ValidatorStatusProjection::effective('active', self::CHAIN, $lastIndexedAt));
        }

        public function testAStaleChainReadsUnknownWhateverTheRow(): void
        {
            self::heardFrom(self::CHAIN, ValidatorStatusProjection::STALE_AFTER + 1);
            self::threeCleanRuns();

            self::assertSame('unknown', ValidatorStatusProjection::effective('active', self::CHAIN, self::R0));
        }

        public function testUnseenCutoffsListOnlyChainsThatHaveOne(): void
        {
            self::threeCleanRuns(3);
            ValidatorIndexCleanRuns::record(4, self::R0);

            self::assertSame([3 => self::R1], ValidatorStatusProjection::unseenCutoffs('active', [3, 4, 5, 0]));
        }

        /**
         * Only a stored `active` is judged. On the Cosmos family and Polkadot
         * the index lists only the active set and enrichment writes every
         * other row's status, so a correct `inactive` is a row no clean run
         * returns: it must keep showing `inactive`, never `unknown`.
         *
         * @return iterable<string, array{0: string, 1: string}>
         */
        public static function storedStatuses(): iterable
        {
            yield 'active is judged'      => ['active', 'unknown'];
            yield 'inactive shows'        => ['inactive', 'inactive'];
            yield 'jailed shows'          => ['jailed', 'jailed'];
            yield 'an empty status shows' => ['', ''];
        }

        #[\PHPUnit\Framework\Attributes\DataProvider('storedStatuses')]
        public function testOnlyAStoredActiveIsJudgedUnseen(string $stored, string $expected): void
        {
            self::heardFrom(self::CHAIN, 60);
            self::threeCleanRuns();

            foreach ([self::R2, null] as $unseenAt) {
                self::assertTrue(ValidatorStatusProjection::isUnseen(self::CHAIN, $unseenAt), 'the row IS unseen');
                self::assertSame($stored === 'active', ValidatorStatusProjection::readsUnseen($stored, self::CHAIN, $unseenAt));
                self::assertSame($expected, ValidatorStatusProjection::effective($stored, self::CHAIN, $unseenAt));
            }
            self::assertFalse(ValidatorStatusProjection::readsUnseen($stored, self::CHAIN, self::R0), 'a listed row is never unseen');
        }

        public function testUnseenCutoffsAreForTheActiveFilterOnly(): void
        {
            self::threeCleanRuns(3);

            foreach (['inactive', 'jailed', '', 'unknown', 'Active'] as $status) {
                self::assertSame([], ValidatorStatusProjection::unseenCutoffs($status, [3]), "status '{$status}'");
            }
            self::assertSame([3 => self::R1], ValidatorStatusProjection::unseenCutoffs('active', [3]));
        }

        public function testTheCutoffIsReadOncePerRequest(): void
        {
            self::threeCleanRuns();
            self::assertSame(self::R1, ValidatorStatusProjection::unseenCutoff(self::CHAIN));

            ValidatorIndexCleanRuns::record(self::CHAIN, '2026-11-24 20:00:00');
            self::assertSame(self::R1, ValidatorStatusProjection::unseenCutoff(self::CHAIN), 'memoised for the request');

            ValidatorStatusProjection::reset();
            self::assertSame(self::R0, ValidatorStatusProjection::unseenCutoff(self::CHAIN));
        }

        // ── The stamp ───────────────────────────────────────────────────

        public function testMarkIndexedStampsInBoundedStatements(): void
        {
            $GLOBALS['wpdb'] = new UnseenStampWpdb();
            $addresses = [];
            for ($i = 0; $i < 1001; $i++) {
                $addresses[] = 'val' . $i;
            }
            $addresses[] = 'val7';  // a repeat
            $addresses[] = '';      // nothing

            self::assertTrue(ValidatorRepository::markIndexed(self::CHAIN, $addresses, self::R0));

            $sql = $GLOBALS['wpdb']->sql;
            self::assertCount(3, $sql, '1001 distinct addresses in statements of 500');
            foreach ($sql as $statement) {
                self::assertStringStartsWith("UPDATE wp_bcc_onchain_validators SET last_indexed_at = '" . self::R0 . "' WHERE chain_id = 5 AND operator_address IN (", $statement);
            }
            self::assertSame(500, substr_count($sql[0], "'val"));
            self::assertSame(1, substr_count($sql[2], "'val"));
            self::assertSame(1, substr_count(implode('', $sql), "'val7'"), 'once each');
        }

        public function testAFailedStatementIsReportedAndStopsTheStamp(): void
        {
            $GLOBALS['wpdb'] = new UnseenStampWpdb();
            $GLOBALS['wpdb']->failOn = 1;

            self::assertFalse(ValidatorRepository::markIndexed(self::CHAIN, array_map(static fn (int $i): string => 'v' . $i, range(1, 1200)), self::R0));
            self::assertCount(1, $GLOBALS['wpdb']->sql);
        }

        public function testNothingToStampSendsNothing(): void
        {
            $GLOBALS['wpdb'] = new UnseenStampWpdb();

            self::assertTrue(ValidatorRepository::markIndexed(self::CHAIN, ['', ''], self::R0));
            self::assertFalse(ValidatorRepository::markIndexed(0, ['val1'], self::R0));
            self::assertSame([], $GLOBALS['wpdb']->sql);
        }

        // ── The readers ─────────────────────────────────────────────────

        public function testTheCardAndValidatorStatsReadUnknownForAnUnseenRow(): void
        {
            self::heardFrom(self::CHAIN, 60);
            self::threeCleanRuns();

            $signals = new \ReflectionMethod(CardViewService::class, 'resolveOnchainSignals');
            $signals->setAccessible(true);
            $card = static fn (?string $at, string $status = 'active'): object => (object) [
                'status' => $status, 'uptime_30d' => '99.50', 'commission_rate' => '5.00', 'voting_power_rank' => '3',
                'total_stake' => '1000', 'self_stake' => '10', 'delegator_count' => '12', 'jailed_count' => '0',
                'fetched_at' => '2026-08-01 00:00:00', 'chain_id' => (string) self::CHAIN, 'last_indexed_at' => $at,
                'chain_slug' => 'cosmos', 'chain_name' => 'Cosmos Hub',
            ];
            $stats = static fn (?string $at, string $status = 'active'): object => (object) [
                'moniker' => 'Validator One', 'operator_address' => 'cosmosvaloper1one', 'status' => $status, 'commission_rate' => '5.00', 'total_stake' => '1000',
                'delegator_count' => '12', 'native_token' => 'atom', 'chain_name' => 'Cosmos Hub', 'page_slug' => null,
                'chain_id' => self::CHAIN, 'last_indexed_at' => $at,
            ];

            self::assertSame('active', $signals->invoke(null, 'validator', 9, [$card(self::R0)])['status'] ?? 'missing');
            self::assertSame('unknown', $signals->invoke(null, 'validator', 9, [$card(self::R2)])['status'] ?? 'missing');
            self::assertSame('active', ValidatorGroupsEndpoint::composeValidatorStats($stats(self::R1), null)['status'] ?? 'missing');
            self::assertSame('unknown', ValidatorGroupsEndpoint::composeValidatorStats($stats(null), null)['status'] ?? 'missing');

            // A stored `inactive` (or `jailed`) is a status a fetch saw: an
            // unlisted row with it shows as stored on both readers.
            foreach (['inactive', 'jailed'] as $stored) {
                self::assertSame($stored, $signals->invoke(null, 'validator', 9, [$card(self::R2, $stored)])['status'] ?? 'missing');
                self::assertSame($stored, ValidatorGroupsEndpoint::composeValidatorStats($stats(null, $stored), null)['status'] ?? 'missing');
            }
        }

        /** The three readers' queries select the column the projection needs. */
        public function testTheReadersQueriesSelectLastIndexedAt(): void
        {
            $src  = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Domain/Onchain/Repositories/ValidatorRepository.php');
            $code = '';
            foreach (token_get_all($src) as $t) {
                $code .= is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $t[1]) : $t;
            }

            foreach (['findCardRowsByPageIds', 'findSignalsByPageId', 'findCommunityStatsByIds'] as $method) {
                $at = strpos($code, 'function ' . $method . '(');
                self::assertNotFalse($at, $method);
                $next = strpos($code, 'public static function', $at + 10);
                $body = substr($code, $at, $next === false ? null : $next - $at);
                self::assertStringContainsString('v.last_indexed_at', $body, "{$method} selects v.last_indexed_at");
            }
        }
    }

    /** Records every statement; can fail the Nth. */
    final class UnseenStampWpdb
    {
        public string $prefix = 'wp_';
        public string $last_error = '';
        /** @var list<string> */
        public array $sql = [];
        public int $failOn = 0;

        /** @param mixed ...$args */
        public function prepare(string $sql, ...$args): string
        {
            $sql = str_replace(['%d', '%s'], ['%d', "'%s'"], $sql);
            return vsprintf($sql, $args);
        }

        /** @return int|false */
        public function query(string $sql)
        {
            $this->sql[] = $sql;

            return count($this->sql) === $this->failOn ? false : 1;
        }
    }
}
