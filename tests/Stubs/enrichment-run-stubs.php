<?php

/**
 * The collaborators of EnrichmentScheduler::run(), scripted. Load it in a
 * separate process, before anything autoloads the real classes. What a run
 * reads and writes is in \EnrichmentRun.
 */

declare(strict_types=1);

namespace {
    defined('HOUR_IN_SECONDS') || define('HOUR_IN_SECONDS', 3600);
    defined('DAY_IN_SECONDS') || define('DAY_IN_SECONDS', 86400);

    final class EnrichmentRun
    {
        /** @var array<int, array{features: list<string>, resting?: bool, driver?: bool, type?: string}> chain id => script */
        public static array $chains = [];
        /** @var array<int, list<object>> chain id => due rows */
        public static array $due = [];
        /** @var list<string> operator addresses whose read fails */
        public static array $failing = [];
        /** @var list<string> operator addresses read, in order */
        public static array $read = [];
        /** @var list<array{array<int, string|null>, int, int}> */
        public static array $batches = [];
        /** @var list<array{int, int, string}> */
        public static array $failures = [];
        /** @var list<string> addresses after which their chain starts resting */
        public static array $restAfter = [];
        /** @var array<int, array{waiting: int, longest_wait: int}>|null null: the read fails */
        public static ?array $backlog = [];
        public static bool $queueReadFails = false;
        /** @var list<string> */
        public static array $warnings = [];
        /** @var list<string> */
        public static array $errors = [];
        /** @var list<int> rows whose logo was refreshed after their read */
        public static array $logosRefreshed = [];
        /** How many times the published-logo batch ran. */
        public static int $logoBatches = 0;
        /** Another run holds the lock. */
        public static bool $lockHeld = false;
        /** @var array<int, true> Solana rows that take nothing for now */
        public static array $held = [];
        /** How many times they were read. */
        public static int $heldReads = 0;
        /** Called after each read. */
        public static ?\Closure $onRead = null;
    }

    // No shared cache, unless the test loaded one before this file.
    if (!function_exists('wp_cache_incr')) {
        function wp_cache_incr(string $k, int $by, string $g): bool { return false; }
        function wp_cache_set(string $k, mixed $v, string $g, int $ttl): bool { return true; }
        function wp_cache_get(string $k, string $g): bool { return false; }
    }
}

namespace BCC\Core\DB {
    final class AdvisoryLock
    {
        public static function acquire(string $k, int $t): bool { return !\EnrichmentRun::$lockHeld; }
        public static function release(string $k): void {}
    }
}

namespace BCC\Core\Log {
    final class Logger
    {
        public static function info(string $m): void {}
        public static function warning(string $m): void { \EnrichmentRun::$warnings[] = $m; }
        public static function error(string $m): void { \EnrichmentRun::$errors[] = $m; }
    }
}

namespace BCC\Trust\Onchain\Support {
    final class OnchainCircuitBreaker
    {
        public static function isResting(int $id): bool { return \EnrichmentRun::$chains[$id]['resting'] ?? false; }
        /** @param list<int> $ids @return array<int, array{status: string, failures: int}> */
        public static function getAllStatus(array $ids): array { return []; }
    }

    final class ValidatorIndexCleanRuns
    {
        /** @return list<string> */
        public static function forChain(int $id): array { return ['2026-12-01 00:00:00', '2026-11-30 20:00:00']; }
    }
}

namespace BCC\Trust\Onchain\Services {
    final class ValidatorLogoService
    {
        public static function maybeRefresh(int $id): void { \EnrichmentRun::$logosRefreshed[] = $id; }
        public static function fetchPublished(): void { \EnrichmentRun::$logoBatches++; }
    }
}

namespace BCC\Trust\Onchain\Factories {
    final class FetcherFactory
    {
        public static function has_driver(string $type): bool { return \EnrichmentRun::$chains[(int) $type]['driver'] ?? true; }

        public static function make_for_chain(object $chain): object
        {
            return new class ((int) $chain->id) {
                public function __construct(private int $id) {}

                public function supports_feature(string $f): bool
                {
                    return in_array($f, \EnrichmentRun::$chains[$this->id]['features'], true);
                }

                /** @return array<string, mixed> */
                public function enrich_validator(string $address, ?object $row = null): array
                {
                    \EnrichmentRun::$read[] = $address;
                    if (\EnrichmentRun::$onRead !== null) {
                        (\EnrichmentRun::$onRead)();
                    }
                    if (in_array($address, \EnrichmentRun::$restAfter, true)) {
                        \EnrichmentRun::$chains[$this->id]['resting'] = true;
                    }

                    return in_array($address, \EnrichmentRun::$failing, true) ? [] : ['operator_address' => $address];
                }
            };
        }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    final class SolanaVoteRepository
    {
        /** @return array<int, true> */
        public static function blockedIds(): array
        {
            \EnrichmentRun::$heldReads++;

            return \EnrichmentRun::$held;
        }
    }

    final class ChainRepository
    {
        /** @return list<object> */
        public static function getActive(): array
        {
            return array_map(self::chain(...), array_keys(\EnrichmentRun::$chains));
        }

        public static function getById(int $id): object { return self::chain($id); }

        private static function chain(int $id): object
        {
            $type = \EnrichmentRun::$chains[$id]['type'] ?? (string) $id;

            return (object) ['id' => $id, 'chain_type' => $type, 'name' => 'chain ' . $id];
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
            if (\EnrichmentRun::$queueReadFails) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'scripted');
            }
            \EnrichmentRun::$batches[] = [$chains, $perChain, $limit];
            $out = [];
            for ($turn = 0; $turn < $perChain * 2; $turn++) {
                foreach (array_keys($chains) as $id) {
                    if (isset(\EnrichmentRun::$due[$id][$turn])) {
                        $out[] = \EnrichmentRun::$due[$id][$turn];
                    }
                }
            }

            return array_slice($out, 0, max(0, $limit));
        }

        /** @param array<int, string|null> $chains @return array<int, array{waiting: int, longest_wait: int}> */
        public static function enrichmentBacklog(array $chains): array
        {
            return \EnrichmentRun::$backlog ?? throw new RepositoryReadFailure(self::class, __FUNCTION__, 'scripted');
        }

        /** @param array<string, mixed> $data */
        public static function enrichByOperator(array $data, int $ttl): bool { return true; }

        public static function markEnrichmentSuccess(int $id, string $next): void {}

        public static function markEnrichmentFailure(int $id, int $attempts, string $retryAfter): void
        {
            \EnrichmentRun::$failures[] = [$id, $attempts, $retryAfter];
        }
    }
}
