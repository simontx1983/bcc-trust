<?php
/**
 * PhotoRepository — read-side access to peepso_photos for the v1.5
 * photo body hydrator.
 *
 * BCC writes route through bcc-core's PeepSoPhotoWriter (single-graph
 * rule, mirrors PeepSoReactionRepository's read-only pattern). This
 * repo reads, with ONE exception: {@see self::deleteByIds()} removes the
 * rows of a photo post that has been deleted, after its files are gone
 * (PeepSo's own photos plugin removes the same rows when it deletes a post;
 * BCC trashes instead, so nothing else would).
 *
 * Backing table: {prefix}peepso_photos
 *   pho_id, pho_post_id, pho_owner_id, pho_album_id, pho_module_id,
 *   pho_file_name, pho_orig_name, pho_filesystem_name, pho_size,
 *   pho_ext, pho_thumbs (JSON), pho_token (S3), pho_stored (bool)
 *
 * For V1 we surface the full image URL only — no thumbnail variant.
 * The feed page caps at 20 items so per-card image bandwidth stays
 * bounded; introducing thumbnail-variant logic now would be premature
 * (a thumbnail micro-optimization that adds complexity for no real
 * win). When the cap goes up, lift `pho_thumbs` JSON parsing into
 * this repo and surface a `thumbnail_url` on the body.
 *
 * S3 mode: when `pho_stored = 1` and `pho_token` is set, PeepSo
 * stores the photo on Amazon S3. V1 BCC does not handle S3 URL
 * construction; sites running PeepSo's S3 photo storage will see
 * the photo URL fall back to the local-storage convention, which
 * may 404 on S3-only deployments. Documented as a Phase 2 follow-up
 * — most BCC installs run local storage today.
 *
 * @package BCC\Trust\Core\Repositories
 * @since v1.5 (2026-05, Phase 1b photo composer)
 */

namespace BCC\Trust\Core\Repositories;

use BCC\Core\Repositories\ProbesReads;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type PhotoRow object{
 *   pho_id: int|numeric-string,
 *   pho_post_id: int|numeric-string,
 *   pho_owner_id: int|numeric-string,
 *   pho_filesystem_name: string,
 *   pho_ext: string|null,
 *   pho_token: string|null,
 *   pho_stored: int|numeric-string|null
 * }
 * @phpstan-type PhotoFilesRow object{
 *   pho_id: int|numeric-string,
 *   pho_post_id: int|numeric-string,
 *   pho_owner_id: int|numeric-string,
 *   pho_filesystem_name: string,
 *   pho_thumbs: string|null,
 *   pho_token: string|null,
 *   pho_stored: int|numeric-string|null
 * }
 */
final class PhotoRepository
{
    use ProbesReads;

    private const TABLE_SUFFIX = 'peepso_photos';

    private const COLUMNS = 'pho_id, pho_post_id, pho_owner_id, pho_filesystem_name, pho_ext, pho_token, pho_stored';

    /** What removing a photo's files needs: the names it was stored under, never more. */
    private const COLUMNS_FILES = 'pho_id, pho_post_id, pho_owner_id, pho_filesystem_name, pho_thumbs, pho_token, pho_stored';

    /** The most photos one post can hold in a removal (a post holds a handful; this is a ceiling, not a page). */
    private const FILES_ROW_CAP = 100;

    private static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::TABLE_SUFFIX;
    }

    /**
     * Batch-load photo rows for a list of parent wp_post IDs. One
     * SELECT per feed page; bounded IN(...) with at most page-size
     * placeholders (~20 typical, 50 max).
     *
     * Returns a map keyed by `pho_post_id` (the parent's wp_post.ID,
     * which is what FeedItem.external_id carries for photo kinds) →
     * the first PhotoRow for that post. Multi-photo posts return only
     * the first row in V1 (single-photo composer), matching the
     * Phase 1b composer's single-photo constraint.
     *
     * Empty input returns []. Missing entries in the result mean "no
     * photo row found for this post" — caller should fall through to
     * an empty body or a safe placeholder.
     *
     * @param list<int> $postIds
     * @return array<int, object>
     * @phpstan-return array<int, PhotoRow>
     */
    public function findByPostIds(array $postIds): array
    {
        if ($postIds === []) {
            return [];
        }

        // Filter + dedupe + bound the IN clause.
        $clean = [];
        foreach ($postIds as $id) {
            $iid = (int) $id;
            if ($iid > 0) {
                $clean[$iid] = true;
            }
        }
        if ($clean === []) {
            return [];
        }
        $ids = array_keys($clean);

        global $wpdb;
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));

        $sql = 'SELECT ' . self::COLUMNS . '
                  FROM ' . self::table() . '
                 WHERE pho_post_id IN (' . $placeholders . ')
                 ORDER BY pho_id ASC';

        /** @phpstan-var list<PhotoRow>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...$ids));
        if (!is_array($rows)) {
            return [];
        }

        // Index by pho_post_id, first-row-wins (multi-photo posts
        // surface only their cover image in V1).
        $out = [];
        foreach ($rows as $r) {
            $postId = (int) $r->pho_post_id;
            if ($postId > 0 && !isset($out[$postId])) {
                $out[$postId] = $r;
            }
        }
        return $out;
    }

    /**
     * Batch-load all photos in a single album, newest first. Bounded
     * by `$limit` (defaults to 200 — comfortable headroom for a single
     * album view without unbounded scans). Owner filter is a
     * defense-in-depth check so a stale album_id from a different user
     * can't leak rows.
     *
     * ⚠ Every row, whatever post it came from: the OWNER's read. Anyone
     * else's goes through {@see findVisibleByAlbumId()}.
     *
     * Returns photos in `pho_id DESC` order — PeepSo's stored timeline
     * (no `pho_created` on this table, the ID is the only stable
     * ordering signal).
     *
     * @return list<object>
     * @phpstan-return list<PhotoRow>
     */
    public function findByAlbumId(int $albumId, int $ownerId, int $limit = 200): array
    {
        if ($albumId <= 0 || $ownerId <= 0) {
            return [];
        }

        $limit = max(1, min(500, $limit));

        global $wpdb;
        $sql = 'SELECT ' . self::COLUMNS . '
                  FROM ' . self::table() . '
                 WHERE pho_album_id = %d
                   AND pho_owner_id = %d
                 ORDER BY pho_id DESC
                 LIMIT %d';

        /** @phpstan-var list<PhotoRow>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare($sql, $albumId, $ownerId, $limit));
        return is_array($rows) ? $rows : [];
    }

    /**
     * {@see findByAlbumId()} for a viewer who is not the owner: only photos
     * whose source post is in $sourcePostIds
     * (`PeepSoAlbumAccess::visibleSourcePostIds()`).
     *
     * ⚠ The filter is in the WHERE, before the LIMIT, so the newest $limit
     * VISIBLE photos come back however many others the album holds.
     *
     * @param list<int> $sourcePostIds 0 stands for a photo without a post
     * @return list<object>|null null when the read failed, never "no photos"
     * @phpstan-return list<PhotoRow>|null
     */
    public function findVisibleByAlbumId(int $albumId, int $ownerId, array $sourcePostIds, int $limit = 200): ?array
    {
        if ($albumId <= 0 || $ownerId <= 0 || $sourcePostIds === []) {
            return [];
        }

        global $wpdb;
        $sql = 'SELECT ' . self::COLUMNS . '
                  FROM ' . self::table() . '
                 WHERE pho_album_id = %d
                   AND pho_owner_id = %d
                   AND pho_post_id IN (' . self::intPlaceholders($sourcePostIds) . ')
                 ORDER BY pho_id DESC
                 LIMIT %d';

        /** @phpstan-var list<PhotoRow>|null $rows */
        $rows = self::trustedRows((string) $wpdb->prepare(
            $sql,
            $albumId,
            $ownerId,
            ...[...$sourcePostIds, max(1, min(500, $limit))]
        ));

        return $rows;
    }

    /**
     * How many photos each of $ownerId's albums shows a viewer who may see
     * $sourcePostIds. One aggregate for every album; an album with none is
     * absent.
     *
     * @param list<int> $sourcePostIds 0 stands for a photo without a post
     * @return array<int, int>|null album id => count; null when the read failed
     */
    public function countVisibleByAlbum(int $ownerId, array $sourcePostIds): ?array
    {
        if ($ownerId <= 0 || $sourcePostIds === []) {
            return [];
        }

        global $wpdb;
        $rows = self::trustedRows((string) $wpdb->prepare(
            'SELECT pho_album_id, COUNT(*) AS photo_count
               FROM ' . self::table() . '
              WHERE pho_owner_id = %d
                AND pho_post_id IN (' . self::intPlaceholders($sourcePostIds) . ')
              GROUP BY pho_album_id',
            $ownerId,
            ...$sourcePostIds
        ));
        if ($rows === null) {
            return null;
        }

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) ($row->pho_album_id ?? 0)] = (int) ($row->photo_count ?? 0);
        }

        return $counts;
    }

    /**
     * Of $photoIds (album covers), the ones a viewer who may see
     * $sourcePostIds is shown.
     *
     * @param list<int> $photoIds
     * @param list<int> $sourcePostIds 0 stands for a photo without a post
     * @return array<int, object>|null pho_id => row; null when the read failed
     * @phpstan-return array<int, PhotoRow>|null
     */
    public function findVisibleByIds(array $photoIds, int $ownerId, array $sourcePostIds): ?array
    {
        $photoIds = array_values(array_filter($photoIds, static fn (int $id): bool => $id > 0));
        if ($photoIds === [] || $ownerId <= 0 || $sourcePostIds === []) {
            return [];
        }

        global $wpdb;
        /** @phpstan-var list<PhotoRow>|null $rows */
        $rows = self::trustedRows((string) $wpdb->prepare(
            'SELECT ' . self::COLUMNS . '
               FROM ' . self::table() . '
              WHERE pho_id IN (' . self::intPlaceholders($photoIds) . ')
                AND pho_owner_id = %d
                AND pho_post_id IN (' . self::intPlaceholders($sourcePostIds) . ')',
            ...[...$photoIds, $ownerId, ...$sourcePostIds]
        ));
        if ($rows === null) {
            return null;
        }

        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row->pho_id] = $row;
        }

        return $byId;
    }

    /** @param non-empty-list<int> $ids */
    private static function intPlaceholders(array $ids): string
    {
        return implode(',', array_fill(0, count($ids), '%d'));
    }

    /**
     * Resolve the owner user id for a photo by its `pho_id`. Returns
     * null when the photo doesn't exist (deleted, never uploaded, or
     * unknown id). Used by the §3.3.9 alt-text write endpoint to
     * verify `current_user_id() === pho_owner_id` before storing the
     * author-supplied alt — single PK lookup, no JOIN.
     *
     * Note: this is a read against PeepSo's own table, mirroring the
     * "BCC reads peepso_photos, never writes" rule documented in the
     * file-level docblock above.
     */
    public function findOwnerByPhotoId(int $phoId): ?int
    {
        if ($phoId <= 0) {
            return null;
        }

        global $wpdb;
        $owner = $wpdb->get_var($wpdb->prepare(
            'SELECT pho_owner_id FROM ' . self::table() . ' WHERE pho_id = %d LIMIT 1',
            $phoId
        ));

        if ($owner === null || $owner === '') {
            return null;
        }
        return (int) $owner;
    }

    /**
     * The photo rows of one post, with the names their files were stored under. Null when the
     * read failed: an unreadable list must never be taken for "no photos".
     *
     * @return list<object>|null
     * @phpstan-return list<PhotoFilesRow>|null
     */
    public function findFilesByPostId(int $postId): ?array
    {
        if ($postId <= 0) {
            return [];
        }

        global $wpdb;
        $sql = 'SELECT ' . self::COLUMNS_FILES . '
                  FROM ' . self::table() . '
                 WHERE pho_post_id = %d
                 ORDER BY pho_id ASC
                 LIMIT ' . self::FILES_ROW_CAP;

        /** @phpstan-var list<PhotoFilesRow>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare($sql, $postId));
        if (!is_array($rows) || (string) $wpdb->last_error !== '') {
            return null;
        }

        return $rows;
    }

    /**
     * Remove photo rows by id, after their files are gone.
     *
     * @param list<int> $phoIds
     */
    public function deleteByIds(array $phoIds): bool
    {
        $ids = [];
        foreach ($phoIds as $id) {
            if ((int) $id > 0) {
                $ids[(int) $id] = true;
            }
        }
        if ($ids === []) {
            return true;
        }

        global $wpdb;
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $result       = $wpdb->query($wpdb->prepare(
            'DELETE FROM ' . self::table() . ' WHERE pho_id IN (' . $placeholders . ')',
            ...array_keys($ids)
        ));

        return $result !== false;
    }

    /**
     * Resolve the public URL for a photo row.
     *
     * Local-storage convention: `<peepso_uri>users/<owner>/photos/<filename>`.
     * Mirrors PeepSoPhotosModel::get_photo_thumbs_url's URL pattern
     * (without the /thumbs/ segment). Returns empty string when the
     * photo is S3-only (`pho_stored = 1` with `pho_token`) — V1 does
     * not construct S3 URLs; the caller surfaces "" and the frontend
     * gracefully omits the image.
     *
     * @param object $row
     * @phpstan-param PhotoRow $row
     */
    public static function resolvePhotoUrl(object $row): string
    {
        $stored = (int) ($row->pho_stored ?? 0);
        $token  = (string) ($row->pho_token ?? '');
        if ($stored === 1 && $token !== '') {
            // S3 mode — V1 does not resolve. Phase 2 will read PeepSo
            // option `photos_aws_s3_*` config and construct the
            // signed URL or CloudFront prefix.
            return '';
        }

        $owner    = (int) ($row->pho_owner_id ?? 0);
        $filename = (string) ($row->pho_filesystem_name ?? '');
        if ($owner <= 0 || $filename === '') {
            return '';
        }

        if (!class_exists('PeepSo')) {
            return '';
        }

        $base = (string) \PeepSo::get_peepso_uri();
        if ($base === '') {
            return '';
        }

        return $base . 'users/' . $owner . '/photos/' . $filename;
    }
}
