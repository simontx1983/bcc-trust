<?php

namespace BCC\Trust\Onchain\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * F-584: the validator status a member sees is the one the chain last
 * reported, and only while BCC can still reach that chain, and still sees
 * that validator.
 *
 * `bcc_onchain_validators.status` is written only when a fetch returns the
 * row. So a stored status goes stale in two ways, and a reader that shows
 * the status to members passes it through here to catch both:
 *
 *  1. THE CHAIN STOPPED ANSWERING. Every validator on it keeps its last
 *     value ("active") indefinitely. A chain with no successful provider
 *     call in STALE_AFTER reads `unknown`. The signal is
 *     {@see OnchainCircuitBreaker::getStaleChains()} (any successful call for
 *     the chain advances it), the same one behind the admin "Chain data is
 *     stale" notice. That notice warns at its own 48 h default, so admins
 *     hear about a chain a day before members see `unknown`. A chain with no
 *     recorded success, or an unknown chain id, counts as stale.
 *
 *  2. THE CHAIN ANSWERS, BUT NO LONGER LISTS THE VALIDATOR. A validator that
 *     left the set (or a row from an endpoint the chain no longer serves)
 *     is never returned again, so it too keeps its last value. A row STORED
 *     AS `active` that UNSEEN_RUNS consecutive clean index runs of its chain
 *     did not return reads `unknown`: its `last_indexed_at` (stamped by every
 *     clean run that returns it) is older than the UNSEEN_RUNS-th most recent
 *     clean run ({@see ValidatorIndexCleanRuns}). A chain with fewer recorded
 *     clean runs than that judges no row this way yet.
 *
 *     ⚠ ONLY `active` IS JUDGED. On the Cosmos family (the bonded set) and
 *     Polkadot (the elected set) the index lists only the ACTIVE set, and
 *     enrichment re-reads every other row one by one and writes its status.
 *     So a stored `inactive` or `jailed` is a status a fetch saw, on a row no
 *     index run returns by construction: judging it would hide every correct
 *     `inactive` behind `unknown`. The stale claim this catches is the one
 *     nothing corrects, a row stuck at `active`.
 *
 * Nothing is written. The stored row keeps the provider's value, so a chain
 * that answers again, or a validator a clean run returns again, reads its
 * real status on the next request.
 *
 * Raw on purpose, never passed through here: admin views, the operator's
 * own `chain_reported_status` (MeValidatorPagesEndpoint), and every writer.
 *
 * @package BCC\Trust\Onchain\Support
 */
final class ValidatorStatusProjection
{
    /** 72 hours: 18 missed runs of the 4-hourly validator index. */
    public const STALE_AFTER = 259200;

    /**
     * A row that this many consecutive clean index runs of its chain did not
     * return reads `unknown`. Two, so one run that misses a row (a set that
     * changed between pages, say) never hides a validator by itself.
     */
    public const UNSEEN_RUNS = 2;

    /**
     * 6 hours: how old the newest clean run may be for a sentence about what a
     * validator does "in this period". Runs are 4 hours apart, so an older one
     * means a run failed or was not clean, and the period may be over.
     */
    public const LISTING_IS_CURRENT = 21600;

    /** The one stored status the unseen rule judges (see the class docblock). */
    public const UNSEEN_JUDGES = 'active';

    /** What a stale chain's validators read. */
    public const UNKNOWN = 'unknown';

    /** @var array<int, bool> chain id => stale, for this request */
    private static array $stale = [];

    /** @var array<int, string|null> chain id => unseen cutoff, for this request */
    private static array $cutoff = [];

    /** Is $chainId's data too old to show its validators' status? */
    public static function isStale(int $chainId): bool
    {
        if ($chainId <= 0) {
            return true;
        }

        return self::$stale[$chainId] ??= OnchainCircuitBreaker::getStaleChains([$chainId], self::STALE_AFTER) !== [];
    }

    /**
     * The instant a row's `last_indexed_at` must reach to count as still
     * listed on $chainId: the UNSEEN_RUNS-th most recent clean run. Null
     * while the chain has fewer clean runs recorded, so no row is judged.
     */
    public static function unseenCutoff(int $chainId): ?string
    {
        if ($chainId <= 0) {
            return null;
        }
        if (!array_key_exists($chainId, self::$cutoff)) {
            self::$cutoff[$chainId] = ValidatorIndexCleanRuns::forChain($chainId)[self::UNSEEN_RUNS - 1] ?? null;
        }

        return self::$cutoff[$chainId];
    }

    /**
     * Did the last UNSEEN_RUNS clean runs of $chainId all leave this row out?
     * A row never stamped (null) counts as unseen once the chain has a cutoff.
     * That includes a validator first inserted by the admin manual fetch
     * (ChainsPage), which upserts without stamping because it has no
     * partial-fetch detection: on a chain with a cutoff it reads unseen until
     * the next scheduled clean run returns it (at most one 4-hourly run).
     *
     * Says nothing about the stored status; readers ask readsUnseen().
     */
    public static function isUnseen(int $chainId, ?string $lastIndexedAt): bool
    {
        $cutoff = self::unseenCutoff($chainId);

        return $cutoff !== null && ($lastIndexedAt === null || $lastIndexedAt < $cutoff);
    }

    /**
     * Does this row read `unknown` because its chain no longer lists it? Only
     * a stored UNSEEN_JUDGES (`active`) row is judged; any other stored
     * status is one a fetch saw, and shows as stored.
     */
    public static function readsUnseen(string $status, int $chainId, ?string $lastIndexedAt): bool
    {
        return $status === self::UNSEEN_JUDGES && self::isUnseen($chainId, $lastIndexedAt);
    }

    /**
     * Does the projection hide this stored row? True on a stale chain, or for
     * an `active` row its chain no longer lists: exactly when effective()
     * replaces the stored status with `unknown`.
     *
     * A hidden row's figures are as old as its status. The index writes rank
     * and stake only on rows it returns, so a row it stopped returning keeps
     * the rank and stake of its last run, which a listed validator may now
     * hold. A reader that shows those figures beside the status serves them
     * as null when this is true, so the status and the figures always come
     * from the same decision.
     *
     * ⚠ It is NOT "the status reads unknown". A stored `unknown` on a current
     * chain is not hidden: it is what a fetch saw (or a new row), and its
     * figures are as current as its status.
     *
     * ⚠ $lastIndexedAt IS REQUIRED, as for effective().
     */
    public static function hidesStoredRow(string $status, int $chainId, ?string $lastIndexedAt): bool
    {
        return self::isStale($chainId) || self::readsUnseen($status, $chainId, $lastIndexedAt);
    }

    /**
     * The status a member sees: the stored one, or `unknown` on a stale chain
     * or for an `active` row its chain no longer lists.
     *
     * ⚠ $lastIndexedAt IS REQUIRED, not defaulted: a reader that forgot to
     * select the column must not silently skip the second check.
     */
    public static function effective(string $status, int $chainId, ?string $lastIndexedAt): string
    {
        return self::hidesStoredRow($status, $chainId, $lastIndexedAt) ? self::UNKNOWN : $status;
    }

    /**
     * Is this stored `inactive` a NEAR validator that its chain still lists,
     * but that did no work? On NEAR `inactive` is stored for two reasons: the
     * list no longer has the validator, or it has it with an empty work record
     * (NearFetcher). Listed means returned by the NEWEST clean run, stricter
     * than isUnseen(), so the sentence built on it is not said of a validator
     * that has just left; and that run must be recent (LISTING_IS_CURRENT).
     * Like servedUptime(), it is asked only for a row that is not hidden.
     */
    public static function isListedWithoutWork(string $status, string $chainType, int $chainId, ?string $lastIndexedAt): bool
    {
        if ($status !== 'inactive' || $chainType !== 'near' || $lastIndexedAt === null) {
            return false;
        }
        $newest = ValidatorIndexCleanRuns::forChain($chainId)[0] ?? null;

        return $newest !== null
            && $lastIndexedAt >= $newest
            && (int) strtotime($newest . ' UTC') >= time() - self::LISTING_IS_CURRENT;
    }

    /**
     * The chains among $chainIds whose validators' status is current, for an
     * SQL allowlist. Unknown or non-positive ids are left out.
     *
     * @param list<int> $chainIds
     * @return list<int>
     */
    public static function currentAmong(array $chainIds): array
    {
        $current = [];
        foreach ($chainIds as $chainId) {
            $chainId = (int) $chainId;
            if (!isset($current[$chainId]) && !self::isStale($chainId)) {
                $current[$chainId] = true;
            }
        }

        return array_keys($current);
    }

    /**
     * The unseen cutoff of each chain in $chainIds that has one, for an SQL
     * filter on $status: a row on such a chain matches only when its
     * `last_indexed_at` is at or after its chain's cutoff. Empty unless
     * $status is UNSEEN_JUDGES, since no other stored status is judged.
     *
     * @param list<int> $chainIds
     * @return array<int, string>
     */
    public static function unseenCutoffs(string $status, array $chainIds): array
    {
        if ($status !== self::UNSEEN_JUDGES) {
            return [];
        }

        $cutoffs = [];
        foreach ($chainIds as $chainId) {
            $cutoff = self::unseenCutoff((int) $chainId);
            if ($cutoff !== null) {
                $cutoffs[(int) $chainId] = $cutoff;
            }
        }

        return $cutoffs;
    }

    /**
     * The signing figure a reader may show for a stored row.
     *
     * On a Cosmos chain the figure is "signed X% of N blocks, M missed", so it
     * is served only when all of this holds: it was measured over the chain's
     * own block window (the window, missed count and read time are stored), it
     * was read within STALE_AFTER, the row reads `active`, and the row is not
     * hidden. A row written before the window was read has none of the three
     * and serves nothing until it is read again.
     *
     * Other chains serve the stored percentage with no block counts: their
     * fetchers measure something else (NEAR: the current epoch) or nothing.
     *
     * @param object $row    carries uptime_30d and, for Cosmos, uptime_at,
     *                       uptime_window_blocks, uptime_missed_blocks, status
     * @param bool   $hidden hidesStoredRow() for this row
     * @return array{percent: float|null, window_blocks: int|null, missed_blocks: int|null}
     */
    public static function servedUptime(object $row, string $chainType, bool $hidden): array
    {
        $none    = ['percent' => null, 'window_blocks' => null, 'missed_blocks' => null];
        $percent = $row->uptime_30d ?? null;
        // An unknown chain type serves nothing: which rule applies to the
        // figure cannot be told.
        // A hidden row's figure is as old as its `unknown` status, on every
        // chain, so it is not shown either.
        if ($hidden || $percent === null || $chainType === '') {
            return $none;
        }
        if ($chainType !== 'cosmos') {
            return ['percent' => (float) $percent] + $none;
        }

        $readAt = $row->uptime_at ?? null;
        $window = $row->uptime_window_blocks ?? null;
        $missed = $row->uptime_missed_blocks ?? null;
        if (
            ($row->status ?? '') !== 'active'
            || $readAt === null
            || $window === null
            || $missed === null
            || (int) strtotime($readAt . ' UTC') < time() - self::STALE_AFTER
        ) {
            return $none;
        }

        return [
            'percent'       => (float) $percent,
            'window_blocks' => (int) $window,
            'missed_blocks' => (int) $missed,
        ];
    }

    /** Forget this request's answers (tests, long-running CLI). */
    public static function reset(): void
    {
        self::$stale  = [];
        self::$cutoff = [];
    }
}
