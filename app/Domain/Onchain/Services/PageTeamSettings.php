<?php

namespace BCC\Trust\Onchain\Services;

use BCC\Core\Repositories\PostMetaRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A validator page's stored team permissions: the grid the owner sets
 * (which delegable powers each team role holds), as PageClaimRolePolicy
 * takes it. Stored as JSON in one page meta row:
 * {"roles": {...}, "updated_at": "Y-m-d H:i:s", "updated_by": int}.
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
 * The write replaces the page's rows with exactly one (core's
 * PostMetaRepository::replaceWithOneRow(): insert, then delete the older
 * rows), inside the caller's transaction.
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
        $rows = self::rows($pageId);
        if ($rows === null) {
            return null;
        }

        return $rows === [] ? [] : self::fold($rows);
    }

    /**
     * One metadata batch for an invocation's delegated list decisions. A
     * failed read is null; a malformed page value is null for that page,
     * never defaults. Owners do not need this delegated settings read.
     *
     * @param list<int> $pageIds
     * @return array<int,array<mixed>|null>|null
     */
    public static function readMany(array $pageIds): ?array
    {
        $ids = array_values(array_unique($pageIds));
        if (count($ids) > 100 || array_filter($ids, static fn (int $id): bool => $id <= 0) !== []) {
            return null;
        }
        if ($ids === []) {
            return [];
        }
        $read = PostMetaRepository::valuesOrUnknown($ids, [self::META_KEY]);
        if ($read === null) {
            return null;
        }
        $out = [];
        foreach ($ids as $id) {
            $rows = self::decodeRows($read[$id][self::META_KEY] ?? []);
            $out[$id] = $rows === null ? null : ($rows === [] ? [] : self::fold($rows));
        }
        return $out;
    }

    /**
     * The owner's permissions page: the effective grid for both team roles,
     * and who saved it when (the newest row's; null when nothing is
     * stored or the row does not say). NULL when the settings cannot be
     * read: the page then says so, and never shows the defaults.
     *
     * @return array{roles: array{administrator: array<string, bool>, representative: array<string, bool>}, updated_at: string|null, updated_by: int|null}|null
     */
    public static function readView(int $pageId): ?array
    {
        $rows = self::rows($pageId);
        if ($rows === null) {
            return null;
        }
        if ($rows === []) {
            return ['roles' => PageClaimRolePolicy::effective([]), 'updated_at' => null, 'updated_by' => null];
        }
        $newest = $rows[count($rows) - 1];
        $at     = $newest['updated_at'] ?? null;
        $by     = $newest['updated_by'] ?? null;

        return [
            'roles'      => self::fold($rows),
            'updated_at' => is_string($at) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $at) === 1 ? $at : null,
            'updated_by' => is_int($by) && $by > 0 ? $by : null,
        ];
    }

    /**
     * Replace the page's stored grid with $roles (a grid
     * PageClaimRolePolicy::parseGrid() returned), naming who saved it when.
     * Inside the caller's transaction, whose rollback undoes it.
     *
     * @param array{administrator: array<string, bool>, representative: array<string, bool>} $roles
     * @throws \RuntimeException when the row could not be written
     */
    public static function write(int $pageId, array $roles, int $updatedBy, int $now): void
    {
        if ($pageId <= 0 || $updatedBy <= 0) {
            throw new \InvalidArgumentException('A page and the member saving its team permissions are required.');
        }
        $json = json_encode(
            ['roles' => $roles, 'updated_at' => gmdate('Y-m-d H:i:s', $now), 'updated_by' => $updatedBy],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
        );
        if (!PostMetaRepository::replaceWithOneRow($pageId, self::META_KEY, $json)) {
            throw new \RuntimeException('The team permissions could not be saved.');
        }
    }

    /**
     * Every stored row, decoded, oldest first: [] when nothing is stored,
     * NULL when the read cannot be trusted or any row is not a grid.
     *
     * @return list<array<mixed>>|null
     */
    private static function rows(int $pageId): ?array
    {
        if ($pageId <= 0) {
            return null;
        }
        $read = PostMetaRepository::valuesOrUnknown([$pageId], [self::META_KEY]);
        if ($read === null) {
            return null;
        }
        return self::decodeRows($read[$pageId][self::META_KEY] ?? []);
    }

    /**
     * @param list<string> $values
     * @return list<array<mixed>>|null
     */
    private static function decodeRows(array $values): ?array
    {
        $rows = [];
        foreach ($values as $raw) {
            $decoded = json_decode($raw, true);
            if (!is_array($decoded) || !is_array($decoded['roles'] ?? null)) {
                return null;
            }
            $rows[] = $decoded;
        }

        return $rows;
    }

    /**
     * @param non-empty-list<array<mixed>> $rows
     * @return array{administrator: array<string, bool>, representative: array<string, bool>}
     */
    private static function fold(array $rows): array
    {
        $folded = null;
        foreach ($rows as $row) {
            /** @var array<mixed> $stored */
            $stored = $row['roles'];
            $grid   = PageClaimRolePolicy::effective($stored);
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
