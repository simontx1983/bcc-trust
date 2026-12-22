<?php

namespace BCC\Trust\Onchain\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * When each chain's last clean validator-index runs happened, newest first.
 *
 * A clean run is one that passed partial-fetch detection AND stamped
 * `last_indexed_at` on every row it returned
 * ({@see \BCC\Trust\Onchain\Repositories\ValidatorRepository::markIndexed()}).
 * Both use the same instant, the run's own start, so "this row was returned
 * by that run" is exactly `last_indexed_at >= that run's time`.
 *
 * {@see ValidatorStatusProjection::unseenCutoff()} reads it to tell a
 * validator its chain no longer lists from one it still does.
 *
 * Stored in one non-autoloaded option, `chain id => list of instants`
 * (`Y-m-d H:i:s`, UTC), KEEP entries per chain. Anything malformed in it is
 * ignored, never trusted: a bad entry can only make the projection judge
 * fewer rows, never more.
 *
 * @package BCC\Trust\Onchain\Support
 */
final class ValidatorIndexCleanRuns
{
    public const OPTION = 'bcc_onchain_validator_clean_runs';

    /**
     * How many runs are kept per chain. Neither
     * ValidatorStatusProjection::UNSEEN_RUNS nor
     * ChainRefreshService::RETIRE_RUNS may exceed it.
     */
    public const KEEP = 18;

    private const INSTANT = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/';

    /**
     * The chain's recorded clean runs, newest first.
     *
     * @return list<string>
     */
    public static function forChain(int $chainId): array
    {
        $all = get_option(self::OPTION, []);
        if (!is_array($all) || !isset($all[$chainId]) || !is_array($all[$chainId])) {
            return [];
        }

        return self::normalize($all[$chainId]);
    }

    /**
     * Record a clean run of $chainId at $runAt. True when it is stored (or
     * was already the newest entry).
     */
    public static function record(int $chainId, string $runAt): bool
    {
        if ($chainId <= 0 || preg_match(self::INSTANT, $runAt) !== 1) {
            return false;
        }

        $all = get_option(self::OPTION, []);
        if (!is_array($all)) {
            $all = [];
        }

        $runs = self::normalize(is_array($all[$chainId] ?? null) ? $all[$chainId] : []);
        if (($runs[0] ?? null) === $runAt) {
            return true;
        }

        $all[$chainId] = self::normalize(array_merge([$runAt], $runs));

        return update_option(self::OPTION, $all, false);
    }

    /**
     * Valid instants only, newest first, no repeats, at most KEEP.
     *
     * @param array<mixed> $runs
     * @return list<string>
     */
    private static function normalize(array $runs): array
    {
        $valid = [];
        foreach ($runs as $run) {
            if (is_string($run) && preg_match(self::INSTANT, $run) === 1) {
                $valid[$run] = true;
            }
        }
        $valid = array_keys($valid);
        rsort($valid, SORT_STRING);

        return array_slice($valid, 0, self::KEEP);
    }
}
