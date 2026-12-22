<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Services\EnrichmentScheduler;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Every due validator gets its turn. Real table, real selection query.
 *
 * The order used to be "no self-stake first, then highest stake". Some chains
 * never send a self-stake, so all their rows went first every day, and the
 * rest were compared by raw stake across tokens with different units. A chain
 * that loses both comparisons was not reached while the others filled the
 * run's places ({@see testTheOldOrderNeverReachedTheSmallChain()}).
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversMethod(ValidatorRepository::class, 'fetchEnrichmentBatch')]
#[CoversMethod(ValidatorRepository::class, 'enrichmentBacklog')]
#[CoversMethod(ValidatorRepository::class, 'markEnrichmentFailure')]
final class ValidatorReadQueueIntegrationTest extends TestCase
{
    private const NO_SELF_STAKE = 1; // a chain that never sends one
    private const BIG_NUMBERS   = 2; // a token with large raw amounts
    private const SMALL         = 3; // small raw amounts, self-stakes stored
    private const CLEAN_RUN     = 7200; // the chain's last clean run, seconds ago

    private static int $now;

    protected function setUp(): void
    {
        global $wpdb;
        self::$now = time();
        $wpdb->query('TRUNCATE TABLE `' . ValidatorRepository::table() . '`');
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->query('SET timestamp = DEFAULT');
    }

    private static function at(int $secondsAgo): string
    {
        return gmdate('Y-m-d H:i:s', self::$now - $secondsAgo);
    }

    /** @param array<string, mixed> $over */
    private static function row(int $chain, string $address, array $over = []): int
    {
        global $wpdb;
        $ok = $wpdb->insert(ValidatorRepository::table(), $over + [
            'operator_address'    => $address,
            'chain_id'            => $chain,
            'status'              => 'active',
            'total_stake'         => '100',
            'self_stake'          => '5',
            'fetched_at'          => self::at(0),
            'expires_at'          => self::at(0),
            'last_enriched_at'    => self::at(2 * 86400),
            'last_indexed_at'     => self::at(0),
            'next_enrichment_at'  => self::at(3600),
            'enrichment_attempts' => 0,
        ]);
        self::assertNotFalse($ok, 'fixture insert: ' . $wpdb->last_error);

        return (int) $wpdb->insert_id;
    }

    /** Ten due rows on each chain; the small chain's have waited longest. */
    private static function threeBusyChains(): void
    {
        for ($i = 0; $i < 10; $i++) {
            self::row(self::NO_SELF_STAKE, "none-{$i}", ['self_stake' => null, 'next_enrichment_at' => self::at(60 + $i)]);
            self::row(self::BIG_NUMBERS, "big-{$i}", ['total_stake' => '900000000', 'next_enrichment_at' => self::at(60 + $i)]);
            self::row(self::SMALL, "small-{$i}", ['next_enrichment_at' => self::at(6 * 86400 + $i)]);
        }
    }

    /**
     * @param array<int, string|null> $chains
     * @return list<string>
     */
    private static function batch(array $chains, int $perChain = 50, int $limit = 100): array
    {
        global $wpdb;
        $wpdb->last_error = '';
        $rows = ValidatorRepository::fetchEnrichmentBatch($chains, $perChain, $limit);
        self::assertSame('', $wpdb->last_error);

        return array_map(static fn (object $r): string => (string) $r->operator_address, $rows);
    }

    /** @return array<int, string|null> */
    private static function allChains(): array
    {
        return [self::NO_SELF_STAKE => null, self::BIG_NUMBERS => null, self::SMALL => null];
    }

    /** The defect, on the ORDER BY this replaces: 20 places, and the chain that waited 6 days gets none. */
    public function testTheOldOrderNeverReachedTheSmallChain(): void
    {
        global $wpdb;
        self::threeBusyChains();

        $picked = $wpdb->get_results(
            'SELECT chain_id FROM `' . ValidatorRepository::table() . '`
             WHERE (next_enrichment_at IS NULL OR next_enrichment_at <= UTC_TIMESTAMP())
               AND (retry_after IS NULL OR retry_after <= UTC_TIMESTAMP())
               AND enrichment_attempts < 10
             ORDER BY CASE
                    WHEN wallet_link_id IS NOT NULL AND self_stake IS NULL THEN 0
                    WHEN wallet_link_id IS NOT NULL THEN 1
                    WHEN self_stake IS NULL THEN 2
                    ELSE 3
                END ASC, total_stake DESC, last_enriched_at ASC
             LIMIT 20'
        );
        $chains = array_count_values(array_map(static fn (object $r): int => (int) $r->chain_id, $picked));
        ksort($chains);

        self::assertSame([self::NO_SELF_STAKE => 10, self::BIG_NUMBERS => 10], $chains);

        // The same rows, the same 20 places, the new order.
        $new = array_count_values(array_map(
            static fn (string $a): string => explode('-', $a)[0],
            self::batch(self::allChains(), 50, 20)
        ));
        ksort($new);
        self::assertSame(['big' => 6, 'none' => 7, 'small' => 7], $new);
    }

    /** Three chains of 30 due rows and 20 places a run: five runs read all 90, each once. */
    public function testEveryDueRowIsReachedInAsManyRunsAsTheRowsNeed(): void
    {
        foreach ([self::NO_SELF_STAKE => [null, '7'], self::BIG_NUMBERS => ['5', '900000000'], self::SMALL => ['5', '1']] as $chain => [$self, $stake]) {
            for ($i = 0; $i < 30; $i++) {
                self::row($chain, "{$chain}-{$i}", ['self_stake' => $self, 'total_stake' => $stake]);
            }
        }

        $read = [];
        for ($run = 0; $run < 5; $run++) {
            foreach (ValidatorRepository::fetchEnrichmentBatch(self::allChains(), 50, 20) as $row) {
                $read[] = (string) $row->operator_address;
                ValidatorRepository::markEnrichmentSuccess((int) $row->id, self::at(-43200));
            }
        }

        self::assertCount(90, $read);
        self::assertCount(90, array_unique($read));
        self::assertSame([], ValidatorRepository::enrichmentBacklog(self::allChains()));
    }

    public function testInsideAChainTheLongestDueGoesFirst(): void
    {
        self::row(self::SMALL, 'hour', ['next_enrichment_at' => self::at(3600), 'total_stake' => '999']);
        self::row(self::SMALL, 'week', ['next_enrichment_at' => self::at(7 * 86400), 'total_stake' => '1']);
        self::row(self::SMALL, 'day', ['next_enrichment_at' => self::at(86400), 'self_stake' => null]);
        self::row(self::SMALL, 'later', ['next_enrichment_at' => self::at(-60)]);

        self::assertSame(['week', 'day', 'hour'], self::batch([self::SMALL => null]));
    }

    public function testTheFirstClaimedRowGoesAheadThenOneAfterEveryFourOthers(): void
    {
        for ($i = 0; $i < 6; $i++) {
            self::row(self::SMALL, "open-{$i}", ['next_enrichment_at' => self::at(86400 - $i)]);
        }
        for ($i = 0; $i < 4; $i++) {
            self::row(self::SMALL, "claimed-{$i}", ['wallet_link_id' => 1, 'next_enrichment_at' => self::at(600 - $i)]);
        }

        self::assertSame(
            ['claimed-0', 'open-0', 'open-1', 'open-2', 'open-3', 'claimed-1', 'open-4', 'open-5', 'claimed-2', 'claimed-3'],
            self::batch([self::SMALL => null])
        );
    }

    /**
     * The worst case for the other rows: so many claimed ones that they always
     * fill their fifth. A twelfth of a real run's places (5, not 60) and 72
     * others, which need about four fifths of what is left to them. Hourly runs
     * over four simulated days, starting with every row due at once. A row is
     * read every 12 to 36 h.
     */
    public function testWithClaimedRowsFillingTheirShareEveryOtherRowIsStillReadWithinItsTime(): void
    {
        global $wpdb;
        for ($i = 0; $i < 72; $i++) {
            self::row(self::SMALL, "open-{$i}");
        }
        for ($i = 0; $i < 10; $i++) {
            self::row(self::SMALL, "claimed-{$i}", ['wallet_link_id' => 1 + $i]);
        }

        $runs        = 4 * 24;
        $lastRead    = [];
        $longest     = 0;
        $claimedRead = 0;
        for ($hour = 0; $hour < $runs; $hour++) {
            $now = self::$now + $hour * 3600;
            $wpdb->query('SET timestamp = ' . $now);
            foreach (array_slice(ValidatorRepository::fetchEnrichmentBatch([self::SMALL => null], 5, 10), 0, 5) as $row) {
                $address = (string) $row->operator_address;
                $linked  = $row->wallet_link_id !== null;
                $next    = $now + EnrichmentScheduler::refreshSeconds($address, $linked);
                ValidatorRepository::markEnrichmentSuccess((int) $row->id, gmdate('Y-m-d H:i:s', $next));
                if ($linked) {
                    $claimedRead++;
                    continue;
                }
                if (!isset($lastRead[$address])) {
                    self::assertLessThan(24, $hour, 'the first round, with everything due at once, takes under a day');
                }
                $longest            = max($longest, $now - ($lastRead[$address] ?? $now));
                $lastRead[$address] = $now;
            }
        }

        self::assertGreaterThanOrEqual($runs, $claimedRead, 'the claimed rows fill their fifth');
        self::assertCount(72, $lastRead, 'every other row was read');
        $longest = max($longest, $now - min($lastRead));
        self::assertLessThanOrEqual(37 * 3600, $longest, 'and again within 36 h, or at the hourly run after that');
    }

    /** A list that comes back short makes many rows due at once; they still only get their chain's turns. */
    public function testAShortListCannotFillTheRun(): void
    {
        for ($i = 0; $i < 150; $i++) {
            self::row(self::BIG_NUMBERS, "unlisted-{$i}", [
                'next_enrichment_at' => self::at(-86400),
                'last_indexed_at'    => self::at(self::CLEAN_RUN + 14400),
                'last_enriched_at'   => self::at(self::CLEAN_RUN + 3600),
            ]);
        }
        self::row(self::BIG_NUMBERS, 'overdue', ['next_enrichment_at' => self::at(86400)]);
        for ($i = 0; $i < 30; $i++) {
            self::row(self::SMALL, "small-{$i}", ['next_enrichment_at' => self::at(60)]);
            self::row(self::NO_SELF_STAKE, "none-{$i}", ['next_enrichment_at' => self::at(60)]);
        }

        $clean = self::at(self::CLEAN_RUN);
        $batch = self::batch([self::NO_SELF_STAKE => $clean, self::BIG_NUMBERS => $clean, self::SMALL => $clean], 50, 120);
        $count = array_count_values(array_map(static fn (string $a): string => explode('-', $a)[0], $batch));
        ksort($count);

        self::assertSame(['none' => 30, 'overdue' => 1, 'small' => 30, 'unlisted' => 49], $count);
        self::assertContains('overdue', array_slice($batch, 0, 3), 'a row of the same chain that has waited longer still goes first');
    }

    public function testOnlyTheNamedChainsAreRead(): void
    {
        self::threeBusyChains();

        self::assertSame(['small-9', 'small-8'], self::batch([self::SMALL => null], 2));
        self::assertSame([], self::batch([]));
    }

    /** The index clears retry_after on a row it returns; a failing row must still queue behind the others. */
    public function testAFailedRowGoesToTheBackOfTheLineAndStaysOutUntilItsRetry(): void
    {
        global $wpdb;
        $id = self::row(self::SMALL, 'fails', ['next_enrichment_at' => self::at(9 * 86400)]);
        self::row(self::SMALL, 'waits', ['next_enrichment_at' => self::at(86400)]);

        ValidatorRepository::markEnrichmentFailure($id, 1, self::at(-900));
        self::assertSame(['waits'], self::batch([self::SMALL => null]));

        $wpdb->update(ValidatorRepository::table(), ['retry_after' => null, 'enrichment_attempts' => 0], ['id' => $id]);
        self::assertSame(['waits'], self::batch([self::SMALL => null]), 'the index reset does not bring it forward');

        ValidatorRepository::markEnrichmentFailure($id, 1, self::at(60));
        self::assertSame(['waits', 'fails'], self::batch([self::SMALL => null]));
    }

    public function testARowThatGaveUpIsTriedAgainOnceItsRetryTimeHasPassed(): void
    {
        self::row(self::SMALL, 'again', ['enrichment_attempts' => 10, 'retry_after' => self::at(60)]);
        self::row(self::SMALL, 'not-yet', ['enrichment_attempts' => 10, 'retry_after' => self::at(-60)]);

        self::assertSame(['again'], self::batch([self::SMALL => null]));
    }

    /** The queue reads only the due time, and no failure path writes a status. */
    public function testAJailedRowGetsItsTurnAndFailedReadsLeaveItsStatus(): void
    {
        global $wpdb;
        $long   = self::at(40 * 86400);
        $jailed = self::row(self::SMALL, 'jailed', ['status' => 'jailed', 'next_enrichment_at' => self::at(2 * 86400), 'last_indexed_at' => $long, 'fetched_at' => $long]);
        self::row(self::SMALL, 'before', ['next_enrichment_at' => self::at(3 * 86400)]);
        self::row(self::SMALL, 'after', ['next_enrichment_at' => self::at(86400)]);

        $chain = [self::SMALL => self::at(self::CLEAN_RUN)];
        self::assertSame(['before', 'jailed', 'after'], self::batch($chain));

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            ValidatorRepository::markEnrichmentFailure($jailed, $attempt, self::at(60));
        }
        EnrichmentScheduler::markDeadValidators([self::SMALL]);
        ValidatorRepository::retireUnlisted(self::SMALL, self::at(self::CLEAN_RUN), 100);

        $row = $wpdb->get_row('SELECT status, enrichment_attempts FROM `' . ValidatorRepository::table() . "` WHERE id = {$jailed}");
        self::assertSame(['jailed', '10'], [$row->status, (string) $row->enrichment_attempts]);
        self::assertSame(['before', 'after', 'jailed'], self::batch($chain), 'tried again once its retry time has passed');
    }

    /** Scheduled for tomorrow, but the last clean run left it out: due now, unless it was read since. */
    public function testAnActiveRowItsChainStoppedListingIsDueAtOnce(): void
    {
        $tomorrow = ['next_enrichment_at' => self::at(-86400)];
        $gone     = $tomorrow + ['last_indexed_at' => self::at(self::CLEAN_RUN + 14400), 'last_enriched_at' => self::at(self::CLEAN_RUN + 3600)];

        self::row(self::SMALL, 'gone', $gone);
        self::row(self::SMALL, 'gone-never-read', ['last_enriched_at' => null] + $gone);
        self::row(self::SMALL, 'gone-read-since', ['last_enriched_at' => self::at(self::CLEAN_RUN - 60)] + $gone);
        self::row(self::SMALL, 'gone-inactive', ['status' => 'inactive'] + $gone);
        self::row(self::SMALL, 'gone-retrying', ['retry_after' => self::at(-60)] + $gone);
        self::row(self::SMALL, 'listed', ['last_indexed_at' => self::at(self::CLEAN_RUN)] + $gone);
        self::row(self::SMALL, 'never-stamped', ['last_indexed_at' => null] + $gone);

        self::assertSame(['gone', 'gone-never-read'], self::batch([self::SMALL => self::at(self::CLEAN_RUN)]));
        self::assertSame([], self::batch([self::SMALL => null]), 'a chain without a recorded clean run judges nobody');
    }

    public function testTheBacklogSaysHowManyWaitAndForHowLong(): void
    {
        self::row(self::SMALL, 'day', ['next_enrichment_at' => self::at(86400)]);
        self::row(self::SMALL, 'hour');
        self::row(self::SMALL, 'later', ['next_enrichment_at' => self::at(-60)]);
        self::row(self::BIG_NUMBERS, 'fine', ['next_enrichment_at' => self::at(-60)]);

        $backlog = ValidatorRepository::enrichmentBacklog([self::SMALL => null, self::BIG_NUMBERS => null]);

        self::assertIsArray($backlog);
        self::assertSame([self::SMALL], array_keys($backlog));
        self::assertSame(2, $backlog[self::SMALL]['waiting']);
        self::assertEqualsWithDelta(86400, $backlog[self::SMALL]['longest_wait'], 30);
        self::assertSame([], ValidatorRepository::enrichmentBacklog([]));
    }
}
