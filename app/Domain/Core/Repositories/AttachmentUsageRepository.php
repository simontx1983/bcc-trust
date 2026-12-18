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
 *     pasted into a body by its address).
 *
 * `$exceptPostId` leaves out the post that is being released, whose own pointer
 * is about to go.
 *
 * FAIL CLOSED: a read that failed answers null, and the caller treats null as
 * "in use": a file kept by mistake is recoverable, a file deleted by mistake is
 * not. Every query is bounded (LIMIT 1).
 *
 * @package BCC\Trust\Core\Repositories
 */

namespace BCC\Trust\Core\Repositories;

use BCC\Trust\Core\Database\TableRegistry;

if (!defined('ABSPATH')) {
    exit;
}

final class AttachmentUsageRepository
{
    /**
     * True when something else still uses the picture, false when nothing does, null when it could not be read.
     *
     * @param string $fileStem the stored file's name without its extension; empty = skip the text check (never: the caller refuses an empty stem)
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
            "SELECT post_id FROM {$meta} WHERE meta_key = '_thumbnail_id' AND meta_value = %s AND post_id <> %d LIMIT 1",
            (string) $attachmentId,
            $exceptPostId
        );

        // A comment's picture: the JSON blob holds `"attachment_id":<id>` followed by a comma or the closing brace.
        $queries[] = $wpdb->prepare(
            "SELECT post_id FROM {$meta} WHERE meta_key = %s AND (meta_value LIKE %s OR meta_value LIKE %s) AND post_id <> %d LIMIT 1",
            CommentRepository::MEDIA_META_KEY,
            '%' . $wpdb->esc_like('"attachment_id":' . $attachmentId . ',') . '%',
            '%' . $wpdb->esc_like('"attachment_id":' . $attachmentId . '}') . '%',
            $exceptPostId
        );

        // The text of a post or comment that spells the file's name.
        $queries[] = $wpdb->prepare(
            "SELECT ID FROM {$posts} WHERE post_type NOT IN ('attachment', 'revision') AND post_content LIKE %s AND ID <> %d LIMIT 1",
            '%' . $wpdb->esc_like($fileStem) . '%',
            $exceptPostId
        );

        // An operator profile's logo. (No table-exists probe: a missing table makes the read fail, and a failed read keeps the picture.)
        $profiles  = TableRegistry::operatorProfiles();
        $queries[] = $wpdb->prepare(
            "SELECT user_id FROM {$profiles} WHERE logo_attachment_id = %d LIMIT 1",
            $attachmentId
        );

        foreach ($queries as $sql) {
            $wpdb->last_error = '';
            $found = $wpdb->get_var($sql);
            if (self::lastError($wpdb) !== '') {
                return null;
            }
            if ($found !== null && $found !== '') {
                return true;
            }
        }

        return false;
    }

    /** Read apart from the reset above, so the answer is what the query left behind. */
    private static function lastError(\wpdb $db): string
    {
        return (string) $db->last_error;
    }
}
