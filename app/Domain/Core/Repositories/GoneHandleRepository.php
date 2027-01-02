<?php
/**
 * The list of handles that belonged to deleted accounts
 * (`wp_bcc_gone_handles`: one fingerprint per row, nothing else).
 *
 * UNCACHED on purpose: one primary-key read, only when somebody picks a
 * handle, and a stale "not on the list" would hand the handle out.
 *
 * A read that did not run throws; the caller must not take it for "not on
 * the list". A table that doesn't exist yet (a request that arrives before
 * the schema step of a deploy) is created once per request, and the
 * statement runs again.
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

class GoneHandleRepository
{
    use GuardsReadFailures;
    use CreatesMissingTable;

    private const CREATOR = 'bcc_trust_create_gone_handles_table';

    /** Far above what one member can hold: a handle changes at most once in seven days. */
    private const HANDLES_CAP = 1000;

    /**
     * Is this fingerprint on the list?
     *
     * @throws RepositoryReadFailure when the read did not run
     */
    public function has(string $fingerprint): bool
    {
        global $wpdb;

        $sql = (string) $wpdb->prepare(
            'SELECT fingerprint FROM ' . TableRegistry::goneHandles() . ' WHERE fingerprint = %s LIMIT 1',
            $fingerprint
        );

        try {
            return self::runRead($sql, __FUNCTION__, true) !== [];
        } catch (RepositoryReadFailure $e) {
            if (!self::createMissingTable($e->dbError(), self::CREATOR)) {
                throw $e;
            }
        }

        return self::runRead($sql, __FUNCTION__, true) !== [];
    }

    /**
     * Add fingerprints; one already there stays as it is. Tried twice.
     *
     * @param  list<string> $fingerprints
     * @return bool false when they could not be written
     */
    public function add(array $fingerprints): bool
    {
        if ($fingerprints === []) {
            return true;
        }

        global $wpdb;

        $sql = (string) $wpdb->prepare(
            'INSERT IGNORE INTO ' . TableRegistry::goneHandles() . ' (fingerprint) VALUES '
                . implode(', ', array_fill(0, count($fingerprints), '(%s)')),
            ...$fingerprints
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
     * Take fingerprints off again: the account they belong to was not
     * deleted after all.
     *
     * @param  list<string> $fingerprints
     * @return bool false when they could not be removed
     */
    public function remove(array $fingerprints): bool
    {
        if ($fingerprints === []) {
            return true;
        }

        global $wpdb;

        return $wpdb->query($wpdb->prepare(
            'DELETE FROM ' . TableRegistry::goneHandles() . ' WHERE fingerprint IN ('
                . implode(', ', array_fill(0, count($fingerprints), '%s')) . ')',
            ...$fingerprints
        )) !== false;
    }

    /**
     * The handles a member holds or held: the current one and every retired
     * one, as stored.
     *
     * @return list<string>
     * @throws RepositoryReadFailure when the read did not run
     */
    public function handlesOf(int $userId, string $currentKey, string $retiredKey): array
    {
        global $wpdb;

        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->usermeta}
              WHERE user_id = %d AND meta_key IN (%s, %s)
              ORDER BY umeta_id ASC
              LIMIT " . self::HANDLES_CAP,
            $userId,
            $currentKey,
            $retiredKey
        ), __FUNCTION__, true);

        $handles = [];
        foreach ($rows as $row) {
            $handles[] = (string) ($row->meta_value ?? '');
        }

        return $handles;
    }
}
