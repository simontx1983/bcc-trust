<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Repositories;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Strict bounded facts for list power decisions; no policy or memo.
 * @phpstan-type PageFact array{author_id:int,post_exists:bool,post_type:string|null,post_status:string|null,published:bool}
 */
final class PagePowerReadRepository
{
    use GuardsReadFailures;

    public const MAX_PAGES = 100;
    public const MAX_PAIRS = 500;

    /**
     * Recognized validator bindings, including unavailable page posts. This
     * map classifies scope only; its presence grants no visibility or power.
     *
     * @param list<int> $pageIds
     * @return array<int,int> page id => post author (zero is valid)
     */
    public static function validatorPageAuthors(array $pageIds): array
    {
        $out = [];
        foreach (self::validatorPageFacts($pageIds) as $id => $fact) {
            $out[$id] = $fact['author_id'];
        }
        return $out;
    }

    /**
     * Binding classification and post eligibility in ONE bounded query.
     * Every binding predicate names the requested id, not the optional post,
     * so a missing/unpublished/non-page post cannot select an owner fallback.
     *
     * @param list<int> $pageIds
     * @return array<int,PageFact>
     */
    public static function validatorPageFacts(array $pageIds): array
    {
        $ids = self::ids($pageIds, self::MAX_PAGES);
        if ($ids === []) {
            return [];
        }
        global $wpdb;
        $validators = ValidatorRepository::table();
        $wallets = WalletRepository::table();
        $chains = ChainRepository::table();
        $requested = implode(' UNION ALL ', array_fill(0, count($ids), 'SELECT %d AS requested_id'));
        $rows = self::runRead($wpdb->prepare(
            "SELECT asked.requested_id AS ID, p.ID AS post_id, p.post_author, p.post_type, p.post_status
               FROM ({$requested}) asked LEFT JOIN {$wpdb->posts} p ON p.ID = asked.requested_id
              WHERE (EXISTS (SELECT 1 FROM {$validators} v JOIN {$wallets} w ON w.id = v.wallet_link_id
                              JOIN {$chains} c ON c.id = v.chain_id WHERE w.post_id = asked.requested_id)
                  OR EXISTS (SELECT 1 FROM {$wpdb->postmeta} pm JOIN {$validators} v ON v.id = CAST(pm.meta_value AS UNSIGNED)
                              JOIN {$chains} c ON c.id = v.chain_id
                              WHERE pm.post_id = asked.requested_id AND pm.meta_key = '_bcc_onchain_validator_id'))
              LIMIT %d",
            ...[...$ids, count($ids) + 1]
        ), __FUNCTION__, true);
        if (!is_array($wpdb->last_result) || count($rows) > count($ids)) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Page authority facts are unresolved.');
        }
        $out = [];
        foreach ($rows as $row) {
            $id = self::integer($row->ID ?? null);
            if ($id <= 0 || !in_array($id, $ids, true) || isset($out[$id])
                || !property_exists($row, 'post_id') || !property_exists($row, 'post_author')
                || !property_exists($row, 'post_type') || !property_exists($row, 'post_status')
            ) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Page authority facts are unresolved.');
            }
            $exists = $row->post_id !== null;
            if (!$exists) {
                if ($row->post_author !== null || $row->post_type !== null || $row->post_status !== null) {
                    throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Missing page facts are unresolved.');
                }
                $author = 0;
                $type = null;
                $status = null;
            } else {
                $author = self::integer($row->post_author);
                $type = $row->post_type;
                $status = $row->post_status;
                if (self::integer($row->post_id) !== $id || !is_string($type) || $type === '' || !is_string($status) || $status === '') {
                    throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Existing page facts are unresolved.');
                }
            }
            $out[$id] = ['author_id' => $author, 'post_exists' => $exists, 'post_type' => $type, 'post_status' => $status,
                'published' => $exists && $type === 'peepso-page' && $status === 'publish'];
        }
        return $out;
    }

    /**
     * Account existence and the live PeepSo role, not mirrored user_info
     * branding or search visibility. Missing accounts/roles grant nothing.
     *
     * @param list<int> $userIds
     * @return array<int,string>
     */
    public static function accountRoles(array $userIds): array
    {
        $ids = self::ids($userIds, self::MAX_PAIRS);
        if ($ids === []) {
            return [];
        }
        global $wpdb;
        $ph = implode(',', array_fill(0, count($ids), '%d'));
        $rows = self::runRead($wpdb->prepare(
            "SELECT u.ID, pu.usr_role FROM {$wpdb->users} u
              JOIN {$wpdb->prefix}peepso_users pu ON pu.usr_id = u.ID
              WHERE u.ID IN ({$ph}) LIMIT %d",
            ...[...$ids, count($ids) + 1]
        ), __FUNCTION__, true);
        if (!is_array($wpdb->last_result) || count($rows) > count($ids)) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Member authority facts are unresolved.');
        }
        $out = [];
        foreach ($rows as $row) {
            $id = self::integer($row->ID ?? null);
            $role = $row->usr_role ?? null;
            if ($id <= 0 || !in_array($id, $ids, true) || isset($out[$id]) || !is_string($role)) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Member authority facts are unresolved.');
            }
            $out[$id] = $role;
        }
        return $out;
    }

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    private static function ids(array $ids, int $limit): array
    {
        $out = array_values(array_unique($ids));
        if (count($out) > $limit || array_filter($out, static fn (int $id): bool => $id <= 0) !== []) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Authority facts exceed their read bound.');
        }
        return $out;
    }

    private static function integer(mixed $value): int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        if (is_string($value) && $value !== '' && ctype_digit($value)) {
            $parsed = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if (is_int($parsed)) {
                return $parsed;
            }
        }
        throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Authority facts are malformed.');
    }
}
