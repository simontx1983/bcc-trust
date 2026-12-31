<?php
/**
 * The codes of the page "Do not contact me again"
 * (`wp_bcc_no_more_messages`: a code and a time per row, nothing else).
 *
 * UNCACHED on purpose: one indexed read per press, and an answer from a
 * cache could say "saved" about a code that is not.
 *
 * Every read throws when it did not run; "nothing found" is never a guess.
 * Database errors are not printed by wpdb, because it prints the whole
 * statement and that holds the code.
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

class NoMoreMessagesRepository
{
    use GuardsReadFailures;

    /** @throws RepositoryReadFailure when the read did not run */
    public function has(string $code): bool
    {
        global $wpdb;

        return $this->read((string) $wpdb->prepare(
            'SELECT id FROM ' . TableRegistry::noMoreMessages() . ' WHERE code = %s LIMIT 1',
            $code
        ), __FUNCTION__) !== [];
    }

    /**
     * The number of the newest row, 0 without rows. It stands for "how many
     * codes": rows are only added, so it is that count or a little more, and
     * the database finds it without reading the table. Rows somebody deletes
     * by hand still count.
     *
     * @throws RepositoryReadFailure when the read did not run
     */
    public function highestId(): int
    {
        $rows = $this->read('SELECT MAX(id) AS highest FROM ' . TableRegistry::noMoreMessages(), __FUNCTION__);

        return (int) ($rows[0]->highest ?? 0);
    }

    /**
     * Save a code. One that is already there keeps its first time.
     *
     * @return bool false when it could not be written
     */
    public function add(string $code, string $utcTime): bool
    {
        global $wpdb;

        // Not INSERT IGNORE: that one also hides errors that are no duplicate.
        $sql = (string) $wpdb->prepare(
            'INSERT INTO ' . TableRegistry::noMoreMessages() . ' (code, created_at) VALUES (%s, %s)
             ON DUPLICATE KEY UPDATE code = code',
            $code,
            $utcTime
        );

        $printed = $wpdb->suppress_errors(true);
        $written = $wpdb->query($sql);
        $wpdb->suppress_errors($printed);

        return $written !== false;
    }

    /**
     * Rows after $afterId, in the order they were saved.
     *
     * @return list<array{id: int, code: string, created_at: string}>
     * @throws RepositoryReadFailure when the read did not run
     */
    public function after(int $afterId, int $limit): array
    {
        global $wpdb;

        $rows = $this->read((string) $wpdb->prepare(
            'SELECT id, code, created_at FROM ' . TableRegistry::noMoreMessages()
                . ' WHERE id > %d ORDER BY id ASC LIMIT %d',
            $afterId,
            $limit
        ), __FUNCTION__);

        return array_map(static fn (object $row): array => [
            'id'         => (int) ($row->id ?? 0),
            'code'       => (string) ($row->code ?? ''),
            'created_at' => (string) ($row->created_at ?? ''),
        ], $rows);
    }

    /**
     * @return list<object>
     * @throws RepositoryReadFailure
     */
    private function read(string $sql, string $method): array
    {
        global $wpdb;

        $printed = $wpdb->suppress_errors(true);
        try {
            return self::runRead($sql, $method, true);
        } finally {
            $wpdb->suppress_errors($printed);
        }
    }
}
