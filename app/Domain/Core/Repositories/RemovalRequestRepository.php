<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Repositories;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Support\Encryption;
use BCC\Trust\Onchain\Repositories\GuardsReadFailures;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Read and write access to `bcc_removal_requests`.
 *
 * What was typed is encrypted before it reaches a statement and decrypted only
 * in here. Nothing that carries it reaches a log.
 *
 * Uncached: a row is written once and read by a job or by the people who
 * answer requests.
 *
 * @phpstan-type RemovalDetails array{place: string, words: string, contact: string, name: string}
 * @phpstan-type RemovalRow object{id: string, number: string, kind: string, good_faith: string, checked: string|null, received_at: string, taken_by: string, asked_by: string, asked_for: string, outcome: string, closed_by: string, closed_at: string|null}
 * @phpstan-type RemovalEntry array{client_key: string, number: string, kind: string, details: RemovalDetails, good_faith: bool, received_at: string}
 */
final class RemovalRequestRepository
{
    use GuardsReadFailures;

    /** Everything but what was typed. */
    private const COLUMNS = 'id, number, kind, good_faith, checked, received_at, taken_by, asked_by, asked_for, outcome, closed_by, closed_at';

    /**
     * Save one request. The same `client_key` again changes nothing and
     * answers the row that is already there.
     *
     * @param RemovalEntry $entry
     * @return array{id: int, number: string, created: bool}
     * @throws RepositoryException when it was not saved
     */
    public function add(#[\SensitiveParameter] array $entry): array
    {
        global $wpdb;

        try {
            $details = Encryption::encryptStrict(json_encode($entry['details'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } catch (\Throwable) {
            throw new RepositoryException('A removal request could not be encrypted.');
        }

        // One statement answers both "saved" and "already there": with
        // LAST_INSERT_ID(id) the existing row's id comes back as insert_id.
        $affected = $wpdb->query((string) $wpdb->prepare(
            'INSERT INTO ' . TableRegistry::removalRequests() . ' (client_key, number, kind, details, good_faith, received_at)
             VALUES (%s, %s, %s, %s, %d, %s)
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)',
            $entry['client_key'],
            $entry['number'],
            $entry['kind'],
            $details,
            $entry['good_faith'] ? 1 : 0,
            $entry['received_at']
        ));
        $id = $affected === false ? 0 : (int) $wpdb->insert_id;
        if ($id <= 0) {
            throw new RepositoryException('A removal request was not saved.');
        }
        if ((int) $affected === 1) {
            return ['id' => $id, 'number' => $entry['number'], 'created' => true];
        }

        return ['id' => $id, 'number' => $this->numberOf($id), 'created' => false];
    }

    /** What the bot check said. Not called when it could not be asked: the row stays NULL. */
    public function setChecked(int $id, bool $passed): void
    {
        global $wpdb;

        $wpdb->query((string) $wpdb->prepare(
            'UPDATE ' . TableRegistry::removalRequests() . ' SET checked = %d WHERE id = %d',
            $passed ? 1 : 0,
            $id
        ));
    }

    /**
     * What the confirmation needs, or null when there is none to send: it went
     * out already, or the row can't be decrypted.
     *
     * @return array{number: string, contact: string}|null
     * @throws RepositoryReadFailure when the read did not run
     */
    public function findToConfirm(int $id): ?array
    {
        global $wpdb;

        /** @var list<object{number: string, details: string}> $rows */
        $rows = self::runRead((string) $wpdb->prepare(
            'SELECT number, details FROM ' . TableRegistry::removalRequests() . '
              WHERE id = %d AND mailed_at IS NULL
              LIMIT 1',
            $id
        ), __FUNCTION__, true);
        if ($rows === []) {
            return null;
        }
        $details = self::decrypted($rows[0]->details);

        return $details === null ? null : ['number' => $rows[0]->number, 'contact' => $details['contact']];
    }

    /** Before the mail goes out. False when another worker has it. */
    public function takeForMail(int $id, string $at): bool
    {
        global $wpdb;

        return $wpdb->query((string) $wpdb->prepare(
            'UPDATE ' . TableRegistry::removalRequests() . ' SET mailed_at = %s WHERE id = %d AND mailed_at IS NULL',
            $at,
            $id
        )) === 1;
    }

    /** The mail did not go out, so the row doesn't say it did. */
    public function giveBackMail(int $id, string $at): void
    {
        global $wpdb;

        $wpdb->query((string) $wpdb->prepare(
            'UPDATE ' . TableRegistry::removalRequests() . ' SET mailed_at = NULL WHERE id = %d AND mailed_at = %s',
            $id,
            $at
        ));
    }

    /**
     * One page of requests, without anything that was typed: the open ones
     * oldest first, the closed ones newest first.
     *
     * @return list<RemovalRow>
     * @throws RepositoryReadFailure
     */
    public function page(bool $open, int $limit, int $offset): array
    {
        global $wpdb;

        /** @var list<RemovalRow> $rows */
        $rows = self::runRead((string) $wpdb->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ' . TableRegistry::removalRequests() . '
              WHERE closed_at IS ' . ($open ? 'NULL ORDER BY received_at, id' : 'NOT NULL ORDER BY closed_at DESC, id DESC') . '
              LIMIT %d OFFSET %d',
            $limit,
            $offset
        ), __FUNCTION__, true);

        return $rows;
    }

    /**
     * @return RemovalRow|null
     * @throws RepositoryReadFailure
     */
    public function find(int $id): ?object
    {
        global $wpdb;

        /** @var list<RemovalRow> $rows */
        $rows = self::runRead((string) $wpdb->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ' . TableRegistry::removalRequests() . ' WHERE id = %d LIMIT 1',
            $id
        ), __FUNCTION__, true);

        return $rows[0] ?? null;
    }

    /**
     * @return RemovalDetails|null null when it can't be decrypted
     * @throws RepositoryReadFailure
     */
    public function detailsOf(int $id): ?array
    {
        global $wpdb;

        /** @var list<object{details: string}> $rows */
        $rows = self::runRead((string) $wpdb->prepare(
            'SELECT details FROM ' . TableRegistry::removalRequests() . ' WHERE id = %d LIMIT 1',
            $id
        ), __FUNCTION__, true);

        return $rows === [] ? null : self::decrypted($rows[0]->details);
    }

    /**
     * "I have it". Whoever was first keeps it.
     *
     * @throws RepositoryException
     */
    public function take(int $id, int $userId, string $at): void
    {
        $this->write('UPDATE ' . TableRegistry::removalRequests() . ' SET taken_by = %d, taken_at = %s WHERE id = %d AND taken_by = 0', $userId, $at, $id);
    }

    /**
     * One of the two asks to close it with this outcome. From now on it rings
     * until the other one answers.
     *
     * @param int $askedBefore who had asked when the request was read, 0 = nobody
     * @return bool false when somebody has asked or closed it meanwhile
     * @throws RepositoryException
     */
    public function askToClose(int $id, string $outcome, int $userId, int $askedBefore): bool
    {
        return $this->write('UPDATE ' . TableRegistry::removalRequests() . ' SET asked_by = %d, asked_for = %s, rung_at = NULL WHERE id = %d AND asked_by = %d AND closed_at IS NULL', $userId, $outcome, $id, $askedBefore) === 1;
    }

    /**
     * A picture this request names is offline already, by a block that was made
     * for another one or by hand. The first such block stays.
     *
     * @throws RepositoryException
     */
    public function alsoNeeds(int $id, string $block): void
    {
        $this->write('UPDATE ' . TableRegistry::removalRequests() . " SET also_block = %s
              WHERE id = %d AND also_block = ''
                AND NOT EXISTS (SELECT 1 FROM " . TableRegistry::blockedFiles() . ' f WHERE f.block = %s AND f.request_id = %d)', $block, $id, $block, $id);
    }

    /** Which requests need a block. Takes the block twice. */
    public static function needsBlock(): string
    {
        return '(also_block = %s OR id IN (SELECT f.request_id FROM ' . TableRegistry::blockedFiles() . ' f WHERE f.block = %s))';
    }

    /**
     * A picture of this block comes back. Every closed request that needs it
     * is open again: nobody has it, so it rings. Where one person has asked to
     * close it, the other one must be asked anew.
     *
     * @throws RepositoryException
     */
    public function reopenAllWith(string $block): void
    {
        $this->write('UPDATE ' . TableRegistry::removalRequests() . " SET asked_for = '' WHERE closed_at IS NULL AND " . self::needsBlock(), $block, $block);
        $this->write('UPDATE ' . TableRegistry::removalRequests() . " SET outcome = '', closed_by = 0, closed_at = NULL, asked_by = 0, asked_for = '', taken_by = 0, taken_at = NULL, rung_at = NULL
              WHERE closed_at IS NOT NULL AND " . self::needsBlock(), $block, $block);
    }

    /**
     * @return bool false when it is closed already
     * @throws RepositoryException
     */
    public function close(int $id, string $outcome, int $userId, string $at): bool
    {
        return $this->write('UPDATE ' . TableRegistry::removalRequests() . ' SET outcome = %s, closed_by = %d, closed_at = %s WHERE id = %d AND closed_at IS NULL', $outcome, $userId, $at, $id) === 1;
    }

    /**
     * What the alerts need to know.
     *
     * A request waits while nobody has it, while one person has asked
     * the other one to close it, and from $lateHours after it came until it is closed. A test has
     * no time.
     *
     * @return array{waiting: int, unrung: int, late: int, oldest: string|null, last_rung: string|null, last_id: int}
     *         unrung = no alert has named it yet, or none since it is late,
     *         oldest = the first that nobody has or that was received before $overBefore,
     *         last_id = the newest that waits
     * @throws RepositoryReadFailure
     */
    public function toRing(int $lateHours, string $now, string $overBefore): array
    {
        global $wpdb;
        $table = TableRegistry::removalRequests();
        $waits = '(taken_by = 0 OR asked_by <> 0 OR late)';

        /** @var list<object{waiting: string, unrung: string, late: string, oldest: string|null, last_rung: string|null, last_id: string|null}> $rows */
        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT COALESCE(SUM({$waits}), 0) AS waiting,
                    COALESCE(SUM({$waits} AND (rung_at IS NULL OR (late AND rung_at < late_at))), 0) AS unrung,
                    COALESCE(SUM(late), 0) AS late,
                    MIN(CASE WHEN taken_by = 0 OR (late AND received_at <= %s) THEN received_at END) AS oldest,
                    (SELECT MAX(rung_at) FROM {$table}) AS last_rung,
                    MAX(CASE WHEN {$waits} THEN id END) AS last_id
               FROM (SELECT id, received_at, rung_at, taken_by, asked_by,
                            received_at + INTERVAL %d HOUR AS late_at,
                            (received_at + INTERVAL %d HOUR <= %s AND kind <> 'test') AS late
                       FROM {$table}
                      WHERE closed_at IS NULL) AS still_open",
            $overBefore,
            $lateHours,
            $lateHours,
            $now
        ), __FUNCTION__, true);

        return [
            'waiting'   => (int) ($rows[0]->waiting ?? 0),
            'unrung'    => (int) ($rows[0]->unrung ?? 0),
            'late'      => (int) ($rows[0]->late ?? 0),
            'oldest'    => $rows[0]->oldest ?? null,
            'last_rung' => $rows[0]->last_rung ?? null,
            'last_id'   => (int) ($rows[0]->last_id ?? 0),
        ];
    }

    /**
     * One that came in while the alert went out has not been rung for.
     *
     * @throws RepositoryException
     */
    public function markRung(int $lastId, string $at): void
    {
        $this->write('UPDATE ' . TableRegistry::removalRequests() . ' SET rung_at = %s WHERE id <= %d AND closed_at IS NULL', $at, $lastId);
    }

    /** @throws RepositoryException */
    private function write(string $sql, int|string ...$values): int
    {
        global $wpdb;

        $changed = $wpdb->query((string) $wpdb->prepare($sql, ...$values));

        return $changed === false ? throw new RepositoryException('A removal request could not be changed.') : (int) $changed;
    }

    /**
     * @return array{place: string, words: string, contact: string, name: string}|null null when it can't be read
     */
    private static function decrypted(string $stored): ?array
    {
        $details = json_decode(Encryption::decrypt($stored), true);
        if (!is_array($details)) {
            return null;
        }
        $part = static fn (string $name): string => is_string($details[$name] ?? null) ? $details[$name] : '';

        return ['place' => $part('place'), 'words' => $part('words'), 'contact' => $part('contact'), 'name' => $part('name')];
    }

    /** @throws RepositoryException */
    private function numberOf(int $id): string
    {
        global $wpdb;

        try {
            /** @var list<object{number: string}> $rows */
            $rows = self::runRead((string) $wpdb->prepare(
                'SELECT number FROM ' . TableRegistry::removalRequests() . ' WHERE id = %d LIMIT 1',
                $id
            ), __FUNCTION__, true);
        } catch (RepositoryReadFailure) {
            $rows = [];
        }

        return $rows[0]->number ?? throw new RepositoryException('A removal request could not be read back.');
    }
}
