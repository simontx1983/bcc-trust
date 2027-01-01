<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Services\ChainRefreshService;
use BCC\Trust\Onchain\Support\ValidatorIndexCleanRuns;
use BCC\Trust\Onchain\Support\ValidatorStatusProjection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Retiring the rows a chain's list no longer returns, against the REAL table:
 * only `active` rows of that chain not stamped since the cutoff change, their
 * figures go with the status, and a validator that returns is written back.
 */
#[Group('integration')]
#[Group('mariadb')]
final class ValidatorRetireUnlistedIntegrationTest extends TestCase
{
    private const CHAIN  = 990003; // chain ids no fixture elsewhere uses
    private const OTHER  = 990004;
    private const CUTOFF = '2026-12-10 08:00:00';
    private const BEFORE = '2026-12-10 04:00:00';

    private const RETIRED = [
        'status' => 'inactive', 'voting_power_rank' => null, 'total_stake' => null, 'self_stake' => null,
        'delegator_count' => null, 'delegator_count_at' => null, 'uptime_30d' => null,
        'uptime_at' => null, 'uptime_window_blocks' => null, 'uptime_missed_blocks' => null,
        'fetched_at' => '2026-12-01 00:00:00',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
        parent::tearDown();
    }

    private function purge(): void
    {
        global $wpdb;
        update_option(ValidatorIndexCleanRuns::OPTION, [], false);
        $wpdb->query($wpdb->prepare(
            'DELETE FROM `' . ValidatorRepository::table() . '` WHERE chain_id IN (%d, %d)',
            self::CHAIN,
            self::OTHER
        ));
        $wpdb->query($wpdb->prepare('DELETE FROM `' . ChainRepository::table() . '` WHERE id = %d', self::CHAIN));
        ChainRepository::clearCache();
        ValidatorStatusProjection::reset();
    }

    /** Gives CHAIN a type; without this it has no row in the chains table. */
    private function chainIs(string $type): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert(ChainRepository::table(), [
            'id' => self::CHAIN, 'slug' => 'retire-unlisted', 'name' => 'Retire Unlisted', 'chain_type' => $type,
            'rpc_url' => 'https://retire-unlisted.example.test', 'is_active' => 0,
        ]), 'chain fixture: ' . $wpdb->last_error);
        ChainRepository::clearCache();
    }

    private function commission(string $addr): ?string
    {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare(
            'SELECT commission_rate FROM `' . ValidatorRepository::table() . '` WHERE chain_id = %d AND operator_address = %s',
            self::CHAIN,
            $addr
        ));
    }

    /** @return array<string, mixed> */
    private function incoming(string $addr, string $status = 'active', int $chain = self::CHAIN): array
    {
        return [
            'operator_address'  => $addr,
            'chain_id'          => $chain,
            'moniker'           => $addr,
            'status'            => $status,
            'commission_rate'   => 5.0,
            'total_stake'       => 100.0,
            'jailed_count'      => 0,
            'voting_power_rank' => 1,
        ];
    }

    /** A stored row with every figure set, last returned by the run at $seen. */
    private function seed(string $addr, ?string $seen, string $status = 'active', int $chain = self::CHAIN): void
    {
        global $wpdb;
        ValidatorRepository::bulkUpsert([$this->incoming($addr, $status, $chain)], 3600);
        $seenSql = $seen === null ? 'NULL' : $wpdb->prepare('%s', $seen);
        $wpdb->query(
            'UPDATE `' . ValidatorRepository::table() . "` SET self_stake = 5, delegator_count = 7, uptime_30d = 99.5,
                    delegator_count_at = '2026-12-01 00:00:00',
                    uptime_at = '2026-12-01 00:00:00', uptime_window_blocks = 10000, uptime_missed_blocks = 50,
                    fetched_at = '2026-12-01 00:00:00', last_indexed_at = {$seenSql}"
            . $wpdb->prepare(' WHERE chain_id = %d AND operator_address = %s', $chain, $addr)
        );
        self::assertSame('', (string) $wpdb->last_error);
    }

    /** @return array<string, ?string> */
    private function row(string $addr, int $chain = self::CHAIN): array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT status, voting_power_rank, total_stake, self_stake, delegator_count, delegator_count_at,
                    uptime_30d, uptime_at, uptime_window_blocks, uptime_missed_blocks, fetched_at
               FROM `' . ValidatorRepository::table() . '` WHERE chain_id = %d AND operator_address = %s',
            $chain,
            $addr
        ));
        self::assertSame('', (string) $wpdb->last_error);
        self::assertIsObject($row);

        return (array) $row;
    }

    public function testOnlyActiveRowsTheListStoppedReturningAreRetired(): void
    {
        $this->seed('gone', self::BEFORE);
        $this->seed('never', null);
        $this->seed('at-cutoff', self::CUTOFF);
        $this->seed('later', '2026-12-10 12:00:00');
        $this->seed('jailed', self::BEFORE, 'jailed');
        $this->seed('elsewhere', self::BEFORE, 'active', self::OTHER);
        $untouched = [
            'at-cutoff' => $this->row('at-cutoff'),
            'later'     => $this->row('later'),
            'jailed'    => $this->row('jailed'),
        ];
        $elsewhere = $this->row('elsewhere', self::OTHER);

        self::assertSame(2, ValidatorRepository::retireUnlisted(self::CHAIN, self::CUTOFF, 100));

        self::assertSame(self::RETIRED, $this->row('gone'));
        self::assertSame(self::RETIRED, $this->row('never'));
        foreach ($untouched as $addr => $before) {
            self::assertSame($before, $this->row($addr), $addr);
        }
        self::assertSame($elsewhere, $this->row('elsewhere', self::OTHER), 'another chain');
        self::assertSame(0, ValidatorRepository::retireUnlisted(self::CHAIN, self::CUTOFF, 100), 'a second run changes nothing');
    }

    public function testAValidatorThatReturnsIsWrittenBack(): void
    {
        $this->seed('back', self::BEFORE);
        ValidatorRepository::retireUnlisted(self::CHAIN, self::CUTOFF, 100);

        ValidatorRepository::bulkUpsert([$this->incoming('back')], 3600);

        $row = $this->row('back');
        self::assertSame(['active', '1', '100.00000000'], [$row['status'], $row['voting_power_rank'], $row['total_stake']]);
    }

    /** NEAR, early in a period: the list returns the row, but its status cannot be told yet. */
    public function testARunThatSendsNoStatusKeepsTheStoredOneAndWritesTheRest(): void
    {
        foreach (['active', 'inactive', 'jailed', 'unknown'] as $stored) {
            $this->seed($stored, self::BEFORE, $stored);
            $before = $this->row($stored);
            $sent   = $this->incoming($stored);
            unset($sent['status']);

            $same = ValidatorRepository::bulkUpsert([$sent], 3600);
            self::assertSame([0, 1], [$same['updated'], $same['unchanged']], "{$stored}: a missing status is no change");

            $sent['total_stake'] = 250.0;
            self::assertSame(1, ValidatorRepository::bulkUpsert([$sent], 3600)['updated']);
            $row = $this->row($stored);
            self::assertSame([$stored, '250.00000000'], [$row['status'], $row['total_stake']]);
            self::assertSame($before['delegator_count'], $row['delegator_count']);
        }

        $new = $this->incoming('new');
        unset($new['status']);
        ValidatorRepository::bulkUpsert([$new], 3600);
        self::assertSame('unknown', $this->row('new')['status'], 'a new row has no stored one to keep');
    }

    /** NEAR: stored `inactive` while listed without work, then off the list. Its stake is no longer current. */
    public function testAnInactiveRowReadAsRetiredLosesItsFiguresOnlyAfterTwoRunsWithoutIt(): void
    {
        $this->chainIs('near');
        $this->seed('idle', self::BEFORE, 'inactive');
        $read = static fn (): bool => ValidatorRepository::enrichByOperator(
            ['chain_id' => self::CHAIN, 'operator_address' => 'idle', 'retired' => true]
        );
        self::assertTrue(ValidatorIndexCleanRuns::record(self::CHAIN, self::BEFORE));
        self::assertTrue(ValidatorIndexCleanRuns::record(self::CHAIN, self::CUTOFF));
        ValidatorStatusProjection::reset();

        self::assertTrue($read());
        self::assertSame(['inactive', '100.00000000'], [$this->row('idle')['status'], $this->row('idle')['total_stake']], 'one run without it');

        self::assertTrue(ValidatorIndexCleanRuns::record(self::CHAIN, '2026-12-10 12:00:00'));
        ValidatorStatusProjection::reset();
        self::assertTrue($read());
        $row = $this->row('idle');
        self::assertNotSame('2026-12-01 00:00:00', $row['fetched_at']);
        self::assertSame(['fetched_at' => $row['fetched_at']] + self::RETIRED, ['fetched_at' => $row['fetched_at']] + $row);
        self::assertSame('5.00', $this->commission('idle'));
    }

    public function testTheCountSplitsWhatWouldBeRetiredByWhetherItWasReadLately(): void
    {
        $this->seed('unread', self::BEFORE);
        $this->seed('never-unread', null);
        $this->seed('read', self::BEFORE);
        $this->seed('listed', '2026-12-10 12:00:00');
        $this->seed('jailed', self::BEFORE, 'jailed');
        $this->seed('elsewhere', self::BEFORE, 'active', self::OTHER);
        ValidatorRepository::enrichByOperator(['chain_id' => self::CHAIN, 'operator_address' => 'read', 'status' => 'active']);

        self::assertSame(
            ['active' => 4, 'recent' => 1, 'unread' => 2],
            ValidatorRepository::countUnlisted(self::CHAIN, self::CUTOFF, self::CUTOFF)
        );
        self::assertSame(
            ['active' => 0, 'recent' => 0, 'unread' => 0],
            ValidatorRepository::countUnlisted(990005, self::CUTOFF, self::CUTOFF)
        );
        self::assertNull(ValidatorRepository::countUnlisted(self::CHAIN, '', self::CUTOFF));
        $GLOBALS['wpdb']->failQueriesMatching = '/unlisted_rows/';
        self::assertNull(ValidatorRepository::countUnlisted(self::CHAIN, self::CUTOFF, self::CUTOFF));
    }

    /**
     * 20 active rows last returned together at $seen, of which the list now
     * returns 14.
     *
     * @return list<string> the 6 it leaves out
     */
    private function aListThatIsNowShort(int $seen): array
    {
        $listed  = [];
        $dropped = [];
        for ($i = 0; $i < 20; $i++) {
            $addr = 'v' . $i;
            $this->seed($addr, gmdate('Y-m-d H:i:s', $seen));
            if ($i < 14) {
                $listed[] = $addr;
            } else {
                $dropped[] = $addr;
            }
        }
        ValidatorRepository::markIndexed(self::CHAIN, $listed, gmdate('Y-m-d H:i:s'));

        return $dropped;
    }

    /**
     * @param array<string> $addresses
     * @return list<string> those now inactive, sorted
     */
    private function retiredAmong(array $addresses): array
    {
        $retired = array_values(array_filter(
            $addresses,
            fn (string $addr): bool => $this->row($addr)['status'] === 'inactive'
        ));
        sort($retired);

        return $retired;
    }

    private function recordCleanRun(int $at): void
    {
        self::assertTrue(ValidatorIndexCleanRuns::record(self::CHAIN, gmdate('Y-m-d H:i:s', $at)));
    }

    /** What a clean run does after its stamps: record itself, then the retire step. */
    private function cleanRunThatRetires(int $now): void
    {
        $this->recordCleanRun($now);
        (new \ReflectionMethod(ChainRefreshService::class, 'retireUnlisted'))
            ->invoke(null, self::CHAIN, 'Test', gmdate('Y-m-d H:i:s', $now));
    }

    /** Enough clean runs, an hour apart and ending now, then the retire step. */
    private function retireAfterADayOfCleanRuns(): void
    {
        $now = time();
        for ($i = ChainRefreshService::RETIRE_RUNS - 1; $i > 0; $i--) {
            $this->recordCleanRun($now - $i * 3600);
        }
        $this->cleanRunThatRetires($now);
    }

    public function testAShortListRetiresNobodyWhileTheValidatorsAreStillReadOneByOne(): void
    {
        $dropped = $this->aListThatIsNowShort(time() - 5 * DAY_IN_SECONDS);
        foreach ($dropped as $addr) {
            ValidatorRepository::enrichByOperator(['chain_id' => self::CHAIN, 'operator_address' => $addr, 'status' => 'active']);
        }

        $this->retireAfterADayOfCleanRuns();

        foreach ($dropped as $addr) {
            self::assertSame('active', $this->row($addr)['status'], $addr);
        }
    }

    /**
     * Polkadot: validators whose own read still answers, but without a usable
     * status, hold back the ones that no longer answer at all. Once those reads
     * say `retired` they leave, and the rest follow at the usual pace.
     */
    public function testValidatorsReadAsRetiredLeaveAndNoLongerHoldBackTheUnreadOnes(): void
    {
        $this->chainIs('polkadot');
        $dropped  = $this->aListThatIsNowShort(time() - 5 * DAY_IN_SECONDS);
        $answers  = array_slice($dropped, 0, 4);
        $silent   = array_slice($dropped, 4);
        $read     = static fn (string $addr, array $answer): bool => ValidatorRepository::enrichByOperator(
            ['chain_id' => self::CHAIN, 'operator_address' => $addr, 'delegator_count' => 0] + $answer
        );
        foreach ($answers as $addr) {
            self::assertTrue($read($addr, []));
        }

        $this->retireAfterADayOfCleanRuns();
        self::assertSame([], $this->retiredAmong($dropped), 'four of twenty were read lately: over the limit');

        ValidatorStatusProjection::reset();
        self::assertTrue($read('v0', ['retired' => true]));
        self::assertSame(['active', '100.00000000'], [$this->row('v0')['status'], $this->row('v0')['total_stake']], 'the list still returns it');
        self::assertSame('5.00', $this->commission('v0'));

        foreach ($answers as $addr) {
            self::assertTrue($read($addr, ['retired' => true]));
        }
        self::assertSame($answers, $this->retiredAmong($dropped));

        $this->cleanRunThatRetires(time() + 60);
        foreach ($dropped as $addr) {
            $row = $this->row($addr);
            self::assertSame(['inactive', null, null], [$row['status'], $row['total_stake'], $row['self_stake']], $addr);
            self::assertNull($this->commission($addr), $addr);
        }
        self::assertCount(2, $silent);
        self::assertSame([], $this->retiredAmong(array_map(static fn (int $i): string => 'v' . $i, range(0, 13))), 'every listed validator stays');
    }

    public function testAnotherChainKeepsTheCommissionOfARetiredRow(): void
    {
        $this->chainIs('cosmos');
        $this->seed('gone', self::BEFORE);

        self::assertSame(1, ValidatorRepository::retireUnlisted(self::CHAIN, self::CUTOFF, 100));

        self::assertSame(self::RETIRED, $this->row('gone'));
        self::assertSame('5.00', $this->commission('gone'));
    }

    public function testABacklogNobodyHasReadSinceClearsOverSeveralRuns(): void
    {
        $dropped = $this->aListThatIsNowShort(time() - 5 * DAY_IN_SECONDS);

        $this->retireAfterADayOfCleanRuns();
        self::assertCount(3, $this->retiredAmong($dropped), 'one run takes three of the six');
        $this->cleanRunThatRetires(time() + 60);

        foreach ($dropped as $addr) {
            self::assertSame('inactive', $this->row($addr)['status'], $addr);
        }
        self::assertSame('active', $this->row('v0')['status']);
    }

    public function testAGapWithNoCleanRunIsNotTimeSpentOffTheList(): void
    {
        $now  = time();
        $seen = $now - 5 * DAY_IN_SECONDS;
        // Full lists up to five days ago, nothing clean since, then short ones.
        for ($i = ChainRefreshService::RETIRE_RUNS - 1; $i >= 0; $i--) {
            $this->recordCleanRun($seen - $i * 4 * 3600);
        }
        $dropped = $this->aListThatIsNowShort($seen);

        $this->recordCleanRun($now - 4 * 3600);
        $this->cleanRunThatRetires($now);
        foreach ($dropped as $addr) {
            self::assertSame('active', $this->row($addr)['status'], "two short runs: {$addr}");
        }

        // Every counted run but one is short.
        for ($i = 1; $i <= ChainRefreshService::RETIRE_RUNS - 3; $i++) {
            $this->recordCleanRun($now - $i * 600);
        }
        $this->cleanRunThatRetires($now);
        foreach ($dropped as $addr) {
            self::assertSame('active', $this->row($addr)['status'], "one short of the count: {$addr}");
        }

        $this->recordCleanRun($now - 3 * 3600);
        $this->cleanRunThatRetires($now);
        self::assertCount(3, $this->retiredAmong($dropped), 'the count is reached: the first three go');
        $this->cleanRunThatRetires($now + 60);
        foreach ($dropped as $addr) {
            self::assertSame('inactive', $this->row($addr)['status'], $addr);
        }
        self::assertSame('active', $this->row('v0')['status']);
    }

    /**
     * Solana and NEAR validators are not read one by one, so a list that stays
     * short has only the per-run cap between it and the whole chain.
     */
    public function testAListThatStaysShortWithNoOneByOneReadsRetiresAFewARunOldestFirst(): void
    {
        $now     = time();
        $listed  = [];
        $dropped = [];
        for ($i = 0; $i < 32; $i++) {
            $listed[] = 'v' . $i;
            $this->seed('v' . $i, gmdate('Y-m-d H:i:s', $now - 4 * DAY_IN_SECONDS));
        }
        // Seeded newest first, so row order cannot stand in for age.
        for ($i = 7; $i >= 1; $i--) {
            $dropped[$i] = 'gone' . $i;
            $this->seed('gone' . $i, gmdate('Y-m-d H:i:s', $now - (4 + $i) * DAY_IN_SECONDS));
        }
        $this->seed('never', null);
        ValidatorRepository::markIndexed(self::CHAIN, $listed, gmdate('Y-m-d H:i:s', $now));
        $all = array_merge(array_values($dropped), ['never']);

        $this->retireAfterADayOfCleanRuns();
        self::assertSame(['gone6', 'gone7', 'never'], $this->retiredAmong($all));

        $this->cleanRunThatRetires($now + 60);
        self::assertSame(['gone3', 'gone4', 'gone5', 'gone6', 'gone7', 'never'], $this->retiredAmong($all));

        $this->cleanRunThatRetires($now + 120);
        self::assertCount(8, $this->retiredAmong($all));
        foreach ($listed as $addr) {
            self::assertSame('active', $this->row($addr)['status'], $addr);
        }
    }

    public function testAFailedWriteIsReportedAndABadCallWritesNothing(): void
    {
        $this->seed('gone', self::BEFORE);

        self::assertSame(0, ValidatorRepository::retireUnlisted(0, self::CUTOFF, 100));
        self::assertSame(0, ValidatorRepository::retireUnlisted(self::CHAIN, '', 100));
        self::assertSame(0, ValidatorRepository::retireUnlisted(self::CHAIN, self::CUTOFF, 0));
        $GLOBALS['wpdb']->failQueriesMatching = '/' . preg_quote("SET status = 'inactive'", '/') . '/';
        self::assertNull(ValidatorRepository::retireUnlisted(self::CHAIN, self::CUTOFF, 100));
        $GLOBALS['wpdb']->clearFaultInjection();

        self::assertSame('active', $this->row('gone')['status']);
    }
}
