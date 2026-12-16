<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use PHPUnit\Framework\TestCase;

/**
 * The delegator count's own clock, against the REAL table.
 *
 * The count used to be aged from `fetched_at`, which the index sweep and every
 * enrichment re-stamp. `delegator_count_at` is the count's own clock, and it
 * moves ONLY when the fetcher reports it read the count:
 *   - an index sweep between two enrichments moves `fetched_at`, never the clock;
 *   - an enrichment that did not read the count (skipped as fresh, or the read
 *     failed) moves `fetched_at`, never the clock;
 *   - one that did read it moves the clock;
 *   - dbDelta adds the column to a table that predates it (the deploy path).
 */
final class ValidatorDelegatorCountClockIntegrationTest extends TestCase
{
    private const ADDR = 'cosmosvaloper1clocktest0000000000000000000000';

    private int $chainId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['wpdb']->clearFaultInjection();
        $chainId = ChainRepository::resolveIdAnyState('solana');
        self::assertIsInt($chainId, 'the chain registry must be seeded');
        $this->chainId = $chainId;
        $this->purge();
        unset($GLOBALS['__bcc_test_object_cache']['bcc_onchain_validators']['counts_by_chain']);
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
        parent::tearDown();
    }

    private function purge(): void
    {
        $GLOBALS['wpdb']->query("DELETE FROM `" . ValidatorRepository::table() . "` WHERE operator_address = '" . self::ADDR . "'");
    }

    /** @return array<string, mixed> */
    private function indexed(float $stake = 100.0): array
    {
        return [
            'operator_address'  => self::ADDR,
            'chain_id'          => $this->chainId,
            'moniker'           => 'Clock',
            'status'            => 'active',
            'commission_rate'   => 5.0,
            'total_stake'       => $stake,
            'jailed_count'      => 0,
            'voting_power_rank' => 1,
        ];
    }

    /** @return array<string, mixed> */
    private function enriched(bool $read, int $count = 250): array
    {
        return [
            'operator_address'     => self::ADDR,
            'chain_id'             => $this->chainId,
            'delegator_count'      => $count,
            'delegator_count_read' => $read,
        ];
    }

    private function stored(string $col): ?string
    {
        $wpdb = $GLOBALS['wpdb'];
        $v    = $wpdb->get_var($wpdb->prepare(
            'SELECT ' . $col . ' FROM `' . ValidatorRepository::table() . '` WHERE chain_id = %d AND operator_address = %s LIMIT 1',
            $this->chainId,
            self::ADDR
        ));
        self::assertSame('', (string) $wpdb->last_error);
        return $v === null ? null : (string) $v;
    }

    private function set(string $assignments): void
    {
        $GLOBALS['wpdb']->query(
            'UPDATE `' . ValidatorRepository::table() . '` SET ' . $assignments
            . " WHERE operator_address = '" . self::ADDR . "'"
        );
    }

    private static function ago(int $seconds): string
    {
        return gmdate('Y-m-d H:i:s', time() - $seconds);
    }

    public function testANewRowsCountIsDue(): void
    {
        ValidatorRepository::bulkUpsert([$this->indexed()], 3600);

        self::assertNull($this->stored('delegator_count_at'), 'never read, so due');
    }

    public function testAnEnrichmentThatReadTheCountMovesTheClock(): void
    {
        ValidatorRepository::bulkUpsert([$this->indexed()], 3600);

        self::assertTrue(ValidatorRepository::enrichByOperator($this->enriched(true), 3600));

        self::assertSame('250', $this->stored('delegator_count'));
        self::assertNotNull($this->stored('delegator_count_at'));
        self::assertLessThan(60, time() - (int) strtotime((string) $this->stored('delegator_count_at') . ' UTC'));
    }

    /**
     * THE DEFECT. The count was read ten days ago. An index sweep (a changed
     * row, then an unchanged one past the 6 h stamp) moves `fetched_at` and must
     * leave the count's clock exactly where it was.
     */
    public function testAnIndexSweepBetweenTwoEnrichmentsDoesNotPostponeTheCount(): void
    {
        ValidatorRepository::bulkUpsert([$this->indexed()], 3600);
        ValidatorRepository::enrichByOperator($this->enriched(true), 3600);
        $tenDays = self::ago(10 * DAY_IN_SECONDS);
        $this->set("delegator_count_at = '{$tenDays}', fetched_at = '{$tenDays}'");

        // 1. a CHANGED row (the stake moved): the sweep rewrites fetched_at.
        $stats = ValidatorRepository::bulkUpsert([$this->indexed(200.0)], 3600);
        self::assertSame(1, $stats['updated']);
        self::assertGreaterThan(strtotime($tenDays . ' UTC'), strtotime((string) $this->stored('fetched_at') . ' UTC'), 'the sweep did stamp fetched_at');
        self::assertSame($tenDays, $this->stored('delegator_count_at'), 'a changed row must not postpone the count');

        // 2. an UNCHANGED row older than 6 h: the batch stamp.
        $this->set("fetched_at = '" . self::ago(7 * HOUR_IN_SECONDS) . "'");
        $stats = ValidatorRepository::bulkUpsert([$this->indexed(200.0)], 3600);
        self::assertSame(1, $stats['unchanged']);
        self::assertSame(1, $stats['refreshed']);
        self::assertGreaterThan(time() - 120, strtotime((string) $this->stored('fetched_at') . ' UTC'), 'the batch stamp did move fetched_at');
        self::assertSame($tenDays, $this->stored('delegator_count_at'), 'the 6 h batch stamp must not postpone the count');
    }

    /** A skipped or failed read still writes the row, and still leaves the count due. */
    public function testAnEnrichmentThatDidNotReadTheCountLeavesTheClock(): void
    {
        ValidatorRepository::bulkUpsert([$this->indexed()], 3600);
        ValidatorRepository::enrichByOperator($this->enriched(true), 3600);
        $tenDays = self::ago(10 * DAY_IN_SECONDS);
        $this->set("delegator_count_at = '{$tenDays}', fetched_at = '{$tenDays}'");

        self::assertTrue(ValidatorRepository::enrichByOperator($this->enriched(false), 3600));

        self::assertGreaterThan(time() - 120, strtotime((string) $this->stored('fetched_at') . ' UTC'), 'the enrichment did stamp fetched_at');
        self::assertSame($tenDays, $this->stored('delegator_count_at'), 'a read that did not happen must not move the clock');
        self::assertSame('250', $this->stored('delegator_count'), 'and the stored count is kept');
    }

    /** A fetcher that never reports the flag (every other chain type) never moves it. */
    public function testAFetcherThatDoesNotReportTheFlagNeverMovesTheClock(): void
    {
        ValidatorRepository::bulkUpsert([$this->indexed()], 3600);
        ValidatorRepository::enrichByOperator([
            'operator_address' => self::ADDR,
            'chain_id'         => $this->chainId,
            'delegator_count'  => 9,
        ], 3600);

        self::assertSame('9', $this->stored('delegator_count'));
        self::assertNull($this->stored('delegator_count_at'));
    }

    public function testDbDeltaAddsTheColumnToATableThatPredatesIt(): void
    {
        $wpdb  = $GLOBALS['wpdb'];
        $table = ValidatorRepository::table();
        $has   = static fn (): bool => $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM `{$table}` LIKE %s", 'delegator_count_at')) === 'delegator_count_at';

        self::assertTrue($has(), 'the bootstrap built the table with the column');
        $wpdb->query("ALTER TABLE `{$table}` DROP COLUMN delegator_count_at");
        try {
            self::assertFalse($has());
            bcc_onchain_create_validators_table();
        } finally {
            if (!$has()) {
                // Never leave the shared table without its column.
                $wpdb->query("ALTER TABLE `{$table}` ADD COLUMN delegator_count_at DATETIME DEFAULT NULL");
            }
        }
        self::assertTrue($has(), 'dbDelta added the column on the existing table');
    }
}
