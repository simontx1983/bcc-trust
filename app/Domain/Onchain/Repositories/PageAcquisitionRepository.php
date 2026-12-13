<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Repositories;

use BCC\Trust\Core\Security\TransactionGuard;
use BCC\Trust\Onchain\ValueObjects\PageAcquisitionState;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Strict private acquisition storage. Callers own canonical page locks.
 *
 * @phpstan-import-type Acquisition from PageAcquisitionState
 * @phpstan-type HeldAcquisition array{meta_id:int,raw:string,state:Acquisition}
 */
final class PageAcquisitionRepository
{
    use GuardsReadFailures;

    public const META_KEY = '_bcc_validator_page_acquisition';
    public const MAX_PAGES = 100;

    /**
     * Null is confirmed absence, never an unreadable or duplicate record.
     * @param list<int> $pageIds
     * @return array<int,HeldAcquisition|null>
     */
    public static function readMany(array $pageIds): array
    {
        if (count($pageIds) > self::MAX_PAGES) {
            throw self::failure(__FUNCTION__);
        }
        $asked = [];
        foreach ($pageIds as $pageId) {
            if (!is_int($pageId) || $pageId <= 0) {
                throw self::failure(__FUNCTION__);
            }
            $asked[$pageId] = true;
        }
        if ($asked === []) {
            return [];
        }
        global $wpdb;
        $ids = array_keys($asked);
        $maximum = count($ids) === 1 ? 2 : 2 * count($ids) + 1;
        $ph = implode(',', array_fill(0, count($ids), '%d'));
        $rows = self::runRead($wpdb->prepare(
            "SELECT meta_id, post_id, meta_key, meta_value FROM {$wpdb->postmeta}"
                . " WHERE BINARY meta_key = BINARY %s AND post_id IN ({$ph}) ORDER BY meta_id ASC LIMIT %d",
            ...[self::META_KEY, ...$ids, $maximum]
        ), __FUNCTION__, true);
        if (!is_array($wpdb->last_result) || !array_is_list($wpdb->last_result) || count($rows) > count($ids)) {
            throw self::failure(__FUNCTION__);
        }
        $out = array_fill_keys($ids, null);
        foreach ($rows as $row) {
            if (!is_object($row)) {
                throw self::failure(__FUNCTION__);
            }
            $metaId = self::positiveId($row->meta_id ?? null);
            $pageId = self::positiveId($row->post_id ?? null);
            $raw = $row->meta_value ?? null;
            if ($metaId === null || $pageId === null || !isset($asked[$pageId]) || $out[$pageId] !== null
                || ($row->meta_key ?? null) !== self::META_KEY || !is_string($raw)) {
                throw self::failure(__FUNCTION__);
            }
            try {
                $state = PageAcquisitionState::decode($raw);
            } catch (\InvalidArgumentException) {
                throw self::failure(__FUNCTION__);
            }
            $out[$pageId] = ['meta_id' => $metaId, 'raw' => $raw, 'state' => $state];
        }
        return $out;
    }

    /**
     * No overwrite fallback. The canonical write boundary must hold the page.
     * @param Acquisition $state
     * @return HeldAcquisition
     */
    public static function insertIfAbsentInTransaction(int $pageId, array $state): array
    {
        self::requireTransaction(__METHOD__);
        if ($pageId <= 0) {
            throw self::failure(__FUNCTION__);
        }
        $raw = PageAcquisitionState::encode($state);
        global $wpdb;
        $ok = self::write($pageId, $wpdb->prepare(
            "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) SELECT %d, %s, %s FROM DUAL"
                . " WHERE NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} WHERE post_id = %d AND BINARY meta_key = BINARY %s LIMIT 1)",
            $pageId, self::META_KEY, $raw, $pageId, self::META_KEY
        ));
        $metaId = self::positiveId($wpdb->insert_id);
        if (!$ok || $metaId === null) {
            throw self::failure(__FUNCTION__);
        }
        return self::confirmed($pageId, $metaId, $raw);
    }

    /**
     * Original storage identity and byte-exact expected value are required.
     * @param HeldAcquisition $held
     * @param Acquisition $state
     * @return HeldAcquisition
     */
    public static function replaceHeldInTransaction(int $pageId, array $held, array $state): array
    {
        self::requireTransaction(__METHOD__);
        if ($pageId <= 0 || !is_int($held['meta_id'] ?? null) || $held['meta_id'] <= 0
            || !is_string($held['raw'] ?? null) || !is_array($held['state'] ?? null)
            || PageAcquisitionState::decode($held['raw']) !== $held['state']) {
            throw self::failure(__FUNCTION__);
        }
        $raw = PageAcquisitionState::encode($state);
        if ($held['raw'] === $raw) {
            return self::confirmed($pageId, $held['meta_id'], $raw);
        }
        global $wpdb;
        if (!self::write($pageId, $wpdb->prepare(
            "UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_id = %d AND post_id = %d"
                . ' AND BINARY meta_key = BINARY %s AND BINARY meta_value = BINARY %s LIMIT 1',
            $raw, $held['meta_id'], $pageId, self::META_KEY, $held['raw']
        ))) {
            throw self::failure(__FUNCTION__);
        }
        return self::confirmed($pageId, $held['meta_id'], $raw);
    }

    private static function requireTransaction(string $site): void
    {
        if (!TransactionGuard::inside($site)) {
            throw new \LogicException('Acquisition storage requires the current transaction.');
        }
    }

    private static function write(int $pageId, string $sql): bool
    {
        global $wpdb;
        $wpdb->last_error = '';
        $result = $wpdb->query($sql);
        $error = self::lastReadError();
        wp_cache_delete($pageId, 'post_meta');
        return $result === 1 && $error === '';
    }

    /** @return HeldAcquisition */
    private static function confirmed(int $pageId, int $metaId, string $raw): array
    {
        $saved = self::readMany([$pageId])[$pageId];
        if ($saved === null || $saved['meta_id'] !== $metaId || $saved['raw'] !== $raw) {
            throw self::failure(__FUNCTION__);
        }
        return $saved;
    }

    private static function positiveId(mixed $value): ?int
    {
        if (!is_int($value) && (!is_string($value) || preg_match('/^[1-9][0-9]*$/D', $value) !== 1)) {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return is_int($id) ? $id : null;
    }

    private static function failure(string $method): RepositoryReadFailure
    {
        return new RepositoryReadFailure(self::class, $method, 'Private acquisition storage is unavailable.');
    }
}
