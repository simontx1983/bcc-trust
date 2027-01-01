<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Repositories;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Support\NamedPicture;
use BCC\Trust\Onchain\Repositories\GuardsReadFailures;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Read and write access to `bcc_blocked_files`, and the one question its way
 * back needs: does anything still show this picture?
 *
 * Uncached: read when a person or a request acts, never for a page.
 *
 * @phpstan-type BlockedFile object{part: string, picture: string, path: string}
 */
final class BlockedFileRepository
{
    use GuardsReadFailures;

    /** More files than the pictures of one post have. */
    public const MAX_FILES = 600;

    /**
     * Write down the files of one block before the first one moves.
     *
     * @param list<array{picture: string, path: string, bytes: int, sha256: string}> $files the key in the list is the file's part
     * @throws RepositoryException when it was not saved
     */
    public function add(string $block, array $files, int $requestId, int $userId, string $at): void
    {
        global $wpdb;

        $rows = [];
        foreach ($files as $part => $file) {
            $rows[] = $wpdb->prepare(
                '(%s, %d, %d, %s, %s, %d, %s, %d, %s)',
                $block,
                $part,
                $requestId,
                $file['picture'],
                $file['path'],
                $file['bytes'],
                $file['sha256'],
                $userId,
                $at
            );
        }
        $saved = $wpdb->query(
            'INSERT INTO ' . TableRegistry::blockedFiles() . ' (block, part, request_id, picture, path, bytes, sha256, blocked_by, blocked_at)
             VALUES ' . implode(', ', $rows)
        );
        if ($saved !== count($files)) {
            throw new RepositoryException('The files of a picture could not be written down.');
        }
    }

    /**
     * These files did not move after all.
     *
     * @param list<int> $parts
     */
    public function forget(string $block, array $parts): void
    {
        global $wpdb;

        if ($parts !== []) {
            $wpdb->query((string) $wpdb->prepare(
                'DELETE FROM ' . TableRegistry::blockedFiles() . ' WHERE block = %s AND part IN (' . implode(', ', array_fill(0, count($parts), '%d')) . ')',
                ...[$block, ...$parts]
            ));
        }
    }

    /**
     * The files of one block that are still closed.
     *
     * @return list<BlockedFile>
     * @throws RepositoryReadFailure
     */
    public function closedFiles(string $block): array
    {
        global $wpdb;

        /** @var list<BlockedFile> $rows */
        $rows = self::runRead((string) $wpdb->prepare(
            'SELECT part, picture, path FROM ' . TableRegistry::blockedFiles() . '
              WHERE block = %s AND restored_at IS NULL AND gone = 0
              ORDER BY part
              LIMIT %d',
            $block,
            self::MAX_FILES
        ), __FUNCTION__, true);

        return $rows;
    }

    /**
     * The latest block that still holds this picture, or null.
     *
     * @throws RepositoryReadFailure
     */
    public function blockOf(string $picture): ?string
    {
        global $wpdb;

        /** @var list<object{block: string}> $rows */
        $rows = self::runRead((string) $wpdb->prepare(
            'SELECT block FROM ' . TableRegistry::blockedFiles() . '
              WHERE picture = %s AND restored_at IS NULL AND gone = 0
              ORDER BY id DESC
              LIMIT 1',
            $picture
        ), __FUNCTION__, true);

        return $rows[0]->block ?? null;
    }

    /**
     * What to compare other files with.
     *
     * @return array<int, list<string>> fingerprints by size in bytes
     * @throws RepositoryReadFailure
     */
    public function fingerprints(string $block): array
    {
        global $wpdb;

        /** @var list<object{bytes: string, sha256: string}> $rows */
        $rows = self::runRead((string) $wpdb->prepare(
            'SELECT bytes, sha256 FROM ' . TableRegistry::blockedFiles() . ' WHERE block = %s AND restored_at IS NULL LIMIT %d',
            $block,
            self::MAX_FILES
        ), __FUNCTION__, true);
        $found = [];
        foreach ($rows as $row) {
            $found[(int) $row->bytes][] = $row->sha256;
        }

        return $found;
    }

    /**
     * These files are back at their place. A failed write changes nothing on
     * the disk: the next "undo" sees them there.
     *
     * @param list<int> $parts
     */
    public function markRestored(string $block, array $parts, int $userId, string $at): void
    {
        global $wpdb;

        if ($parts !== []) {
            $wpdb->query((string) $wpdb->prepare(
                'UPDATE ' . TableRegistry::blockedFiles() . ' SET restored_at = %s, restored_by = %d
                  WHERE block = %s AND restored_at IS NULL AND part IN (' . implode(', ', array_fill(0, count($parts), '%d')) . ')',
                ...[$at, $userId, $block, ...$parts]
            ));
        }
    }

    /** The member removed their profile picture. A blocked one must not come back. */
    public function markAvatarGone(int $userId): void
    {
        global $wpdb;

        $wpdb->query((string) $wpdb->prepare(
            'UPDATE ' . TableRegistry::blockedFiles() . ' SET gone = 1 WHERE picture LIKE %s AND restored_at IS NULL',
            $wpdb->esc_like('users/' . $userId . '/') . '%' . $wpdb->esc_like('-avatar')
        ));
    }

    /**
     * Whether anything still points at the picture. Somebody may have deleted
     * or replaced it while it was blocked, and then it must stay away.
     *
     * @throws RepositoryReadFailure
     */
    public function isStillUsed(NamedPicture $picture): bool
    {
        global $wpdb;

        $starts = $wpdb->esc_like($picture->name);
        if ($picture->kind === 'photo') {
            // The photo's row can outlive its member's account.
            return self::runRead((string) $wpdb->prepare(
                "SELECT p.pho_id FROM {$wpdb->prefix}peepso_photos p
                   INNER JOIN {$wpdb->users} u ON u.ID = p.pho_owner_id
                  WHERE p.pho_filesystem_name LIKE %s
                  LIMIT 1",
                $starts . '.%'
            ), __FUNCTION__, true) !== [];
        }
        if ($picture->kind === 'upload') {
            /** @var list<object{meta_value: string}> $rows */
            $rows = self::runRead((string) $wpdb->prepare(
                "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value LIKE %s LIMIT 20",
                $wpdb->esc_like($picture->folder . '/') . $starts . '%'
            ), __FUNCTION__, true);
            foreach ($rows as $row) {
                if ($picture->owns(basename($row->meta_value))) {
                    return true;
                }
            }

            return false;
        }

        // A profile or community picture: its owner's record holds the first ten signs of the name.
        // A community's cover has its address there; the signs stay when the cover is removed.
        $signs = substr($picture->name, 0, 10);
        [$table, $column, $key, $value] = match (true) {
            $picture->area === 'users'  => [$wpdb->usermeta, 'user_id', 'peepso_' . $picture->kind . '_hash', $signs],
            $picture->kind === 'cover'  => [$wpdb->postmeta, 'post_id', GroupCoverUrlRepository::META_KEY, '%/' . $signs . '-cover.%'],
            default                     => [$wpdb->postmeta, 'post_id', 'peepso_group_' . $picture->kind . '_hash', $signs],
        };

        return self::runRead((string) $wpdb->prepare(
            "SELECT {$column} FROM {$table} WHERE {$column} = %d AND meta_key = %s AND meta_value LIKE %s LIMIT 1",
            $picture->ownerId(),
            $key,
            $value
        ), __FUNCTION__, true) !== [];
    }
}
