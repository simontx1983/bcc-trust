<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Repositories;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\Services\HandleService;
use BCC\Trust\Onchain\Repositories\GuardsReadFailures;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * What wp-admin's Users screen reads besides WordPress's own list: one read
 * for the links above the list and one for the rows on it.
 *
 * The number on a link and the list behind it use the same condition, so they
 * can't disagree.
 */
final class UsersScreenRepository
{
    use GuardsReadFailures;

    public const ADMINISTRATORS = 'administrators';
    public const WAITING        = 'waiting';
    public const SUSPENDED      = 'suspended';
    public const BANNED         = 'banned';

    /** The kinds of account the links above the list show. */
    public const KINDS = [self::ADMINISTRATORS, self::WAITING, self::SUSPENDED, self::BANNED];

    /**
     * How many accounts there are, and how many of each kind.
     *
     * @return array<string, int>|null 'all' and every one of KINDS; null when it could not be read
     */
    public static function counts(): ?array
    {
        global $wpdb;

        $columns = ["(SELECT COUNT(*) FROM {$wpdb->users}) AS n_all"];
        foreach (self::KINDS as $kind) {
            $columns[] = "(SELECT COUNT(*) FROM {$wpdb->users} WHERE " . self::kindSql($kind) . ") AS n_{$kind}";
        }

        try {
            $row = self::runReadRow('SELECT ' . implode(', ', $columns), __FUNCTION__, true);
        } catch (RepositoryReadFailure) {
            return null; // logged there
        }

        $counts = [];
        foreach (['all', ...self::KINDS] as $kind) {
            $counts[$kind] = (int) ($row->{'n_' . $kind} ?? 0);
        }

        return $counts;
    }

    /**
     * Suspension and last sign-in for the rows on the screen.
     *
     * @param list<int> $userIds
     * @return array<int, array{suspended: bool, last_login: string|null}>|null
     *         by user id, without the members who have no row; null when it could not be read
     */
    public static function states(array $userIds): ?array
    {
        $ids = array_values(array_unique(array_filter($userIds, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        try {
            $rows = self::runRead(
                'SELECT user_id, is_suspended, last_login FROM ' . TableRegistry::userInfo()
                . ' WHERE user_id IN (' . implode(',', $ids) . ') LIMIT ' . count($ids),
                __FUNCTION__,
                true
            );
        } catch (RepositoryReadFailure) {
            return null; // logged there
        }

        $states = [];
        foreach ($rows as $row) {
            $row = get_object_vars($row);
            $states[(int) $row['user_id']] = [
                'suspended'  => (int) $row['is_suspended'] === 1,
                'last_login' => $row['last_login'] === null ? null : (string) $row['last_login'],
            ];
        }

        return $states;
    }

    /**
     * Accounts of one kind, as a condition on WordPress's users table.
     *
     * @param string $kind one of KINDS
     */
    public static function kindSql(string $kind): string
    {
        global $wpdb;

        return match ($kind) {
            self::ADMINISTRATORS => self::metaSql($wpdb->prefix . 'capabilities', 'LIKE', '%"administrator"%'),
            self::WAITING        => self::metaSql(AuthSupport::META_EMAIL_VERIFIED, '=', '0'),
            self::SUSPENDED      => 'EXISTS (SELECT 1 FROM ' . TableRegistry::userInfo() . " bcc_info
                WHERE bcc_info.user_id = {$wpdb->users}.ID AND bcc_info.is_suspended = 1)",
            self::BANNED         => MemberBanRepository::bannedSql($wpdb->users . '.ID'),
            default              => throw new \InvalidArgumentException('unknown kind of account'),
        };
    }

    /** Accounts whose handle, name, email, sign-in name or number fits, as a condition like {@see kindSql()}. */
    public static function searchSql(string $term): string
    {
        global $wpdb;

        $like = '%' . $wpdb->esc_like($term) . '%';

        return '(' . $wpdb->prepare(
            "{$wpdb->users}.display_name LIKE %s OR {$wpdb->users}.user_email LIKE %s OR {$wpdb->users}.user_login LIKE %s",
            $like,
            $like,
            $like
        )
            . (ctype_digit($term) ? $wpdb->prepare(" OR {$wpdb->users}.ID = %d", (int) $term) : '')
            . ' OR ' . self::metaSql(HandleService::META_HANDLE, 'LIKE', $like) . ')';
    }

    /** @param '='|'LIKE' $operator */
    private static function metaSql(string $key, string $operator, string $value): string
    {
        global $wpdb;

        return (string) $wpdb->prepare(
            "EXISTS (SELECT 1 FROM {$wpdb->usermeta} bcc_meta
                WHERE bcc_meta.user_id = {$wpdb->users}.ID AND bcc_meta.meta_key = %s AND bcc_meta.meta_value {$operator} %s)",
            $key,
            $value
        );
    }
}
