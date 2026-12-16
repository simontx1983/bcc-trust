<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Services\ChainRefreshService;
use BCC\Trust\Onchain\Support\ValidatorIndexCleanRuns;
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
        $wpdb->query($wpdb->prepare(
            'DELETE FROM `' . ValidatorRepository::table() . '` WHERE chain_id IN (%d, %d)',
            self::CHAIN,
            self::OTHER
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
                    uptime_30d, fetched_at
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

        self::assertSame(2, ValidatorRepository::retireUnlisted(self::CHAIN, self::CUTOFF));

        self::assertSame(self::RETIRED, $this->row('gone'));
        self::assertSame(self::RETIRED, $this->row('never'));
        foreach ($untouched as $addr => $before) {
            self::assertSame($before, $this->row($addr), $addr);
        }
        self::assertSame($elsewhere, $this->row('elsewhere', self::OTHER), 'another chain');
        self::assertSame(0, ValidatorRepository::retireUnlisted(self::CHAIN, self::CUTOFF), 'a second run changes nothing');
    }

    public function testAValidatorThatReturnsIsWrittenBack(): void
    {
        $this->seed('back', self::BEFORE);
        ValidatorRepository::retireUnlisted(self::CHAIN, self::CUTOFF);

        ValidatorRepository::bulkUpsert([$this->incoming('back')], 3600);

        $row = $this->row('back');
        self::assertSame(['active', '1', '100.00000000'], [$row['status'], $row['voting_power_rank'], $row['total_stake']]);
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
     * 20 active rows, 14 the list still returns and 6 it left out five days
     * ago: a list that has stayed short for longer than the 72 h.
     *
     * @return list<string> the 6
     */
    private function aListThatStayedShort(): array
    {
        $listed  = [];
        $dropped = [];
        for ($i = 0; $i < 20; $i++) {
            $addr = 'v' . $i;
            $this->seed($addr, gmdate('Y-m-d H:i:s', time() - 5 * DAY_IN_SECONDS));
            if ($i < 14) {
                $listed[] = $addr;
            } else {
                $dropped[] = $addr;
            }
        }
        ValidatorRepository::markIndexed(self::CHAIN, $listed, gmdate('Y-m-d H:i:s'));

        return $dropped;
    }

    /** What a clean run does after its stamps: two recorded runs, then the retire step. */
    private function retireAfterTwoCleanRuns(): void
    {
        $now = gmdate('Y-m-d H:i:s');
        ValidatorIndexCleanRuns::record(self::CHAIN, gmdate('Y-m-d H:i:s', time() - 3600));
        ValidatorIndexCleanRuns::record(self::CHAIN, $now);
        (new \ReflectionMethod(ChainRefreshService::class, 'retireUnlisted'))->invoke(null, self::CHAIN, 'Test', $now);
    }

    public function testAShortListRetiresNobodyWhileTheValidatorsAreStillReadOneByOne(): void
    {
        $dropped = $this->aListThatStayedShort();
        foreach ($dropped as $addr) {
            ValidatorRepository::enrichByOperator(['chain_id' => self::CHAIN, 'operator_address' => $addr, 'status' => 'active']);
        }

        $this->retireAfterTwoCleanRuns();

        foreach ($dropped as $addr) {
            self::assertSame('active', $this->row($addr)['status'], $addr);
        }
    }

    public function testRowsNobodyHasReadSinceAreRetiredHoweverManyThereAre(): void
    {
        $dropped = $this->aListThatStayedShort();

        $this->retireAfterTwoCleanRuns();

        foreach ($dropped as $addr) {
            self::assertSame('inactive', $this->row($addr)['status'], $addr);
        }
        self::assertSame('active', $this->row('v0')['status']);
    }

    public function testAFailedWriteIsReportedAndABadCallWritesNothing(): void
    {
        $this->seed('gone', self::BEFORE);

        self::assertSame(0, ValidatorRepository::retireUnlisted(0, self::CUTOFF));
        self::assertSame(0, ValidatorRepository::retireUnlisted(self::CHAIN, ''));
        $GLOBALS['wpdb']->failQueriesMatching = '/' . preg_quote("SET status = 'inactive'", '/') . '/';
        self::assertNull(ValidatorRepository::retireUnlisted(self::CHAIN, self::CUTOFF));
        $GLOBALS['wpdb']->clearFaultInjection();

        self::assertSame('active', $this->row('gone')['status']);
    }
}
