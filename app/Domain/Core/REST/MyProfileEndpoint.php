<?php
/**
 * MyProfileEndpoint — handles /bcc/v1/me/profile.
 *
 * Five routes covering the §3.1 "Profile + account" settings surface:
 *
 *   PATCH  /me/profile           — update bio (text)
 *   POST   /me/profile/avatar    — upload custom avatar (multipart)
 *   DELETE /me/profile/avatar    — remove custom avatar (revert to default)
 *   POST   /me/profile/cover     — upload cover photo (multipart)
 *   DELETE /me/profile/cover     — remove cover photo
 *
 * Auth: required. Self-only — every route operates on `get_current_user_id()`
 * with no admin-override surface in V1. Anonymous requests return 401 with
 * the canonical error envelope (§1.4).
 *
 * Bio storage: `wp_users.description` via `wp_update_user`. Sanitized with
 * `sanitize_textarea_field` (strips ALL tags) and length-capped at 500
 * chars. The User view-model already exposes the bio via
 * `UserViewService::resolveBio` — no read-side change needed.
 *
 * Avatar / cover storage: PeepSo owns the image pipeline (resize, multiple
 * sizes, hash-named filesystem, user_meta `peepso_avatar_hash` /
 * `peepso_cover_hash`). We wrap PeepSo's PUBLIC methods on PeepSoUser
 * rather than reimplementing image processing:
 *   - move_avatar_file($src, $delete) + finalize_move_avatar_file($add_to_stream)
 *   - delete_avatar()
 *   - move_cover_file($src, $add_to_stream)
 *   - delete_cover_photo()
 *
 * If PeepSo is not loaded (defense-in-depth — the headless cleanup left
 * PeepSo as the canonical user/profile data layer), avatar/cover routes
 * return 503 with `bcc_peepso_unavailable`. Bio still works because it's
 * pure WordPress.
 *
 * Response shape (every route on success): the full updated User
 * view-model per §3.1, so the frontend can replace its local cache
 * without a separate refetch.
 *
 * Cache: `no-store` — per-viewer mutation responses with no shared-cache
 * value.
 *
 * @package BCC\Trust\Core\REST
 * @since V2 Phase 2 (Profile + account)
 */

declare(strict_types=1);

namespace BCC\Trust\Core\REST;

use BCC\Core\Media\ImageNormaliser;
use BCC\Core\PeepSo\PeepSoMediaCache;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Support\BearerAuth;
use BCC\Trust\Core\Support\PlainTextFields;
use BCC\Trust\Core\Support\ReservedWords;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class MyProfileEndpoint
{
    private const ROUTE_NAMESPACE = 'bcc/v1';

    /** Bio max length — matches PeepSo's typical profile-text cap. */
    private const BIO_MAX_LENGTH = 500;

    /** wp_users.display_name is VARCHAR(250); 60 is the display budget. */
    private const DISPLAY_NAME_MAX_LENGTH = 60;

    /** Avatar upload size cap in bytes (2 MB). PeepSo will resize smaller. */
    private const AVATAR_MAX_BYTES = 2 * 1024 * 1024;

    /** Cover photo upload size cap in bytes (5 MB). Covers are larger. */
    private const COVER_MAX_BYTES = 5 * 1024 * 1024;

    /**
     * Max total pixels (width × height) accepted before the image is handed
     * to GD/Imagick. A small (< max-bytes) but pixel-huge image is a
     * decompression bomb — it expands to a massive in-memory bitmap on decode
     * and OOMs the worker, so MIME + byte-size checks alone don't stop it.
     * 24 MP (~a 6000×4000 photo) is far above any avatar/cover need.
     */
    private const MAX_IMAGE_PIXELS = 24_000_000;

    /** Max single-side length — guards extreme-aspect-ratio bombs (e.g. 1×10⁶). */
    private const MAX_IMAGE_SIDE = 10_000;

    /**
     * Allowed image MIME types. Server detects actual MIME via
     * `wp_check_filetype_and_ext` rather than trusting the request's
     * Content-Type header.
     *
     * @var list<string>
     */
    private const ALLOWED_IMAGE_TYPES = [
        'image/jpeg',
        'image/png',
        'image/webp',
    ];

    public static function register(): void
    {
        $instance = new self();

        // PATCH /me/profile — update bio (text only).
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/me/profile',
            [
                'methods'             => WP_REST_Server::EDITABLE,
                'callback'            => [$instance, 'patch'],
                'permission_callback' => '__return_true',
            ]
        );

        // POST /me/profile/avatar — upload avatar.
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/me/profile/avatar',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$instance, 'uploadAvatar'],
                'permission_callback' => '__return_true',
            ]
        );

        // DELETE /me/profile/avatar — remove avatar (revert to default).
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/me/profile/avatar',
            [
                'methods'             => WP_REST_Server::DELETABLE,
                'callback'            => [$instance, 'deleteAvatar'],
                'permission_callback' => '__return_true',
            ]
        );

        // POST /me/profile/cover — upload cover photo.
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/me/profile/cover',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$instance, 'uploadCover'],
                'permission_callback' => '__return_true',
            ]
        );

        // DELETE /me/profile/cover — remove cover photo.
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/me/profile/cover',
            [
                'methods'             => WP_REST_Server::DELETABLE,
                'callback'            => [$instance, 'deleteCover'],
                'permission_callback' => '__return_true',
            ]
        );

        // PATCH /me/profile/cover/position — drag-to-position cover crop.
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/me/profile/cover/position',
            [
                'methods'             => WP_REST_Server::EDITABLE,
                'callback'            => [$instance, 'patchCoverPosition'],
                'permission_callback' => '__return_true',
            ]
        );
    }

    // ──────────────────────────────────────────────────────────────────
    // Bio
    // ──────────────────────────────────────────────────────────────────

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function patch(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        // Per-ACCOUNT limit on cheap self-scoped writes (F-134).
        if (!\BCC\Core\Security\Throttle::allow('me_write', \BCC\Trust\Core\REST\Auth\AuthSupport::ME_WRITE_RATE_LIMIT, 60, 'me_write:' . $userId)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests. Please slow down.', 429);
        }

        // §M suspension gate (F-109): bio and display name are public content.
        if (!\BCC\Core\Permissions\Permissions::is_not_suspended($userId, false)) {
            return ApiResponse::error('bcc_forbidden', 'Your account is suspended.', 403);
        }

        // Text-only profile fields: `bio` and — since the display-name
        // hygiene slice (owner-directed 2026-08-06) — `display_name`.
        // At least one must be present.
        $bioRaw     = $request->get_param('bio');
        $displayRaw = $request->get_param('display_name');
        if ($bioRaw === null && $displayRaw === null) {
            return ApiResponse::error(
                'bcc_invalid_request',
                'No profile fields provided. Pass `bio` and/or `display_name`.',
                422
            );
        }

        $update = ['ID' => $userId];

        if ($bioRaw !== null) {
            if (!is_string($bioRaw)) {
                return ApiResponse::error(
                    'bcc_invalid_request',
                    'Field `bio` must be a string.',
                    422
                );
            }
            $bio = sanitize_textarea_field($bioRaw);
            // Characters, as the message says, not bytes (F-294): a bio in
            // a non-Latin script hit the limit at a fraction of 500.
            if (mb_strlen($bio) > self::BIO_MAX_LENGTH) {
                return ApiResponse::error(
                    'bcc_invalid_request',
                    sprintf('Bio must be %d characters or fewer.', self::BIO_MAX_LENGTH),
                    422
                );
            }
            $update['description'] = $bio;
        }

        if ($displayRaw !== null) {
            if (!is_string($displayRaw)) {
                return ApiResponse::error(
                    'bcc_invalid_request',
                    'Field `display_name` must be a string.',
                    422
                );
            }
            $display = sanitize_text_field($displayRaw);
            if ($display === '' || mb_strlen($display) > self::DISPLAY_NAME_MAX_LENGTH) {
                return ApiResponse::error(
                    'bcc_invalid_request',
                    sprintf('Display name must be 1–%d characters.', self::DISPLAY_NAME_MAX_LENGTH),
                    422
                );
            }
            // Same hygiene gate the signup paths apply — but here an
            // unacceptable value is a hard 422 (the user is explicitly
            // choosing a name; silently substituting the handle would
            // be a lie), with the reason spelled out.
            if (\BCC\Trust\Core\REST\Auth\AuthSupport::sanitizePublicDisplayName($display, true) === '') {
                return ApiResponse::error(
                    'bcc_invalid_request',
                    'Display names cannot contain "@" or start with the reserved "u_" prefix.',
                    422
                );
            }
            // Staff may use these words, and a name saved before this rule
            // may be sent again unchanged.
            if (ReservedWords::inName($display)
                && !BearerAuth::userIsAdmin($userId)
                && !self::isStoredName($userId, $display)
            ) {
                return ApiResponse::error(
                    'bcc_display_name_reserved',
                    'Display names can\'t use the words "admin" or "support".',
                    422
                );
            }
            $update['display_name'] = $display;
        }

        // wp_slash(): wp_update_user() takes one level of backslashes off.
        $result = wp_update_user(wp_slash($update));
        if (is_wp_error($result)) {
            return ApiResponse::error(
                'bcc_internal_error',
                'Could not update profile. Please try again.',
                500
            );
        }

        return self::userResponse($userId);
    }

    /** True when $display is the name $userId already has, as the API hands it out. */
    private static function isStoredName(int $userId, string $display): bool
    {
        $user = get_userdata($userId);

        return $user !== false && PlainTextFields::decode((string) $user->display_name) === PlainTextFields::decode($display);
    }

    // ──────────────────────────────────────────────────────────────────
    // Avatar
    // ──────────────────────────────────────────────────────────────────

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function uploadAvatar(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        // F-58 throttle FIRST (the throttle-before-credentials rule, as on
        // the page-claim and watch routes).
        $throttled = self::throttleImageUpload($userId);
        if ($throttled !== null) {
            return $throttled;
        }

        // §M suspension gate (F-109): uploading is gated; deleting your own
        // avatar stays open (removing content).
        if (!\BCC\Core\Permissions\Permissions::is_not_suspended($userId, false)) {
            return ApiResponse::error('bcc_forbidden', 'Your account is suspended.', 403);
        }

        $peepso = self::peepsoUserOrError($userId);
        if ($peepso instanceof WP_REST_Response) {
            return $peepso; // PeepSo not loaded — error envelope already built.
        }

        $file = self::extractFile($request, 'avatar', self::AVATAR_MAX_BYTES);
        if ($file instanceof WP_REST_Response) {
            return $file; // Validation error.
        }

        // PeepSoUser::move_avatar_file() handles resize + multi-size
        // generation; finalize_move_avatar_file(false) commits without adding
        // an activity-stream entry — an avatar change is a profile update, not
        // a feed post (PeepSo otherwise auto-posts every avatar swap; same
        // class of bug as the old comment-posted-as-a-normal-post issue).
        //
        // CAVEAT: passing false ALSO suppresses PeepSo's
        // `peepso_user_after_change_avatar` action (it is gated by the same
        // $add_to_stream flag — peepso/classes/user.php:1393). That action is
        // what UserLifecycleService listens on to credit the `complete_profile`
        // quest, so we must emit the quest signal directly below or an avatar
        // upload silently stops counting toward the quest.
        try {
            $peepso->move_avatar_file($file['tmp_name'], true);
            $peepso->finalize_move_avatar_file(false);
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::error('[MyProfileEndpoint] avatar upload failed', [
                'user_id' => $userId,
                'error'   => $e->getMessage(),
            ]);
            return ApiResponse::error(
                'bcc_upload_failed',
                'Could not save avatar. Please try again.',
                500
            );
        }

        // Re-evaluate the complete_profile quest. See the CAVEAT above:
        // PeepSo's avatar hook doesn't fire under finalize(false), so fire the
        // canonical quest signal here (idempotent — QuestService no-ops if
        // already credited) so uploading an avatar still completes the quest.
        do_action('bcc_trust_quest_signal', $userId, 'complete_profile');

        return self::userResponse($userId);
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function deleteAvatar(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);

        $userId = get_current_user_id();
        if ($userId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        // Per-ACCOUNT limit on cheap self-scoped writes (F-134).
        if (!\BCC\Core\Security\Throttle::allow('me_write', \BCC\Trust\Core\REST\Auth\AuthSupport::ME_WRITE_RATE_LIMIT, 60, 'me_write:' . $userId)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests. Please slow down.', 429);
        }

        $peepso = self::peepsoUserOrError($userId);
        if ($peepso instanceof WP_REST_Response) {
            return $peepso;
        }

        $failure = null;
        try {
            $peepso->delete_avatar();
            if (self::hasPictureFile($peepso, self::pictureHash($userId, 'avatar'), ['avatar.jpg', 'avatar-full.jpg', 'avatar-orig.jpg'])) {
                $failure = 'a picture file is still there';
            }
        } catch (\Throwable $e) {
            $failure = $e->getMessage();
        }

        // PeepSo's removal deletes the files and keeps `peepso_avatar_hash`,
        // so no member field changes and the media cache is not cleared by
        // its usual hooks. Clear it here, also after a failure: part of the
        // files may be gone.
        PeepSoMediaCache::bust($userId);
        do_action('bcc_avatar_removed', $userId);

        if ($failure !== null) {
            \BCC\Core\Log\Logger::error('[MyProfileEndpoint] avatar delete failed', [
                'user_id' => $userId,
                'error'   => $failure,
            ]);
            return ApiResponse::error(
                'bcc_internal_error',
                'Could not remove avatar. Please try again.',
                500
            );
        }

        // A member without a picture lands here too: nothing to remove is a success.
        return self::userResponse($userId);
    }

    // ──────────────────────────────────────────────────────────────────
    // Cover photo
    // ──────────────────────────────────────────────────────────────────

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function uploadCover(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        // F-58 throttle FIRST (the throttle-before-credentials rule).
        $throttled = self::throttleImageUpload($userId);
        if ($throttled !== null) {
            return $throttled;
        }

        // §M suspension gate (F-109): uploading is gated; deleting your own
        // cover stays open (removing content).
        if (!\BCC\Core\Permissions\Permissions::is_not_suspended($userId, false)) {
            return ApiResponse::error('bcc_forbidden', 'Your account is suspended.', 403);
        }

        $peepso = self::peepsoUserOrError($userId);
        if ($peepso instanceof WP_REST_Response) {
            return $peepso;
        }

        $file = self::extractFile($request, 'cover', self::COVER_MAX_BYTES);
        if ($file instanceof WP_REST_Response) {
            return $file;
        }

        // move_cover_file() resizes + writes + updates user_meta in one
        // call; no separate finalize step needed.
        // $add_to_stream = false — same rationale as uploadAvatar() above.
        try {
            $peepso->move_cover_file($file['tmp_name'], false);
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::error('[MyProfileEndpoint] cover upload failed', [
                'user_id' => $userId,
                'error'   => $e->getMessage(),
            ]);
            return ApiResponse::error(
                'bcc_upload_failed',
                'Could not save cover photo. Please try again.',
                500
            );
        }

        return self::userResponse($userId);
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function deleteCover(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);

        $userId = get_current_user_id();
        if ($userId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        // Per-ACCOUNT limit on cheap self-scoped writes (F-134).
        if (!\BCC\Core\Security\Throttle::allow('me_write', \BCC\Trust\Core\REST\Auth\AuthSupport::ME_WRITE_RATE_LIMIT, 60, 'me_write:' . $userId)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests. Please slow down.', 429);
        }

        $peepso = self::peepsoUserOrError($userId);
        if ($peepso instanceof WP_REST_Response) {
            return $peepso;
        }

        // Read first: PeepSo forgets the hash even when a file stays.
        $hash    = self::pictureHash($userId, 'cover');
        $failure = null;
        try {
            $peepso->delete_cover_photo();
        } catch (\Throwable $e) {
            $failure = $e->getMessage();
        }
        if (self::hasPictureFile($peepso, $hash, ['cover.jpg', 'cover-750.jpg'])) {
            $failure ??= 'a picture file is still there';
            if ($hash !== '') {
                // Without it the next try would not find the file.
                update_user_meta($userId, 'peepso_cover_hash', $hash);
            }
        }

        // Also after a failure: part of the files may be gone.
        PeepSoMediaCache::bust($userId);

        if ($failure !== null) {
            \BCC\Core\Log\Logger::error('[MyProfileEndpoint] cover delete failed', [
                'user_id' => $userId,
                'error'   => $failure,
            ]);
            return ApiResponse::error(
                'bcc_internal_error',
                'Could not remove cover photo. Please try again.',
                500
            );
        }

        // A member without a cover lands here too: nothing to remove is a success.
        return self::userResponse($userId);
    }

    /**
     * Set the user's cover photo crop position. Body shape:
     *   { x: number, y: number }   // both clamped to 0–100 (percent)
     *
     * Storage: peepso_cover_position_x + peepso_cover_position_y user_meta,
     * read by PeepSo's profile.php for cover rendering. The values are
     * percentages (0 = left/top, 100 = right/bottom), stored as integers.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function patchCoverPosition(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        // Per-ACCOUNT limit on cheap self-scoped writes (F-134).
        if (!\BCC\Core\Security\Throttle::allow('me_write', \BCC\Trust\Core\REST\Auth\AuthSupport::ME_WRITE_RATE_LIMIT, 60, 'me_write:' . $userId)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests. Please slow down.', 429);
        }

        // §M suspension gate (F-109): part of the public profile presentation.
        if (!\BCC\Core\Permissions\Permissions::is_not_suspended($userId, false)) {
            return ApiResponse::error('bcc_forbidden', 'Your account is suspended.', 403);
        }

        $xRaw = $request->get_param('x');
        $yRaw = $request->get_param('y');

        if (!is_numeric($xRaw) || !is_numeric($yRaw)) {
            return ApiResponse::error(
                'bcc_invalid_request',
                'Both `x` and `y` are required (numbers, 0–100 percent).',
                422
            );
        }

        // Clamp to 0–100 — out-of-range values are a client bug we
        // silently correct rather than reject.
        $x = max(0, min(100, (int) $xRaw));
        $y = max(0, min(100, (int) $yRaw));

        update_user_meta($userId, 'peepso_cover_position_x', (string) $x);
        update_user_meta($userId, 'peepso_cover_position_y', (string) $y);

        return self::userResponse($userId);
    }

    // ──────────────────────────────────────────────────────────────────
    // Helpers
    // ──────────────────────────────────────────────────────────────────

    /**
     * Build the success response — the full updated User view-model so
     * the frontend can sync its cache without a refetch. Always
     * `Cache-Control: no-store` since this is per-viewer mutation
     * response.
     */
    private static function userResponse(int $userId): WP_REST_Response
    {
        $user = Plugin::instance()->userViewService()->getUser($userId, $userId);
        if ($user === null) {
            return ApiResponse::error(
                'bcc_internal_error',
                'Could not load updated profile.',
                500
            );
        }

        $resp = ApiResponse::ok($user);
        $resp->header('Cache-Control', 'no-store');
        return $resp;
    }

    /**
     * F-58: avatar + cover uploads share one per-user budget, checked BEFORE
     * the file is read, resized or written. Both were unthrottled, so a
     * script could fill the uploads directory. A burst limit (matching the
     * blog-cover writer) plus an hourly ceiling; see includes/config/limits.php.
     * The burst check runs first, so a refused burst does not spend the
     * hourly budget.
     */
    private static function throttleImageUpload(int $userId): ?WP_REST_Response
    {
        $allowed = \BCC\Core\Security\Throttle::allow(
            'profile_image:' . $userId . ':burst',
            BCC_TRUST_RATE_LIMIT_PROFILE_IMAGE_UPLOAD,
            BCC_TRUST_RATE_WINDOW_PROFILE_IMAGE_UPLOAD
        ) && \BCC\Core\Security\Throttle::allow(
            'profile_image:' . $userId . ':hourly',
            BCC_TRUST_RATE_LIMIT_PROFILE_IMAGE_UPLOAD_HOURLY,
            BCC_TRUST_RATE_WINDOW_PROFILE_IMAGE_UPLOAD_HOURLY
        );

        return $allowed
            ? null
            : ApiResponse::error('bcc_rate_limited', 'Too many image uploads. Try again in a few minutes.', 429);
    }

    /**
     * Get the PeepSoUser instance for the given user, or return a 503
     * error response if PeepSo is not loaded (defense-in-depth — the
     * headless cleanup left PeepSo as the canonical avatar/cover
     * authority).
     *
     * @return \PeepSoUser|WP_REST_Response PeepSoUser instance or error response
     */
    private static function peepsoUserOrError(int $userId)
    {
        if (!class_exists('\\PeepSoUser')) {
            return ApiResponse::error(
                'bcc_peepso_unavailable',
                'Avatar and cover photo storage requires PeepSo. The administrator should activate the PeepSo plugin.',
                503
            );
        }

        return \PeepSoUser::get_instance($userId);
    }

    /**
     * Whether one of the files PeepSo keeps for a member's picture is on
     * disk. PeepSo doesn't report a file it could not delete, so this is how
     * deleteAvatar() and deleteCover() learn of it.
     *
     * @param list<string> $names
     */
    private static function hasPictureFile(\PeepSoUser $peepso, string $hash, array $names): bool
    {
        $prefix = $peepso->get_image_dir() . ($hash !== '' ? $hash . '-' : '');

        foreach ($names as $name) {
            if (file_exists($prefix . $name)) {
                return true;
            }
        }

        return false;
    }

    /** @param 'avatar'|'cover' $picture */
    private static function pictureHash(int $userId, string $picture): string
    {
        $hash = get_user_meta($userId, "peepso_{$picture}_hash", true);

        return is_string($hash) ? $hash : '';
    }

    /**
     * Extract + validate an uploaded image file from the request.
     *
     * Returns the file array on success or a WP_REST_Response error
     * (caller checks instanceof to distinguish).
     *
     * Validation:
     *   - The named field exists in $_FILES
     *   - Upload error code is OK
     *   - Size ≤ $maxBytes
     *   - MIME (detected from file contents, not Content-Type) is in
     *     ALLOWED_IMAGE_TYPES
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     * @return array{name: string, type: string, tmp_name: string, error: int, size: int}|WP_REST_Response
     */
    private static function extractFile(WP_REST_Request $request, string $field, int $maxBytes)
    {
        $files = $request->get_file_params();
        if (!isset($files[$field]) || !is_array($files[$field])) {
            return ApiResponse::error(
                'bcc_invalid_request',
                sprintf('Multipart file field `%s` is required.', $field),
                422
            );
        }

        /** @var array{name: string, type: string, tmp_name: string, error: int, size: int} $file */
        $file = $files[$field];

        // PHP upload error codes — UPLOAD_ERR_OK = 0.
        if (!isset($file['error']) || (int) $file['error'] !== UPLOAD_ERR_OK) {
            return ApiResponse::error(
                'bcc_upload_failed',
                'Upload failed. Try a smaller file or check your connection.',
                422
            );
        }

        if (!isset($file['tmp_name']) || !is_string($file['tmp_name']) || $file['tmp_name'] === '') {
            return ApiResponse::error(
                'bcc_upload_failed',
                'Upload payload was malformed.',
                422
            );
        }

        $size = isset($file['size']) ? (int) $file['size'] : 0;
        if ($size <= 0) {
            return ApiResponse::error(
                'bcc_invalid_request',
                'Uploaded file is empty.',
                422
            );
        }
        if ($size > $maxBytes) {
            return ApiResponse::error(
                'bcc_invalid_request',
                sprintf('File exceeds the %d-byte limit.', $maxBytes),
                422
            );
        }

        // Detect actual MIME from file contents — never trust the
        // request's Content-Type header.
        $detected = wp_check_filetype_and_ext(
            $file['tmp_name'],
            isset($file['name']) && is_string($file['name']) ? $file['name'] : ''
        );
        $mime = isset($detected['type']) && is_string($detected['type']) ? $detected['type'] : '';
        if (!in_array($mime, self::ALLOWED_IMAGE_TYPES, true)) {
            return ApiResponse::error(
                'bcc_invalid_request',
                'Only JPEG, PNG, and WebP images are allowed.',
                422
            );
        }

        // Pixel-dimension guard BEFORE the image reaches GD/Imagick.
        // getimagesize reads only the header, so it's cheap and runs ahead of
        // any decode — the point where a decompression bomb would allocate.
        $dimensions = @getimagesize($file['tmp_name']);
        if (!is_array($dimensions) || $dimensions[0] < 1 || $dimensions[1] < 1) {
            return ApiResponse::error(
                'bcc_invalid_request',
                'Could not read the image. Please upload a valid JPEG, PNG, or WebP.',
                422
            );
        }
        $width  = $dimensions[0];
        $height = $dimensions[1];
        if ($width > self::MAX_IMAGE_SIDE
            || $height > self::MAX_IMAGE_SIDE
            || $width * $height > self::MAX_IMAGE_PIXELS
        ) {
            return ApiResponse::error(
                'bcc_invalid_request',
                'Image dimensions are too large. Please upload a smaller image.',
                422
            );
        }

        // Turn the picture upright and drop its embedded metadata, in place,
        // before PeepSo stores it. The temp file stays an upload, so the
        // move that follows still works. Fails closed: a picture that cannot
        // be cleaned is refused.
        if (!class_exists(ImageNormaliser::class) || !ImageNormaliser::normalise($file['tmp_name'])) {
            return ApiResponse::error(
                'bcc_invalid_request',
                'Could not read the image. Please upload a valid JPEG, PNG, or WebP.',
                422
            );
        }

        return $file;
    }
}
