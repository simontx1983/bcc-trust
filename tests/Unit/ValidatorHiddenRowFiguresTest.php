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
    use BCC\Trust\Core\Services\HallsService;
    use BCC\Trust\Onchain\Repositories\ValidatorRepository;
    use BCC\Trust\Onchain\REST\ValidatorGroupsEndpoint;
    use BCC\Trust\Onchain\Support\ValidatorIndexCleanRuns;
    use BCC\Trust\Onchain\Support\ValidatorStatusProjection;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;

    /**
     * F-635: a row the status projection hides shows no rank, stake or commission.
     *
     * The index writes rank and stake only on the rows a run returns. A
     * validator that left the set keeps the figures of its last run, and a
     * listed validator may hold that rank now. F-584 already reads such a row
     * (and every row on a stale chain) as `unknown`. The member-facing readers
     * now serve its rank, stake, commission and delegator figures as null from
     * the same decision, and the Hall chain preview leaves the row out.
     *
     * Driven through the real ValidatorStatusProjection, ValidatorIndexCleanRuns
     * and OnchainCircuitBreaker over breaker-real-stubs' option store.
     */
    #[RunTestsInSeparateProcesses]
    #[PreserveGlobalState(false)]
    final class ValidatorHiddenRowFiguresTest extends TestCase
    {
        private const CHAIN = 5;
        private const R0 = '2026-11-24 16:00:00'; // newest
        private const R1 = '2026-11-24 12:00:00'; // the unseen cutoff once R0..R2 are recorded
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

        private static function current(): void
        {
            self::heardFrom(self::CHAIN, 60);
        }

        private static function stale(): void
        {
            self::heardFrom(self::CHAIN, ValidatorStatusProjection::STALE_AFTER + 1);
        }

        private static function threeCleanRuns(): void
        {
            ValidatorIndexCleanRuns::record(self::CHAIN, self::R2);
            ValidatorIndexCleanRuns::record(self::CHAIN, self::R1);
            ValidatorIndexCleanRuns::record(self::CHAIN, self::R0);
        }

        /** @return array<string, mixed>|null */
        private static function signals(?string $lastIndexedAt, string $status = 'active', array $over = []): ?array
        {
            $method = new \ReflectionMethod(CardViewService::class, 'resolveOnchainSignals');
            $method->setAccessible(true);
            $row = (object) ($over + [
                'status' => $status, 'uptime_30d' => '99.50', 'commission_rate' => '5.00', 'voting_power_rank' => '3',
                'total_stake' => '1000.00000000', 'self_stake' => '10.00000000', 'delegator_count' => '12', 'jailed_count' => '0',
                'fetched_at' => '2026-08-01 00:00:00', 'chain_id' => (string) self::CHAIN, 'last_indexed_at' => $lastIndexedAt,
                // A chain whose stored percentage is served as it is.
                'chain_slug' => 'near', 'chain_name' => 'NEAR', 'chain_type' => 'near',
            ]);

            /** @var array<string, mixed>|null */
            return $method->invoke(null, 'validator', 9, [$row]);
        }

        /** @return array<string, mixed>|null */
        private static function stats(?string $lastIndexedAt, string $status = 'active'): ?array
        {
            return ValidatorGroupsEndpoint::composeValidatorStats((object) [
                'moniker' => 'Validator One', 'operator_address' => 'cosmosvaloper1one', 'status' => $status, 'commission_rate' => '5.00', 'total_stake' => '1000',
                'delegator_count' => '12', 'native_token' => 'atom', 'chain_name' => 'Cosmos Hub', 'page_slug' => null,
                'chain_id' => self::CHAIN, 'last_indexed_at' => $lastIndexedAt,
            ], null);
        }

        // ── The predicate ───────────────────────────────────────────────

        /** @return iterable<string, array{0: string, 1: ?string, 2: bool}> */
        public static function rows(): iterable
        {
            foreach (['active', 'jailed', 'inactive', 'unknown'] as $status) {
                foreach (['listed' => self::R0, 'at the cutoff' => self::R1, 'unlisted' => self::R2, 'never stamped' => null] as $label => $at) {
                    foreach ([false, true] as $stale) {
                        yield sprintf('%s, %s, %s chain', $status, $label, $stale ? 'stale' : 'current') => [$status, $at, $stale];
                    }
                }
            }
        }

        /** hidesStoredRow() is exactly "effective() replaced the stored status". */
        #[DataProvider('rows')]
        public function testTheRowIsHiddenExactlyWhenTheStatusIsReplaced(string $status, ?string $at, bool $stale): void
        {
            $stale ? self::stale() : self::current();
            self::threeCleanRuns();

            $hidden = ValidatorStatusProjection::hidesStoredRow($status, self::CHAIN, $at);

            self::assertSame($hidden ? 'unknown' : $status, ValidatorStatusProjection::effective($status, self::CHAIN, $at));
            self::assertSame(
                $stale || ($status === 'active' && ($at === null || $at < self::R1)),
                $hidden,
                'stale chain, or an `active` row the last two clean runs left out'
            );
        }

        public function testAStoredUnknownOnACurrentChainIsNotHidden(): void
        {
            self::current();
            self::threeCleanRuns();

            self::assertFalse(ValidatorStatusProjection::hidesStoredRow('unknown', self::CHAIN, null));
        }

        // ── The card's onchain_signals ──────────────────────────────────

        public function testAListedRowShowsItsFigures(): void
        {
            self::current();
            self::threeCleanRuns();

            $s = self::signals(self::R0);

            self::assertIsArray($s);
            self::assertSame(['active', 3, '1000.00000000', '10.00000000', 12], [$s['status'], $s['voting_power_rank'], $s['total_stake'], $s['self_stake'], $s['delegator_count']]);
        }

        public function testAnUnlistedRowShowsNoRankStakeCommissionOrDelegators(): void
        {
            self::current();
            self::threeCleanRuns();

            $s = self::signals(self::R2);

            self::assertIsArray($s);
            self::assertSame('unknown', $s['status']);
            self::assertSame([null, null, null, null], [$s['voting_power_rank'], $s['total_stake'], $s['self_stake'], $s['delegator_count']]);
            // Past jailings are history, not a current figure: the one count that stays.
            self::assertSame([null, null, 0], [$s['uptime_30d'], $s['commission_rate'], $s['jailed_count']]);
        }

        /** A Cosmos signing figure reaches the card with the blocks it covers, and not from a hidden row. */
        public function testTheCardCarriesACosmosSigningFigureWithItsBlocks(): void
        {
            self::current();
            self::threeCleanRuns();
            $cosmos = [
                'chain_type' => 'cosmos', 'uptime_at' => gmdate('Y-m-d H:i:s'),
                'uptime_window_blocks' => '10000', 'uptime_missed_blocks' => '50',
            ];

            $listed = self::signals(self::R0, 'active', $cosmos);
            $hidden = self::signals(self::R2, 'active', $cosmos);
            $old    = self::signals(self::R0, 'active', ['chain_type' => 'cosmos']);

            self::assertIsArray($listed);
            self::assertIsArray($hidden);
            self::assertIsArray($old);
            $keys = static fn (array $s): array => [$s['uptime_30d'], $s['uptime_window_blocks'], $s['uptime_missed_blocks']];
            self::assertSame([0.995, 10000, 50], $keys($listed));
            self::assertSame([null, null, null], $keys($hidden));
            self::assertSame([null, null, null], $keys($old), 'a figure measured before the window was read');
        }

        public function testEveryRowOnAStaleChainShowsNoRankStakeOrDelegators(): void
        {
            self::stale();
            self::threeCleanRuns();

            $s = self::signals(self::R0);

            self::assertIsArray($s);
            self::assertSame('unknown', $s['status']);
            self::assertSame([null, null, null, null], [$s['voting_power_rank'], $s['total_stake'], $s['self_stake'], $s['delegator_count']]);
        }

        /**
         * A stored `inactive` is a status a fetch saw: shown with its stake,
         * listed or not. Its rank is left over from when it was active.
         */
        public function testAStoredInactiveUnlistedRowKeepsItsStakeAndNoRank(): void
        {
            self::current();
            self::threeCleanRuns();

            $s = self::signals(self::R2, 'inactive');

            self::assertIsArray($s);
            self::assertSame(['inactive', null, '1000.00000000', 12], [$s['status'], $s['voting_power_rank'], $s['total_stake'], $s['delegator_count']]);
        }

        /** @return iterable<string, array{0: string, 1: int|null}> */
        public static function ranksByStatus(): iterable
        {
            yield 'active'   => ['active', 3];
            yield 'inactive' => ['inactive', null];
            yield 'jailed'   => ['jailed', null];
            // Not a statement that it left the set: nothing is blanked.
            yield 'unknown'  => ['unknown', 3];
        }

        /** Listed or not makes no difference: only the active set is ranked. */
        #[DataProvider('ranksByStatus')]
        public function testOnlyAValidatorStillInTheSetShowsARank(string $status, ?int $rank): void
        {
            self::current();
            self::threeCleanRuns();

            $s = self::signals(self::R0, $status);

            self::assertIsArray($s);
            self::assertSame([$status, $rank], [$s['status'], $s['voting_power_rank']]);
        }

        public function testWithFewerThanTwoCleanRunsNoRowIsHidden(): void
        {
            self::current();
            ValidatorIndexCleanRuns::record(self::CHAIN, self::R0);

            $s = self::signals(null);

            self::assertIsArray($s);
            self::assertSame(['active', 3], [$s['status'], $s['voting_power_rank']]);
        }

        // ── validator_stats ─────────────────────────────────────────────

        public function testValidatorStatsShowNoStakeCommissionOrDelegatorsForAHiddenRow(): void
        {
            self::current();
            self::threeCleanRuns();

            $listed   = self::stats(self::R1);
            $unlisted = self::stats(null);

            self::assertIsArray($listed);
            self::assertIsArray($unlisted);
            self::assertSame(['active', 1000.0, 12, 5.0], [$listed['status'], $listed['total_stake'], $listed['delegator_count'], $listed['commission']]);
            self::assertSame(['unknown', null, null, null], [$unlisted['status'], $unlisted['total_stake'], $unlisted['delegator_count'], $unlisted['commission']]);

            // Not hidden: a status a fetch saw, on a row no run returns.
            foreach (['inactive', 'jailed', 'unknown'] as $status) {
                $kept = self::stats(null, $status);
                self::assertIsArray($kept);
                self::assertSame([$status, 5.0], [$kept['status'], $kept['commission']]);
            }
        }

        public function testValidatorStatsOnAStaleChainShowNoStakeCommissionOrDelegators(): void
        {
            self::stale();

            $s = self::stats(self::R0);

            self::assertIsArray($s);
            self::assertSame(['unknown', null, null, null], [$s['status'], $s['total_stake'], $s['delegator_count'], $s['commission']]);
        }

        // ── The Hall chain preview ──────────────────────────────────────

        /** @return list<object> */
        private static function preview(): array
        {
            $method = new \ReflectionMethod(HallsService::class, 'previewValidatorRows');
            $method->setAccessible(true);

            /** @var list<object> */
            return $method->invoke(null, self::CHAIN);
        }

        private static function normalised(string $sql): string
        {
            return trim((string) preg_replace('/\s+/', ' ', $sql));
        }

        public function testAStaleChainPreviewsNoValidatorsAndReadsNothing(): void
        {
            $GLOBALS['wpdb'] = new HiddenRowPreviewWpdb();
            self::stale();
            self::threeCleanRuns();

            self::assertSame([], self::preview());
            self::assertSame([], $GLOBALS['wpdb']->sql);
        }

        public function testAChainWithACutoffPreviewsOnlyListedValidators(): void
        {
            $GLOBALS['wpdb'] = new HiddenRowPreviewWpdb();
            self::current();
            self::threeCleanRuns();

            self::preview();

            self::assertCount(1, $GLOBALS['wpdb']->sql);
            self::assertStringEndsWith(
                "FROM wp_bcc_onchain_validators WHERE chain_id = 5 AND status NOT IN ('inactive', 'jailed') AND last_indexed_at >= '" . self::R1 . "' ORDER BY total_stake DESC LIMIT 6",
                self::normalised($GLOBALS['wpdb']->sql[0])
            );
        }

        public function testAChainWithoutACutoffPreviewsAsBefore(): void
        {
            $GLOBALS['wpdb'] = new HiddenRowPreviewWpdb();
            self::current();
            ValidatorIndexCleanRuns::record(self::CHAIN, self::R0);

            self::preview();

            self::assertCount(1, $GLOBALS['wpdb']->sql);
            self::assertStringEndsWith(
                "FROM wp_bcc_onchain_validators WHERE chain_id = 5 AND status NOT IN ('inactive', 'jailed') ORDER BY total_stake DESC LIMIT 6",
                self::normalised($GLOBALS['wpdb']->sql[0])
            );
        }

        public function testTheRepositoryReadWithoutACutoffIsUnchanged(): void
        {
            $GLOBALS['wpdb'] = new HiddenRowPreviewWpdb();

            ValidatorRepository::getActiveForChain(7, 25);

            self::assertStringEndsWith(
                "FROM wp_bcc_onchain_validators WHERE chain_id = 7 AND status NOT IN ('inactive', 'jailed') ORDER BY total_stake DESC LIMIT 25",
                self::normalised($GLOBALS['wpdb']->sql[0])
            );
        }
    }

    /** Records each SELECT; answers no rows. */
    final class HiddenRowPreviewWpdb
    {
        public string $prefix = 'wp_';
        public string $last_error = '';
        /** @var list<string> */
        public array $sql = [];

        /** @param mixed ...$args */
        public function prepare(string $sql, ...$args): string
        {
            $sql = str_replace(['%d', '%s'], ['%d', "'%s'"], $sql);
            return vsprintf($sql, $args);
        }

        /** @return list<object> */
        public function get_results(string $sql): array
        {
            $this->sql[] = $sql;

            return [];
        }
    }
}
