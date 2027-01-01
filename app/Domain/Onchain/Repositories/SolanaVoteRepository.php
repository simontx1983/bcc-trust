<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Repositories;

use BCC\Core\DB\DB;
use BCC\Trust\Onchain\Support\SolanaRowDecision;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The stored credit history and open case of each Solana validator (see
 * schema-solana-votes.php).
 *
 * Every read is fail-closed: a read that did not run throws, because "no
 * case" and "no history" both decide who may take a validator's page.
 *
 * Written only while the validator index lock is held (the index run and the
 * staff confirmation), so a state read in a run is still the state it writes.
 *
 * @phpstan-import-type SolanaState from SolanaRowDecision
 * @phpstan-import-type SolanaRow from SolanaRowDecision
 * @phpstan-type SolanaCase array{validator_id: int, moniker: string|null, operator_address: string, vote_account: string|null, case_kind: string|null, case_state: string|null, seen_identity: string|null, seen_vote: string|null, since: string, former_of: string|null}
 */
final class SolanaVoteRepository
{
    use GuardsReadFailures;

    /** As many rows as the validator index itself reads for a chain. */
    private const CHAIN_LIMIT = 10000;

    /** Rows per write: one statement for each. */
    private const SAVE_CHUNK = 200;

    /** @var array<string, string> column => placeholder, in write order */
    private const STATE = [
        'vote_account' => '%s', 'epoch' => '%d', 'credits' => '%d',
        'case_kind' => '%s', 'case_state' => '%s', 'seen_identity' => '%s', 'seen_vote' => '%s',
        'case_since' => '%s', 'unclear_since' => '%s', 'checked_at' => '%s', 'keep_name' => '%d',
    ];

    private const STATE_SQL = 's.vote_account AS s_vote_account, s.epoch, s.credits, s.case_kind, s.case_state,
                               s.seen_identity, s.seen_vote, s.case_since, s.unclear_since, s.checked_at, s.keep_name';

    public static function table(): string
    {
        return DB::table('onchain_solana_votes');
    }

    /**
     * Every stored validator of the chain, with its history and case.
     *
     * @return list<SolanaRow>
     * @throws RepositoryReadFailure
     */
    public static function rowsForChain(int $chainId): array
    {
        global $wpdb;

        return array_map(self::row(...), self::runRead((string) $wpdb->prepare(
            'SELECT v.id, v.operator_address, v.vote_account, v.last_indexed_at, ' . self::STATE_SQL . '
               FROM ' . ValidatorRepository::table() . ' v
               LEFT JOIN ' . self::table() . ' s ON s.validator_id = v.id
              WHERE v.chain_id = %d
              LIMIT ' . self::CHAIN_LIMIT,
            $chainId
        ), __FUNCTION__, true));
    }

    /**
     * The chain's validators that somebody could lose: they have a page, a
     * claim (in any state) or a linked wallet.
     *
     * @return array<int, true>
     * @throws RepositoryReadFailure
     */
    public static function protectedIds(int $chainId): array
    {
        global $wpdb;

        $ids = [];
        foreach (self::runRead((string) $wpdb->prepare(
            'SELECT v.id
               FROM ' . ValidatorRepository::table() . " v
              WHERE v.chain_id = %d
                AND (v.wallet_link_id IS NOT NULL
                     OR v.id IN (SELECT CAST(pm.meta_value AS UNSIGNED)
                                   FROM {$wpdb->postmeta} pm
                                  WHERE pm.meta_key = '_bcc_onchain_validator_id')
                     OR EXISTS (SELECT 1 FROM " . ClaimRepository::table() . " c
                                 WHERE c.entity_type = 'validator' AND c.entity_id = v.id))
              LIMIT " . self::CHAIN_LIMIT,
            $chainId
        ), __FUNCTION__, true) as $row) {
            $ids[(int) ($row->id ?? 0)] = true;
        }

        return $ids;
    }

    /**
     * One validator with its history and case; null when there is no such row.
     * With $forUpdate the row is locked until the caller's transaction ends.
     *
     * @return SolanaRow|null
     * @throws RepositoryReadFailure
     */
    public static function find(int $validatorId, bool $forUpdate = false): ?array
    {
        global $wpdb;

        $row = self::runReadRow((string) $wpdb->prepare(
            'SELECT v.id, v.operator_address, v.vote_account, v.last_indexed_at, ' . self::STATE_SQL . '
               FROM ' . ValidatorRepository::table() . ' v
               LEFT JOIN ' . self::table() . ' s ON s.validator_id = v.id
              WHERE v.id = %d
              LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : ''),
            $validatorId
        ), __FUNCTION__, true);

        return $row === null ? null : self::row($row);
    }

    /**
     * Validators that take nothing from any list for now.
     *
     * @return array<int, true>
     * @throws RepositoryReadFailure
     */
    public static function blockedIds(): array
    {
        $ids = [];
        foreach (self::runRead(
            'SELECT validator_id FROM ' . self::table() . " WHERE case_state IN ('" . implode("', '", SolanaRowDecision::BLOCKED) . "') LIMIT " . self::CHAIN_LIMIT,
            __FUNCTION__,
            true
        ) as $row) {
            $ids[(int) ($row->validator_id ?? 0)] = true;
        }

        return $ids;
    }

    /**
     * The staff list: open cases, and histories nobody could compare since
     * before $unclearBefore. The longest waiting first. `former_of` names
     * another validator that had the new identity address before.
     *
     * @return list<SolanaCase>
     * @throws RepositoryReadFailure
     */
    public static function openCases(string $unclearBefore, bool $withSuspected, int $limit): array
    {
        global $wpdb;

        $rows = self::runRead((string) $wpdb->prepare(
            'SELECT v.id, v.chain_id, v.moniker, v.operator_address, v.vote_account, s.case_kind, s.case_state, s.seen_identity, s.seen_vote,
                    COALESCE(s.case_since, s.unclear_since) AS since
               FROM ' . self::table() . ' s
               JOIN ' . ValidatorRepository::table() . ' v ON v.id = s.validator_id
              WHERE (s.case_state IS NOT NULL AND (%d = 1 OR s.case_state <> %s))
                 OR (s.case_state IS NULL AND s.unclear_since < %s)
              ORDER BY s.case_state IS NULL, since, v.id
              LIMIT %d',
            $withSuspected ? 1 : 0,
            SolanaRowDecision::SUSPECTED,
            $unclearBefore,
            $limit
        ), __FUNCTION__, true);

        $moved = [];
        foreach ($rows as $row) {
            if (($row->case_kind ?? null) === SolanaRowDecision::NEW_IDENTITY) {
                $moved[(int) ($row->chain_id ?? 0)][] = (string) ($row->seen_identity ?? '');
            }
        }
        $once = [];
        foreach ($moved as $chainId => $addresses) {
            $once[$chainId] = FormerAddressRepository::onceAt($chainId, $addresses);
        }

        $cases = [];
        foreach ($rows as $row) {
            $id     = (int) ($row->id ?? 0);
            $others = ($row->case_kind ?? null) === SolanaRowDecision::NEW_IDENTITY
                ? array_diff_key($once[(int) ($row->chain_id ?? 0)][(string) ($row->seen_identity ?? '')] ?? [], [$id => true])
                : [];
            $cases[] = [
                'validator_id'     => $id,
                'moniker'          => self::text($row->moniker ?? null),
                'operator_address' => (string) ($row->operator_address ?? ''),
                'vote_account'     => self::text($row->vote_account ?? null),
                'case_kind'        => self::text($row->case_kind ?? null),
                'case_state'       => self::text($row->case_state ?? null),
                'seen_identity'    => self::text($row->seen_identity ?? null),
                'seen_vote'        => self::text($row->seen_vote ?? null),
                'since'            => (string) ($row->since ?? ''),
                'former_of'        => array_values($others)[0] ?? null,
            ];
        }

        return $cases;
    }

    /**
     * Validators with a new identity address and a stored history, whose case
     * the run of $runAt saw and an earlier one opened. Pages with an owner
     * first; then the newest case, so that one which never comes through (it
     * leads the staff list) doesn't hold up the others.
     *
     * @return list<int>
     * @throws RepositoryReadFailure
     */
    public static function seenAgain(int $chainId, string $runAt, int $limit): array
    {
        global $wpdb;

        return array_map(static fn (object $row): int => (int) ($row->id ?? 0), self::runRead((string) $wpdb->prepare(
            'SELECT v.id
               FROM ' . self::table() . ' s
               JOIN ' . ValidatorRepository::table() . ' v ON v.id = s.validator_id
              WHERE v.chain_id = %d AND s.case_kind = %s AND s.case_state = %s
                AND s.checked_at = %s AND s.case_since < %s AND s.epoch IS NOT NULL
              ORDER BY EXISTS (SELECT 1 FROM ' . ClaimRepository::table() . " c
                                WHERE c.entity_type = 'validator' AND c.entity_id = v.id AND c.status = 'verified') DESC,
                       s.case_since DESC, v.id
              LIMIT %d",
            $chainId,
            SolanaRowDecision::NEW_IDENTITY,
            SolanaRowDecision::WAITING,
            $runAt,
            $runAt,
            $limit
        ), __FUNCTION__, true));
    }

    /**
     * How many validators are in each state, and how many could not be
     * compared since before $unclearBefore.
     *
     * @return array<string, int>
     * @throws RepositoryReadFailure
     */
    public static function counts(string $unclearBefore): array
    {
        global $wpdb;

        $counts = [SolanaRowDecision::WAITING => 0, SolanaRowDecision::SUSPECTED => 0, SolanaRowDecision::HELD => 0, 'unclear' => 0];
        foreach (self::runRead((string) $wpdb->prepare(
            "SELECT COALESCE(case_state, 'unclear') AS state, COUNT(*) AS cnt
               FROM " . self::table() . '
              WHERE case_state IS NOT NULL OR unclear_since < %s
              GROUP BY state
              LIMIT 10',
            $unclearBefore
        ), __FUNCTION__, true) as $row) {
            $counts[(string) ($row->state ?? '')] = (int) ($row->cnt ?? 0);
        }

        return $counts;
    }

    /**
     * Store whole states, new or changed.
     *
     * @param array<int, SolanaState> $states validator id => state
     * @throws \RuntimeException when a write failed; nothing may rest on it then
     */
    public static function save(array $states): void
    {
        global $wpdb;

        $columns = array_keys(self::STATE);
        $updates = implode(', ', array_map(static fn (string $c): string => "{$c} = VALUES({$c})", $columns));

        foreach (array_chunk($states, self::SAVE_CHUNK, true) as $chunk) {
            $values = [];
            foreach ($chunk as $validatorId => $state) {
                $cells = [(string) $wpdb->prepare('%d', $validatorId)];
                foreach (self::STATE as $column => $format) {
                    $value   = $column === 'keep_name' ? (int) $state['keep_name'] : $state[$column];
                    $cells[] = $value === null ? 'NULL' : (string) $wpdb->prepare($format, $value);
                }
                $values[] = '(' . implode(', ', $cells) . ')';
            }
            $ok = $wpdb->query(
                'INSERT INTO ' . self::table() . ' (validator_id, ' . implode(', ', $columns) . ') VALUES '
                . implode(', ', $values) . ' ON DUPLICATE KEY UPDATE ' . $updates
            );
            if ($ok === false) {
                throw new \RuntimeException('Solana vote states could not be stored.');
            }
        }
    }

    /** @return SolanaRow */
    private static function row(object $row): array
    {
        return [
            'id'               => (int) ($row->id ?? 0),
            'operator_address' => (string) ($row->operator_address ?? ''),
            'vote_account'     => self::text($row->vote_account ?? null),
            'last_indexed_at'  => self::text($row->last_indexed_at ?? null),
            'state'            => [
                'vote_account'  => self::text($row->s_vote_account ?? null),
                'epoch'         => isset($row->epoch) ? (int) $row->epoch : null,
                'credits'       => isset($row->credits) ? (int) $row->credits : null,
                'case_kind'     => self::text($row->case_kind ?? null),
                'case_state'    => self::text($row->case_state ?? null),
                'seen_identity' => self::text($row->seen_identity ?? null),
                'seen_vote'     => self::text($row->seen_vote ?? null),
                'case_since'    => self::text($row->case_since ?? null),
                'unclear_since' => self::text($row->unclear_since ?? null),
                'checked_at'    => self::text($row->checked_at ?? null),
                'keep_name'     => (int) ($row->keep_name ?? 0) === 1,
            ],
        ];
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
