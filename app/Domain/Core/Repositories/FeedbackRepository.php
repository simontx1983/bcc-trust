<?php
/**
 * Feedback Repository: read/write access to `bcc_feedback`.
 *
 * What a member typed may hold something private by mistake. So no statement
 * that carries it may reach a log: add() keeps wpdb from printing the failed
 * query, and what it throws names no value and no database error.
 *
 * Uncached: rows are written once and read by a background job or by staff.
 *
 * @package BCC\Trust\Core\Repositories
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Repositories;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Onchain\Repositories\GuardsReadFailures;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type FeedbackEntry array{
 *     user_id: int,
 *     client_key: string,
 *     kind: string,
 *     message: string,
 *     follow_up: string|null,
 *     may_message: int,
 *     page_kind: string,
 *     page_path: string|null,
 *     device: string|null,
 *     browser: string|null,
 *     browser_version: int|null,
 *     window_width: int|null,
 *     window_height: int|null,
 *     theme: string|null,
 *     site_version: string|null,
 *     runs_validator_page: int|null,
 *     sent_at: string
 * }
 * @phpstan-type FeedbackRow object{
 *     id: numeric-string,
 *     user_id: numeric-string,
 *     kind: string,
 *     message: string,
 *     follow_up: string|null,
 *     may_message: numeric-string,
 *     page_kind: string,
 *     page_path: string|null,
 *     device: string|null,
 *     browser: string|null,
 *     browser_version: numeric-string|null,
 *     window_width: numeric-string|null,
 *     window_height: numeric-string|null,
 *     theme: string|null,
 *     site_version: string|null,
 *     runs_validator_page: numeric-string|null,
 *     sent_at: string,
 *     mailed_at: string|null,
 *     done_at: string|null
 * }
 */
final class FeedbackRepository
{
    use GuardsReadFailures;

    /** A row is deleted this many months after it was sent, done or not. */
    public const KEEP_MONTHS = 12;

    /** What add() writes, and how. */
    private const WRITE_FORMATS = [
        'user_id'             => '%d',
        'client_key'          => '%s',
        'kind'                => '%s',
        'message'             => '%s',
        'follow_up'           => '%s',
        'may_message'         => '%d',
        'page_kind'           => '%s',
        'page_path'           => '%s',
        'device'              => '%s',
        'browser'             => '%s',
        'browser_version'     => '%d',
        'window_width'        => '%d',
        'window_height'       => '%d',
        'theme'               => '%s',
        'site_version'        => '%s',
        'runs_validator_page' => '%d',
        'sent_at'             => '%s',
    ];

    private const CLEANUP_BATCH       = 1000;
    private const CLEANUP_MAX_BATCHES = 20;

    /**
     * Save one message. The same member and `client_key` again changes nothing
     * and answers the row that is already there.
     *
     * @param FeedbackEntry $entry
     * @return array{id: int, created: bool}
     * @throws RepositoryException when it was not saved
     */
    public function add(#[\SensitiveParameter] array $entry): array
    {
        global $wpdb;

        $places = [];
        $values = [];
        foreach (self::WRITE_FORMATS as $column => $format) {
            $value = $entry[$column];
            if ($value === null) {
                $places[] = 'NULL';
                continue;
            }
            $places[] = $format;
            $values[] = $value;
        }

        // One statement answers both "saved" and "already there": with
        // LAST_INSERT_ID(id) the existing row's id comes back as insert_id.
        $sql = (string) $wpdb->prepare(
            'INSERT INTO ' . TableRegistry::feedback()
                . ' (' . implode(', ', array_keys(self::WRITE_FORMATS)) . ')'
                . ' VALUES (' . implode(', ', $places) . ')'
                . ' ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)',
            ...$values
        );

        // wpdb writes a failed statement to the error log in full unless told not to.
        $printed = $wpdb->suppress_errors(true);
        try {
            $affected = $wpdb->query($sql);
        } finally {
            $wpdb->suppress_errors($printed);
        }

        $id = $affected === false ? 0 : (int) $wpdb->insert_id;
        if ($id <= 0) {
            // The database's own sentence can quote the text, and wpdb keeps
            // it for whoever looks at last_error next.
            $wpdb->last_error = '';

            throw new RepositoryException('Feedback was not saved.');
        }

        return ['id' => $id, 'created' => (int) $affected === 1];
    }

    /**
     * Is this message here already?
     *
     * @throws RepositoryReadFailure when the read did not run
     */
    public function has(int $userId, string $clientKey): bool
    {
        global $wpdb;

        return self::runRead((string) $wpdb->prepare(
            'SELECT id FROM ' . TableRegistry::feedback() . ' WHERE user_id = %d AND client_key = %s LIMIT 1',
            $userId,
            $clientKey
        ), __FUNCTION__, true) !== [];
    }

    /**
     * What the mail to the team needs, or null when there is nothing to send:
     * it was mailed already, the row is gone, or its member is.
     *
     * @return object{
     *     id: numeric-string,
     *     kind: string,
     *     message: string,
     *     follow_up: string|null,
     *     page_kind: string,
     *     page_path: string|null
     * }|null
     * @throws RepositoryReadFailure when the read did not run
     */
    public function findToMail(int $id): ?object
    {
        global $wpdb;

        /** @var list<object{id: numeric-string, kind: string, message: string, follow_up: string|null, page_kind: string, page_path: string|null}> $rows */
        $rows = self::runRead((string) $wpdb->prepare(
            'SELECT f.id, f.kind, f.message, f.follow_up, f.page_kind, f.page_path
               FROM ' . TableRegistry::feedback() . " f
              INNER JOIN {$wpdb->users} u ON u.ID = f.user_id
              WHERE f.id = %d
                AND f.mailed_at IS NULL
              LIMIT 1",
            $id
        ), __FUNCTION__, true);

        return $rows[0] ?? null;
    }

    /**
     * Mark a row as mailed, before the mail goes out. False when another
     * worker has it, or the row is gone.
     */
    public function takeForMail(int $id, string $at): bool
    {
        global $wpdb;

        return $wpdb->query((string) $wpdb->prepare(
            'UPDATE ' . TableRegistry::feedback() . ' SET mailed_at = %s WHERE id = %d AND mailed_at IS NULL',
            $at,
            $id
        )) === 1;
    }

    /** The mail did not go out: the row waits again. */
    public function giveBackMail(int $id, string $at): void
    {
        global $wpdb;

        $wpdb->query((string) $wpdb->prepare(
            'UPDATE ' . TableRegistry::feedback() . ' SET mailed_at = NULL WHERE id = %d AND mailed_at = %s',
            $id,
            $at
        ));
    }

    /** @throws RepositoryReadFailure when the read did not run */
    public function countMailedSince(string $since): int
    {
        global $wpdb;

        return self::count((string) $wpdb->prepare(
            'SELECT COUNT(*) AS n FROM ' . TableRegistry::feedback() . ' WHERE mailed_at >= %s',
            $since
        ), __FUNCTION__);
    }

    /**
     * Rows sent since then that no mail went out for, oldest first.
     *
     * @return list<int>
     * @throws RepositoryReadFailure when the read did not run
     */
    public function idsNotMailedSince(string $since, int $limit): array
    {
        global $wpdb;

        /** @var list<object{id: numeric-string}> $rows */
        $rows = self::runRead((string) $wpdb->prepare(
            'SELECT id FROM ' . TableRegistry::feedback() . ' WHERE sent_at >= %s AND mailed_at IS NULL ORDER BY id ASC LIMIT %d',
            $since,
            max(1, min(100, $limit))
        ), __FUNCTION__, true);

        return array_map(static fn (object $row): int => (int) $row->id, $rows);
    }

    /**
     * One page of the staff list, newest first.
     *
     * @param string    $kind '' = every kind
     * @param bool|null $done null = both
     * @return list<FeedbackRow>
     * @throws RepositoryReadFailure when the read did not run
     */
    public function listForStaff(string $kind, ?bool $done, int $limit, int $offset): array
    {
        global $wpdb;

        [$where, $values] = self::filter($kind, $done);

        /** @var list<FeedbackRow> $rows */
        $rows = self::runRead((string) $wpdb->prepare(
            'SELECT id, user_id, kind, message, follow_up, may_message, page_kind, page_path, device, browser,
                    browser_version, window_width, window_height, theme, site_version, runs_validator_page,
                    sent_at, mailed_at, done_at
               FROM ' . TableRegistry::feedback() . "
              WHERE {$where}
              ORDER BY id DESC
              LIMIT %d OFFSET %d",
            ...[...$values, max(1, min(100, $limit)), max(0, $offset)]
        ), __FUNCTION__, true);

        return $rows;
    }

    /** @throws RepositoryReadFailure when the read did not run */
    public function countForStaff(string $kind, ?bool $done): int
    {
        global $wpdb;

        [$where, $values] = self::filter($kind, $done);

        return self::count((string) $wpdb->prepare(
            'SELECT COUNT(*) AS n FROM ' . TableRegistry::feedback() . " WHERE {$where}",
            ...$values
        ), __FUNCTION__);
    }

    /**
     * How much came in per kind of page and kind of feedback, and how much of
     * it is not done. One row per pair, so a few dozen at most.
     *
     * @return list<object{page_kind: string, kind: string, total: numeric-string, open: numeric-string}>
     * @throws RepositoryReadFailure when the read did not run
     */
    public function countsPerPageAndKind(): array
    {
        /** @var list<object{page_kind: string, kind: string, total: numeric-string, open: numeric-string}> $rows */
        $rows = self::runRead(
            'SELECT page_kind, kind, COUNT(*) AS total, SUM(done_at IS NULL) AS open
               FROM ' . TableRegistry::feedback() . '
              GROUP BY page_kind, kind
              LIMIT 500',
            __FUNCTION__,
            true
        );

        return $rows;
    }

    /** Staff mark one entry as done, or open it again. False when nothing changed. */
    public function setDone(int $id, bool $done, int $staffId): bool
    {
        global $wpdb;

        $table = TableRegistry::feedback();
        $sql   = $done
            ? $wpdb->prepare("UPDATE {$table} SET done_at = UTC_TIMESTAMP(), done_by = %d WHERE id = %d AND done_at IS NULL", $staffId, $id)
            : $wpdb->prepare("UPDATE {$table} SET done_at = NULL, done_by = NULL WHERE id = %d", $id);

        return $wpdb->query((string) $sql) === 1;
    }

    /** Staff delete one entry. False when nothing was deleted. */
    public function delete(int $id): bool
    {
        global $wpdb;

        return $wpdb->delete(TableRegistry::feedback(), ['id' => $id], ['%d']) === 1;
    }

    /** Delete everything one member sent. False when it could not be done. */
    public function deleteForMember(int $userId): bool
    {
        global $wpdb;

        return $wpdb->delete(TableRegistry::feedback(), ['user_id' => $userId], ['%d']) !== false;
    }

    /**
     * Daily clean-up, in batches: rows older than KEEP_MONTHS, and rows whose
     * member no longer has an account.
     *
     * @return int rows deleted
     */
    public function cleanUp(): int
    {
        global $wpdb;

        $table  = TableRegistry::feedback();
        $cutoff = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('-' . self::KEEP_MONTHS . ' months')
            ->format('Y-m-d H:i:s');

        return self::deleteInBatches((string) $wpdb->prepare(
            "DELETE FROM {$table} WHERE sent_at < %s LIMIT %d",
            $cutoff,
            self::CLEANUP_BATCH
        ), 'old') + self::deleteInBatches((string) $wpdb->prepare(
            "DELETE FROM {$table}
              WHERE NOT EXISTS (SELECT 1 FROM {$wpdb->users} u WHERE u.ID = {$table}.user_id)
              LIMIT %d",
            self::CLEANUP_BATCH
        ), 'without an account');
    }

    /** @return array{string, list<int|string>} a WHERE with placeholders, never without one */
    private static function filter(string $kind, ?bool $done): array
    {
        $where  = 'id > %d';
        $values = [0];
        if ($kind !== '') {
            $where   .= ' AND kind = %s';
            $values[] = $kind;
        }
        if ($done !== null) {
            $where .= $done ? ' AND done_at IS NOT NULL' : ' AND done_at IS NULL';
        }

        return [$where, $values];
    }

    /** @throws RepositoryReadFailure when the read did not run */
    private static function count(string $sql, string $method): int
    {
        /** @var list<object{n: numeric-string}> $rows */
        $rows = self::runRead($sql, $method, true);

        return (int) ($rows[0]->n ?? 0);
    }

    private static function deleteInBatches(string $sql, string $which): int
    {
        global $wpdb;

        $total = 0;
        for ($i = 0; $i < self::CLEANUP_MAX_BATCHES; $i++) {
            $deleted = $wpdb->query($sql);
            if ($deleted === false) {
                Logger::error('[bcc-trust] feedback clean-up failed', [
                    'rows'     => $which,
                    'deleted'  => $total,
                    'db_error' => $wpdb->last_error,
                ]);
                break;
            }
            $total += (int) $deleted;
            if ((int) $deleted < self::CLEANUP_BATCH) {
                break;
            }
        }

        return $total;
    }
}
