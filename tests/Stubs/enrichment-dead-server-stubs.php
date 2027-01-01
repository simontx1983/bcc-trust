<?php

/**
 * A run of a validator job against servers that never answer, on a clock that
 * costs no time. REAL: the job, FetcherFactory, the fetchers, ApiRetry and
 * OnchainCircuitBreaker. Fake: the clock, the wire and the database. Load it
 * in a separate process.
 *
 * The repositories below serve the hourly job; for the list job, load
 * index-run-stubs.php first, and its own take their place.
 */

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/breaker-real-stubs.php';

    defined('BCC_SUBSCAN_API_KEY') || define('BCC_SUBSCAN_API_KEY', 'test');

    final class DeadServerRun
    {
        public const START = 1_800_000_000;
        /** Seconds a healthy request takes. */
        public const ANSWER = 0.35;

        public static float $now = self::START;
        /** @var array<int, string> chain id => chain type */
        public static array $chains = [];
        /** @var array<int, string> chain id => pattern of the requests (path, query and body) its server never answers */
        public static array $dead = [];
        /** @var array<int, float> chain id => seconds each of its answers takes instead */
        public static array $slow = [];
        /** @var array<int, int> chain id => how many validators its list holds */
        public static array $listed = [];
        /** When the host stops the process: the next request suspends the Fiber the job runs in. */
        public static ?float $cutAt = null;
        /** @var array<int, list<object>> chain id => due rows */
        public static array $due = [];
        /** @var list<array{chain: int, path: string, timeout: int}> every attempt on the wire */
        public static array $sent = [];
        /** @var array<int, float> row id => when it was read */
        public static array $read = [];
        /** @var list<int> */
        public static array $failed = [];
        /** @var array<int, int> chain id => seconds a logo lookup takes there */
        public static array $logoSeconds = [];

        /** @param array<int, string> $chains */
        public static function start(array $chains, int $rowsPerChain): void
        {
            \BccBreakerStore::reset();
            self::$now    = self::START;
            self::$chains = $chains;
            self::$dead   = self::$slow = self::$due = self::$logoSeconds = self::$listed = [];
            self::$cutAt  = null;
            foreach (array_keys($chains) as $chain) {
                for ($i = 0; $i < $rowsPerChain; $i++) {
                    $id = $chain * 1000 + $i;
                    self::$due[$chain][] = (object) [
                        'id' => $id, 'chain_id' => (string) $chain, 'wallet_link_id' => null, 'enrichment_attempts' => '0',
                        'operator_address' => \BCC\Core\Crypto\Bech32::encode('cosmosvaloper', str_pad((string) $id, 20, 'v')),
                        'commission_read_at' => null,
                        // Read on Solana only, where a row without it is never asked about.
                        'vote_account' => 'v' . $id,
                    ];
                }
            }
            self::nextRun();
        }

        /** Clears this recorder's lists and what the drivers keep in memory. Not the scheduler's: run() has to start clean by itself. */
        public static function nextRun(): void
        {
            self::$sent = self::$read = self::$failed = [];
            \BccBreakerStore::$log = [];
            foreach ([
                \BCC\Trust\Onchain\Fetchers\CosmosFetcher::class,
                \BCC\Trust\Onchain\Fetchers\NearFetcher::class,
                \BCC\Trust\Onchain\Fetchers\PolkadotFetcher::class,
                \BCC\Trust\Onchain\Fetchers\SolanaFetcher::class,
            ] as $class) {
                foreach ((new \ReflectionClass($class))->getProperties(\ReflectionProperty::IS_STATIC) as $static) {
                    $static->setValue(null, $static->getDefaultValue());
                }
            }
        }

        public static function chain(int $id): object
        {
            return (object) [
                'id' => $id, 'slug' => 'chain-' . $id, 'name' => 'Chain ' . $id, 'chain_type' => self::$chains[$id],
                'rest_url' => "https://chain{$id}.test", 'rpc_url' => "https://chain{$id}.test", 'decimals' => 6, 'bech32_prefix' => 'cosmos',
            ];
        }

        /** @param array<string, mixed> $args @return array{code: int, body: string}|\WP_Error */
        public static function answer(string $url, array $args): array|\WP_Error
        {
            if (self::$cutAt !== null && self::$now >= self::$cutAt) {
                \Fiber::suspend();
            }
            $chain = (int) filter_var((string) parse_url($url, PHP_URL_HOST), FILTER_SANITIZE_NUMBER_INT);
            $path  = (string) parse_url($url, PHP_URL_PATH);
            $query = (string) parse_url($url, PHP_URL_QUERY);
            $body  = (string) ($args['body'] ?? '');
            self::$sent[] = ['chain' => $chain, 'path' => $path, 'timeout' => (int) $args['timeout']];

            if (isset(self::$dead[$chain]) && preg_match(self::$dead[$chain], "{$path}?{$query} {$body}") === 1) {
                self::$now += (float) $args['timeout'];
                return new \WP_Error('http_request_failed', 'timed out');
            }
            self::$now += self::$slow[$chain] ?? self::ANSWER;

            return ['code' => 200, 'body' => match (true) {
                isset(self::$listed[$chain])                      => self::list($chain, $query, $body),
                str_ends_with($path, '/validators')               => '{"validators":[],"pagination":{"next_key":null}}',
                preg_match('#/validators/[^/]+$#', $path) === 1   => '{"validator":{"operator_address":"v","tokens":"5000000","status":"BOND_STATUS_UNBONDED"}}',
                default                                           => '{"pagination":{"total":"5"},"delegation_response":{"balance":{"amount":"5"}}}',
            }];
        }

        /** A chain's whole list as its server sends it: Cosmos in two pages, Polkadot 25 a page, the others at once. */
        private static function list(int $chain, string $query, string $body): string
        {
            $names = array_map(static fn (int $i): string => "v{$chain}-{$i}", range(1, self::$listed[$chain]));
            $half  = intdiv(count($names), 2);
            $page  = (int) (json_decode($body, true)['page'] ?? 0);
            $rows  = static fn (array $names, string $key, array $more): array => array_map(static fn (string $n): array => [$key => $n] + $more, $names);

            return (string) json_encode(match (self::$chains[$chain]) {
                'cosmos'    => str_contains($query, 'pagination.key')
                    ? ['validators' => $rows(array_slice($names, $half), 'operator_address', ['tokens' => '5']), 'pagination' => ['next_key' => null]]
                    : ['validators' => $rows(array_slice($names, 0, $half), 'operator_address', ['tokens' => '5']), 'pagination' => ['next_key' => 'PAGE2']],
                'thorchain' => $rows($names, 'node_address', ['status' => 'Active', 'total_bond' => '5']),
                'polkadot'  => ['code' => 0, 'data' => ['count' => count($names), 'list' => $rows(array_slice($names, $page * 25, 25), 'stash_account', ['bonded_total' => '5', 'is_active' => true])]],
                'near'      => ['result' => ['current_validators' => $rows($names, 'account_id', ['stake' => '5'])]],
                'solana'    => ['result' => ['delinquent' => [], 'current' => array_map(static fn (string $n): array => ['nodePubkey' => $n, 'votePubkey' => $n . 'v', 'activatedStake' => 5], $names)]],
            });
        }

        /** @return int how many rows of a chain were read */
        public static function readOn(int $chain): int
        {
            return count(array_filter(array_keys(self::$read), static fn (int $id): bool => intdiv($id, 1000) === $chain));
        }

        /** @return list<array{chain: int, path: string, timeout: int}> */
        public static function sentTo(int $chain): array
        {
            return array_values(array_filter(self::$sent, static fn (array $s): bool => $s['chain'] === $chain));
        }
    }

    class WP_Error
    {
        public function __construct(private string $code = '', private string $message = '') {}
        public function get_error_code(): string { return $this->code; }
        public function get_error_message(): string { return $this->message; }
    }

    function is_wp_error(mixed $thing): bool { return $thing instanceof \WP_Error; }
    /** @param array<string, mixed> $args */
    function wp_remote_get(string $url, array $args = []): array|\WP_Error { return DeadServerRun::answer($url, $args); }
    /** @param array<string, mixed> $args */
    function wp_remote_post(string $url, array $args = []): array|\WP_Error { return DeadServerRun::answer($url, $args); }
    function wp_remote_retrieve_response_code(mixed $r): int { return is_array($r) ? $r['code'] : 0; }
    function wp_remote_retrieve_body(mixed $r): string { return is_array($r) ? $r['body'] : ''; }
    function wp_remote_retrieve_header(mixed $r, string $h): string { return ''; }
    function wp_cache_incr(string $k, int $by = 1, string $g = ''): bool { return false; }
}

namespace BCC\Trust\Onchain\Repositories {
    if (!class_exists(SolanaVoteRepository::class, false)) {
        final class SolanaVoteRepository
        {
            /** @return array<int, true> no row is held */
            public static function blockedIds(): array { return []; }
        }
    }
}

namespace BCC\Core\Http {
    final class SafeHttpClient
    {
        /** @param array<string, mixed> $args @return array<string, mixed> */
        public static function prepareArgs(string $url, array $args = []): array { return $args; }

        /**
         * @param list<string> $urls
         * @param array<string, mixed> $args
         * @return list<array{code: int, body: string}|\WP_Error>
         */
        public static function getBatchSameHost(array $urls, array $args = []): array
        {
            return array_map(static fn (string $url): array|\WP_Error => \DeadServerRun::answer($url, $args), $urls);
        }
    }
}

namespace BCC\Trust\Onchain\Support {
    function time(): int { return (int) \DeadServerRun::$now; }
    function sleep(int $seconds): int { \DeadServerRun::$now += $seconds; return 0; }

    if (!class_exists(ValidatorIndexCleanRuns::class, false)) {
        final class ValidatorIndexCleanRuns
        {
            /** @return list<string> */
            public static function forChain(int $id): array { return []; }
        }
    }
}

namespace BCC\Trust\Onchain\Fetchers {
    function time(): int { return (int) \DeadServerRun::$now; }
    function microtime(bool $asFloat = false): float { return \DeadServerRun::$now; }
    function usleep(int $micros): void { \DeadServerRun::$now += $micros / 1_000_000; }
}

namespace BCC\Trust\Onchain\Services {
    function time(): int { return (int) \DeadServerRun::$now; }
    function microtime(bool $asFloat = false): float { return \DeadServerRun::$now; }

    final class ValidatorLogoService
    {
        public static function maybeRefresh(int $id): void { \DeadServerRun::$now += \DeadServerRun::$logoSeconds[intdiv($id, 1000)] ?? 0; }
        public static function fetchPublished(): void {}
    }
}

namespace BCC\Trust\Onchain\Repositories {
    if (!class_exists(ValidatorRepository::class, false)) {
        final class ChainRepository
        {
            /** @return list<object> */
            public static function getActive(): array { return array_map(self::getById(...), array_keys(\DeadServerRun::$chains)); }

            public static function getById(int $id): object
            {
                return \DeadServerRun::chain($id);
            }
        }

        final class ValidatorRepository
        {
            /**
             * The chains in turn, as the real query orders them.
             *
             * @param array<int, string|null> $chains
             * @return list<object>
             */
            public static function fetchEnrichmentBatch(array $chains, int $perChain, int $limit): array
            {
                $out = [];
                for ($turn = 0; $turn < $perChain; $turn++) {
                    foreach (array_keys($chains) as $id) {
                        if (isset(\DeadServerRun::$due[$id][$turn])) {
                            $out[] = \DeadServerRun::$due[$id][$turn];
                        }
                    }
                }

                return array_slice($out, 0, max(0, $limit));
            }

            /** @param array<int, string|null> $chains @return array<int, array{waiting: int, longest_wait: int}> */
            public static function enrichmentBacklog(array $chains): array { return []; }

            /** @param array<string, mixed> $data */
            public static function enrichByOperator(array $data, int $ttl): bool { return true; }

            public static function markEnrichmentSuccess(int $id, string $next): void { \DeadServerRun::$read[$id] = \DeadServerRun::$now; }

            public static function markEnrichmentFailure(int $id, int $attempts, string $retryAfter): void { \DeadServerRun::$failed[] = $id; }
        }
    }
}
