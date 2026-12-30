<?php

namespace BCC\Trust\Disputes\Repositories;

use BCC\Core\DB\DB;
use BCC\Core\DTO\RowAssert;
use BCC\Trust\Disputes\Domain\DisputeStatus;
use BCC\Trust\Disputes\DTO\DisputeDecisionDTO;
use BCC\Trust\Disputes\DTO\DisputeDetailDTO;
use BCC\Trust\Onchain\Repositories\GuardsReadFailures;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Owns `bcc_dispute_decisions`: who decided a dispute, when, how, and why.
 *
 * The row is both the record and the lock. A dispute gets a result only
 * through it (DisputeRepository::beginResolveTransaction() joins it, and
 * DisputeAdjudicator reads it again in its own transaction), and the UNIQUE
 * key on dispute_id means the first decision wins and is final.
 *
 * It is a table of its own, not an activity-log entry, because activity-log
 * rows are deleted after 90 days.
 *
 * Every read a decision depends on throws when it did not run: "no decision"
 * is an answer the callers act on. There is no method to change a decision; penalty_applied_at
 * and downvote_result record what was really carried out.
 */
final class DisputeDecisionRepository
{
    use GuardsReadFailures;

    private const COLUMNS = 'id, dispute_id, decided_by, decided_at, decision, vote_outcome, counted_voters, apply_penalty, penalty_applied_at, downvote_result, reason';

    public static function decisions_table(): string
    {
        return DB::table('dispute_decisions');
    }

    /**
     * Store the decision. Runs inside the caller's transaction, which holds
     * the lock on the dispute row.
     *
     * @param array{
     *     dispute_id: int,
     *     decided_by: int,
     *     decision: string,
     *     vote_outcome: string,
     *     counted_voters: int,
     *     weight_uphold: float,
     *     weight_reject: float,
     *     quorum_met: bool,
     *     apply_penalty: bool,
     *     reason: string,
     *     vote_active: bool,
     *     vote_type: int,
     *     vote_text_hash: string
     * } $decision
     * @return int the new row's id; 0 when the dispute already has a decision
     * @throws \RuntimeException when the row could not be written
     */
    public static function insert(array $decision): int
    {
        if (!\BCC\Trust\Core\Security\TransactionGuard::inside(__METHOD__)) {
            throw new \LogicException('DisputeDecisionRepository::insert() runs only inside TransactionManager::run().');
        }

        global $wpdb;

        $inserted = $wpdb->insert(self::decisions_table(), [
            'dispute_id'     => $decision['dispute_id'],
            'decided_by'     => $decision['decided_by'],
            'decided_at'     => gmdate('Y-m-d H:i:s'),
            'decision'       => $decision['decision'],
            'vote_outcome'   => $decision['vote_outcome'],
            'counted_voters' => $decision['counted_voters'],
            'weight_uphold'  => $decision['weight_uphold'],
            'weight_reject'  => $decision['weight_reject'],
            'quorum_met'     => $decision['quorum_met'] ? 1 : 0,
            'apply_penalty'  => $decision['apply_penalty'] ? 1 : 0,
            'reason'         => $decision['reason'],
            'vote_active'    => $decision['vote_active'] ? 1 : 0,
            'vote_type'      => $decision['vote_type'],
            'vote_text_hash' => $decision['vote_text_hash'],
        ], ['%d', '%d', '%s', '%s', '%s', '%d', '%f', '%f', '%d', '%d', '%s', '%d', '%d', '%s']);

        // Before insert_id: a failed insert can leave an earlier row's id there.
        if ($inserted === false) {
            $error = (string) $wpdb->last_error;
            if (stripos($error, 'Duplicate entry') !== false) {
                return 0;
            }
            throw new \RuntimeException('[bcc-disputes] the decision could not be stored: ' . $error);
        }

        $id = (int) $wpdb->insert_id;
        if ($id <= 0) {
            throw new \RuntimeException('[bcc-disputes] the decision could not be stored: no row id');
        }

        return $id;
    }

    /** @throws RepositoryReadFailure */
    public static function find(int $decisionId): ?DisputeDecisionDTO
    {
        return self::readOne('id', $decisionId, __FUNCTION__);
    }

    /** @throws RepositoryReadFailure */
    public static function findForDispute(int $disputeId): ?DisputeDecisionDTO
    {
        return self::readOne('dispute_id', $disputeId, __FUNCTION__);
    }

    /**
     * Decisions whose dispute still waits: the job that carries them out was
     * lost or did not start. Oldest first.
     *
     * @return list<int> decision ids
     * @throws RepositoryReadFailure
     */
    public static function listNotStarted(string $decidedBefore, int $limit): array
    {
        global $wpdb;
        $table    = self::decisions_table();
        $disputes = DisputeRepository::disputes_table();

        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT x.id FROM {$table} x
              INNER JOIN {$disputes} d ON d.id = x.dispute_id
              WHERE d.status = 'awaiting_staff' AND x.decided_at < %s
              ORDER BY x.id ASC
              LIMIT %d",
            $decidedBefore,
            $limit
        ), __FUNCTION__, true);

        return array_map(static fn (object $row): int => (int) ($row->id ?? 0), $rows);
    }

    /**
     * Which of these disputes ended with nothing left to remove or keep: the
     * downvote was already gone (DisputeDecisionDTO::DOWNVOTE_GONE). One read for
     * a whole list, and none when no dispute on it is finished.
     *
     * The only read here that answers a failure with "none" (logged): it adds
     * a detail to a list that shows the staff decision either way.
     *
     * @param list<DisputeDetailDTO> $disputes
     * @return array<int, true> dispute id => true
     */
    public static function downvoteGoneAmong(array $disputes): array
    {
        $ids = [];
        foreach ($disputes as $dispute) {
            if (in_array($dispute->status, DisputeStatus::STAFF_DECISIONS, true)) {
                $ids[] = $dispute->id;
            }
        }
        if ($ids === []) {
            return [];
        }

        global $wpdb;
        $table        = self::decisions_table();
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));

        try {
            $rows = self::runRead((string) $wpdb->prepare(
                "SELECT dispute_id FROM {$table}
                  WHERE dispute_id IN ({$placeholders}) AND downvote_result = %s
                  LIMIT %d",
                ...[...$ids, DisputeDecisionDTO::DOWNVOTE_GONE, count($ids)]
            ), __FUNCTION__, true);
        } catch (RepositoryReadFailure) {
            return [];
        }

        $gone = [];
        foreach ($rows as $row) {
            $gone[(int) ($row->dispute_id ?? 0)] = true;
        }

        return $gone;
    }

    /** The penalty was carried out. Runs in the penalty's own transaction. */
    public static function markPenaltyApplied(int $decisionId): void
    {
        self::record('penalty_applied_at', gmdate('Y-m-d H:i:s'), $decisionId);
    }

    /**
     * What happened to the downvote. Runs in the transaction that carries the
     * decision out.
     *
     * @param DisputeDecisionDTO::DOWNVOTE_* $result
     */
    public static function recordDownvoteResult(int $decisionId, string $result): void
    {
        self::record('downvote_result', $result, $decisionId);
    }

    /**
     * Delete the decisions of every dispute on a page. The caller deletes the
     * disputes afterwards, in the same transaction.
     *
     * @throws \RuntimeException when the delete failed
     */
    public static function deleteForPage(int $pageId): void
    {
        global $wpdb;
        $table    = self::decisions_table();
        $disputes = DisputeRepository::disputes_table();

        $deleted = $wpdb->query($wpdb->prepare(
            "DELETE x FROM {$table} x INNER JOIN {$disputes} d ON d.id = x.dispute_id WHERE d.page_id = %d",
            $pageId
        ));
        if ($deleted === false) {
            throw new \RuntimeException('[bcc-disputes] the decisions could not be deleted: ' . (string) $wpdb->last_error);
        }
    }

    /**
     * Written once: a value that is there stays.
     *
     * @param 'penalty_applied_at'|'downvote_result' $column
     * @throws \RuntimeException when the row could not be written
     */
    private static function record(string $column, string $value, int $decisionId): void
    {
        global $wpdb;
        $table = self::decisions_table();

        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET {$column} = %s WHERE id = %d AND {$column} IS NULL",
            $value,
            $decisionId
        ));
        if ($updated === false) {
            throw new \RuntimeException("[bcc-disputes] {$column} could not be stored: " . (string) $wpdb->last_error);
        }
    }

    /**
     * @param 'id'|'dispute_id' $key
     * @throws RepositoryReadFailure
     */
    private static function readOne(string $key, int $value, string $method): ?DisputeDecisionDTO
    {
        if ($value <= 0) {
            return null;
        }

        global $wpdb;
        $table = self::decisions_table();

        $row = self::runReadRow((string) $wpdb->prepare(
            'SELECT ' . self::COLUMNS . " FROM {$table} WHERE {$key} = %d LIMIT 1",
            $value
        ), $method, true);

        return $row === null ? null : self::hydrate((array) $row);
    }

    /** @param array<string, scalar|null> $row */
    private static function hydrate(array $row): DisputeDecisionDTO
    {
        return new DisputeDecisionDTO(
            id:                 RowAssert::requireDigitInt($row, 'id'),
            dispute_id:         RowAssert::requireDigitInt($row, 'dispute_id'),
            decided_by:         RowAssert::requireDigitInt($row, 'decided_by'),
            decided_at:         RowAssert::requireString($row, 'decided_at'),
            decision:           RowAssert::requireString($row, 'decision'),
            vote_outcome:       RowAssert::requireString($row, 'vote_outcome'),
            counted_voters:     RowAssert::requireDigitInt($row, 'counted_voters'),
            apply_penalty:      RowAssert::requireDigitInt($row, 'apply_penalty') === 1,
            penalty_applied_at: RowAssert::optString($row, 'penalty_applied_at'),
            downvote_result:    RowAssert::optString($row, 'downvote_result'),
            reason:             RowAssert::requireString($row, 'reason'),
        );
    }
}
