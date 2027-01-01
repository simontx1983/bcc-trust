<?php
/**
 * The to-do rows of deleted members (`wp_bcc_member_erasures`), and the two
 * statements the erasure runs on other tables by name: a batched delete of
 * one member's rows, and "does this account still exist".
 *
 * UNCACHED on purpose: the job reads it once a minute and must see what the
 * last run left.
 *
 * Times are UTC, `Y-m-d H:i:s`. A read that did not run throws; the caller
 * must not take it for "nothing to do" or "the account is gone".
 *
 * @package BCC\Trust\Core\Repositories
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Repositories;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Onchain\Repositories\GuardsReadFailures;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type ErasureRow array{user_id: int, requested_at: string, started_by: string, was_staff: bool, open_steps: array<string, string>, tries: int, next_run_at: string|null}
 */
class MemberErasureRepository
{
    use GuardsReadFailures;
    use CreatesMissingTable;

    private const CREATOR = 'bcc_trust_create_member_erasures_table';

    private const COLUMNS = 'user_id, requested_at, started_by, was_staff, open_steps, tries, next_run_at';

    /**
     * Write the row of a deletion that starts now. A row left by an earlier
     * try is taken over, with a new date. Tried twice.
     *
     * @param array<string, string> $openSteps step => last answer
     * @return bool false when it could not be written
     */
    public function open(int $userId, string $requestedAt, string $startedBy, bool $wasStaff, array $openSteps, string $nextRunAt): bool
    {
        global $wpdb;

        $sql = (string) $wpdb->prepare(
            'INSERT INTO ' . TableRegistry::memberErasures() . '
                (user_id, requested_at, started_by, was_staff, open_steps, tries, next_run_at)
             VALUES (%d, %s, %s, %d, %s, 0, %s)
             ON DUPLICATE KEY UPDATE
                requested_at = VALUES(requested_at), started_by = VALUES(started_by),
                was_staff = VALUES(was_staff), open_steps = VALUES(open_steps),
                tries = 0, next_run_at = VALUES(next_run_at)',
            $userId,
            $requestedAt,
            $startedBy,
            $wasStaff ? 1 : 0,
            self::encode($openSteps),
            $nextRunAt
        );

        foreach ([1, 2] as $try) {
            if ($wpdb->query($sql) !== false) {
                return true;
            }
            if ($try === 1) {
                self::createMissingTable(self::lastReadError(), self::CREATOR);
            }
        }

        return false;
    }

    /**
     * Rows with work left, the soonest first, due or not. The job's one
     * query; idx_next_run serves both the filter and the order.
     *
     * @return list<ErasureRow>
     * @throws RepositoryReadFailure when the read did not run
     */
    public function soonest(int $limit): array
    {
        global $wpdb;

        $sql = (string) $wpdb->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ' . TableRegistry::memberErasures() . '
              WHERE next_run_at IS NOT NULL
              ORDER BY next_run_at ASC
              LIMIT %d',
            max(1, min(200, $limit))
        );

        try {
            $rows = self::runRead($sql, __FUNCTION__, true);
        } catch (RepositoryReadFailure $e) {
            if (!self::createMissingTable($e->dbError(), self::CREATOR)) {
                throw $e;
            }
            $rows = self::runRead($sql, __FUNCTION__, true);
        }

        return array_map([self::class, 'toRow'], $rows);
    }

    /**
     * @return ErasureRow|null
     * @throws RepositoryReadFailure when the read did not run
     */
    public function find(int $userId): ?array
    {
        global $wpdb;

        $row = self::runReadRow((string) $wpdb->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ' . TableRegistry::memberErasures() . ' WHERE user_id = %d LIMIT 1',
            $userId
        ), __FUNCTION__, true);

        return $row === null ? null : self::toRow($row);
    }

    /**
     * Store where the work stands. $nextRunAt null: nothing is open.
     *
     * @param array<string, string> $openSteps
     */
    public function save(int $userId, array $openSteps, int $tries, ?string $nextRunAt): bool
    {
        global $wpdb;

        return $wpdb->update(
            TableRegistry::memberErasures(),
            ['open_steps' => self::encode($openSteps), 'tries' => min(65535, $tries), 'next_run_at' => $nextRunAt],
            ['user_id' => $userId],
            ['%s', '%d', '%s'],
            ['%d']
        ) !== false;
    }

    /** Remove the row: the account was not deleted after all. */
    public function remove(int $userId): bool
    {
        global $wpdb;

        return $wpdb->delete(TableRegistry::memberErasures(), ['user_id' => $userId], ['%d']) !== false;
    }

    /**
     * How many members still have work open, how many of them keep failing,
     * and how many have been open since before $overdueBefore.
     *
     * @return array{open: int, failing: int, overdue: int}
     * @throws RepositoryReadFailure when the read did not run
     */
    public function counters(int $failingFrom, string $overdueBefore): array
    {
        global $wpdb;

        $row = self::runReadRow((string) $wpdb->prepare(
            'SELECT COUNT(*) AS open_rows, COALESCE(SUM(tries >= %d), 0) AS failing_rows,
                    COALESCE(SUM(requested_at < %s), 0) AS overdue_rows
               FROM ' . TableRegistry::memberErasures() . '
              WHERE next_run_at IS NOT NULL',
            $failingFrom,
            $overdueBefore
        ), __FUNCTION__, true);

        return [
            'open'    => (int) ($row->open_rows ?? 0),
            'failing' => (int) ($row->failing_rows ?? 0),
            'overdue' => (int) ($row->overdue_rows ?? 0),
        ];
    }

    /**
     * Read from the table itself: a cached user must not stand in for one
     * that is gone.
     *
     * @throws RepositoryReadFailure when the read did not run
     */
    public function accountExists(int $userId): bool
    {
        global $wpdb;

        return self::runRead((string) $wpdb->prepare(
            "SELECT ID FROM {$wpdb->users} WHERE ID = %d LIMIT 1",
            $userId
        ), __FUNCTION__, true) !== [];
    }

    /**
     * Has the account its handle ($handleKey) and its role? Both are rows
     * WordPress deletes before the account itself.
     *
     * @throws RepositoryReadFailure when the read did not run
     */
    public function isComplete(int $userId, string $handleKey): bool
    {
        global $wpdb;

        return (int) self::runReadVar((string) $wpdb->prepare(
            "SELECT COUNT(DISTINCT meta_key) FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key IN (%s, %s)",
            $userId,
            $handleKey,
            $wpdb->prefix . 'capabilities'
        ), __FUNCTION__, true) === 2;
    }

    /**
     * Delete one batch of the rows in which $column holds this number: the
     * member's, or that of their own score page.
     *
     * $table and $column come from MemberErasureSteps only, never from input.
     *
     * @return int|null rows deleted (fewer than $limit: none are left), or
     *                  null when the statement did not run
     */
    public function deleteBatch(string $table, string $column, int $number, int $limit): ?int
    {
        global $wpdb;

        $deleted = $wpdb->query($wpdb->prepare(
            "DELETE FROM `{$table}` WHERE `{$column}` = %d LIMIT %d",
            $number,
            $limit
        ));

        return is_int($deleted) ? $deleted : null;
    }

    /** The last known state of the member's own profile, kept to notice a change. */
    public function deleteDivergenceRow(int $userId): bool
    {
        global $wpdb;

        return $wpdb->delete(
            TableRegistry::targetDivergenceState(),
            ['target_kind' => 'user_profile', 'target_id' => $userId],
            ['%s', '%d']
        ) !== false;
    }

    /** @throws RepositoryReadFailure when the read did not run */
    public function countRows(string $table, string $column, int $number): int
    {
        global $wpdb;

        return (int) self::runReadVar((string) $wpdb->prepare(
            "SELECT COUNT(*) FROM `{$table}` WHERE `{$column}` = %d",
            $number
        ), __FUNCTION__, true);
    }

    /** @param array<string, string> $openSteps */
    private static function encode(array $openSteps): string
    {
        return (string) json_encode((object) $openSteps);
    }

    /** @return ErasureRow */
    private static function toRow(object $row): array
    {
        $steps   = [];
        $decoded = json_decode((string) ($row->open_steps ?? ''), true);
        foreach (is_array($decoded) ? $decoded : [] as $step => $answer) {
            $steps[(string) $step] = is_string($answer) ? $answer : '';
        }

        return [
            'user_id'      => (int) ($row->user_id ?? 0),
            'requested_at' => (string) ($row->requested_at ?? ''),
            'started_by'   => (string) ($row->started_by ?? ''),
            'was_staff'    => (int) ($row->was_staff ?? 0) === 1,
            'open_steps'   => $steps,
            'tries'        => (int) ($row->tries ?? 0),
            'next_run_at'  => isset($row->next_run_at) ? (string) $row->next_run_at : null,
        ];
    }
}
