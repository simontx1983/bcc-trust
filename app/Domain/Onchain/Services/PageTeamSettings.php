<?php

namespace BCC\Trust\Onchain\Services;

use BCC\Core\Repositories\PostMetaRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A validator page's stored team permissions: the grid the owner sets
 * (which delegable powers each team role holds), as PageClaimRolePolicy
 * takes it. Stored as JSON in one page meta row: {"roles": {...}}.
 *
 * The read is FAIL-CLOSED, because the defaults grant things:
 *  - nothing stored → [] (Phillip's defaults apply);
 *  - the read could not be trusted, or a stored value is not a grid → NULL,
 *    which grants a team role nothing;
 *  - several rows (an interrupted replace leaves the old row beside the new
 *    one) fold strictest-wins: a power is granted only where every row
 *    grants it.
 * A stored grid is read through PageClaimRolePolicy::effective(), so a
 * power added after the grid was saved takes its default, and anything
 * that is not a delegable power holding a boolean is ignored.
 *
 * @package BCC\Trust\Onchain\Services
 */
final class PageTeamSettings
{
    public const META_KEY = '_bcc_validator_team_permissions';

    /**
     * @return array{administrator: array<string, bool>, representative: array<string, bool>}|array{}|null
     */
    public static function read(int $pageId): ?array
    {
        if ($pageId <= 0) {
            return null;
        }
        $rows = PostMetaRepository::valuesOrUnknown([$pageId], [self::META_KEY]);
        if ($rows === null) {
            return null;
        }
        $values = $rows[$pageId][self::META_KEY] ?? [];
        if ($values === []) {
            return [];
        }

        $folded = null;
        foreach ($values as $raw) {
            $decoded = json_decode($raw, true);
            if (!is_array($decoded) || !is_array($decoded['roles'] ?? null)) {
                return null;
            }
            $grid   = PageClaimRolePolicy::effective($decoded['roles']);
            $folded = $folded === null ? $grid : self::strictest($folded, $grid);
        }

        return $folded;
    }

    /**
     * @param array{administrator: array<string, bool>, representative: array<string, bool>} $a
     * @param array{administrator: array<string, bool>, representative: array<string, bool>} $b
     * @return array{administrator: array<string, bool>, representative: array<string, bool>}
     */
    private static function strictest(array $a, array $b): array
    {
        foreach (PageClaimRolePolicy::TEAM_ROLES as $role) {
            foreach ($a[$role] as $power => $granted) {
                $a[$role][$power] = $granted && ($b[$role][$power] ?? false);
            }
        }

        return $a;
    }
}
