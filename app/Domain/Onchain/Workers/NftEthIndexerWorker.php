<?php

namespace BCC\Trust\Onchain\Workers;

use BCC\Trust\Onchain\Factories\FetcherFactory;
use BCC\Trust\Onchain\Fetchers\EvmFetcher;
use BCC\Trust\Onchain\Repositories\ChainCheckpointRepository;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use BCC\Trust\Onchain\Services\NftHoldingsIndexer;
use BCC\Trust\Onchain\Support\AlchemyCredential;
use BCC\Trust\Onchain\Support\ApiRetry;
use BCC\Trust\Onchain\Support\OnchainCircuitBreaker;
use BCC\Trust\Onchain\Support\ProviderOutcomeReceipt;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * NFT ETH Indexer Worker (V2 Phase 1a).
 *
 * Cron-driven polling worker that walks confirmed Transfer events from
 * Alchemy and hands them to NftHoldingsIndexer. One tick per chain per
 * minute via wp-cron (`bcc_nft_eth_indexer_tick`).
 *
 * Confirmation gating (per locked decision 2026-05-06):
 *   safe_head = head_block - CONFIRMATIONS  (CONFIRMATIONS = 12 for ETH)
 *
 * Reorgs deeper than 12 blocks are vanishingly rare on mainnet ETH;
 * accepting that ~2-minute write lag in exchange for never-wrong
 * ownership state is the locked tradeoff.
 *
 * Per-tick budget gates:
 *   1. CircuitBreaker — if OPEN, skip (degraded state)
 *   2. ChainCheckpointRepository::cuRemainingForToday — if 0, skip
 *      (CU budget exhausted; resets at next UTC midnight)
 *   3. Block-range cap — process at most BLOCKS_PER_TICK blocks per
 *      run; large catch-ups split across multiple ticks
 *
 * On any failure: degrade chain state, persist last_error, do NOT
 * advance checkpoint. Next tick re-attempts the same range.
 *
 * @phpstan-import-type ChainRow from ChainRepository
 * @phpstan-import-type CheckpointRow from ChainCheckpointRepository
 */
final class NftEthIndexerWorker
{
    public const CRON_HOOK                       = 'bcc_nft_eth_indexer_tick';
    public const CRON_INTERVAL                   = 'bcc_one_minute';
    public const CONFIRMATIONS                   = 12;
    public const BLOCKS_PER_TICK                 = 2000;
    public const CU_PER_CALL                     = 120;
    public const MAX_PAGES_PER_TICK              = 5; // safety bound on pagination loop
    public const DEFAULT_DAILY_BUDGET            = 50000;
    public const CRON_OVERDUE_THRESHOLD_SECONDS  = 300;
    /**
     * Per-tick wall-clock cap. Hostinger Business shared caps PHP
     * `max_execution_time` at 30s; budgeting our own 20s ceiling
     * leaves headroom for the response trip back to Vercel Cron and
     * any per-chain teardown. Catch-ups split across multiple ticks
     * are already the design (BLOCKS_PER_TICK + pagination cap), so
     * cutting a long tick short never loses progress — the next
     * tick resumes from the persisted checkpoint.
     */
    public const MAX_RUNTIME_SECONDS             = 20;
    private const ADVISORY_LOCK_PREFIX = 'bcc_nft_indexer_chain_';

    /**
     * Self-heal the every-minute cron registration.
     *
     * Originally the schedule call lived only in the plugin's activation
     * hook. That left a silent drift window: any plugin update that
     * ADDED a cron hook (Phase 1a did exactly this) without triggering
     * a reactivation left the hook permanently absent from
     * `wp_options.cron` — the worker never fired and the empty
     * `wp_bcc_chain_checkpoints` table was the only outward sign.
     *
     * Hooked from `plugins_loaded` so any drift self-heals on the next
     * request. `wp_next_scheduled()` reads the autoloaded `cron` option
     * in memory; the per-request cost is one array lookup.
     *
     * This method NEVER unschedules — clearing the hook is owned by
     * the plugin's deactivation cleanup.
     */
    public static function register(): void
    {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 30, self::CRON_INTERVAL, self::CRON_HOOK);
        }
    }

    /**
     * Run a tick for every active EVM chain.
     *
     * Wall-clock budget: MAX_RUNTIME_SECONDS. Once the budget is
     * spent we stop scheduling further chains — the next tick (1 min
     * later for both WP-Cron and Vercel-Cron) will resume from where
     * we left off. Per-chain progress is durable via the checkpoint,
     * so skipping the rest of the loop never loses work.
     */
    public static function runAllChains(): void
    {
        $chains = ChainRepository::getActive();
        if ($chains === []) {
            return;
        }

        $deadline = microtime(true) + (float) self::MAX_RUNTIME_SECONDS;

        foreach ($chains as $chain) {
            if (microtime(true) >= $deadline) {
                \BCC\Core\Log\Logger::info('[NftEthIndexerWorker] tick budget exhausted — deferring remaining chains', [
                    'max_runtime_seconds' => self::MAX_RUNTIME_SECONDS,
                ]);
                break;
            }
            $chainType = (string) $chain->chain_type;
            if ($chainType !== 'evm') {
                continue;
            }
            $chainId = (int) $chain->id;
            if ($chainId <= 0) {
                continue;
            }

            try {
                self::runForChain($chainId);
            } catch (\Throwable $e) {
                \BCC\Core\Log\Logger::error('[NftEthIndexerWorker] tick failed', [
                    'chain_id' => $chainId,
                    'error'    => $e->getMessage(),
                ]);
                ChainCheckpointRepository::recordFailure(
                    $chainId,
                    ChainCheckpointRepository::STATE_DEGRADED,
                    $e->getMessage()
                );
            }
        }
    }

    /**
     * Run a tick for one chain. Public so admin "Run now" buttons can
     * invoke it directly from `IndexerStatusPage`.
     *
     * Wrapped in a per-chain advisory lock (Phase 1c carry-over from
     * 1a's review): with wp-cron + Helius webhook + admin "Run now"
     * all able to invoke this method, two concurrent ticks for the
     * same chain could double-spend CU and produce overlapping
     * checkpoint advances. The lock is non-blocking — if another
     * worker holds it we silently skip this tick.
     */
    public static function runForChain(int $chainId): void
    {
        if ($chainId <= 0) {
            return;
        }

        $lockKey = self::ADVISORY_LOCK_PREFIX . $chainId;
        if (!\BCC\Core\DB\AdvisoryLock::acquire($lockKey, 0)) {
            \BCC\Core\Log\Logger::info('[NftEthIndexerWorker] tick skipped — concurrent run holds the lock', [
                'chain_id' => $chainId,
            ]);
            return;
        }
        try {
            self::runForChainInsideLock($chainId);
        } finally {
            \BCC\Core\DB\AdvisoryLock::release($lockKey);
        }
    }

    /**
     * Locked body of {@see runForChain()}. Extracted so the lock
     * acquire/release stays tight around the single call site that
     * touches the chain's checkpoint and CU budget.
     */
    private static function runForChainInsideLock(int $chainId): void
    {
        // Step 1: ensure checkpoint row exists (idempotent).
        ChainCheckpointRepository::ensureExists($chainId);

        $checkpoint = ChainCheckpointRepository::get($chainId);
        if ($checkpoint === null) {
            return;
        }
        if ((string) $checkpoint->state === ChainCheckpointRepository::STATE_DISABLED) {
            return; // Operator-paused.
        }

        // Step 2: circuit-breaker gate.
        // ⚠ NON-MUTATING. Several gates below (CU budget, missing chain row,
        // missing driver, a non-EVM fetcher, a placeholder rpc_url) return
        // without contacting anything, so this check must not consume the
        // half-open recovery probe. ApiRetry claims it immediately before the
        // request it is about to make — see issue #264.
        if (OnchainCircuitBreaker::isResting($chainId)) {
            ChainCheckpointRepository::recordFailure(
                $chainId,
                ChainCheckpointRepository::STATE_BREAKER_OPEN,
                'Circuit breaker open'
            );
            return;
        }

        // Step 3: CU-budget gate.
        $dailyBudget = defined('BCC_ETH_DAILY_RPC_BUDGET')
            ? (int) constant('BCC_ETH_DAILY_RPC_BUDGET')
            : self::DEFAULT_DAILY_BUDGET;
        $cuRemaining = ChainCheckpointRepository::cuRemainingForToday($chainId, $dailyBudget);
        if ($cuRemaining < self::CU_PER_CALL) {
            ChainCheckpointRepository::recordFailure(
                $chainId,
                ChainCheckpointRepository::STATE_DEGRADED,
                'Daily CU budget exhausted'
            );
            return;
        }

        // Step 4: resolve fetcher + chain.
        $chain = ChainRepository::getById($chainId);
        if ($chain === null) {
            return;
        }
        if (!FetcherFactory::has_driver((string) $chain->chain_type)) {
            return;
        }
        $fetcher = FetcherFactory::make_for_chain($chain);
        if (!($fetcher instanceof EvmFetcher)) {
            return; // Phase 1a only runs against EvmFetcher.
        }

        // Step 5: discover head + safe_head.
        $headResult = self::fetchHeadBlock($fetcher);
        $headBlock  = $headResult['block'];
        if ($headBlock <= 0) {
            // ⚠ ONE CHARGE FOR ONE LOGICAL REQUEST. When the head poll reached
            // the wire and failed, ApiRetry already charged the breaker once
            // for it; charging again here is the same failure counted twice,
            // and 4 + 1 used to be the whole threshold. When the poll never
            // reached the wire (no rpc_url) or came back 200 with an
            // unusable body, nothing was charged and this verdict is the
            // operation's only charge — which is the point, not an exception.
            if ($headResult['outcome']->domainMayCharge()) {
                OnchainCircuitBreaker::recordFailure($chainId);
            }
            ChainCheckpointRepository::recordFailure(
                $chainId,
                ChainCheckpointRepository::STATE_DEGRADED,
                $headResult['error'] ?? 'eth_blockNumber returned 0'
            );
            return;
        }
        // First-run priming: when last_processed_block = 0 we don't want to
        // back-walk the entire chain. Anchor at safe_head so the indexer
        // picks up forward events from "now."
        $lastProcessed = (int) $checkpoint->last_processed_block;
        if ($lastProcessed === 0) {
            $lastProcessed = max(0, $headBlock - self::CONFIRMATIONS);
        }

        $safeHead = $headBlock - self::CONFIRMATIONS;
        if ($safeHead <= $lastProcessed) {
            ChainCheckpointRepository::recordSuccess($chainId, $lastProcessed, $headBlock);
            return; // Nothing to do — already caught up to safe head.
        }

        // Step 5.5: zero-wallet short-circuit. A chain with no linked
        // wallets can never ingest a transfer — every row the firehose
        // returns is filtered out at ingest (WalletRepository lookup in
        // NftHoldingsIndexer). Before this gate, zero-wallet chains
        // burned the full page budget per tick on guaranteed skips and,
        // on transfer-dense chains, hit the dense-block stall path every
        // minute (sustained `dense_block_stall` alert + wasted CU).
        //
        // We follow the head instead of freezing the checkpoint: when a
        // first wallet links later, the V1 snapshot fetch covers history
        // and the V2 walker only needs "from now" — a months-stale
        // checkpoint would trigger a pointless deep catch-up walk.
        //
        // Only the cheap eth_blockNumber head poll (Step 5, un-budgeted)
        // is spent; ALL getAssetTransfers paging is skipped. This gate
        // MUST precede the transfer paging: chains on public RPCs that
        // don't support the Alchemy method (e.g. Avalanche/BSC) would
        // otherwise fail loudly every tick now that fetch errors are
        // explicit (fetch_transfers_since returning null).
        //
        // A wallet read that did not run throws: the tick ends here and the
        // checkpoint stays where it is.
        if (!WalletRepository::hasAnyLinksForChain($chainId)) {
            ChainCheckpointRepository::recordSuccess($chainId, $safeHead, $headBlock);
            OnchainCircuitBreaker::recordSuccess($chainId);
            \BCC\Core\Log\Logger::info('[NftEthIndexerWorker] no linked wallets — following head', [
                'chain_id'         => $chainId,
                'head_block'       => $headBlock,
                'checkpoint_block' => $safeHead,
            ]);
            return;
        }

        // Step 6: clamp the per-tick range so a long catch-up splits
        // across multiple ticks instead of blowing CU budget in one shot.
        $rangeFrom = $lastProcessed + 1;
        $rangeTo   = min($safeHead, $rangeFrom + self::BLOCKS_PER_TICK - 1);

        // Step 7: paginate through the range, ingesting batches.
        $pageKey   = null;
        $cuUsed    = 0;
        $totalIns  = 0;
        $totalDel  = 0;
        $totalSkip = 0;

        // Highest block number observed across every transfer ingested this
        // tick. Alchemy getAssetTransfers returns rows in ascending
        // (blockNum, logIndex) order, so after reading N pages every block
        // STRICTLY LESS THAN $maxBlockSeen is fully covered — the only block
        // that could still hold un-read transfers in the pages we didn't
        // fetch is $maxBlockSeen itself (the page may have cut mid-block at
        // the boundary). This is the safe-advance watermark used in Step 8
        // when the range only partially drains. 0 = no transfers seen.
        $maxBlockSeen = 0;

        // Track remaining budget locally — addCuUsage below persists the
        // authoritative server-side value, but we don't need to re-read
        // it per page just to gate the loop. The pre-loop value (Step 3)
        // is the starting point.
        $remainingLocal = $cuRemaining;

        // Set when a page fetch fails (transport error, JSON-RPC error,
        // malformed body — fetch_transfers_since returns null). A failed
        // page means we CANNOT prove the range was read, so the normal
        // Step-8 advance is skipped in favor of the error path below.
        $fetchFailed = false;

        // The receipt of the page that FAILED, and only that page. It is
        // assigned from a receipt constructed inside the loop body, so it can
        // never carry a previous page's outcome: each iteration gets its own
        // object and the loop breaks the moment one fails.
        $failedPageOutcome = null;

        // Boundary-block carry buffer. Holds the transfers of the highest
        // block seen so far that we CANNOT yet prove is complete — the
        // next page may carry more of the same block (Alchemy paginates
        // within a block). It is never ingested until either a strictly
        // higher block appears (proving this one is done) or the range
        // fully drains on the final page. On a partial drain or a fetch
        // failure it is DISCARDED, and the next tick re-reads its block
        // whole from $maxBlockSeen.
        //
        // Why: NftHoldingsRepository::applyDeltas guards the 1155 delta
        // upsert with `VALUES(last_seen_block) > last_seen_block`, so a
        // second delta for the same (wallet, contract, token) key at the
        // SAME block is dropped. Ingesting a block in two halves (a page
        // split mid-block) therefore silently under-counts 1155 balances.
        // Handing ingest() only whole blocks makes that guard correct by
        // construction and keeps the Step-8 boundary re-read loss-free.
        $carry = [];

        for ($pageNum = 0; $pageNum < self::MAX_PAGES_PER_TICK; $pageNum++) {
            if ($remainingLocal < self::CU_PER_CALL) {
                break;
            }

            // ⚠ CONSTRUCTED INSIDE THE LOOP, DELIBERATELY. One page is one
            // logical provider request; a receipt hoisted above the loop
            // would let page 1's transport failure suppress the verdict on
            // page 2, which is exactly the leak this design exists to avoid.
            $pageOutcome = new ProviderOutcomeReceipt();
            $page = $fetcher->fetch_transfers_since($rangeFrom, $rangeTo, $pageKey, $pageOutcome);
            // Charge CU unconditionally — a failed call may still have
            // hit the provider (same posture as before this error path
            // existed; under-counting risks budget overrun).
            ChainCheckpointRepository::addCuUsage($chainId, self::CU_PER_CALL);
            $cuUsed         += self::CU_PER_CALL;
            $remainingLocal -= self::CU_PER_CALL;

            if ($page === null) {
                $fetchFailed = true;
                $failedPageOutcome = $pageOutcome;
                break; // $carry intentionally discarded — see Step 7.5.
            }

            $pageKey = $page['page_key'];

            // Prepend the carried boundary block. Its block number is <=
            // every block in this page (ascending (blockNum, logIndex)
            // order across pages), so the merged list stays ordered.
            $combined = $carry === []
                ? $page['transfers']
                : array_merge($carry, $page['transfers']);
            $carry = [];

            if ($combined === []) {
                if ($pageKey === null) {
                    break; // Range fully drained (empty tail).
                }
                continue;
            }

            $maxBlockInBatch = 0;
            foreach ($combined as $transfer) {
                $blockNumber = (int) ($transfer['block_number'] ?? 0);
                if ($blockNumber > $maxBlockInBatch) {
                    $maxBlockInBatch = $blockNumber;
                }
            }
            if ($maxBlockInBatch > $maxBlockSeen) {
                $maxBlockSeen = $maxBlockInBatch;
            }

            if ($pageKey === null) {
                // Final page: the max block is complete too — ingest all.
                $toIngest = $combined;
            } else {
                // More pages may follow: the max block may continue into
                // the next page. Carry it; ingest only proven-complete
                // blocks (everything strictly below the batch max).
                $toIngest = [];
                foreach ($combined as $transfer) {
                    if ((int) ($transfer['block_number'] ?? 0) === $maxBlockInBatch) {
                        $carry[] = $transfer;
                    } else {
                        $toIngest[] = $transfer;
                    }
                }
            }

            if ($toIngest !== []) {
                $batchResult = NftHoldingsIndexer::ingest($chainId, $toIngest);
                $totalIns  += $batchResult['inserts'];
                $totalDel  += $batchResult['deletes'];
                $totalSkip += $batchResult['skipped'];
            }

            if ($pageKey === null) {
                break; // Range fully drained.
            }
        }

        // Step 7.5: fetch-error path. Historically a failed page was
        // indistinguishable from an empty range (the fetcher returned the
        // empty-success shape on wp_error / malformed JSON / JSON-RPC
        // error), so the worker advanced the checkpoint over blocks it
        // NEVER READ — permanent data loss on any transient provider
        // failure. Now the failure is explicit: abort the tick without
        // the normal Step-8 advance. Transfers already ingested from
        // earlier successful pages this tick are safe (ingest is
        // idempotent), and per the safe-partial-advance invariant
        // (Step 8 below) we may still advance to maxBlockSeen - 1 —
        // every block strictly below the watermark was proven read by
        // the SUCCESSFUL pages. Otherwise the checkpoint holds and the
        // next tick re-reads the same range.
        if ($fetchFailed) {
            $errorAdvanceTarget = null;
            if ($maxBlockSeen > 0 && ($maxBlockSeen - 1) >= $rangeFrom) {
                $errorAdvanceTarget = $maxBlockSeen - 1;
                ChainCheckpointRepository::recordSuccess($chainId, $errorAdvanceTarget, $headBlock);
            }
            // recordFailure after the (optional) advance so the row ends
            // degraded with last_error set, but keeps the advanced block.
            //
            // ⚠ ONLY IF THE FAILING PAGE DID NOT ALREADY CHARGE. A page that
            // died on the wire was charged once by ApiRetry; adding this
            // verdict made one failed page cost 5, the entire threshold. A
            // page rejected before the wire (bad rpc_url, invalid range) or
            // returned as a malformed 200 charged nothing, and then this
            // verdict is the tick's only charge.
            if ($failedPageOutcome === null || $failedPageOutcome->domainMayCharge()) {
                OnchainCircuitBreaker::recordFailure($chainId);
            }
            ChainCheckpointRepository::recordFailure(
                $chainId,
                ChainCheckpointRepository::STATE_DEGRADED,
                'alchemy_getAssetTransfers page fetch failed (see EVM Fetcher log for cause)'
            );
            \BCC\Core\Log\Logger::warning('[NftEthIndexerWorker] transfer page fetch failed — tick aborted without full advance', [
                'chain_id'            => $chainId,
                'range'               => "[{$rangeFrom}, {$rangeTo}]",
                'max_block_seen'      => $maxBlockSeen,
                'pages_read'          => intdiv($cuUsed, self::CU_PER_CALL),
                'cu_used'             => $cuUsed,
                'checkpoint_advanced' => $errorAdvanceTarget !== null,
                'checkpoint_block'    => $errorAdvanceTarget,
            ]);
            return;
        }

        // Step 8: advance checkpoint — INVARIANT: the checkpoint only
        // advances over FULLY-READ blocks.
        //
        // Full drain ($pageKey === null): the whole [rangeFrom, rangeTo]
        // range is read; advance to $rangeTo exactly. Happy path, common
        // case, unchanged.
        //
        // Partial drain ($pageKey !== null): the loop broke early on
        // MAX_PAGES_PER_TICK or the CU budget, so unread pages of
        // [rangeFrom, rangeTo] still hold Transfer events. Advancing to
        // $rangeTo would compute $rangeFrom = $rangeTo + 1 next tick and
        // PERMANENTLY SKIP those unread pages — the original data-loss bug.
        // But leaving the checkpoint at $lastProcessed unconditionally is a
        // LIVELOCK: a range whose transfer count exceeds the page budget
        // (MAX_PAGES_PER_TICK × ALCHEMY_MAX_COUNT) never drains, so the
        // checkpoint never moves and Step 6 recomputes the identical range
        // forever, re-reading the same pages and burning CU with zero
        // forward progress.
        //
        // SAFE PARTIAL ADVANCE resolves both: Alchemy returns transfers in
        // ascending (blockNum, logIndex) order, so after reading N pages
        // every block STRICTLY LESS THAN $maxBlockSeen is fully covered —
        // only $maxBlockSeen itself might have more transfers in the unread
        // tail (the page can cut mid-block at the boundary). So the highest
        // block we can SAFELY claim as processed is $maxBlockSeen - 1. We
        // advance the checkpoint there; the next tick resumes at
        // $maxBlockSeen, re-reading only the boundary block onward. That
        // re-read is loss-free because the boundary block ($maxBlockSeen)
        // was NEVER ingested this tick — it sat in $carry and was discarded
        // when the loop broke, so the next tick reads it whole from scratch.
        // (For the 721 path this also composes with idempotent upsertMany —
        // GREATEST(last_seen_block, VALUES(...)) keyed on (wallet_link_id,
        // contract_address, token_id), OUT-leg delete a no-op on a missing
        // row — but the carry buffer is what makes the 1155 delta path
        // safe: applyDeltas' `> last_seen_block` guard would otherwise drop
        // the re-read block's deltas as "already applied.")
        // This guarantees monotonic progress whenever the read pages span
        // >= 2 distinct blocks (the overwhelmingly common case).
        //
        // PATHOLOGICAL edge: $safeBlock < $rangeFrom means even the FIRST
        // block of the range couldn't be fully covered in the page budget
        // ($maxBlockSeen == $rangeFrom, i.e. all 5000+ transfers landed in a
        // single block). We can't safely advance — advancing to
        // $maxBlockSeen would skip the unread tail of that same block. So we
        // hold the checkpoint AND emit a DegradationMetric so an operator
        // sees the dense-block stall instead of a silent CU-burning spin.
        // NOTE: this fetch is NOT contract-scoped — getAssetTransfers reads
        // the chain-wide ERC-721/1155 firehose — so a single block with
        // >5000 transfers is entirely realistic on high-throughput chains
        // (observed sustained on Optimism, 2026-07). The zero-wallet
        // short-circuit at Step 5.5 keeps walletless chains out of this
        // path; a wallet-bearing chain hitting it is a real operator
        // signal (page budget too small for that chain's density).
        $rangeFullyDrained = ($pageKey === null);
        $checkpointTarget  = null;
        if ($rangeFullyDrained) {
            $checkpointTarget = $rangeTo;
        } elseif ($maxBlockSeen > 0) {
            $safeBlock = $maxBlockSeen - 1;
            if ($safeBlock >= $rangeFrom) {
                $checkpointTarget = $safeBlock;
            } else {
                // Dense single-block stall — cannot advance without loss.
                \BCC\Core\Observability\DegradationMetrics::record('nft_indexer', 'dense_block_stall');
                // The metric alone is context-free — give the operator
                // chasing the alert the chain + range without DB
                // archaeology.
                \BCC\Core\Log\Logger::warning('[NftEthIndexerWorker] dense block stall — page budget exhausted inside a single block', [
                    'chain_id'       => $chainId,
                    'range'          => "[{$rangeFrom}, {$rangeTo}]",
                    'max_block_seen' => $maxBlockSeen,
                    'pages_read'     => intdiv($cuUsed, self::CU_PER_CALL),
                    'cu_used'        => $cuUsed,
                ]);
            }
        }
        // ($maxBlockSeen === 0 on a partial drain means the read pages held
        // zero ingestable transfers yet Alchemy still returned a pageKey —
        // we can't prove any block is fully covered, so we hold and let the
        // next tick re-read. No metric: this is a benign re-read, not a
        // stuck dense block.)

        if ($checkpointTarget !== null) {
            ChainCheckpointRepository::recordSuccess($chainId, $checkpointTarget, $headBlock);
        }
        OnchainCircuitBreaker::recordSuccess($chainId);

        \BCC\Core\Log\Logger::info('[NftEthIndexerWorker] tick complete', [
            'chain_id'             => $chainId,
            'range'                => "[{$rangeFrom}, {$rangeTo}]",
            'head_block'           => $headBlock,
            'cu_used'              => $cuUsed,
            'inserts'              => $totalIns,
            'deletes'              => $totalDel,
            'skipped'              => $totalSkip,
            'paginated'            => $pageKey !== null,
            'max_block_seen'       => $maxBlockSeen,
            'checkpoint_advanced'  => $checkpointTarget !== null,
            'checkpoint_block'     => $checkpointTarget,
        ]);
    }

    /**
     * Lightweight `eth_blockNumber` poll. CU cost is 16, so we don't
     * bother decrementing the budget for this (one call per tick is
     * negligible).
     *
     * Returns a typed result so the caller can surface the actual
     * upstream cause in the per-chain `last_error` column. Historically
     * this returned `int` with 0 on any failure, which collapsed every
     * cause — RPC unreachable, JSON-RPC error, Alchemy "network not
     * enabled for this app", malformed response — into the same
     * useless "returned 0" string. The dashboard couldn't distinguish
     * "CONFIGURATION FIX REQUIRED" from "TRANSIENT NETWORK BLIP," and
     * the only way to find out was a curl probe.
     *
     * The repo truncates `last_error` to 255 chars on write; this
     * method only normalises whitespace + strips control chars so the
     * stored value renders cleanly in the admin table and log lines.
     *
     * ── THE RECEIPT ─────────────────────────────────────────────────────
     * The head poll is ONE logical provider request, and {@see ApiRetry}
     * settles it on the breaker exactly once. The caller still has to decide
     * what a zero head block means, so the outcome comes back with the
     * result: a caller that charges its own verdict on top would charge the
     * same failed request twice. The two configuration refusals above never
     * touch the wire, so their receipt stays empty and the caller's verdict
     * IS the only charge — which is correct, because nothing else recorded
     * that this tick failed.
     *
     * @return array{block: int, error: ?string, outcome: ProviderOutcomeReceipt}
     */
    private static function fetchHeadBlock(EvmFetcher $fetcher): array
    {
        $outcome = new ProviderOutcomeReceipt();
        $chain = $fetcher->get_chain();

        // ⚠⚠ THE SAME RESOLVER THE TRANSFER WALK USES —
        // {@see AlchemyCredential::jsonRpcUrlFor()}. This head block BOUNDS that
        // walk, so taking it from a different endpoint would let the two disagree
        // across a reorg: the checkpoint would advance to a head the transfer
        // endpoint has not seen, and the skipped range would never be re-walked
        // because the checkpoint says it was.
        //
        // ⚠ Alchemy-preferred, but NOT Alchemy-required. `eth_blockNumber` is
        // standard and the old code accepted any non-template endpoint; a chain on
        // a self-hosted node keeps working. Narrowing that is a separate decision
        // from where the credential lives.
        //
        // ⚠ The credential now comes from `BCC_ALCHEMY_API_KEY` rather than the
        // chain row, so the two former error strings no longer talk about an
        // `rpc_url` suffix — they name what an operator can actually set. Neither
        // has ever carried the endpoint value, and this one does not either.
        $rpcUrl = AlchemyCredential::jsonRpcUrlFor($chain);
        if ($rpcUrl === null) {
            return [
                'block'   => 0,
                'error'   => 'eth_blockNumber: no endpoint for this chain (set BCC_ALCHEMY_API_KEY or configure rpc_url)',
                'outcome' => $outcome,
            ];
        }

        $body = wp_json_encode([
            'jsonrpc' => '2.0',
            'id'      => 1,
            'method'  => 'eth_blockNumber',
            'params'  => [],
        ]);

        $response = ApiRetry::post($rpcUrl, [
            'timeout'   => 10,
            'headers'   => ['Content-Type' => 'application/json'],
            'body'      => $body,
            'sslverify' => true,
        ], [
            'label'    => 'EVM eth_blockNumber',
            'chain_id' => (int) $chain->id,
            'outcome'  => $outcome,
            // ⚠ THE BREAKER OUTCOME IS DECIDED HERE, NOT AT THE STATUS LINE.
            // Alchemy answers "MATIC_MAINNET is not enabled for this app" with
            // HTTP 200 and a JSON-RPC error object. Letting that settle as a
            // success credited a recovery that never happened.
            'validate_success' => static fn(string $body, int $code): bool
                => self::headPollPayloadIsUsable($body),
        ]);

        if (is_wp_error($response)) {
            return [
                'block' => 0,
                'error' => 'eth_blockNumber transport: ' . self::cleanErrorBody($response->get_error_message()),
                'outcome' => $outcome,
            ];
        }

        $rawBody = wp_remote_retrieve_body($response);
        $json    = json_decode($rawBody, true);

        // Non-JSON body — most commonly Alchemy returning a plain-text
        // error like "MATIC_MAINNET is not enabled for this app." when
        // the chain isn't provisioned on the app. Surface verbatim
        // (truncated by the repo) so the next operator doesn't repeat
        // today's curl-probe diagnostic dance.
        if (!is_array($json)) {
            return [
                'block' => 0,
                'error' => 'eth_blockNumber non-JSON response: ' . self::cleanErrorBody($rawBody),
                'outcome' => $outcome,
            ];
        }

        // JSON-RPC error object — the well-formed failure path.
        if (isset($json['error']) && is_array($json['error'])) {
            $msg = isset($json['error']['message']) && is_string($json['error']['message'])
                ? $json['error']['message']
                : '(no error.message)';
            return [
                'block' => 0,
                'error' => 'eth_blockNumber RPC error: ' . self::cleanErrorBody($msg),
                'outcome' => $outcome,
            ];
        }

        if (!isset($json['result']) || !is_string($json['result'])) {
            return [
                'block' => 0,
                'error' => 'eth_blockNumber missing result field: ' . self::cleanErrorBody($rawBody),
                'outcome' => $outcome,
            ];
        }

        $hex = ltrim($json['result'], '0x');
        if ($hex === '') {
            return ['block' => 0, 'error' => 'eth_blockNumber result was empty string', 'outcome' => $outcome];
        }
        return ['block' => (int) hexdec($hex), 'error' => null, 'outcome' => $outcome];
    }

    /**
     * Is an `eth_blockNumber` 200 body a USABLE head poll?
     *
     * ── WHY THIS IS PUBLIC, AND WHY IT IS ONE FUNCTION ──────────────────
     * Two things need the same answer: {@see ApiRetry}'s `validate_success`
     * hook, which decides the BREAKER outcome for the request, and
     * {@see fetchHeadBlock()}, which decides what to tell the operator. If
     * they could disagree, the breaker would record a success for a response
     * the worker then treated as a failure — which is exactly the defect this
     * predicate exists to close. One function, one verdict.
     *
     * It is also the seam a test drives, so the rule under test is the rule
     * that ships rather than a copy of it written in the test.
     *
     * A body is usable only when it is JSON, carries no JSON-RPC `error`
     * member, and has a non-empty string `result`. Everything else — a
     * plain-text "not enabled for this app", a JSON-RPC error object, a
     * missing or empty result — means the host answered and we still have no
     * head block.
     */
    public static function headPollPayloadIsUsable(string $body): bool
    {
        $json = json_decode($body, true);
        if (!is_array($json)) {
            return false;
        }
        if (isset($json['error']) && is_array($json['error'])) {
            return false;
        }
        if (!isset($json['result']) || !is_string($json['result'])) {
            return false;
        }

        return ltrim($json['result'], '0x') !== '';
    }

    /**
     * Single-line, control-char-free cleanup of an upstream error
     * body for embedding in `last_error`. Caps at 200 chars to leave
     * headroom for the caller's prefix label inside the repository's
     * 255-char column truncation.
     */
    private static function cleanErrorBody(string $raw): string
    {
        $cleaned = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $raw);
        if (!is_string($cleaned)) {
            $cleaned = $raw;
        }
        $cleaned = trim((string) preg_replace('/\s+/', ' ', $cleaned));
        return function_exists('mb_substr') ? mb_substr($cleaned, 0, 200) : substr($cleaned, 0, 200);
    }
}
