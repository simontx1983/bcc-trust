<?php
/**
 * OAuth link records (state and parked result), kept in user meta rows.
 *
 * Every read and write of these two keys goes through this class with raw
 * SQL, so the claim can be ONE conditional delete: user-meta functions are
 * not atomic, and two simultaneous requests must not both win.
 *
 * Keys are private (`_bcc_<provider>_link_state`, `_bcc_<provider>_link_pending`)
 * and nothing else reads them.
 *
 * @package BCC\Trust\Core\Repositories
 */

namespace BCC\Trust\Core\Repositories;

use BCC\Trust\Core\Exceptions\RepositoryException;

if (!defined('ABSPATH')) {
    exit;
}

final class OAuthLinkRepository
{
    /**
     * Replace the record for ($userId, $key) with $value.
     *
     * @throws RepositoryException on database failure
     */
    public function put(int $userId, string $key, string $value): void
    {
        global $wpdb;
        $table = $wpdb->usermeta;

        $this->delete($userId, $key);
        $result = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$table} (user_id, meta_key, meta_value) VALUES (%d, %s, %s)",
            $userId,
            $key,
            $value
        ));
        if ($result === false) {
            throw new RepositoryException('OAuthLinkRepository::put failed');
        }
    }

    /**
     * @return array{id:int, value:string}|null
     */
    public function get(int $userId, string $key): ?array
    {
        global $wpdb;
        $table = $wpdb->usermeta;

        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT umeta_id, meta_value FROM {$table} WHERE user_id = %d AND meta_key = %s ORDER BY umeta_id DESC LIMIT 1",
            $userId,
            $key
        ), ARRAY_A);
        if (!is_array($row) || !isset($row['umeta_id'], $row['meta_value'])) {
            return null;
        }
        return ['id' => (int) $row['umeta_id'], 'value' => (string) $row['meta_value']];
    }

    /**
     * Claim a record: ONE conditional delete that requires exactly one
     * affected row. The value is part of the condition, so a record that was
     * replaced or already claimed in between is not claimed. Two simultaneous
     * claims have exactly one winner.
     */
    public function claim(int $id, string $value): bool
    {
        global $wpdb;
        $table = $wpdb->usermeta;

        $affected = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$table} WHERE umeta_id = %d AND meta_value = %s",
            $id,
            $value
        ));
        return $affected === 1;
    }

    public function delete(int $userId, string $key): void
    {
        global $wpdb;
        $table = $wpdb->usermeta;

        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$table} WHERE user_id = %d AND meta_key = %s",
            $userId,
            $key
        ));
    }

    /**
     * Bounded scan for the daily purge.
     *
     * @param list<string> $keys
     * @return list<array{id:int, value:string}>
     */
    public function listByKeys(array $keys, int $limit): array
    {
        global $wpdb;
        $table = $wpdb->usermeta;

        if ($keys === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($keys), '%s'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT umeta_id, meta_value FROM {$table} WHERE meta_key IN ({$placeholders}) ORDER BY umeta_id ASC LIMIT %d",
            ...array_merge($keys, [$limit])
        ), ARRAY_A);
        if (!is_array($rows)) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['umeta_id'], $row['meta_value'])) {
                $out[] = ['id' => (int) $row['umeta_id'], 'value' => (string) $row['meta_value']];
            }
        }
        return $out;
    }
}
