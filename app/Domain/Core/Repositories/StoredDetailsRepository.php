<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Repositories;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Onchain\Repositories\ClaimHoldRepository;
use BCC\Trust\Onchain\Repositories\GuardsReadFailures;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * What is stored past its end date, for {@see \BCC\Trust\Core\Services\RetentionLimits}
 * and {@see \BCC\Trust\Core\CLI\RetentionCommand}.
 *
 * Every read that did not run throws: "could not look" is never "nothing there".
 */
final class StoredDetailsRepository
{
    use GuardsReadFailures;

    /** What the browser said about itself at the last device check. Stored until 2027, never read. */
    public const DEVICE_DETAILS_KEY = 'bcc_last_fingerprint_data';

    /**
     * Members whose device details from before are still stored.
     *
     * @throws RepositoryReadFailure
     */
    public function countDeviceDetails(): int
    {
        global $wpdb;

        return (int) self::runReadVar($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key = %s",
            self::DEVICE_DETAILS_KEY
        ), __FUNCTION__, true);
    }

    /** Delete all of them. Nothing writes or reads them any more; count again to see that they are gone. */
    public function deleteDeviceDetails(): void
    {
        delete_metadata('user', 0, self::DEVICE_DETAILS_KEY, '', true);
    }

    /**
     * Reviews made before $before (site time, {@see \BCC\Trust\Core\Support\SiteClock}) that still hold an IP address.
     *
     * @return array{count: int, oldest: string|null}
     * @throws RepositoryReadFailure
     */
    public function reviewAddresses(string $before): array
    {
        global $wpdb;

        return self::countAndOldest($wpdb->prepare(
            'SELECT COUNT(*) AS found, MIN(created_at) AS oldest FROM ' . TableRegistry::votes() . '
              WHERE ip_address IS NOT NULL AND created_at < %s',
            $before
        ), __FUNCTION__);
    }

    /**
     * Empty the address of the oldest $limit of them. Nothing else changes.
     *
     * ⚠ `updated_at = updated_at` is needed: the column renews itself with
     * every change, and the clean-up of withdrawn reviews counts from it.
     *
     * @return int|null null when the statement failed
     */
    public function emptyReviewAddresses(string $before, int $limit): ?int
    {
        global $wpdb;
        $changed = $wpdb->query($wpdb->prepare(
            'UPDATE ' . TableRegistry::votes() . ' SET ip_address = NULL, updated_at = updated_at
              WHERE ip_address IS NOT NULL AND created_at < %s ORDER BY created_at ASC LIMIT %d',
            $before,
            max(1, $limit)
        ));

        return $changed === false ? null : (int) $changed;
    }

    /**
     * Claiming holds that still name somebody who tried before $beforeUtc.
     *
     * @return array{count: int, oldest: string|null}
     * @throws RepositoryReadFailure
     */
    public function holdAttempts(string $beforeUtc): array
    {
        global $wpdb;

        return self::countAndOldest($wpdb->prepare(
            'SELECT COUNT(*) AS found, MIN(last_try_at) AS oldest FROM ' . ClaimHoldRepository::table() . ' WHERE last_try_at < %s',
            $beforeUtc
        ), __FUNCTION__);
    }

    /** @return int|null null when the statement failed */
    public function emptyHoldAttempts(string $beforeUtc, int $limit): ?int
    {
        global $wpdb;
        ClaimHoldRepository::forget();
        $changed = $wpdb->query($wpdb->prepare(
            'UPDATE ' . ClaimHoldRepository::table() . ' SET last_try_at = NULL, last_try_by = NULL
              WHERE last_try_at < %s ORDER BY id ASC LIMIT %d',
            $beforeUtc,
            max(1, $limit)
        ));

        return $changed === false ? null : (int) $changed;
    }

    /**
     * @return array{count: int, oldest: string|null}
     * @throws RepositoryReadFailure
     */
    private static function countAndOldest(string $sql, string $method): array
    {
        $row = self::runReadRow($sql, $method, true);
        $v   = $row === null ? [] : get_object_vars($row);

        return [
            'count'  => (int) ($v['found'] ?? 0),
            'oldest' => isset($v['oldest']) && is_string($v['oldest']) ? $v['oldest'] : null,
        ];
    }
}
