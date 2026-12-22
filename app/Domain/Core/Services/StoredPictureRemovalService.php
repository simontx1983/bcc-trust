<?php
/**
 * StoredPictureRemovalService — when a picture stops existing, so do its files.
 *
 * A member deletes a photo post, a comment with a picture, a blog post with a
 * cover or pictures in its text, or replaces or removes a page image. The item disappears from every
 * page, but its files used to stay on disk, and their addresses kept opening for
 * anyone who had them. This removes them with the item.
 *
 * Two kinds of file, two proofs:
 *
 *  1. PHOTO POSTS (PeepSo's own files, `<peepso dir>/users/<owner>/photos/`).
 *     The names come from the post's own rows and nothing else. A name must be
 *     a plain file name; the row's owner must be the post's author; a row kept
 *     on remote storage is left alone. The removal itself is bcc-core's
 *     {@see \BCC\Core\Media\MemberFileRemover} inside that member's folder: no
 *     link at any level, nothing outside. A row is removed only when ALL its
 *     files are gone (or were already), so a refused or failed file keeps its
 *     row and a later run can finish.
 *
 *  2. UPLOADED PICTURES (WordPress attachments from the shared cover upload:
 *     blog covers, page images, comment pictures, pictures in an article's
 *     text). An attachment is deleted
 *     only when ALL of this holds: it is an attachment authored by the member
 *     whose item it was; it has no parent post; its file is one of our own
 *     uploads (the `cover-` name); and nothing else uses it
 *     ({@see AttachmentUsageRepository}). Any doubt keeps it.
 *
 * A deleted item that is restored from the trash comes back WITHOUT its picture
 * (no row, no pointer), not with a broken one. The pictures in an article's TEXT go
 * too, but only when the AUTHOR deletes it or its row goes for good. A draft, a hide
 * and a trash by staff keep them. The text itself is not rewritten, so an article
 * restored after its author's delete still names the pictures it lost.
 *
 * Never throws into a request: a failure is logged by id and the item's own delete
 * has already succeeded. Logs carry ids and counts, never a name or a path.
 *
 * @package BCC\Trust\Core\Services
 */

namespace BCC\Trust\Core\Services;

use BCC\Core\Log\Logger;
use BCC\Core\Media\MemberFileRemover;
use BCC\Core\Media\MemberFolders;
use BCC\Core\Repositories\PostMetaRepository;
use BCC\Trust\Core\Repositories\AttachmentUsageRepository;
use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Repositories\PhotoAltRepository;
use BCC\Trust\Core\Repositories\PhotoRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-import-type PhotoFilesRow from PhotoRepository
 */
final class StoredPictureRemovalService
{
    public const POST_TYPE    = 'peepso-post';
    public const COMMENT_TYPE = 'peepso-comment';

    /** The name every picture from the shared cover upload starts with (BlogCoverImageWriter::STORED_NAME_PREFIX). */
    public const UPLOAD_NAME_PREFIX = 'cover-';

    /**
     * The part of an upload's name that every version of the file shares: BlogCoverImageWriter::neutralStoredName()
     * without its extension. A resized version only adds to it (`-300x200`, `-scaled`).
     */
    private const UPLOAD_BASE_NAME = 'cover-[0-9a-f]{16}(?![0-9a-f])';

    /** Pictures of one text that are looked at in one go; each one costs a search through all texts. */
    private const MAX_TEXT_PICTURES = 50;

    public const RELEASED = 'released';
    public const KEPT     = 'kept';

    /** A stored photo name: letters, digits, dot, dash, underscore; no path part. */
    private const FILE_NAME = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,199}$/';

    private PhotoRepository $photos;
    private PhotoAltRepository $alts;
    private AttachmentUsageRepository $usage;

    /** @var (callable(): string)|null the users folder, a seam for tests; default: bcc-core's */
    private $usersRoot;

    /**
     * @param (callable(): string)|null $usersRoot
     */
    public function __construct(
        ?PhotoRepository $photos = null,
        ?PhotoAltRepository $alts = null,
        ?AttachmentUsageRepository $usage = null,
        ?callable $usersRoot = null
    ) {
        $this->photos    = $photos ?? new PhotoRepository();
        $this->alts      = $alts ?? new PhotoAltRepository();
        $this->usage     = $usage ?? new AttachmentUsageRepository();
        $this->usersRoot = $usersRoot;
    }

    // ── A deleted post ───────────────────────────────────────────────────

    /**
     * The post's photo files and rows, and the cover of a blog post. Safe to call for any post id:
     * a post with no photo and no cover is a no-op, and calling twice is harmless.
     *
     * The pictures in an article's text go on two occasions only, see {@see textPicturesGo()}.
     */
    public function onPostRemoved(int $postId): void
    {
        $this->safely('post', $postId, function () use ($postId): void {
            $post = $postId > 0 ? get_post($postId) : null;
            if (!($post instanceof \WP_Post) || $post->post_type !== self::POST_TYPE) {
                return;
            }
            $authorId = (int) $post->post_author;

            $this->removePhotoFiles($postId, $authorId);

            $coverId = (int) get_post_thumbnail_id($postId);
            if ($coverId > 0) {
                delete_post_thumbnail($postId);
                $this->releaseAttachment($coverId, $authorId);
            }

            $names = self::textPicturesGo($authorId) ? self::uploadNames(self::textOf($post)) : [];
            if ($names !== [] && $this->isArticle($postId)) {
                // Its row is still there and its text still names them, so the check leaves this post out.
                $this->releaseTextPictures($postId, $names, $authorId, $postId);
            }
        });
    }

    /**
     * The post row goes for good, or the author deletes the post (a move to the trash plus `bcc_post_deleted`).
     *
     * That event also fires when staff delete a member's post, which may be undone, so the person signed in must
     * be the author: PostsEndpoint hands exactly that id to PostsService::deletePost(), which calls it the owner.
     */
    private static function textPicturesGo(int $authorId): bool
    {
        return doing_action('before_delete_post')
            || (doing_action('bcc_post_deleted') && $authorId > 0 && get_current_user_id() === $authorId);
    }

    /**
     * A deleted comment's picture: the file, and the pointer that would show it again after a restore.
     */
    public function onCommentRemoved(int $commentPostId): void
    {
        $this->safely('comment', $commentPostId, function () use ($commentPostId): void {
            $post = $commentPostId > 0 ? get_post($commentPostId) : null;
            if (!($post instanceof \WP_Post) || $post->post_type !== self::COMMENT_TYPE) {
                return;
            }

            $raw = get_post_meta($commentPostId, CommentRepository::MEDIA_META_KEY, true);
            if (!is_string($raw) || $raw === '') {
                return;
            }
            $media = json_decode($raw, true);
            delete_post_meta($commentPostId, CommentRepository::MEDIA_META_KEY);

            $attachmentId = is_array($media) && isset($media['attachment_id']) ? (int) $media['attachment_id'] : 0;
            if ($attachmentId > 0) {
                $this->releaseAttachment($attachmentId, (int) $post->post_author);
            }
        });
    }

    // ── A replaced or removed image ──────────────────────────────────────

    /**
     * A page image or blog cover was replaced or removed: what it pointed at before may now be unused.
     */
    public function onImageChanged(int $postId, int $previousAttachmentId, int $ownerId): void
    {
        $this->safely('image', $postId, function () use ($postId, $previousAttachmentId, $ownerId): void {
            if ($postId <= 0 || $previousAttachmentId <= 0) {
                return;
            }
            $this->releaseAttachment($previousAttachmentId, $ownerId);
        });
    }

    /**
     * An article's text was saved: an upload the old text named and the saved one does not may now be unused.
     *
     * @param string $previousText the text (body and excerpt) before the save
     */
    public function onArticleTextChanged(int $postId, string $previousText, int $ownerId): void
    {
        $this->safely('text', $postId, function () use ($postId, $previousText, $ownerId): void {
            $before = self::uploadNames($previousText);
            if ($before === []) {
                return;
            }
            $post = get_post($postId);
            if (!($post instanceof \WP_Post)) {
                Logger::warning('[StoredPictureRemoval] the saved text could not be read; pictures kept', ['post_id' => $postId]);

                return;
            }
            // The saved row, not what the caller meant to save: a name that is still in it is still in use.
            $this->releaseTextPictures($postId, array_values(array_diff($before, self::uploadNames(self::textOf($post)))), $ownerId);
        });
    }

    /** The item's own delete has already happened: a failure here is logged by id and never thrown. */
    private function safely(string $what, int $id, callable $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            Logger::warning('[StoredPictureRemoval] picture files not removed', ['what' => $what, 'id' => $id, 'error' => $e->getMessage()]);
        }
    }

    // ── The two proofs ───────────────────────────────────────────────────

    /**
     * Delete an uploaded picture, when it is proven to be the member's own, unattached and unused.
     *
     * @param int $deletedPostId the post being deleted, whose own text does not count as a use; 0 = none
     * @return self::RELEASED|self::KEPT
     */
    public function releaseAttachment(int $attachmentId, int $ownerId, int $deletedPostId = 0): string
    {
        $reason = $this->keepReason($attachmentId, $ownerId, $deletedPostId);
        if ($reason !== null) {
            if ($reason !== 'in_use') {
                // "In use" is the normal answer for a shared picture; anything else is worth a trace.
                Logger::audit('[StoredPictureRemoval] picture kept', ['attachment_id' => $attachmentId, 'owner_id' => $ownerId, 'reason' => $reason]);
            }

            return self::KEPT;
        }

        $deleted = wp_delete_attachment($attachmentId, true);
        if ($deleted === false || $deleted === null) {
            Logger::warning('[StoredPictureRemoval] picture could not be deleted', ['attachment_id' => $attachmentId, 'owner_id' => $ownerId]);

            return self::KEPT;
        }
        Logger::audit('[StoredPictureRemoval] picture deleted', ['attachment_id' => $attachmentId, 'owner_id' => $ownerId]);

        return self::RELEASED;
    }

    /** Why an attachment must stay, or null when it is proven removable. */
    private function keepReason(int $attachmentId, int $ownerId, int $deletedPostId): ?string
    {
        if ($attachmentId <= 0 || $ownerId <= 0) {
            return 'invalid';
        }
        $attachment = get_post($attachmentId);
        if (!($attachment instanceof \WP_Post) || $attachment->post_type !== 'attachment') {
            return 'not_an_attachment';
        }
        if ((int) $attachment->post_author !== $ownerId) {
            return 'author_mismatch';
        }
        if ((int) $attachment->post_parent !== 0) {
            return 'has_parent';
        }
        $file = (string) get_attached_file($attachmentId);
        $name = basename(str_replace('\\', '/', $file));
        if ($name === '' || !str_starts_with($name, self::UPLOAD_NAME_PREFIX)) {
            return 'not_our_upload';
        }
        $stem = (string) preg_replace('/\.[^.]+$/', '', $name);
        if ($stem === '' || $stem === self::UPLOAD_NAME_PREFIX) {
            return 'not_our_upload';
        }

        // A text may name another version of the file than the one on the attachment (WordPress stores
        // `cover-…-scaled.jpg` for a large upload), so ask for the part they share.
        $shared = self::uploadNames($stem)[0] ?? $stem;

        // Null (unreadable) keeps it too: a file kept by mistake can be removed later, the other way round cannot.
        $used = $this->usage->isUsed($attachmentId, $shared, $deletedPostId);
        if ($used === null) {
            return 'usage_unreadable';
        }

        return $used ? 'in_use' : null;
    }

    // ── Pictures in an article's text ────────────────────────────────────

    /** Blog articles only. A marker that could not be read keeps the pictures. */
    private function isArticle(int $postId): bool
    {
        $markers = PostMetaRepository::valuesOrUnknown([$postId], ['_bcc_activity_module']);
        if ($markers === null) {
            Logger::warning('[StoredPictureRemoval] the kind of post could not be read; pictures in its text kept', ['post_id' => $postId]);

            return false;
        }

        return in_array('blog', $markers[$postId]['_bcc_activity_module'] ?? [], true);
    }

    private static function textOf(\WP_Post $post): string
    {
        return $post->post_content . "\n" . $post->post_excerpt;
    }

    /**
     * The shared part of every upload name in a text, each once.
     *
     * Read from the NAME, not from the whole address: the same file is reached through more than one (a resized
     * version, an image proxy). The name is random and the lookup asks for the member's own attachment, so a
     * foreign address cannot point at someone's picture.
     *
     * @return list<string>
     */
    private static function uploadNames(string $text): array
    {
        if (!preg_match_all('/(?<![A-Za-z0-9_-])' . self::UPLOAD_BASE_NAME . '/', $text, $matches)) {
            return [];
        }

        return array_values(array_unique($matches[0]));
    }

    /**
     * @param list<string> $names
     */
    private function releaseTextPictures(int $postId, array $names, int $ownerId, int $deletedPostId = 0): void
    {
        if ($names === []) {
            return;
        }
        if (count($names) > self::MAX_TEXT_PICTURES) {
            Logger::warning('[StoredPictureRemoval] more pictures in one text than are handled at once; the rest are kept', ['post_id' => $postId, 'pictures' => count($names)]);
            $names = array_slice($names, 0, self::MAX_TEXT_PICTURES);
        }

        $ids = $this->usage->ownUploadIds($ownerId, $names);
        if ($ids === null) {
            Logger::warning('[StoredPictureRemoval] the pictures in a text could not be looked up; kept', ['post_id' => $postId]);

            return;
        }
        foreach ($ids as $attachmentId) {
            $this->releaseAttachment($attachmentId, $ownerId, $deletedPostId);
        }
    }

    // ── Photo files ──────────────────────────────────────────────────────

    private function removePhotoFiles(int $postId, int $authorId): void
    {
        $rows = $this->photos->findFilesByPostId($postId);
        if ($rows === null) {
            Logger::warning('[StoredPictureRemoval] photo rows could not be read', ['post_id' => $postId]);

            return;
        }
        if ($rows === []) {
            return;
        }
        if (!class_exists(MemberFileRemover::class) || !class_exists(MemberFolders::class)) {
            Logger::warning('[StoredPictureRemoval] the file remover is not loaded; photo files kept', ['post_id' => $postId]);

            return;
        }
        $usersRoot = $this->usersRoot !== null ? ($this->usersRoot)() : MemberFolders::usersRoot();
        if ($usersRoot === '') {
            Logger::warning('[StoredPictureRemoval] no users folder; photo files kept', ['post_id' => $postId]);

            return;
        }

        $done  = [];
        $files = 0;
        $kept  = 0;
        foreach ($rows as $row) {
            $phoId   = (int) $row->pho_id;
            $ownerId = (int) $row->pho_owner_id;
            if ($ownerId <= 0 || $ownerId !== $authorId) {
                $kept++;
                Logger::audit('[StoredPictureRemoval] photo kept', ['post_id' => $postId, 'photo_id' => $phoId, 'reason' => 'owner_mismatch']);
                continue;
            }
            if ((int) ($row->pho_stored ?? 0) === 1 || (string) ($row->pho_token ?? '') !== '') {
                $kept++;
                Logger::audit('[StoredPictureRemoval] photo kept', ['post_id' => $postId, 'photo_id' => $phoId, 'reason' => 'remote_storage']);
                continue;
            }
            $names = self::fileNames($row);
            if ($names === null) {
                $kept++;
                Logger::audit('[StoredPictureRemoval] photo kept', ['post_id' => $postId, 'photo_id' => $phoId, 'reason' => 'unusable_name']);
                continue;
            }

            // The root is the users folder and the path runs through the member's folder, so a link AT the
            // member's folder is refused like a link at any other level (the shape core's removeFor uses).
            $memberFolder = $usersRoot . '/' . $ownerId;
            $clean        = true;
            if (file_exists($memberFolder) || is_link($memberFolder)) {
                foreach ($names as $relative) {
                    $status = MemberFileRemover::removeFile($usersRoot, $memberFolder . '/' . $relative);
                    if ($status === MemberFileRemover::REMOVED) {
                        $files++;
                    } elseif ($status !== MemberFileRemover::MISSING) {
                        $clean = false;
                    }
                }
            }
            // A member folder that does not exist holds nothing: the files are already gone.

            if ($clean) {
                $done[] = $phoId;
            } else {
                $kept++;
                Logger::warning('[StoredPictureRemoval] a photo file was not removed; its row is kept', ['post_id' => $postId, 'photo_id' => $phoId]);
            }
        }

        if ($done !== []) {
            foreach ($done as $phoId) {
                $this->alts->delete($phoId);
            }
            if (!$this->photos->deleteByIds($done)) {
                Logger::warning('[StoredPictureRemoval] photo rows could not be removed', ['post_id' => $postId]);
            }
        }
        Logger::audit('[StoredPictureRemoval] photo post files', ['post_id' => $postId, 'photos' => count($done), 'files' => $files, 'kept' => $kept]);
    }

    /**
     * The files of one photo row, as paths under the owner's folder. Null when a name is not a plain file name,
     * or when the row's thumbnail list is there but unreadable.
     *
     * @param object $row
     * @phpstan-param PhotoFilesRow $row
     * @return list<string>|null
     */
    private static function fileNames(object $row): ?array
    {
        $main = (string) $row->pho_filesystem_name;
        if (preg_match(self::FILE_NAME, $main) !== 1) {
            return null;
        }
        $paths = ['photos/' . $main];
        // PeepSo keeps the original of an animated picture beside its still, under the same name with .gif.
        if (str_ends_with(strtolower($main), '.jpg')) {
            $paths[] = 'photos/' . substr($main, 0, -4) . '.gif';
        }

        // Nothing recorded (empty text, `[]`) means no thumbnails. Text that is there but does not decode to a
        // list means we cannot tell which files belong to the row: keep the row.
        $rawThumbs = trim((string) ($row->pho_thumbs ?? ''));
        if ($rawThumbs !== '') {
            $thumbs = json_decode($rawThumbs, true);
            if (!is_array($thumbs)) {
                return null;
            }
            foreach ($thumbs as $thumb) {
                if (!is_string($thumb) || $thumb === '' || stripos($thumb, 'amazonaws.com') !== false) {
                    continue;
                }
                $name = basename(str_replace('\\', '/', $thumb));
                if (preg_match(self::FILE_NAME, $name) !== 1) {
                    return null;
                }
                $paths[] = 'photos/thumbs/' . $name;
            }
        }

        return array_values(array_unique($paths));
    }
}
