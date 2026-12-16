<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The ONE builder of a validator's `onchain_signals` figures from a stored
 * `bcc_onchain_validators` row: the public card and the operator dashboard
 * both call it, so the two can never disagree about a validator's status or
 * figures (F-584 / F-635 spent two fixes on exactly that drift).
 *
 * Pure: no I/O of its own beyond what {@see ValidatorStatusProjection} reads.
 *
 * Units: `uptime_30d` and `commission_rate` are DECIMAL(5,2) percents in the
 * table ("98.73"); they leave here as 0..1 ratios, so no client has to
 * remember the convention. Stakes are DECIMAL(30,8) and stay strings to keep
 * Cosmos token precision. When the stored row is hidden by the projection the
 * status reads `unknown` and the rank, stake and delegator figures are null,
 * because they are only written on rows the index returns. An `inactive` or
 * `jailed` validator has no rank either: only the active set is ranked.
 *
 * @phpstan-type SignalsRow object{
 *     status: string,
 *     chain_id: int|numeric-string,
 *     last_indexed_at: string|null,
 *     uptime_30d: string|null,
 *     commission_rate: string|null,
 *     voting_power_rank: string|null,
 *     total_stake: string|null,
 *     self_stake: string|null,
 *     delegator_count: string|null,
 *     jailed_count: string|null,
 *     fetched_at: string|null
 * }
 * @phpstan-type Signals array{
 *     status: string,
 *     uptime_30d: float|null,
 *     commission_rate: float|null,
 *     voting_power_rank: int|null,
 *     total_stake: string|null,
 *     self_stake: string|null,
 *     delegator_count: int|null,
 *     jailed_count: int|null,
 *     last_fetched_at: string|null
 * }
 */
final class ValidatorSignalsComposer
{
    /**
     * @phpstan-param SignalsRow $row
     * @phpstan-return Signals
     */
    public static function compose(object $row): array
    {
        $uptime = $row->uptime_30d !== null ? (float) $row->uptime_30d / 100.0 : null;
        $comm   = $row->commission_rate !== null ? (float) $row->commission_rate / 100.0 : null;

        // F-584: the status reads `unknown` while the chain has stopped
        // answering, or once its clean index runs no longer list this
        // validator. F-635: the rank, stake and delegator figures are as old
        // as that status (the index writes them only on rows it returns), so
        // the same decision serves them as null.
        $hidden = ValidatorStatusProjection::hidesStoredRow((string) $row->status, (int) $row->chain_id, $row->last_indexed_at);

        // Only the active set is ranked. The index run does not return a
        // validator once it is inactive or jailed, so a stored rank is left
        // over. A stored `unknown` is not a statement that it left the set,
        // so it keeps its rank.
        $leftTheSet = in_array((string) $row->status, ['inactive', 'jailed'], true);

        return [
            'status'            => $hidden ? ValidatorStatusProjection::UNKNOWN : (string) $row->status,
            'uptime_30d'        => $uptime,
            'commission_rate'   => $comm,
            'voting_power_rank' => !$hidden && !$leftTheSet && $row->voting_power_rank !== null ? (int) $row->voting_power_rank : null,
            'total_stake'       => $hidden ? null : $row->total_stake,
            'self_stake'        => $hidden ? null : $row->self_stake,
            'delegator_count'   => !$hidden && $row->delegator_count !== null ? (int) $row->delegator_count : null,
            'jailed_count'      => $row->jailed_count !== null ? (int) $row->jailed_count : null,
            'last_fetched_at'   => self::iso8601($row->fetched_at),
        ];
    }

    /**
     * A MySQL DATETIME (UTC) as ISO-8601 with a trailing Z; null for an
     * empty, zero or unparseable value so a client can show "never fetched".
     */
    public static function iso8601(?string $mysqlDateTime): ?string
    {
        if ($mysqlDateTime === null || $mysqlDateTime === '' || $mysqlDateTime === '0000-00-00 00:00:00') {
            return null;
        }
        $ts = strtotime($mysqlDateTime . ' UTC');
        if ($ts === false) {
            return null;
        }

        return gmdate('Y-m-d\TH:i:s\Z', $ts);
    }
}
