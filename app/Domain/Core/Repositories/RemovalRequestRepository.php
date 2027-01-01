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
 * @phpstan-type RemovalEntry array{client_key: string, number: string, kind: string, details: RemovalDetails, good_faith: bool, received_at: string}
 */
final class RemovalRequestRepository
{
    use GuardsReadFailures;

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
