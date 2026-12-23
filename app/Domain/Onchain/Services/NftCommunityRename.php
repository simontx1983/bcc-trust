<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Services;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\CLI\ApplyGuard;
use BCC\Trust\Core\Support\PlainTextFields;
use BCC\Trust\Onchain\Repositories\GatedGroupRepository;
use BCC\Trust\Onchain\Repositories\NftCommunityNameRepository as Names;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Takes the "Holders: " off the stored names of NFT communities, once, and
 * puts it back on request. New communities are created without it
 * (GatedGroupProvisioningService).
 *
 * ── WHICH NAMES ARE OURS TO CHANGE ──────────────────────────────────────
 * The name of an NFT community that starts with exactly the prefix, and whose
 * rest is the name the collection has now, or the name in the description
 * written when the community was created (a collection can be renamed later).
 * Any other name was written by a person: it is listed and stays.
 *
 * Only the name changes. The web address, the description and the modified
 * date stay.
 *
 * ── UNDO ────────────────────────────────────────────────────────────────
 * The name before the rename is saved in post meta first. planUndo() puts it
 * back wherever the name is still the one written here.
 *
 * Its only caller is `wp bcc-trust nft-community-names`.
 *
 * @phpstan-type SameName array{id: int, slug: string, status: string, name: string, kind: string}
 * @phpstan-type Rename array{id: int, slug: string, status: string, from: string, to: string, same_name: list<SameName>}
 * @phpstan-type LeftAlone array{id: int, slug: string, name: string, reason: string}
 * @phpstan-type RenamePlan array{renames: list<Rename>, left: list<LeftAlone>, without_prefix: int}
 * @phpstan-import-type CommunityRow from Names
 */
final class NftCommunityRename
{
    public const RENAME = 'rename';
    public const UNDO   = 'undo';

    /** `kind` of a community a member made. */
    public const MEMBER_MADE = '';

    public const LEFT_BY_HAND       = 'the name matches neither the collection nor our own description, so a person may have written it';
    public const LEFT_NO_COLLECTION = 'no collection name was found, and our own description does not hold this name';
    public const LEFT_EMPTY         = 'nothing would be left without the prefix';
    public const LEFT_CHANGED_SINCE = 'the name is no longer the one the rename wrote';

    /** A run stops after this many failed writes. */
    public const MAX_FAILED = 5;

    /** Batches read at most: far more communities than exist, so only a loop guard. */
    public const MAX_BATCHES = 100;

    /** @return RenamePlan|null null = the communities could not all be read */
    public static function planRename(): ?array
    {
        $rows = self::readAll(Names::communitiesAfter(...));
        if ($rows === null) {
            return null;
        }

        $renames = [];
        $left    = [];
        $without = 0;
        $byKey   = [];
        foreach ($rows as $row) {
            $to = null;
            if ($row['kind'] === GatedGroupRepository::KIND_HOLDERS) {
                $answer = self::newName($row);
                if ($answer['to'] !== null) {
                    $to        = $answer['to'];
                    $renames[] = ['id' => $row['id'], 'slug' => $row['slug'], 'status' => $row['status'], 'from' => $row['name'], 'to' => $to, 'same_name' => []];
                } elseif ($answer['reason'] !== null) {
                    $left[] = ['id' => $row['id'], 'slug' => $row['slug'], 'name' => $row['name'], 'reason' => $answer['reason']];
                } else {
                    $without++;
                }
            }
            if ($row['status'] !== 'trash') {
                $byKey[self::sameNameKey($to ?? $row['name'])][] = [
                    'id'     => $row['id'],
                    'slug'   => $row['slug'],
                    'status' => $row['status'],
                    'name'   => $to ?? $row['name'],
                    'kind'   => $row['kind'],
                ];
            }
        }

        foreach ($renames as $i => $rename) {
            foreach ($byKey[self::sameNameKey($rename['to'])] ?? [] as $other) {
                if ($other['id'] !== $rename['id']) {
                    $renames[$i]['same_name'][] = $other;
                }
            }
        }

        return ['renames' => $renames, 'left' => $left, 'without_prefix' => $without];
    }

    /** @return RenamePlan|null null = the saved names could not all be read */
    public static function planUndo(): ?array
    {
        $rows = self::readAll(Names::savedAfter(...));
        if ($rows === null) {
            return null;
        }

        $renames = [];
        $left    = [];
        $seen    = [];
        foreach ($rows as $row) {
            if (isset($seen[$row['id']])) {
                continue; // a second saved row of the same community
            }
            $seen[$row['id']] = true;

            $saved = self::decodeSaved($row['saved']);
            if ($saved === null || $saved['last'] !== $row['name']) {
                $left[] = ['id' => $row['id'], 'slug' => $row['slug'], 'name' => $row['name'], 'reason' => self::LEFT_CHANGED_SINCE];
                continue;
            }
            $renames[] = ['id' => $row['id'], 'slug' => $row['slug'], 'status' => $row['status'], 'from' => $saved['last'], 'to' => $saved['first'], 'same_name' => []];
        }

        return ['renames' => $renames, 'left' => $left, 'without_prefix' => 0];
    }

    /**
     * Bound to the environment, the direction and the list: each rename and
     * which communities share its name. One that got the same name since then
     * makes the token stop matching too.
     *
     * @param list<Rename> $renames
     */
    public static function token(string $env, string $direction, array $renames): string
    {
        $keys = [$direction];
        foreach ($renames as $rename) {
            $others = array_map(static fn (array $o): string => $o['id'] . '=' . $o['kind'], $rename['same_name']);
            $keys[] = hash('sha256', serialize([$rename['id'], $rename['from'], $rename['to'], $others]));
        }

        return ApplyGuard::token($env, $keys);
    }

    /**
     * Write the planned names. Each is written only while the name is still
     * the one in the plan.
     *
     * @param list<Rename> $renames
     * @return array{written: int, changed: int, failed: int, not_tried: int} `changed` = somebody changed the name since the plan
     */
    public static function apply(string $direction, array $renames): array
    {
        $result = ['written' => 0, 'changed' => 0, 'failed' => 0, 'not_tried' => 0];
        foreach ($renames as $rename) {
            if ($result['failed'] >= self::MAX_FAILED) {
                $result['not_tried']++;
                continue;
            }
            try {
                $written = $direction === self::UNDO
                    ? self::putBack($rename['id'], $rename['from'], $rename['to'])
                    : self::rename($rename['id'], $rename['from'], $rename['to']);
            } catch (\Throwable $e) {
                Logger::error('[NFT community names] a write threw', ['group_id' => $rename['id'], 'error' => get_class($e)]);
                $written = null;
            }
            $result[$written === true ? 'written' : ($written === false ? 'changed' : 'failed')]++;
        }

        return $result;
    }

    /**
     * The name without the prefix, or why it stays. Both null: it does not
     * start with the prefix, so there is nothing to do.
     *
     * @param CommunityRow $row
     * @return array{to: string|null, reason: string|null}
     */
    public static function newName(array $row): array
    {
        $prefix = GatedGroupProvisioningService::OLD_NAME_PREFIX;
        if (trim($row['name']) === trim($prefix)) {
            return ['to' => null, 'reason' => self::LEFT_EMPTY];
        }
        if (!str_starts_with($row['name'], $prefix)) {
            return ['to' => null, 'reason' => null];
        }

        // WordPress may store "&" as "&amp;", so both sides are compared as typed.
        $rest       = substr($row['name'], strlen($prefix));
        $name       = PlainTextFields::decode($rest);
        $collection = trim(PlainTextFields::decode((string) $row['collection_name']));
        $ours       = sprintf(GatedGroupProvisioningService::DESCRIPTION, $name);
        if ($name === $collection || trim(PlainTextFields::decode($row['description'])) === $ours) {
            return ['to' => $rest, 'reason' => null];
        }

        return ['to' => null, 'reason' => $collection === '' ? self::LEFT_NO_COLLECTION : self::LEFT_BY_HAND];
    }

    /**
     * Two names with the same key read as the same name. Letter case, spaces,
     * invisible characters and a "Holders:" in front don't count.
     */
    public static function sameNameKey(string $name): string
    {
        $plain = PlainTextFields::decode($name);
        $key   = mb_strtolower(preg_replace('/[\s\p{Z}\p{C}]+/u', '', $plain) ?? $plain, 'UTF-8');
        $old   = 'holders:';

        return str_starts_with($key, $old) && $key !== $old ? substr($key, strlen($old)) : $key;
    }

    /**
     * Save the old name, read it back, then write the new one. In that order:
     * a name is never changed without the way back stored. A saved name whose
     * community was then not renamed does nothing, because undo asks for an
     * exact match.
     */
    private static function rename(int $groupId, string $from, string $to): ?bool
    {
        $json = wp_json_encode(['first' => $from, 'last' => $to]);
        if (!is_string($json)) {
            return null;
        }
        // False also means "same value already stored", so read it back.
        update_post_meta($groupId, Names::SAVED_META, wp_slash($json));
        $stored = get_post_meta($groupId, Names::SAVED_META, true);
        if (!is_string($stored) || self::decodeSaved($stored) !== ['first' => $from, 'last' => $to]) {
            return null;
        }

        $written = Names::compareAndSetName($groupId, $from, $to);
        if ($written === true) {
            clean_post_cache($groupId);
        }

        return $written;
    }

    private static function putBack(int $groupId, string $from, string $to): ?bool
    {
        $written = Names::compareAndSetName($groupId, $from, $to);
        if ($written === true) {
            delete_post_meta($groupId, Names::SAVED_META);
            clean_post_cache($groupId);
        }

        return $written;
    }

    /** @return array{first: string, last: string}|null */
    private static function decodeSaved(string $json): ?array
    {
        $saved = json_decode($json, true);

        return is_array($saved) && is_string($saved['first'] ?? null) && is_string($saved['last'] ?? null)
            ? ['first' => $saved['first'], 'last' => $saved['last']]
            : null;
    }

    /**
     * Every row, batch by batch. A read that failed or did not reach the end
     * gives no plan.
     *
     * @template T of array{id: int, ...}
     * @param callable(int, int): (list<T>|null) $read
     * @return list<T>|null
     */
    private static function readAll(callable $read): ?array
    {
        $all   = [];
        $after = 0;
        for ($batch = 0; $batch < self::MAX_BATCHES; $batch++) {
            $rows = $read($after, Names::PAGE_MAX);
            if ($rows === null) {
                return null;
            }
            foreach ($rows as $row) {
                $all[] = $row;
                $after = $row['id'];
            }
            if (count($rows) < Names::PAGE_MAX) {
                return $all;
            }
        }

        return null;
    }
}
