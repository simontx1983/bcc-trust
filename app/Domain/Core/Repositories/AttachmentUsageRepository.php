<?php
/**
 * AttachmentUsageRepository — "is this uploaded picture still used anywhere?"
 *
 * One answer, read-only: before an uploaded picture is deleted because the item
 * that carried it is gone, every place that can still point at it is asked.
 *
 * The places:
 *   - a post's featured image (`_thumbnail_id`): a blog cover or a page image;
 *   - a comment's picture (`CommentRepository::MEDIA_META_KEY`, a JSON blob);
 *   - an operator profile's logo (`bcc_operator_profiles.logo_attachment_id`);
 *   - the text of any post or comment that spells the file's name (a picture
 *     pasted into a body or an excerpt by its address). Every status counts: a
 *     draft and a trashed post can come back;
 *   - a dispute's evidence link (`bcc_disputes.evidence_url`) that spells the
 *     file's name. Every status counts: a closed dispute keeps its record.
 *
 * Callers remove the pointer of the item being deleted BEFORE asking, so a pointer
 * that is still there belongs to something that stays. The text of a post cannot be
 * removed first, so the post that is being deleted is named instead.
 *
 * FAIL CLOSED: a read that failed answers null, and the caller treats null as
 * "in use": a file kept by mistake is recoverable, a file deleted by mistake is
 * not. Every query is bounded.
 *
 * @package BCC\Trust\Core\Repositories
 */

namespace BCC\Trust\Core\Repositories;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Disputes\Repositories\DisputeRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class AttachmentUsageRepository
{
    /**
     * True when something else still uses the picture, false when nothing does, null when it could not be read.
     *
     * @param string $fileStem the stored file's name without its extension; empty = skip the text check (never: the caller refuses an empty stem)
     * @param int    $exceptPostId a post whose own text does not count, because it is being deleted; 0 = none
     */
    public function isUsed(int $attachmentId, string $fileStem, int $exceptPostId = 0): ?bool
    {
        if ($attachmentId <= 0 || $fileStem === '') {
            return null;
        }

        global $wpdb;
        $meta  = $wpdb->postmeta;
        $posts = $wpdb->posts;

        $queries = [];

        // A featured image on some other post.
        $queries[] = $wpdb->prepare(
            "SELECT post_id FROM {$meta} WHERE meta_key = '_thumbnail_id' AND meta_value = %s LIMIT 1",
            (string) $attachmentId
        );

        // A comment's picture: the JSON blob holds `"attachment_id":<id>` followed by a comma or the closing brace.
        $queries[] = $wpdb->prepare(
            "SELECT post_id FROM {$meta} WHERE meta_key = %s AND (meta_value LIKE %s OR meta_value LIKE %s) LIMIT 1",
            CommentRepository::MEDIA_META_KEY,
            '%' . $wpdb->esc_like('"attachment_id":' . $attachmentId . ',') . '%',
            '%' . $wpdb->esc_like('"attachment_id":' . $attachmentId . '}') . '%'
        );

        // The text of a post or comment that spells the file's name.
        $named     = '%' . $wpdb->esc_like($fileStem) . '%';
        $queries[] = $wpdb->prepare(
            "SELECT ID FROM {$posts}
              WHERE post_type NOT IN ('attachment', 'revision')
                AND ID <> %d
                AND (post_content LIKE %s OR post_excerpt LIKE %s)
              LIMIT 1",
            $exceptPostId,
            $named,
            $named
        );

        // An operator profile's logo. (No table-exists probe: a missing table makes the read fail, and a failed read keeps the picture.)
        $profiles  = TableRegistry::operatorProfiles();
        $queries[] = $wpdb->prepare(
            "SELECT user_id FROM {$profiles} WHERE logo_attachment_id = %d LIMIT 1",
            $attachmentId
        );

        // A dispute's evidence link that spells the file's name.
        $disputes  = DisputeRepository::disputes_table();
        $queries[] = $wpdb->prepare(
            "SELECT id FROM {$disputes} WHERE evidence_url LIKE %s LIMIT 1",
            $named
        );

        foreach ($queries as $sql) {
            $wpdb->last_error = '';
            $found = $wpdb->get_var($sql);
            if (self::lastError() !== '') {
                return null;
            }
            if ($found !== null && $found !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * The member's own uploads with these names (the stored name without extension or size, which WordPress keeps
     * as the attachment's slug). One indexed read for all of them.
     *
     * @param list<string> $names
     * @return list<int>|null null when it could not be read
     */
    public function ownUploadIds(int $ownerId, array $names): ?array
    {
        if ($ownerId <= 0) {
            return null;
        }
        if ($names === []) {
            return [];
        }

        global $wpdb;
        $marks = implode(', ', array_fill(0, count($names), '%s'));

        $wpdb->last_error = '';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts}
              WHERE post_name IN ({$marks})
                AND post_type = 'attachment'
                AND post_author = %d
              ORDER BY ID ASC
              LIMIT %d",
            ...[...$names, $ownerId, count($names)]
        ));
        if (!is_array($rows) || self::lastError() !== '') {
            return null;
        }

        return array_values(array_map(static fn (object $row): int => (int) ($row->ID ?? 0), $rows));
    }

    /** Read apart from the reset above, so the answer is what the query left behind. */
    private static function lastError(): string
    {
        global $wpdb;

        return (string) $wpdb->last_error;
    }
}
