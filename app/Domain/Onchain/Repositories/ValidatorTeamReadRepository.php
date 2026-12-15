<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Repositories;

use BCC\Trust\Onchain\Services\PageClaimRolePolicy;

/**
 * Bounded, fail-closed reads for the member's own team resources.
 *
 * These projections contain no owner claim, wallet or relationship evidence.
 * Page and member visibility are applied by the read service before egress.
 *
 * @phpstan-type TeamPageRow array{membership_id: int, page_id: int, role: string}
 * @phpstan-type InviteRow array{membership_id: int, page_id: int, role: string, invited_by: int|null, added_by_staff: bool, invited_at: string, expires_at: string}
 * @phpstan-type PageRef array{page_id: int, title: string, slug: string}
 */
final class ValidatorTeamReadRepository
{
    use GuardsReadFailures;

    public const DEFAULT_LIMIT = 25;
    public const MAX_LIMIT = 100;

    /**
     * Fetch one raw cursor page plus its lookahead. The caller advances by
     * the raw membership id even when page privacy removes a visible item.
     *
     * @return list<InviteRow>
     */
    public static function pendingInvites(int $userId, int $before, int $limit, int $now): array
    {
        if ($userId <= 0 || $before < 0 || $limit < 1 || $limit > self::MAX_LIMIT) {
            throw new \InvalidArgumentException('Invalid invite page.');
        }

        global $wpdb;
        $table = ClaimRepository::table();
        $cursor = $before === 0 ? '' : ' AND id < %d';
        $params = [$userId, ...PageClaimRolePolicy::TEAM_ROLES, gmdate('Y-m-d H:i:s', $now)];
        if ($before > 0) {
            $params[] = $before;
        }
        $params[] = $limit + 1;
        $rows = self::rows($wpdb->prepare(
            "SELECT id, entity_id, claim_role, invited_by, added_by_staff, created_at, invite_expires_at
               FROM {$table}
              WHERE user_id = %d AND entity_type = 'page' AND claim_role IN (%s, %s)
                AND status = 'invited' AND invite_expires_at > %s{$cursor}
              ORDER BY id DESC LIMIT %d",
            ...$params
        ), __FUNCTION__);

        return array_map(static function (array $row): array {
            $inviter = $row['invited_by'] ?? null;
            return [
                'membership_id' => self::positive($row['id'] ?? null),
                'page_id' => self::positive($row['entity_id'] ?? null),
                'role' => self::role($row['claim_role'] ?? null),
                'invited_by' => $inviter === null ? null : self::positive($inviter),
                'added_by_staff' => self::boolean($row['added_by_staff'] ?? null),
                'invited_at' => self::text($row['created_at'] ?? null),
                'expires_at' => self::text($row['invite_expires_at'] ?? null),
            ];
        }, $rows);
    }

    /** @return list<TeamPageRow> */
    public static function activeTeams(int $userId, int $before, int $limit): array
    {
        if ($userId <= 0 || $before < 0 || $limit < 1 || $limit > self::MAX_LIMIT) {
            throw new \InvalidArgumentException('Invalid team page.');
        }

        global $wpdb;
        $table = ClaimRepository::table();
        $cursor = $before === 0 ? '' : ' AND id < %d';
        $params = [$userId, ...PageClaimRolePolicy::TEAM_ROLES];
        if ($before > 0) {
            $params[] = $before;
        }
        $params[] = $limit + 1;
        $rows = self::rows($wpdb->prepare(
            "SELECT id, entity_id, claim_role FROM {$table}
              WHERE user_id = %d AND entity_type = 'page' AND claim_role IN (%s, %s)
                AND status = 'active'{$cursor}
              ORDER BY id DESC LIMIT %d",
            ...$params
        ), __FUNCTION__);

        return array_map(static fn (array $row): array => [
            'membership_id' => self::positive($row['id'] ?? null),
            'page_id' => self::positive($row['entity_id'] ?? null),
            'role' => self::role($row['claim_role'] ?? null),
        ], $rows);
    }

    /**
     * Team sizes per page, as counts only: no user id, name, role or invite
     * id leaves this read. `active` is the active administrators and
     * representatives; `pending` is invites that have not expired (the same
     * rule as pendingInvites()). A page with neither is absent from the map.
     *
     * One grouped read per chunk of MAX_LIMIT pages; the result is at most
     * two rows per page. Fail-closed like the rest of this class.
     *
     * @param list<int> $pageIds
     * @return array<int, array{active: int, pending: int}>
     * @throws RepositoryReadFailure when a read did not run
     */
    public static function countsByPage(array $pageIds, int $now): array
    {
        $ids = array_values(array_unique(array_filter($pageIds, static fn (int $id): bool => $id > 0)));
        $out = [];
        if ($ids === []) {
            return $out;
        }

        global $wpdb;
        $table = ClaimRepository::table();
        $until = gmdate('Y-m-d H:i:s', $now);
        foreach (array_chunk($ids, self::MAX_LIMIT) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
            $rows = self::rows($wpdb->prepare(
                "SELECT entity_id, status, COUNT(*) AS member_count FROM {$table}
                  WHERE entity_type = 'page' AND claim_role IN (%s, %s)
                    AND entity_id IN ({$placeholders})
                    AND (status = 'active' OR (status = 'invited' AND invite_expires_at > %s))
                  GROUP BY entity_id, status
                  LIMIT %d",
                ...[...PageClaimRolePolicy::TEAM_ROLES, ...$chunk, $until, count($chunk) * 2]
            ), __FUNCTION__);
            foreach ($rows as $row) {
                $pageId = self::positive($row['entity_id'] ?? null);
                $count  = filter_var($row['member_count'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                $status = $row['status'] ?? null;
                if (!is_int($count) || ($status !== 'active' && $status !== 'invited')) {
                    throw new RepositoryReadFailure(self::class, __FUNCTION__, 'invalid_team_projection');
                }
                $out[$pageId] ??= ['active' => 0, 'pending' => 0];
                $out[$pageId][$status === 'active' ? 'active' : 'pending'] += $count;
            }
        }

        return $out;
    }

    /**
     * Basic page labels only. Authority and the canonical page-privacy gate
     * remain separate; a missing post is not replaced with a fabricated page.
     *
     * @param list<int> $pageIds
     * @return array<int, PageRef>
     */
    public static function pages(array $pageIds): array
    {
        $ids = array_values(array_unique(array_filter($pageIds, static fn (int $id): bool => $id > 0)));
        $out = [];
        global $wpdb;
        $validators = ValidatorRepository::table();
        $wallets = WalletRepository::table();
        $chains = ChainRepository::table();
        foreach (array_chunk($ids, self::MAX_LIMIT) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
            $rows = self::rows($wpdb->prepare(
                "SELECT p.ID, p.post_title, p.post_name FROM {$wpdb->posts} p
                  WHERE p.ID IN ({$placeholders}) AND p.post_type = 'peepso-page' AND p.post_status <> 'trash'
                    AND (EXISTS (SELECT 1 FROM {$validators} v
                           JOIN {$wallets} w ON w.id = v.wallet_link_id
                           JOIN {$chains} c ON c.id = v.chain_id WHERE w.post_id = p.ID)
                      OR EXISTS (SELECT 1 FROM {$wpdb->postmeta} pm
                           JOIN {$validators} v ON v.id = CAST(pm.meta_value AS UNSIGNED)
                           JOIN {$chains} c ON c.id = v.chain_id
                          WHERE pm.post_id = p.ID AND pm.meta_key = '_bcc_onchain_validator_id'))
                  LIMIT %d",
                ...[...$chunk, count($chunk)]
            ), __FUNCTION__);
            foreach ($rows as $row) {
                $id = self::positive($row['ID'] ?? null);
                $out[$id] = [
                    'page_id' => $id,
                    'title' => self::text($row['post_title'] ?? null),
                    'slug' => self::text($row['post_name'] ?? null),
                ];
            }
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function rows(string $sql, string $method): array
    {
        return array_map(static fn (object $row): array => get_object_vars($row), self::runRead($sql, $method, true));
    }

    private static function positive(mixed $value): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[1-9][0-9]*$/D', $value) === 1) {
            $parsed = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (is_int($parsed)) {
                return $parsed;
            }
        }
        throw new RepositoryReadFailure(self::class, __FUNCTION__, 'invalid_team_projection');
    }

    private static function text(mixed $value): string
    {
        if (!is_string($value)) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'invalid_team_projection');
        }
        return $value;
    }

    private static function role(mixed $value): string
    {
        if (!is_string($value) || !in_array($value, PageClaimRolePolicy::TEAM_ROLES, true)) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'invalid_team_projection');
        }
        return $value;
    }

    private static function boolean(mixed $value): bool
    {
        if (in_array($value, [true, 1, '1'], true)) {
            return true;
        }
        if (in_array($value, [false, 0, '0'], true)) {
            return false;
        }
        throw new RepositoryReadFailure(self::class, __FUNCTION__, 'invalid_team_projection');
    }
}
