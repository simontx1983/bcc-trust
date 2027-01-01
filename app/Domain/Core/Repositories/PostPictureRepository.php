<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Repositories;

use BCC\Trust\Core\Support\NamedPicture;
use BCC\Trust\Onchain\Repositories\GuardsReadFailures;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Every stored picture one post shows: its photos, an article's cover and the
 * uploads in an article's text.
 *
 * Only the author's own pictures count. A text can name anybody's picture by
 * its address, and that one is not the post's.
 *
 * Not the post's: pictures in its comments, and those of a post it shares.
 *
 * Uncached: read when somebody asks to block a post's pictures.
 */
final class PostPictureRepository
{
    use GuardsReadFailures;

    /** More than an article holds. */
    private const MAX_UPLOADS = 50;

    /**
     * @param string $post the number or the eight letters from the post's address
     * @return array{pictures: list<NamedPicture>, complete: bool} empty when there is no such post or it has no picture of ours. Not complete = it has more than are read here
     * @throws RepositoryReadFailure when it could not be read
     */
    public function ofPost(string $post): array
    {
        global $wpdb;

        $actId = ctype_digit($post) ? (int) $post : (new PostShortcodeRepository())->resolveActId($post);
        if ($actId === null || $actId <= 0) {
            return ['pictures' => [], 'complete' => true];
        }
        /** @var list<object{ID: string, post_author: string, post_content: string, post_excerpt: string}> $rows */
        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT p.ID, p.post_author, p.post_content, p.post_excerpt
               FROM {$wpdb->prefix}peepso_activities a
               INNER JOIN {$wpdb->posts} p ON p.ID = a.act_external_id AND p.post_type = 'peepso-post'
              WHERE a.act_id = %d
              LIMIT 1",
            $actId
        ), __FUNCTION__, true);
        if ($rows === [] || (int) $rows[0]->post_author <= 0) {
            return ['pictures' => [], 'complete' => true];
        }
        $postId   = (int) $rows[0]->ID;
        $authorId = (int) $rows[0]->post_author;
        $marks    = $this->marksOf($postId);

        $photos = (new PhotoRepository())->findFilesByPostId($postId)
            ?? throw new RepositoryReadFailure(self::class, __FUNCTION__, 'the photos of a post could not be read');

        $files = [];
        foreach ($photos as $photo) {
            if ((int) $photo->pho_owner_id !== $authorId) {
                continue;
            }
            $files[] = 'users/' . $authorId . '/photos/' . $photo->pho_filesystem_name;
            // PeepSo keeps some photos of a community's posts in the community's folder.
            if (($marks['peepso_group_id'] ?? 0) > 0) {
                $files[] = 'groups/' . $marks['peepso_group_id'] . '/photos/' . $photo->pho_filesystem_name;
            }
        }
        $names = array_values(array_unique(array_map(static fn (NamedPicture $named): string => $named->name, NamedPicture::allIn($rows[0]->post_content . "\n" . $rows[0]->post_excerpt))));
        foreach ($this->uploadsOf($authorId, $marks['_thumbnail_id'] ?? 0, $names) as $path) {
            $files[] = 'uploads/' . $path;
        }

        $pictures = [];
        foreach ($files as $file) {
            $picture = NamedPicture::ofFile($file);
            if ($picture !== null) {
                $pictures[$picture->key()] = $picture;
            }
        }

        return ['pictures' => array_values($pictures), 'complete' => count($photos) < PhotoRepository::FILES_ROW_CAP && count($names) <= self::MAX_UPLOADS];
    }

    /**
     * @return array<string, int> the post's community and its cover, by key
     * @throws RepositoryReadFailure
     */
    private function marksOf(int $postId): array
    {
        global $wpdb;

        /** @var list<object{meta_key: string, meta_value: string}> $rows */
        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT meta_key, meta_value FROM {$wpdb->postmeta}
              WHERE post_id = %d AND meta_key IN ('peepso_group_id', '_thumbnail_id')
              ORDER BY meta_id DESC
              LIMIT 20",
            $postId
        ), __FUNCTION__, true);
        $marks = [];
        foreach ($rows as $row) {
            $marks[$row->meta_key] = (int) $row->meta_value;
        }

        return $marks;
    }

    /**
     * @param list<string> $names
     * @return list<string> paths below the uploads folder
     * @throws RepositoryReadFailure
     */
    private function uploadsOf(int $authorId, int $coverId, array $names): array
    {
        global $wpdb;

        $names = array_slice($names, 0, self::MAX_UPLOADS);
        if ($coverId <= 0 && $names === []) {
            return [];
        }
        $named = $names === [] ? '' : ' OR p.post_name IN (' . implode(', ', array_fill(0, count($names), '%s')) . ')';

        /** @var list<object{meta_value: string}> $rows */
        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT m.meta_value
               FROM {$wpdb->posts} p
               INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wp_attached_file'
              WHERE p.post_type = 'attachment' AND p.post_author = %d AND (p.ID = %d{$named})
              LIMIT %d",
            ...[$authorId, $coverId, ...$names, self::MAX_UPLOADS + 1]
        ), __FUNCTION__, true);

        return array_map(static fn (object $row): string => $row->meta_value, $rows);
    }
}
