<?php

namespace BCC\Trust\Onchain\Repositories;

use BCC\Core\DB\DB;
use BCC\Core\Log\Logger;


if (!defined('ABSPATH')) {
    exit;
}

/**
 * Per-chain indexer-progress repository (V2 Phase 1a).
 *
 * Owns `wp_bcc_chain_checkpoints`. Intentionally a shared primitive —
 * future chain-walking workers extend it with new state columns
 * rather than create parallel tables.
 *
 * Daily CU-budget accounting (per spike 1):
 *   - cu_used_today increments on every Alchemy call (120 CU flat)
 *   - cu_budget_reset_at rolls forward when the worker's tick crosses
 *     a UTC date boundary; cu_used_today is then zeroed
 *   - BCC_ETH_DAILY_RPC_BUDGET (default 50 000 CU/day) gates calls
 *
 * ── THE `cw_*` COLUMNS ARE STILL HERE, AND NOTHING READS THEM (S9a) ────
 * They carried overall per-chain CosmWasm discovery/backfill state: where
 * the historical walk of `/cosmwasm/wasm/v1/code` had reached, the highest
 * code id seen, whether the chain had a wasm module at all, and when each
 * periodic pass last ran. S8 deleted every reader; S9a removed them from
 * this class's SELECT list and deleted the twelve writers that had gone
 * callerless with the scanner.
 *
 * S9b then dropped them, in a separate deploy behind a verified backup,
 * because they held real values — `cw_discovery_state` was non-empty on
 * every checkpoint row on both staging and production. This class had
 * already stopped asking for them, which is what made that drop safe rather
 * than silent.
 *
 * The per-code-family and per-contract tables those columns pointed at
 * (`wp_bcc_cosmwasm_code_families`, `wp_bcc_cosmwasm_contracts`) went in the
 * same step, along with `idx_cw_discovery`, which spanned two of the columns
 * and therefore had to be dropped before either of them.
 * See `includes/database/drop-scanner-schema.php` and
 * `docs/scanner-schema-drop-runbook.md`.
 *
 * @phpstan-type CheckpointRow object{
 *     chain_id: string,
 *     last_processed_block: string,
 *     head_block: string,
 *     state: string,
 *     cu_used_today: string,
 *     cu_budget_reset_at: string,
 *     last_run_at: string|null,
 *     last_error: string|null,
 *     block_progression_history: string|null
 * }
 *
 * @phpstan-type ProgressionEntry array{block: int, head: int, at: string}
 */
final class ChainCheckpointRepository
{
    use GuardsReadFailures;

    public const STATE_HEALTHY      = 'healthy';
    public const STATE_DEGRADED     = 'degraded';
    public const STATE_BREAKER_OPEN = 'breaker_open';
    public const STATE_DISABLED     = 'disabled';

    // ── CosmWasm discovery per-chain state: RETIRED (S9b) ───────────────
    //
    // Five literals lived here — idle | backfilling | backfilled |
    // unsupported | paused — the exact values `cw_discovery_state` held.
    // S9a kept them deliberately, on the grounds that while the column
    // existed they described live data rather than dead vocabulary.
    //
    // S9b dropped the column, so there is no live data left to describe and
    // the only remaining readers were test doubles that declare their own
    // copies. The drop migration names the literals it needs directly.


    /**
     * Hard cap on stored progression entries. Bounded write amplification:
     * the column is rewritten on every `recordSuccess` call, so keeping
     * the array tiny matters. Five entries is enough to detect monotonic
     * lag drift (4 deltas) while staying under ~300 bytes encoded.
     */
    public const MAX_PROGRESSION_ENTRIES = 5;

    /**
     * ⚠ S9a REMOVED THE SEVEN `cw_*` COLUMNS FROM THIS SELECT LIST WHILE
     * THEY WERE STILL ON THE TABLE; S9b DROPPED THEM.
     *
     * That asymmetry is the whole point of splitting S9 into two deploys.
     * S8 deleted every reader of those fields — a comment-stripped token sweep
     * over `app/`, `includes/` and the bootstrap finds no `->cw_*` and no
     * `['cw_*']` anywhere — so selecting them was already pure cost.
     *
     * Dropping them from the SELECT first means that when S9b drops the
     * columns, this projection is ALREADY not asking for them. The reverse
     * order is the silent-failure mode: a `SELECT` naming a dropped column
     * fails, `guardReadOrThrow`/`guardRead` turn that into an unavailable
     * read, and because the chains projection caches an error sentinel the
     * operator-visible symptom is every chain reporting UNKNOWN.
     *
     * The columns held real values right up to the drop — `cw_discovery_state`
     * was non-empty on all eight checkpoint rows on both staging and
     * production — so S9b was a data-destroying step that needed its backup,
     * not a formality.
     */
    private const COLUMNS = 'chain_id, last_processed_block, head_block, state, cu_used_today,'
        . ' cu_budget_reset_at, last_run_at, last_error, block_progression_history';

    public static function table(): string
    {
        return DB::table('chain_checkpoints');
    }

    /**
     * One chain's checkpoint row.
     *
     * FAIL-SAFE on a read failure (logs, returns null). Every caller but
     * one is a WORKER deciding whether it may do work this tick —
     * {@see \BCC\Trust\Onchain\Workers\CosmwasmDiscoveryWorker},
     * {@see \BCC\Trust\Onchain\Services\HoldingsService},
     * {@see cuRemainingForToday()} — and "no checkpoint, so do nothing and
     * come back next tick" is the safe reading there. Throwing would turn
     * a logged degradation into a fatal inside cron.
     *
     * @return CheckpointRow|null
     */
    public static function get(int $chainId): ?object
    {
        if ($chainId <= 0) {
            return null;
        }

        global $wpdb;
        $table = self::table();
        $cols  = self::COLUMNS;

        /** @var CheckpointRow|null $row */
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT {$cols}
               FROM {$table}
              WHERE chain_id = %d
              LIMIT 1",
            $chainId
        ));
        self::guardRead(__FUNCTION__);

        return $row;
    }

    /**
     * Every chain's checkpoint row. FAIL-SAFE: an unavailable read is logged
     * and returns an empty list rather than throwing.
     *
     * ⚠ S9a COLLAPSED THE FAIL-CLOSED HALF. This delegated to
     * `readAll(bool $failClosed)`, whose `true` branch existed for
     * `getAllOrFail()` — the operator-facing read that threw instead of
     * returning nothing. S8 deleted that method with the scanner panel that
     * was its only caller, which left the parameter permanently `false` and
     * the `guardReadOrThrow()` branch unreachable.
     *
     * A fail-closed listing is a real capability and may be wanted again, but
     * it should come back with a caller rather than sit here as a dead branch
     * naming a method that no longer exists.
     *
     * @return list<CheckpointRow>
     */
    public static function getAll(): array
    {
        global $wpdb;
        $table = self::table();
        $cols  = self::COLUMNS;

        // No LIMIT here is bounded by the chains table (~10 rows in
        // practice; new chains are admin-curated). This is the one
        // intentional unbounded read in the repo.
        /** @var list<CheckpointRow>|null $rows */
        $rows = $wpdb->get_results("SELECT {$cols} FROM {$table} ORDER BY chain_id ASC");
        self::guardRead('getAll');

        return $rows ?: [];
    }

    /**
     * Initialise a checkpoint row in 'disabled' state. Idempotent —
     * does nothing if the row already exists. Called from the indexer
     * worker's first run on a chain.
     */
    public static function ensureExists(int $chainId): void
    {
        if ($chainId <= 0) {
            return;
        }

        global $wpdb;
        $table = self::table();
        $today = current_time('Y-m-d', true);

        $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$table}
                (chain_id, last_processed_block, head_block, state, cu_used_today, cu_budget_reset_at)
             VALUES (%d, 0, 0, %s, 0, %s)",
            $chainId,
            self::STATE_DISABLED,
            $today
        ));
    }

    /**
     * Advance the checkpoint after a successful tick.
     *
     * Also appends a {block, head, at} entry to `block_progression_history`,
     * capped at MAX_PROGRESSION_ENTRIES. The history powers progression
     * detection in the dashboard: stagnant-but-healthy (worker alive but
     * checkpoint not advancing), monotonic lag drift (chain throughput
     * exceeds BLOCKS_PER_TICK), and backward progression (checkpoint
     * regression — a correctness anomaly).
     *
     * Read-modify-write of the JSON column happens inside the same UPDATE
     * statement (one round trip). Bounded by MAX_PROGRESSION_ENTRIES = 5
     * → ~50-byte entry × 5 ≈ ~300 bytes max payload.
     *
     * ── WHEN THE HISTORY READ FAILS ─────────────────────────────────────
     * This is a READ INSIDE A WRITE PATH, so a failed read is not just a
     * missing answer — it would silently CORRUPT the write. `get_var()`
     * answers a SQL error with null, `decodeProgressionHistory(null)`
     * answers null with `[]`, and the UPDATE would then overwrite a real
     * five-entry history with a fresh one-entry array that looks perfectly
     * legitimate. The progression evidence the dashboard uses to spot
     * stagnation, lag drift and checkpoint regression would be gone, with
     * no error anywhere.
     *
     * So the tick's REAL progress (block, head, state, last_run_at) is
     * still written — losing that would re-walk blocks for no reason —
     * and the history column is left untouched instead of rewritten from
     * a read we know did not run. The failure is logged by the guard.
     */
    public static function recordSuccess(int $chainId, int $lastProcessedBlock, int $headBlock): void
    {
        if ($chainId <= 0) {
            return;
        }

        global $wpdb;
        $table = self::table();
        $now   = current_time('mysql', true);

        // Read current history (one tiny SELECT — bounded by primary key).
        $currentJson    = $wpdb->get_var($wpdb->prepare(
            "SELECT block_progression_history FROM {$table} WHERE chain_id = %d LIMIT 1",
            $chainId
        ));
        $historyUnknown = self::readFailed(__FUNCTION__);

        $data = [
            'last_processed_block' => $lastProcessedBlock,
            'head_block'           => $headBlock,
            'state'                => self::STATE_HEALTHY,
            'last_run_at'          => $now,
            'last_error'           => null,
        ];
        $formats = ['%d', '%d', '%s', '%s', '%s'];

        if (!$historyUnknown) {
            $history    = self::decodeProgressionHistory(is_string($currentJson) ? $currentJson : null);
            $newHistory = self::appendProgressionEntry($history, $lastProcessedBlock, $headBlock);

            $data['block_progression_history'] = (string) wp_json_encode($newHistory);
            $formats[]                         = '%s';
        }

        $wpdb->update(
            $table,
            $data,
            ['chain_id' => $chainId],
            $formats,
            ['%d']
        );
    }

    /**
     * Decode the `block_progression_history` column into a typed list.
     * Returns `[]` on null, malformed JSON, or any shape violation —
     * fail-quiet because the column is bounded-best-effort, not contract.
     *
     * @return list<ProgressionEntry>
     */
    public static function decodeProgressionHistory(?string $json): array
    {
        if ($json === null || $json === '') {
            return [];
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }

        $result = [];
        foreach ($decoded as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $block = isset($entry['block']) && is_numeric($entry['block']) ? (int) $entry['block'] : null;
            $head  = isset($entry['head']) && is_numeric($entry['head']) ? (int) $entry['head'] : null;
            $at    = isset($entry['at']) && is_string($entry['at']) ? $entry['at'] : null;
            if ($block === null || $head === null || $at === null) {
                continue;
            }
            $result[] = ['block' => $block, 'head' => $head, 'at' => $at];
        }
        return $result;
    }

    /**
     * Append a new entry and trim to MAX_PROGRESSION_ENTRIES (oldest first).
     *
     * @param  list<ProgressionEntry> $history
     * @return list<ProgressionEntry>
     */
    private static function appendProgressionEntry(array $history, int $block, int $head): array
    {
        $history[] = [
            'block' => $block,
            'head'  => $head,
            'at'    => gmdate('c'),
        ];

        $overflow = count($history) - self::MAX_PROGRESSION_ENTRIES;
        if ($overflow > 0) {
            $history = array_slice($history, $overflow);
        }
        return array_values($history);
    }

    /**
     * Mark a chain as degraded after a failed tick. Caller decides the
     * state ('degraded' for transient errors, 'breaker_open' when the
     * CircuitBreaker trips).
     */
    public static function recordFailure(int $chainId, string $state, string $lastError): void
    {
        if ($chainId <= 0) {
            return;
        }

        $allowed = [self::STATE_DEGRADED, self::STATE_BREAKER_OPEN, self::STATE_DISABLED];
        if (!in_array($state, $allowed, true)) {
            $state = self::STATE_DEGRADED;
        }

        global $wpdb;
        $table = self::table();
        $now   = current_time('mysql', true);

        $wpdb->update(
            $table,
            [
                'state'       => $state,
                'last_run_at' => $now,
                'last_error'  => mb_substr($lastError, 0, 255),
            ],
            ['chain_id' => $chainId],
            ['%s', '%s', '%s'],
            ['%d']
        );
    }

    public static function setState(int $chainId, string $state): bool
    {
        if ($chainId <= 0) {
            return false;
        }

        $allowed = [
            self::STATE_HEALTHY,
            self::STATE_DEGRADED,
            self::STATE_BREAKER_OPEN,
            self::STATE_DISABLED,
        ];
        if (!in_array($state, $allowed, true)) {
            return false;
        }

        global $wpdb;
        $table = self::table();

        $updated = $wpdb->update(
            $table,
            ['state' => $state],
            ['chain_id' => $chainId],
            ['%s'],
            ['%d']
        );

        return is_int($updated) && $updated >= 0;
    }

    /**
     * Add to today's CU usage. Auto-resets the counter when the date
     * has rolled over since cu_budget_reset_at.
     *
     * Returns the post-increment cu_used_today value (used by the
     * worker to decide whether to circuit-break before the next call).
     *
     * ── WHEN THE LOCKED READ FAILS ──────────────────────────────────────
     * The other READ INSIDE A WRITE PATH. A failed `SELECT … FOR UPDATE`
     * returns null, which the null branch below reads as "this chain has
     * no checkpoint row" — and then returns 0 having written nothing and
     * said nothing. So the guard THROWS here; the throw is caught by this
     * method's own `catch`, which rolls the transaction back and logs the
     * lost CU. The worker still gets its 0 and keeps running (an escaping
     * exception inside cron would be worse than an under-count), but the
     * two cases are no longer the same silence.
     */
    public static function addCuUsage(int $chainId, int $cu): int
    {
        if ($chainId <= 0 || $cu <= 0) {
            return 0;
        }

        global $wpdb;
        $table = self::table();
        $today = current_time('Y-m-d', true);

        // Single statement: reset to %d if the date has changed, else
        // increment. We can't use a CASE without a SELECT so we do this
        // in two steps inside one transaction.
        // Asked, and answered, BEFORE the try: its catch rolls back, which
        // must never reach a transaction this method did not start.
        $startToken = \BCC\Trust\Core\Security\TransactionGuard::mayStart(__METHOD__);
        if ($startToken === null) {
            // The connection could not say whether a transaction is open: not
            // started, nothing rolled back, the same 0 as a failed start.
            Logger::error('[ChainCheckpointRepository] addCuUsage not started — CU usage not recorded', [
                'chain_id' => $chainId,
                'cu'       => $cu,
                'db_error' => 'START TRANSACTION not sent: transaction state unknown',
            ]);
            return 0;
        }
        try {
            // Fail closed if the transaction never opened (DB failover): a
            // no-op START leaves the FOR UPDATE below as a plain read, losing
            // the row lock that serialises concurrent CU increments.
            if (!\BCC\Trust\Core\Security\TransactionGuard::start($startToken)) {
                throw new \RuntimeException('START TRANSACTION failed');
            }
            $sql = (string) $wpdb->prepare(
                "SELECT cu_used_today, cu_budget_reset_at
                   FROM {$table}
                  WHERE chain_id = %d
                  LIMIT 1
                    FOR UPDATE",
                $chainId
            );

            // Caught below by `catch (\Throwable)`: rolls back and logs, so
            // a read that did not run can never be mistaken for the "no such
            // chain" case on the next line.
            //
            // runReadRow rather than get_row + a last_error check: the guard
            // could not see a pre-flush bail, and here that would have
            // skipped the CU increment for the day while the FOR UPDATE row
            // lock this statement exists to take had never been held.
            /** @var object{cu_used_today: int|string, cu_budget_reset_at: string}|null $row */
            $row = self::runReadRow($sql, __FUNCTION__, true);

            if ($row === null) {
                $wpdb->query('ROLLBACK');
                return 0;
            }

            $resetDate = (string) $row->cu_budget_reset_at;
            $current   = (int) $row->cu_used_today;

            if ($resetDate !== $today) {
                $newTotal = $cu;
                $wpdb->update(
                    $table,
                    [
                        'cu_used_today'      => $newTotal,
                        'cu_budget_reset_at' => $today,
                    ],
                    ['chain_id' => $chainId],
                    ['%d', '%s'],
                    ['%d']
                );
            } else {
                $newTotal = $current + $cu;
                $wpdb->update(
                    $table,
                    ['cu_used_today' => $newTotal],
                    ['chain_id' => $chainId],
                    ['%d'],
                    ['%d']
                );
            }

            $wpdb->query('COMMIT');
            return $newTotal;
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            // Log the rollback — returning 0 silently corrupts the daily CU
            // budget breaker. Callers charge CU unconditionally (the provider
            // call already happened), so a lost write under-counts
            // cu_used_today and can overrun real provider spend with no signal.
            Logger::error('[ChainCheckpointRepository] addCuUsage rollback — CU usage not recorded', [
                'chain_id' => $chainId,
                'cu'       => $cu,
                'db_error' => $e->getMessage(),
            ]);
            return 0;
        }
    }

    /**
     * Read-only CU-budget consult — does not mutate the row. Used by
     * the worker to decide whether to skip a tick before doing real work.
     */
    public static function cuRemainingForToday(int $chainId, int $dailyBudget): int
    {
        if ($chainId <= 0 || $dailyBudget <= 0) {
            return 0;
        }

        $row = self::get($chainId);
        if ($row === null) {
            return $dailyBudget;
        }

        $today = current_time('Y-m-d', true);
        if ((string) $row->cu_budget_reset_at !== $today) {
            return $dailyBudget;
        }

        $remaining = $dailyBudget - (int) $row->cu_used_today;
        return $remaining > 0 ? $remaining : 0;
    }

    // ── CosmWasm discovery (per-chain worker state + progress) ──────────












}
