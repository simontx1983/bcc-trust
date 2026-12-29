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
            throw new RepositoryException('Feedback was not saved.');
        }

        return ['id' => $id, 'created' => (int) $affected === 1];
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
