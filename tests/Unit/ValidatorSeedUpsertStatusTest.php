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

namespace BCC\Core\Log {
    if (!class_exists(__NAMESPACE__ . '\\Logger', false)) {
        final class Logger
        {
            /** @param array<string, mixed> $c */
            public static function warning(string $m, array $c = []): void {}
            /** @param array<string, mixed> $c */
            public static function error(string $m, array $c = []): void {}
            /** @param array<string, mixed> $c */
            public static function info(string $m, array $c = []): void {}
        }
    }
}

namespace {
    if (!function_exists('sanitize_text_field')) {
        function sanitize_text_field(string $s): string
        {
            return trim($s);
        }
    }
    if (!function_exists('current_time')) {
        function current_time(string $type, bool $gmt = false): string
        {
            return '2026-12-02 04:00:00';
        }
    }
}

namespace BCC\Trust\Onchain\Tests\Unit {

    use BCC\Trust\Onchain\Repositories\ValidatorRepository;
    use PHPUnit\Framework\Attributes\CoversClass;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;

    /**
     * The wallet seed writes a validator through ValidatorRepository::upsert().
     * A fetch that could not read the status (the Polkadot single-validator
     * call keeps only values it can map) leaves `status` out. An UPDATE then
     * keeps the stored status, the same rule enrichByOperator() follows; only
     * a NEW row starts at `unknown`. A present status is always written.
     */
    #[CoversClass(ValidatorRepository::class)]
    #[RunTestsInSeparateProcesses]
    #[PreserveGlobalState(false)]
    final class ValidatorSeedUpsertStatusTest extends TestCase
    {
        protected function setUp(): void
        {
            parent::setUp();
            $GLOBALS['wpdb'] = new SeedUpsertWpdb();
        }

        /** @return array<string, mixed> what the Polkadot single-validator call yields: no status */
        private static function seed(?string $status = null): array
        {
            $data = [
                'operator_address' => '1SyntheticStash000000000000000000000000000000004',
                'chain_id'         => 19,
                'moniker'          => 'Example Validators',
                'delegator_count'  => 6,
                'commission_rate'  => 3.0,
            ];
            if ($status !== null) {
                $data['status'] = $status;
            }

            return $data;
        }

        /**
         * Each written column with its format: the two lists must stay
         * aligned, or a value is written with another column's format.
         *
         * @param array{data: array<string, mixed>, format: list<string>} $write
         * @return array<string, string>
         */
        private static function formats(array $write): array
        {
            self::assertCount(count($write['data']), $write['format'], 'one format per column');

            return array_combine(array_keys($write['data']), $write['format']);
        }

        public function testAnUpdateWithoutAStatusKeepsTheStoredOne(): void
        {
            $GLOBALS['wpdb']->existing = (object) ['id' => '7', 'live_link_id' => null];

            self::assertSame(7, ValidatorRepository::upsert(self::seed(), 11, 3600));

            self::assertCount(1, $GLOBALS['wpdb']->updates);
            $write = $GLOBALS['wpdb']->updates[0];
            self::assertArrayNotHasKey('status', $write['data'], 'an absent status is never written over a stored one');
            self::assertSame([
                'wallet_link_id' => '%d', 'operator_address' => '%s', 'chain_id' => '%d', 'moniker' => '%s',
                'jailed_count' => '%d', 'fetched_at' => '%s', 'expires_at' => '%s',
                'commission_rate' => '%f', 'delegator_count' => '%d',
            ], self::formats($write));
            self::assertSame(['id' => 7], $write['where']);
        }

        public function testAnUpdateWithAStatusWritesIt(): void
        {
            $GLOBALS['wpdb']->existing = (object) ['id' => '7', 'live_link_id' => '11'];

            ValidatorRepository::upsert(self::seed('inactive'), 11, 3600);

            $write = $GLOBALS['wpdb']->updates[0];
            self::assertSame('inactive', $write['data']['status']);
            self::assertSame('%s', self::formats($write)['status']);
            self::assertSame('%d', self::formats($write)['jailed_count'], 'the columns after status keep their formats');
        }

        /** A figure the fetch sends is written, not emptied, and each column keeps one format. */
        public function testClearedFiguresAreWrittenAsNullBesideTheirFormats(): void
        {
            $GLOBALS['wpdb']->existing = (object) ['id' => '7', 'live_link_id' => '11'];

            ValidatorRepository::upsert(
                self::seed('inactive') + ['clear' => ['total_stake', 'self_stake', 'commission_rate', 'operator_address']],
                11,
                3600
            );

            $write   = $GLOBALS['wpdb']->updates[0];
            $formats = self::formats($write);
            foreach (['total_stake', 'self_stake'] as $col) {
                self::assertArrayHasKey($col, $write['data']);
                self::assertNull($write['data'][$col]);
                self::assertSame('%f', $formats[$col]);
            }
            self::assertSame(3.0, $write['data']['commission_rate']);
            self::assertNotNull($write['data']['operator_address'], 'only the figures can be cleared');
        }

        public function testANewRowWithoutAStatusStartsAtUnknown(): void
        {
            self::assertSame(42, ValidatorRepository::upsert(self::seed(), 11, 3600));

            self::assertSame([], $GLOBALS['wpdb']->updates);
            $write = $GLOBALS['wpdb']->inserts[0];
            self::assertSame('unknown', $write['data']['status']);
            self::assertSame('%s', self::formats($write)['status']);
        }

        public function testANewRowWithAStatusWritesIt(): void
        {
            ValidatorRepository::upsert(self::seed('active'), 11, 3600);

            self::assertSame('active', $GLOBALS['wpdb']->inserts[0]['data']['status']);
        }

        public function testARowLinkedToAnotherWalletIsStillNotRehomed(): void
        {
            $GLOBALS['wpdb']->existing = (object) ['id' => '7', 'live_link_id' => '99'];

            self::assertFalse(ValidatorRepository::upsert(self::seed(), 11, 3600));
            self::assertSame([], $GLOBALS['wpdb']->updates);
            self::assertSame([], $GLOBALS['wpdb']->inserts);
        }
    }

    /** Answers the existing-row lookup and records every write. */
    final class SeedUpsertWpdb
    {
        public string $prefix     = 'wp_';
        public string $last_error = '';
        public int $insert_id     = 0;
        public ?object $existing  = null;
        /** @var list<array{data: array<string, mixed>, format: list<string>, where: array<string, mixed>}> */
        public array $updates = [];
        /** @var list<array{data: array<string, mixed>, format: list<string>}> */
        public array $inserts = [];

        /** @param mixed ...$args */
        public function prepare(string $sql, ...$args): string
        {
            return $sql;
        }

        public function get_row(string $sql): ?object
        {
            return $this->existing;
        }

        /**
         * @param array<string, mixed> $data
         * @param array<string, mixed> $where
         * @param list<string> $format
         * @param list<string> $whereFormat
         */
        public function update(string $table, array $data, array $where, array $format, array $whereFormat): int
        {
            $this->updates[] = ['data' => $data, 'format' => $format, 'where' => $where];

            return 1;
        }

        /**
         * @param array<string, mixed> $data
         * @param list<string> $format
         */
        public function insert(string $table, array $data, array $format): int
        {
            $this->inserts[] = ['data' => $data, 'format' => $format];
            $this->insert_id = 42;

            return 1;
        }
    }
}
