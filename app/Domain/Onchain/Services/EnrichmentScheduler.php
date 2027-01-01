<?php
/**
 * Enrichment Scheduler
 *
 * Production-grade, DB-driven scheduler that replaces naive cron enrichment.
 *
 * Design principles:
 *  - DB is source of truth (next_enrichment_at, retry_after, enrichment_attempts)
 *  - MySQL advisory locks prevent cron overlap; wp_cache counters track API budget
 *  - Every due row gets its turn: chains take turns, longest due first
 *  - Exponential backoff on failure (15m → 1h → 4h → 16h → 24h, weekly after MAX_ATTEMPTS)
 *  - Staggered scheduling prevents thundering herd
 *  - Hard budget cap stops processing when API limit reached
 *
 * @package BCC\Trust\Onchain\Services
 */

namespace BCC\Trust\Onchain\Services;

if (!defined('ABSPATH')) {
    exit;
}

use BCC\Trust\Onchain\Factories\FetcherFactory;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\SolanaVoteRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Support\ApiRetry;
use BCC\Trust\Onchain\Support\OnchainCircuitBreaker;
use BCC\Trust\Onchain\Support\ValidatorIndexCleanRuns;

/**
 * @phpstan-import-type ValidatorRow from ValidatorRepository
 */
final class EnrichmentScheduler
{
    /** @var int API call count at the start of this run (baseline for delta tracking). */
    private static int $apiBaseline = 0;

    /** @var array<int, true>|null Solana rows that take nothing for now, read once per run */
    private static ?array $heldSolanaRows = null;

    /** @var array<int, true> Chains whose other rows wait for the next run, because one read was too slow. */
    private static array $setAside = [];

    // ── Budget limits ───────────────────────────────────────────────────────
    // An unlinked row is read every 12 to 36 h, so a chain needs about 4.6
    // reads an hour per 100 rows, and the run is hourly. Linked rows can take
    // a fifth of a chain's share, so 60 serves about 1,000 others a chain, and
    // 120 about 2,600 in all. A chain that outgrows them shows up as a growing
    // wait in the run's stats.
    const MAX_VALIDATORS_PER_RUN  = 120;  // rows that each cost a request
    const MAX_API_CALLS_PER_RUN   = 200;  // global safety cap
    const MAX_API_CALLS_PER_CHAIN = 60;   // per-chain fairness cap
    // A 'validator_list_read' chain answers every row from one list request,
    // so its rows have places of their own and cost the others no requests.
    // (NEAR also asks each pool for its fee, within limits of its own.)
    const MAX_LIST_ROWS_PER_CHAIN = 100;

    // ── Refresh intervals (seconds) ─────────────────────────────────────────
    const REFRESH_LINKED  = 4 * HOUR_IN_SECONDS;     // Wallet-linked: 4h base
    const REFRESH_DEFAULT = 24 * HOUR_IN_SECONDS;     // Bulk-indexed: 24h base
    const JITTER_RATIO    = 0.5;                      // ±50% jitter

    // ── Retry backoff ───────────────────────────────────────────────────────
    const BACKOFF_BASE    = 900;                       // 15 minutes
    const BACKOFF_MAX     = 24 * HOUR_IN_SECONDS;      // 24h cap
    const MAX_ATTEMPTS    = 10;                        // Then only every BACKOFF_GAVE_UP
    const BACKOFF_GAVE_UP = 7 * DAY_IN_SECONDS;

    /** A row still waiting this long after a run is logged as a warning. */
    const LONG_WAIT       = 24 * HOUR_IN_SECONDS;

    // ── Lock / counter keys (MySQL advisory locks + wp_cache counters) ─────
    const LOCK_KEY        = 'bcc:enrichment_lock';
    const API_COUNTER_KEY = 'bcc:enrichment_api_calls';
    const CACHE_GROUP     = 'bcc_enrichment';
    const LOCK_TTL        = 600;                       // 10 min lock TTL
    const CHAIN_WINDOW    = 600;                       // a chain's calls are counted per 10 min
    // Wall-clock budget = 80% of LOCK_TTL so we always finish cleanly
    // (stats write, lock release) before the lock would expire. Up to
    // ~9s of sleep per failing HTTP call can accumulate fast under a
    // transient outage; without this cap a full batch can exceed
    // LOCK_TTL and PHP max_execution_time mid-write.
    const BATCH_TIME_BUDGET = 480;                     // 8 min
    // What the logo batch after the queue may need of that budget: its own
    // 60 s plus one fetch already under way.
    const LOGO_TIME_RESERVE = 90;
    // One read makes several requests, each tried up to four times, so a
    // server that does not answer could hold a row for over two minutes.
    const ROW_TIME_LIMIT    = 30;
    // A healthy chain's first read, the slowest because it also fetches the
    // chain's list, has stayed under this. Longer means the server is failing:
    // its other rows wait for the next run, and every other chain gets its turn.
    const SLOW_READ         = 20;

    /**
     * Run the enrichment scheduler. Called by the hourly cron hook.
     *
     * `chains` is keyed by chain id: what this run did there, and what is
     * still waiting after it (`longest_wait` in seconds; both null when that
     * could not be read).
     *
     * @return array{processed: int, failed: int, skipped: int, api_calls: int, stopped_reason: string, seconds: int, chains: array<int, array{processed: int, failed: int, waiting: int|null, longest_wait: int|null}>}
     */
    public static function run(): array
    {
        $result = [
            'processed'      => 0,
            'failed'         => 0,
            'skipped'        => 0,
            'api_calls'      => 0,
            'stopped_reason' => 'batch_complete',
            'seconds'        => 0,
            'chains'         => [],
        ];

        // ── MySQL advisory lock: prevent concurrent runs ────────────────
        if (!self::acquireLock()) {
            $result['stopped_reason'] = 'locked';
            self::log('Scheduler skipped — another run is locked.');
            return $result;
        }

        try {
            // ── Snapshot API counter baseline for this run ──────────────
            // Do NOT reset — the indexer may be concurrently incrementing.
            // Track budget as delta from this baseline instead.
            self::$apiBaseline    = self::getApiCount();
            self::$heldSolanaRows = null;
            self::$setAside       = [];
            $runStartedAt         = microtime(true);

            [$perRowChains, $listChains] = self::readableChains();

            // The list chains first: one list request each, and any extra reads
            // bounded by the driver, so they cannot use up the run's time.
            $listRows = ValidatorRepository::fetchEnrichmentBatch(
                $listChains,
                self::MAX_LIST_ROWS_PER_CHAIN,
                self::MAX_LIST_ROWS_PER_CHAIN * 2 * count($listChains)
            );
            // More rows than places: one whose chain starts resting during
            // the run is passed over, and the next row takes the place.
            $rows = ValidatorRepository::fetchEnrichmentBatch(
                $perRowChains,
                self::MAX_API_CALLS_PER_CHAIN,
                self::MAX_API_CALLS_PER_CHAIN * 2 * count($perRowChains)
            );

            if ($listRows === [] && $rows === []) {
                $result['stopped_reason'] = 'no_work';
                self::log('Scheduler: no validators due for enrichment.');
                self::fetchPublishedLogos($runStartedAt);
                return $result;
            }

            self::log(sprintf('Scheduler: %d + %d validators due.', count($rows), count($listRows)));

            $listRows = self::unreadFeesFirst($listRows);

            $goOn = self::readRows($listRows, count($listRows), self::MAX_LIST_ROWS_PER_CHAIN, false, $runStartedAt, $result);
            if ($goOn) {
                self::readRows($rows, self::MAX_VALIDATORS_PER_RUN, self::MAX_API_CALLS_PER_CHAIN, true, $runStartedAt, $result);
            }

            $result['api_calls'] = max(0, self::getApiCount() - self::$apiBaseline);
            $result['seconds']   = (int) round(microtime(true) - $runStartedAt);
            self::recordBacklog($perRowChains + $listChains, $result);

            // Last, so that pictures never take a validator read's place.
            self::fetchPublishedLogos($runStartedAt);

        } catch (RepositoryReadFailure $e) {
            $result['stopped_reason'] = 'queue_read_failed';
            \BCC\Core\Log\Logger::error('[Enrichment] could not read the queue: ' . $e->getMessage());
            return $result;
        } finally {
            self::releaseLock();
        }

        // Log circuit breaker status for chains that have open breakers.
        $chains = ChainRepository::getActive();
        $chainIds = array_map(fn($c) => (int) $c->id, $chains);
        $cbStatus = OnchainCircuitBreaker::getAllStatus($chainIds);
        $openChains = array_filter($cbStatus, fn($s) => $s['status'] !== 'closed');
        if (!empty($openChains)) {
            $openNames = [];
            foreach ($openChains as $cid => $s) {
                foreach ($chains as $c) {
                    if ((int) $c->id === $cid) {
                        $openNames[] = $c->name . '(' . $s['status'] . ',fails=' . $s['failures'] . ')';
                        break;
                    }
                }
            }
            self::log('Circuit breakers: ' . implode(', ', $openNames));
        }

        self::log(sprintf(
            'Scheduler complete: %d processed, %d failed, %d skipped, %d API calls. Stop: %s',
            $result['processed'],
            $result['failed'],
            $result['skipped'],
            $result['api_calls'],
            $result['stopped_reason']
        ));

        return $result;
    }

    /**
     * Fetch some of the logos operators published, when the run has time left
     * for the whole batch inside its own budget.
     */
    private static function fetchPublishedLogos(float $runStartedAt): void
    {
        if ((microtime(true) - $runStartedAt) >= self::BATCH_TIME_BUDGET - self::LOGO_TIME_RESERVE) {
            return;
        }

        ValidatorLogoService::fetchPublished();
    }

    /**
     * The active chains this run can read, as fetchEnrichmentBatch() takes
     * them: those that cost a request per row, and those that answer from one
     * list. A chain that is resting, or has no driver for validators, is left
     * out here, so its rows take no place from the others.
     *
     * A list chain gets no clean-run instant: its read searches the same list
     * the index run reads, so it cannot find a row that list left out.
     *
     * @return array{array<int, string|null>, array<int, null>}
     */
    private static function readableChains(): array
    {
        $perRow = [];
        $list   = [];
        foreach (ChainRepository::getActive() as $chain) {
            $chainId = (int) $chain->id;
            // ⚠ NON-MUTATING, as in readRows(): ApiRetry owns the probe.
            if ($chainId <= 0 || OnchainCircuitBreaker::isResting($chainId) || !FetcherFactory::has_driver($chain->chain_type)) {
                continue;
            }
            $fetcher = FetcherFactory::make_for_chain($chain);
            if (!$fetcher->supports_feature('validator')) {
                continue;
            }
            if ($fetcher->supports_feature('validator_list_read')) {
                $list[$chainId] = null;
            } else {
                $perRow[$chainId] = ValidatorIndexCleanRuns::forChain($chainId)[0] ?? null;
            }
        }

        return [$perRow, $list];
    }

    /**
     * The list rows in the order their fee is read: never answered first, then
     * the longest since it did (a driver has time for only some each run). Only
     * the rows that have a place are reordered, so who gets a turn does not
     * change. Rows of a chain with no fee read have no stamp and keep their order.
     *
     * @param list<ValidatorRow> $rows
     * @return list<ValidatorRow>
     */
    private static function unreadFeesFirst(array $rows): array
    {
        $placed = [];
        $rest   = [];
        $taken  = [];
        foreach ($rows as $row) {
            $chainId         = (int) $row->chain_id;
            $taken[$chainId] = ($taken[$chainId] ?? 0) + 1;
            if ($taken[$chainId] <= self::MAX_LIST_ROWS_PER_CHAIN) {
                $placed[] = $row;
            } else {
                $rest[] = $row;
            }
        }
        // Stable: rows never answered keep their due order.
        usort($placed, static fn (object $a, object $b): int => strcmp((string) ($a->commission_read_at ?? ''), (string) ($b->commission_read_at ?? '')));

        return [...$placed, ...$rest];
    }

    /**
     * Read rows in the order given until $places reads were made, each chain
     * taking at most $perChain of them. A failed read counts as one; a row
     * that is passed over does not.
     *
     * @param list<ValidatorRow> $rows
     * @param bool $charged Whether a read costs a request of its own, and so counts against the API budget.
     * @param array{processed: int, failed: int, skipped: int, api_calls: int, stopped_reason: string, seconds: int, chains: array<int, array{processed: int, failed: int, waiting: int|null, longest_wait: int|null}>} $result
     * @return bool False when a run-wide budget stopped it.
     */
    private static function readRows(array $rows, int $places, int $perChain, bool $charged, float $runStartedAt, array &$result): bool
    {
        $read = 0;
        foreach ($rows as $row) {
            if ($read >= $places) {
                break;
            }

            // Wall-clock budget: bail before we risk exceeding LOCK_TTL
            // or PHP max_execution_time. Checked first so a slow run
            // cannot bypass it via a fast budget check.
            $elapsed = microtime(true) - $runStartedAt;
            if ($elapsed >= self::BATCH_TIME_BUDGET) {
                $result['stopped_reason'] = 'time_budget';
                self::log(sprintf(
                    'Scheduler: time budget reached (%ds). Stopping.',
                    (int) $elapsed
                ));
                return false;
            }

            // Budget check BEFORE starting work on this validator.
            // Uses delta from baseline to ignore concurrent indexer calls.
            //
            // max(0, …) floor: if the wp_cache counter TTL expired
            // mid-run (LOCK_TTL ~600s but run can approach it under
            // slow APIs) and got reset to 0, the raw subtraction
            // goes negative and the budget check becomes a no-op,
            // allowing the run to process past MAX_API_CALLS_PER_RUN.
            // Clamp so a reset-counter forces us to stop, not skip.
            $apiUsed = max(0, self::getApiCount() - self::$apiBaseline);
            if ($charged && $apiUsed >= self::MAX_API_CALLS_PER_RUN) {
                $result['stopped_reason'] = 'api_budget';
                self::log("Scheduler: API budget reached ({$apiUsed} calls). Stopping.");
                return false;
            }

            $chainId = (int) $row->chain_id;
            $result['chains'][$chainId] ??= ['processed' => 0, 'failed' => 0, 'waiting' => null, 'longest_wait' => null];
            $seen = &$result['chains'][$chainId];

            // The chain has had its turns; its other rows wait for the next run.
            if ($seen['processed'] + $seen['failed'] >= $perChain) {
                continue;
            }

            // Its server is not answering well; asked again next run.
            if (isset(self::$setAside[$chainId])) {
                $result['skipped']++;
                continue;
            }

            // Per-chain fairness: skip validators whose chain has exhausted
            // its budget or whose circuit breaker is open.
            //
            // ┌─ PHASE X2 — gate now lives here only (load-bearing) ───┐
            // │ Before 2026-05-13 this gate ALSO existed in            │
            // │ `ApiRetry::request` as a transport-layer pre-check.   │
            // │ Removed there because it conflated scheduler fairness │
            // │ with transport policy and caused silent V1 ownership-  │
            // │ discovery failures under V2 retry pressure. The fix:   │
            // │ this scheduler is the ONLY producer + ONLY consumer   │
            // │ of `isChainBudgetExceeded` going forward. Do not     │
            // │ reintroduce a parallel gate at transport — that's    │
            // │ what the load-bearing block in `ApiRetry::request`    │
            // │ explicitly warns against.                              │
            // └────────────────────────────────────────────────────────┘
            // ⚠ NON-MUTATING, AND EVALUATED PER ROW. This gate runs once
            // for every row in the batch and skips rows without
            // contacting anything, so claiming the half-open recovery
            // probe here consumed it for a request that might never
            // happen — and did so repeatedly. ApiRetry owns the claim;
            // see issue #264.
            if (($charged && self::isChainBudgetExceeded($chainId)) || OnchainCircuitBreaker::isResting($chainId)) {
                $result['skipped']++;
                continue;
            }

            try {
                if (!self::enrichRow($row)) {
                    $result['skipped']++;
                    continue;
                }

                // ┌─ PHASE X2 — scheduler-owned counter increment ─────┐
                // │ Before 2026-05-13 `ApiRetry::request` charged the │
                // │ counter for every HTTP response. After X2 this    │
                // │ scheduler is the sole producer — one increment    │
                // │ per successful `enrichRow`. Semantic shift: the   │
                // │ counter now measures "rows processed this cycle"  │
                // │ rather than "HTTP calls made anywhere," which is │
                // │ the right granularity for per-cycle fairness     │
                // │ (the original design intent). Each enrichRow may │
                // │ make >1 HTTP call internally; we don't care for   │
                // │ fairness purposes — what matters is that one     │
                // │ chain can't run away with more than                │
                // │ MAX_API_CALLS_PER_CHAIN rows in a single cycle.   │
                // │ MAX_API_CALLS_PER_RUN cap still works for the    │
                // │ same reason at the global scope.                  │
                // └────────────────────────────────────────────────────┘
                // A row answered from the run's one list is not charged; a
                // driver's extra read for it is bounded by the driver.
                if ($charged) {
                    self::trackApiCall($chainId);
                }

                self::markSuccess($row, $charged ? 1 : 0);
                $result['processed']++;
                $seen['processed']++;
            } catch (\Throwable $e) {
                self::markFailure($row, $e->getMessage());
                $result['failed']++;
                $seen['failed']++;
            }

            $read++;
        }

        return true;
    }

    /**
     * Add to the stats what is still waiting on each chain after the run, and
     * log a chain whose longest wait shows that its rows are not being reached.
     *
     * @param array<int, string|null> $chains
     * @param array{processed: int, failed: int, skipped: int, api_calls: int, stopped_reason: string, seconds: int, chains: array<int, array{processed: int, failed: int, waiting: int|null, longest_wait: int|null}>} $result
     */
    private static function recordBacklog(array $chains, array &$result): void
    {
        try {
            $backlog = ValidatorRepository::enrichmentBacklog($chains);
        } catch (RepositoryReadFailure $e) {
            \BCC\Core\Log\Logger::error('[Enrichment] could not read what is still waiting: ' . $e->getMessage());
            return;
        }

        foreach (array_keys($chains) as $chainId) {
            $left = $backlog[$chainId] ?? ['waiting' => 0, 'longest_wait' => 0];
            $result['chains'][$chainId] = $left + ($result['chains'][$chainId] ?? ['processed' => 0, 'failed' => 0]);

            if ($left['longest_wait'] >= self::LONG_WAIT) {
                \BCC\Core\Log\Logger::warning(sprintf(
                    '[Enrichment] chain %d: %d validator(s) still waiting, the longest for %s',
                    $chainId,
                    $left['waiting'],
                    self::humanSeconds($left['longest_wait'])
                ));
            }
        }
    }

    // =====================================================================
    // DEAD VALIDATOR CLEANUP
    // =====================================================================

    /**
     * Mark validators as inactive if they haven't been confirmed by the
     * bulk indexer in 30+ days AND have exhausted retry attempts.
     *
     * Called after index_validators() completes. The indexer's bulkUpsert
     * resets enrichment_attempts for every validator it sees (still bonded).
     * So any row that STILL has max attempts after an index run was NOT in
     * the bonded set — it's gone.
     *
     * These rows won't be deleted (historical data), but they'll be marked
     * inactive so the UI shows correct status. The scheduler still tries them
     * once a week, in case one comes back.
     *
     * F-157: scoped to $chainIds, the chains that run actually indexed. A
     * skipped chain's rows are never touched (that run proved nothing about
     * them).
     *
     * @param list<int> $chainIds
     * @return int Number of validators marked inactive.
     */
    public static function markDeadValidators(array $chainIds): int
    {
        $result = ValidatorRepository::markDeadValidators(self::MAX_ATTEMPTS, $chainIds);

        if ($result > 0) {
            self::log(sprintf('Marked %d dead validators as inactive.', $result));
        }

        return $result;
    }

    // =====================================================================
    // ENRICHMENT EXECUTION (Section 4)
    // =====================================================================

    /**
     * Enrich a single validator row.
     *
     * Wraps existing CosmosFetcher::enrich_validator() — does NOT rewrite
     * the enrichment logic. Returns false if the chain/fetcher is unavailable
     * (skip, not failure).
     *
     * @param ValidatorRow $row
     */
    private static function enrichRow(object $row): bool
    {
        $chain = ChainRepository::getById((int) $row->chain_id);
        if (!$chain) {
            self::log("SKIP id={$row->id}: chain_id={$row->chain_id} not found");
            return false;
        }
        if (!FetcherFactory::has_driver($chain->chain_type)) {
            self::log("SKIP id={$row->id}: no driver for chain_type={$chain->chain_type}");
            return false;
        }

        $fetcher = FetcherFactory::make_for_chain($chain);

        if (!$fetcher->supports_feature('validator')) {
            self::log("SKIP id={$row->id}: {$chain->chain_type} doesn't support validator");
            return false;
        }

        // enrich_validator is on FetcherInterface with skip-if-fresh logic
        // built into each implementation. The supports_feature('validator')
        // gate at line 311 above already filtered out non-supporting drivers
        // (their enrich_validator returns []), so the previous
        // method_exists fallback to fetch_validator was dead code.
        if ($chain->chain_type === 'solana') {
            self::$heldSolanaRows ??= SolanaVoteRepository::blockedIds();
            if (isset(self::$heldSolanaRows[(int) $row->id])) {
                // Thrown, not skipped: it backs off instead of taking a place each run.
                throw new \RuntimeException('Held until its vote account is settled: ' . $row->operator_address);
            }
        }

        $data = self::readInTime(
            (int) $row->chain_id,
            $fetcher->supports_feature('validator_list_read'),
            static fn (): array => $fetcher->enrich_validator($row->operator_address, $row)
        );

        if (empty($data)) {
            throw new \RuntimeException('Fetcher returned empty data for ' . $row->operator_address);
        }

        // enrichByOperator returns false on DB error. Prior behaviour
        // ignored that, so a silent UPDATE failure was followed by
        // markEnrichmentSuccess — pushing the validator's next refresh
        // 24h out while its stored columns remained stale. Throw so
        // the scheduler's catch block routes through markFailure with
        // a retry_after and exponential backoff instead.
        if (!ValidatorRepository::enrichByOperator($data, HOUR_IN_SECONDS)) {
            throw new \RuntimeException(
                'ValidatorRepository::enrichByOperator returned false for ' . $row->operator_address
            );
        }

        // Auto-import the validator's logo (Cosmos Keybase identity).
        // Best-effort + throttled + self-swallowing — a logo miss is cosmetic
        // and must never fail or slow the signal enrichment above. Solana's
        // are fetched after the queue instead (fetchPublishedLogos()).
        if ($chain->chain_type !== 'solana') {
            ValidatorLogoService::maybeRefresh((int) $row->id);
        }

        return true;
    }

    /**
     * One row's read, within ROW_TIME_LIMIT. A slow one sets its chain aside
     * for the rest of the run, whether it worked or not: the breaker does not
     * see a server that answers only some requests, since each good answer
     * sets its count back to 0.
     *
     * Except a chain that answers every row from one list, once it has the
     * list: its other rows cost no wait.
     *
     * Only the read is limited and timed. A logo lookup cut short would be
     * noted as checked and not tried again for days.
     *
     * @param callable(): array<string, mixed> $read
     * @return array<string, mixed>
     */
    private static function readInTime(int $chainId, bool $fromList, callable $read): array
    {
        $data = [];
        $from = microtime(true);
        try {
            return $data = ApiRetry::within(self::ROW_TIME_LIMIT, $read);
        } finally {
            $took = microtime(true) - $from;
            if ($took >= self::SLOW_READ && !($fromList && $data !== [])) {
                self::$setAside[$chainId] = true;
                \BCC\Core\Log\Logger::warning(sprintf(
                    '[Enrichment] chain %d: one read took %d s, so its other validators wait for the next run',
                    $chainId,
                    (int) $took
                ));
            }
        }
    }

    // =====================================================================
    // SUCCESS / FAILURE HANDLERS (Section 6 — Retry)
    // =====================================================================

    /**
     * How long after a good read a row is read again, with deterministic jitter:
     *   - Linked validators: 4h ± 50% (2h–6h)
     *   - Unlinked validators: 24h ± 50% (12h–36h)
     *
     * Jitter is seeded from operator_address (same validator always gets
     * the same offset) to distribute load evenly without random drift.
     */
    public static function refreshSeconds(string $operatorAddress, bool $isLinked): int
    {
        $baseTtl    = $isLinked ? self::REFRESH_LINKED : self::REFRESH_DEFAULT;
        $jitter     = (float) (crc32($operatorAddress) & 0x7FFFFFFF) / 0x7FFFFFFF;
        $multiplier = 1.0 + ($jitter - 0.5) * 2 * self::JITTER_RATIO;

        return (int) ($baseTtl * $multiplier);
    }

    /**
     * Mark a validator as successfully enriched, and schedule its next read.
     *
     * @param ValidatorRow $row
     */
    private static function markSuccess(object $row, int $apiCalls): void
    {
        $ttlSeconds = self::refreshSeconds((string) $row->operator_address, ($row->wallet_link_id ?? null) !== null);

        $nextEnrichmentAt = gmdate('Y-m-d H:i:s', time() + $ttlSeconds);
        ValidatorRepository::markEnrichmentSuccess((int) $row->id, $nextEnrichmentAt);

        self::log(sprintf(
            'OK id=%d %s — %d API calls, next in %s',
            $row->id,
            $row->operator_address,
            $apiCalls,
            self::humanSeconds($ttlSeconds)
        ));
    }

    /**
     * Mark a validator as failed with exponential backoff.
     *
     * Backoff formula: min(24h, 15min × 4^(attempts-1))
     *   Attempt 1 → 15 min
     *   Attempt 2 → 1 hour
     *   Attempt 3 → 4 hours
     *   Attempt 4 → 16 hours
     *   Attempt 5+ → 24 hours (capped)
     *   Attempt MAX_ATTEMPTS and later → a week, so a row that gave up still
     *   comes back when its provider does
     *
     * @param ValidatorRow $row
     */
    private static function markFailure(object $row, string $error): void
    {
        $attempts     = min(self::MAX_ATTEMPTS, ((int) ($row->enrichment_attempts ?? 0)) + 1);
        $backoffSec   = $attempts >= self::MAX_ATTEMPTS
            ? self::BACKOFF_GAVE_UP
            : (int) min(self::BACKOFF_MAX, self::BACKOFF_BASE * pow(4, $attempts - 1));
        $retryAfter   = gmdate('Y-m-d H:i:s', time() + $backoffSec);

        ValidatorRepository::markEnrichmentFailure((int) $row->id, $attempts, $retryAfter);

        self::log(sprintf(
            'FAIL id=%d %s — attempt %d, retry in %s. Error: %s',
            $row->id,
            $row->operator_address,
            $attempts,
            self::humanSeconds($backoffSec),
            substr($error, 0, 200)
        ));
    }

    // =====================================================================
    // LOCK + API COUNTER (Section 5)
    // =====================================================================

    /**
     * Acquire MySQL advisory lock. Returns false if another run is in progress.
     * GET_LOCK is session-scoped — auto-releases on process crash or disconnect.
     * Timeout 0 = non-blocking (fail immediately if already held).
     */
    private static function acquireLock(): bool
    {
        return \BCC\Core\DB\AdvisoryLock::acquire(self::LOCK_KEY, 0);
    }

    private static function releaseLock(): void
    {
        \BCC\Core\DB\AdvisoryLock::release(self::LOCK_KEY);
    }

    /**
     * In-process fallback counters for hosts without persistent object cache.
     * wp_cache is volatile per-request without Redis/Memcached, so these
     * static counters ensure budget enforcement within a single cron run.
     */
    private static int $staticGlobalCount = 0;
    /** @var array<int, int> */
    private static array $staticChainCounts = [];

    /**
     * Atomically increment BOTH the global and per-chain API call counters.
     * Uses wp_cache for cross-request persistence (Redis) with an in-process
     * static fallback that always works regardless of cache backend.
     *
     * @param int $chainId Chain ID for per-chain budget tracking.
     */
    public static function trackApiCall(int $chainId = 0): void
    {
        // Always increment static counters (works without Redis).
        self::$staticGlobalCount++;

        // Try wp_cache for cross-request persistence.
        $result = wp_cache_incr(self::API_COUNTER_KEY, 1, self::CACHE_GROUP);
        if ($result === false) {
            wp_cache_set(self::API_COUNTER_KEY, 1, self::CACHE_GROUP, self::LOCK_TTL);
        }

        // Per-chain counter (if chain specified).
        if ($chainId > 0) {
            self::$staticChainCounts[$chainId] = (self::$staticChainCounts[$chainId] ?? 0) + 1;

            $chainKey = self::chainKey($chainId);
            $result   = wp_cache_incr($chainKey, 1, self::CACHE_GROUP);
            if ($result === false) {
                wp_cache_set($chainKey, 1, self::CACHE_GROUP, self::CHAIN_WINDOW);
            }
        }
    }

    /**
     * The window is part of the key, so a chain gets its places back even on
     * a cache whose incr drops the key's lifetime (LiteSpeed's does).
     */
    private static function chainKey(int $chainId): string
    {
        return self::API_COUNTER_KEY . ':' . $chainId . ':' . intdiv(time(), self::CHAIN_WINDOW);
    }

    /**
     * Read current global API call count.
     * Returns the higher of wp_cache (cross-request) and static (in-process).
     */
    public static function getApiCount(): int
    {
        $cached = (int) (wp_cache_get(self::API_COUNTER_KEY, self::CACHE_GROUP) ?: 0);
        return max($cached, self::$staticGlobalCount);
    }

    /**
     * Read the per-chain API call count of the current ten minutes.
     */
    public static function getChainApiCount(int $chainId): int
    {
        $cached = (int) (wp_cache_get(self::chainKey($chainId), self::CACHE_GROUP) ?: 0);
        return max($cached, self::$staticChainCounts[$chainId] ?? 0);
    }

    /**
     * Check if a chain has exceeded its per-chain budget.
     */
    public static function isChainBudgetExceeded(int $chainId): bool
    {
        return self::getChainApiCount($chainId) >= self::MAX_API_CALLS_PER_CHAIN;
    }

    // =====================================================================
    // LOGGING
    // =====================================================================

    private static function log(string $message): void
    {
        \BCC\Core\Log\Logger::info('[Enrichment] ' . $message);
    }

    private static function humanSeconds(int $seconds): string
    {
        if ($seconds < 3600) {
            return round($seconds / 60) . 'm';
        }
        return round($seconds / 3600, 1) . 'h';
    }
}
