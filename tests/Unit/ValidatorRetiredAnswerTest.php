<?php

declare(strict_types=1);

namespace BCC\Core\DB {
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

namespace {
    if (!function_exists('current_time')) {
        function current_time(string $type, bool $gmt = false): string
        {
            return '2026-12-21 12:30:00';
        }
    }
    if (!function_exists('wp_cache_get')) {
        /** The active chains, as ChainRepository caches them. */
        function wp_cache_get(string $key, string $group = ''): mixed
        {
            return $key === 'active_all' ? [
                (object) ['id' => 19, 'slug' => 'polkadot', 'chain_type' => 'polkadot'],
                (object) ['id' => 20, 'slug' => 'another', 'chain_type' => 'cosmos'],
            ] : false;
        }
    }
}

namespace BCC\Trust\Onchain\Tests\Unit {

    use BCC\Trust\Onchain\Fetchers\PolkadotFetcher;
    use BCC\Trust\Onchain\Repositories\ValidatorRepository;
    use BCC\Trust\Onchain\Support\ValidatorIndexCleanRuns;
    use BCC\Trust\Onchain\Support\ValidatorStatusProjection;
    use PHPUnit\Framework\Attributes\CoversClass;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RequiresPhpExtension;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;

    /**
     * A provider that answers `retired` takes a validator off only when the
     * chain's last two clean index runs left it out as well. One answer about a
     * validator the chain still lists changes nothing.
     *
     * The real fetcher and the repository's real SQL, on an in-memory database.
     */
    #[CoversClass(ValidatorRepository::class)]
    #[CoversClass(PolkadotFetcher::class)]
    #[RunTestsInSeparateProcesses]
    #[PreserveGlobalState(false)]
    #[RequiresPhpExtension('pdo_sqlite')]
    final class ValidatorRetiredAnswerTest extends TestCase
    {
        private const CHAIN = 19;
        private const OTHER = 20;
        private const STASH = '1SyntheticStash000000000000000000000000000000004';

        private const OLDER_RUN  = '2026-12-21 04:00:00';
        private const SECOND_RUN = '2026-12-21 08:00:00';
        private const NEWEST_RUN = '2026-12-21 12:00:00';

        /** status, rank, stake, self-stake, commission */
        private const STORED  = ['active', 12, 100.0, 5.0, 3.0];
        private const RETIRED = ['inactive', null, null, null, null];

        private RetiredAnswerWpdb $db;

        protected function setUp(): void
        {
            parent::setUp();
            require_once __DIR__ . '/../Stubs/apiretry-real-stubs.php';
            if (!defined('BCC_SUBSCAN_API_KEY')) {
                define('BCC_SUBSCAN_API_KEY', 'unit-test-key');
            }
            $this->db = $GLOBALS['wpdb'] = new RetiredAnswerWpdb();
            $this->cleanRuns([self::OLDER_RUN, self::SECOND_RUN, self::NEWEST_RUN]);
        }

        /** @param list<string> $runs */
        private function cleanRuns(array $runs): void
        {
            update_option(ValidatorIndexCleanRuns::OPTION, [], false);
            foreach ($runs as $run) {
                self::assertTrue(ValidatorIndexCleanRuns::record(self::CHAIN, $run));
                self::assertTrue(ValidatorIndexCleanRuns::record(self::OTHER, $run));
            }
            ValidatorStatusProjection::reset();
        }

        private function store(?string $lastIndexedAt, string $status = 'active', int $chain = self::CHAIN): void
        {
            $this->db->pdo->prepare(
                'INSERT INTO wp_bcc_onchain_validators
                    (chain_id, operator_address, moniker, status, voting_power_rank, total_stake, self_stake,
                     commission_rate, delegator_count, last_indexed_at)
                 VALUES (?, ?, ?, ?, 12, 100, 5, 3, 7, ?)'
            )->execute([$chain, self::STASH, 'Example', $status, $lastIndexedAt]);
        }

        /** @return list<mixed> the shape of self::STORED */
        private function row(): array
        {
            $row = $this->db->pdo->query(
                'SELECT status, voting_power_rank, total_stake, self_stake, commission_rate FROM wp_bcc_onchain_validators'
            )->fetch(\PDO::FETCH_NUM);
            self::assertIsArray($row);

            return $row;
        }

        /**
         * One hourly read: the provider's answer, mapped by the real fetcher
         * and written by the real writer.
         */
        private function read(string $status, int $chain = self::CHAIN, ?int $commission = 30_000_000): bool
        {
            $info = ['stash_account_display' => ['address' => self::STASH], 'bonded_total' => '0', 'status' => $status];
            if ($commission !== null) {
                $info['validator_prefs_value'] = $commission;
            }
            $fetcher = new RetiredAnswerFetcher((object) [
                'id' => $chain, 'slug' => 'polkadot', 'name' => 'Polkadot', 'chain_type' => 'polkadot', 'decimals' => 10, 'rest_url' => null,
            ]);
            $fetcher->info = $info;

            return ValidatorRepository::enrichByOperator($fetcher->fetch_validator(self::STASH), 3600);
        }

        /** @return iterable<string, array{0: string}> */
        public static function stillListed(): iterable
        {
            yield 'returned by the newest clean run'       => [self::NEWEST_RUN];
            yield 'missed by the newest clean run only'    => [self::SECOND_RUN];
        }

        #[DataProvider('stillListed')]
        public function testAListedValidatorAnsweredRetiredKeepsItsStatusAndFigures(string $lastIndexedAt): void
        {
            $this->store($lastIndexedAt);

            self::assertTrue($this->read('retired'), 'the read is a success: the row is not retried');

            self::assertSame(self::STORED, $this->row());
        }

        public function testAValidatorTheIndexReturnsWhileTheAnswerIsBeingWrittenIsKept(): void
        {
            $this->store(self::OLDER_RUN);
            // The index run stamps the row between the read's two writes.
            $this->db->before = [
                "/SET status = 'inactive'/",
                "UPDATE wp_bcc_onchain_validators SET last_indexed_at = '" . self::NEWEST_RUN . "'",
            ];

            self::assertTrue($this->read('retired'));

            self::assertNull($this->db->before, 'the control: the stamp did land first');
            self::assertSame(self::STORED, $this->row());
        }

        public function testAChainWithoutTwoCleanRunsJudgesNobody(): void
        {
            $this->cleanRuns([self::NEWEST_RUN]);
            $this->store(null);

            self::assertTrue($this->read('retired'));

            self::assertSame(self::STORED, $this->row());
        }

        /** @return iterable<string, array{0: ?string}> */
        public static function unlisted(): iterable
        {
            yield 'missed by the last two clean runs' => [self::OLDER_RUN];
            yield 'never returned by a clean run'     => [null];
        }

        #[DataProvider('unlisted')]
        public function testAnUnlistedValidatorAnsweredRetiredLosesItsStatusAndFigures(?string $lastIndexedAt): void
        {
            $this->store($lastIndexedAt);

            self::assertTrue($this->read('retired'));

            self::assertSame(self::RETIRED, $this->row());
        }

        /** `retired` with no figure beside it, as THORChain's reader passes it on. */
        private function readRetiredOnly(): bool
        {
            return ValidatorRepository::enrichByOperator(
                ['chain_id' => self::OTHER, 'operator_address' => self::STASH, 'retired' => true],
                3600
            );
        }

        public function testARetiredAnswerWithoutFiguresIsASuccessAndKeepsAListedValidator(): void
        {
            $this->store(self::NEWEST_RUN, 'active', self::OTHER);

            self::assertTrue($this->readRetiredOnly(), 'the read is a success: the row is not retried');

            self::assertSame(self::STORED, $this->row());
        }

        public function testARetiredAnswerWithoutFiguresTakesAnUnlistedValidatorOff(): void
        {
            $this->store(self::OLDER_RUN, 'active', self::OTHER);

            self::assertTrue($this->readRetiredOnly());

            self::assertSame(['inactive', null, null, null, 3.0], $this->row());
        }

        public function testAnAnswerWithNothingInItIsStillAFailure(): void
        {
            $this->store(self::OLDER_RUN, 'active', self::OTHER);

            foreach ([[], ['retired' => false], ['retired' => 1]] as $extra) {
                self::assertFalse(ValidatorRepository::enrichByOperator(
                    ['chain_id' => self::OTHER, 'operator_address' => self::STASH] + $extra,
                    3600
                ));
            }
            self::assertSame(self::STORED, $this->row());
        }

        /** @return iterable<string, array{0: string}> */
        public static function wordsThatAreNotRetired(): iterable
        {
            yield 'empty'              => [''];
            yield 'another word'       => ['chilled'];
            yield 'another spelling'   => ['Retired'];
            yield 'a longer word'      => ['retired_soon'];
        }

        #[DataProvider('wordsThatAreNotRetired')]
        public function testAnyOtherWordLeavesAnUnlistedValidatorAsStored(string $word): void
        {
            $this->store(self::OLDER_RUN);

            self::assertTrue($this->read($word));

            self::assertSame(self::STORED, $this->row());
        }

        public function testAJailedValidatorKeepsThatStatus(): void
        {
            $this->store(self::OLDER_RUN, 'jailed');

            self::assertTrue($this->read('retired'));

            self::assertSame('jailed', $this->row()[0]);
        }

        public function testOnlyPolkadotLosesTheCommission(): void
        {
            $this->store(self::OLDER_RUN, 'active', self::OTHER);

            self::assertTrue($this->read('retired', self::OTHER));

            self::assertSame(['inactive', null, null, null, 3.0], $this->row());
        }

        public function testAFailedRetireWriteIsReported(): void
        {
            $this->store(self::OLDER_RUN);
            $this->db->fail = "/SET status = 'inactive'/";

            self::assertFalse($this->read('retired'));

            self::assertSame('active', $this->row()[0]);
        }

        // ── A read that ends in inactive ────────────────────────────────────

        public function testAnInactiveReadClearsTheStakesAndKeepsTheCommissionItRead(): void
        {
            $this->store(self::NEWEST_RUN);

            self::assertTrue($this->read('waiting', self::CHAIN, 70_000_000));

            self::assertSame(['inactive', 12, null, null, 7.0], $this->row());
        }

        public function testAnInactiveReadWithoutACommissionClearsTheOldOne(): void
        {
            $this->store(self::NEWEST_RUN);

            self::assertTrue($this->read('inactive', self::CHAIN, null));

            self::assertSame(['inactive', 12, null, null, null], $this->row());
        }

        public function testAnActiveReadClearsNothing(): void
        {
            $this->store(self::NEWEST_RUN);

            self::assertTrue($this->read('active', self::CHAIN, null));

            self::assertSame(self::STORED, $this->row());
        }
    }

    /** The real fetcher with the wire replaced by one answer. */
    final class RetiredAnswerFetcher extends PolkadotFetcher
    {
        /** @var array<string, mixed> */
        public array $info = [];

        protected function sendPost(string $url, array $args, array $options)
        {
            return \BccHttp::response(200, (string) json_encode(['code' => 0, 'data' => ['info' => $this->info]]));
        }

        protected function sleepMicros(int $micros): void {}
    }

    /** The slice of wpdb these writes use, over SQLite. */
    final class RetiredAnswerWpdb
    {
        public string $prefix     = 'wp_';
        public string $last_error = '';
        public \PDO $pdo;
        /** A pattern whose first query fails. */
        public ?string $fail = null;
        /** @var array{0: string, 1: string}|null run [1] just before the first query that matches [0] */
        public ?array $before = null;

        public function __construct()
        {
            $this->pdo = new \PDO('sqlite::memory:');
            $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $this->pdo->exec(
                'CREATE TABLE wp_bcc_onchain_validators (
                    id INTEGER PRIMARY KEY, chain_id INTEGER, operator_address TEXT, moniker TEXT, identity TEXT,
                    status TEXT, voting_power_rank INTEGER, total_stake REAL, self_stake REAL, commission_rate REAL,
                    commission_read_at TEXT, jailed_count INTEGER, delegator_count INTEGER, delegator_count_at TEXT,
                    uptime_30d REAL, uptime_at TEXT, uptime_window_blocks INTEGER, uptime_missed_blocks INTEGER,
                    fetched_at TEXT, expires_at TEXT, last_indexed_at TEXT
                )'
            );
        }

        /** @param mixed ...$args */
        public function prepare(string $sql, ...$args): string
        {
            $next = 0;

            return (string) preg_replace_callback('/%[dfs]/', function (array $match) use ($args, &$next): string {
                $value = $args[$next++];

                return match ($match[0]) {
                    '%d'    => (string) (int) $value,
                    '%f'    => (string) (float) $value,
                    default => $this->pdo->quote((string) $value),
                };
            }, $sql);
        }

        public function query(string $sql): int|false
        {
            if ($this->before !== null && preg_match($this->before[0], $sql) === 1) {
                [, $first]    = $this->before;
                $this->before = null;
                $this->pdo->exec($first);
            }
            if ($this->fail !== null && preg_match($this->fail, $sql) === 1) {
                $this->last_error = 'injected';

                return false;
            }

            return $this->pdo->exec($sql);
        }
    }
}
