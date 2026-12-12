<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Repositories;

if (!defined('ABSPATH')) {
    exit;
}

/** Strict bounded facts for list power decisions; no policy or memo. */
final class PagePowerReadRepository
{
    use GuardsReadFailures;

    public const MAX_PAGES = 100;
    public const MAX_PAIRS = 500;

    /**
     * Published validator pages, through the same two binding legs as the
     * single-page authority check. Their actual post author is privacy input.
     *
     * @param list<int> $pageIds
     * @return array<int,int> page id => post author (zero is valid)
     */
    public static function validatorPageAuthors(array $pageIds): array
    {
        $ids = self::ids($pageIds, self::MAX_PAGES);
        if ($ids === []) {
            return [];
        }
        global $wpdb;
        $validators = ValidatorRepository::table();
        $wallets = WalletRepository::table();
        $chains = ChainRepository::table();
        $ph = implode(',', array_fill(0, count($ids), '%d'));
        $rows = self::runRead($wpdb->prepare(
            "SELECT p.ID, p.post_author FROM {$wpdb->posts} p
              WHERE p.ID IN ({$ph}) AND p.post_type = 'peepso-page' AND p.post_status = 'publish'
                AND (EXISTS (SELECT 1 FROM {$validators} v JOIN {$wallets} w ON w.id = v.wallet_link_id
                              JOIN {$chains} c ON c.id = v.chain_id WHERE w.post_id = p.ID)
                  OR EXISTS (SELECT 1 FROM {$wpdb->postmeta} pm JOIN {$validators} v ON v.id = CAST(pm.meta_value AS UNSIGNED)
                              JOIN {$chains} c ON c.id = v.chain_id
                              WHERE pm.post_id = p.ID AND pm.meta_key = '_bcc_onchain_validator_id'))
              LIMIT %d",
            ...[...$ids, count($ids)]
        ), __FUNCTION__, true);
        if (!is_array($wpdb->last_result)) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Page authority facts are unresolved.');
        }
        $out = [];
        foreach ($rows as $row) {
            $id = self::integer($row->ID ?? null);
            $author = self::integer($row->post_author ?? null);
            if ($id <= 0 || !in_array($id, $ids, true) || isset($out[$id])) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Page authority facts are unresolved.');
            }
            $out[$id] = $author;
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
