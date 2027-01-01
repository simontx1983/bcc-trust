<?php
/**
 * UserAlbumsEndpoint — handles GET /bcc/v1/users/{slug}/albums.
 *
 * Read-only view of a user's PeepSo photo albums for the §3.1 Photos
 * tab → Albums sub-tab. Mirrors PeepSo's own
 * `PeepSoPhotosAlbumModel::get_user_photos_album` privacy gates so
 * the frontend never has to derive visibility from a raw row:
 *
 *   ACCESS_PUBLIC  (10) — always visible
 *   ACCESS_MEMBERS (20) — visible to logged-in viewers
 *   ACCESS_FRIENDS (30) — visible to friends (+ owner). Honored only
 *                         when the PeepSo Friends plugin is loaded;
 *                         otherwise filtered as PRIVATE.
 *   ACCESS_PRIVATE (40) — visible to owner only
 *
 * Cover URL is resolved via {@see PhotoRepository::resolvePhotoUrl()}
 * so S3-only deployments degrade the same way the feed photo body
 * does (empty string, frontend gracefully omits the cover).
 *
 * `photo_count` and `cover_url` cover the photos this viewer may see: a
 * photo follows the audience of the post it came from
 * ({@see PeepSoAlbumAccess::sourcePostIdsFor()}). The owner's own list
 * counts every photo. When the albums or that audience cannot be read the
 * answer is 503 `bcc_unavailable`, never "no albums", a low count or a
 * missing cover.
 *
 * Per §1: no raw $wpdb here. All DB reads route through
 * {@see PeepSoAlbumRepository::getAlbumsByOwnerOrUnknown()}.
 *
 * @package BCC\Trust\Core\REST
 * @since   §3.1 Photos extension (2026-05-14)
 */

declare(strict_types=1);

namespace BCC\Trust\Core\REST;

use BCC\Core\Log\Logger;
use BCC\Core\Repositories\PeepSoAlbumRepository;
use BCC\Trust\Core\Repositories\PhotoRepository;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Support\FeedUnavailable;
use BCC\Trust\Core\Support\PeepSoAlbumAccess;
use BCC\Trust\Core\Support\PeepSoFriendGate;
use BCC\Trust\Core\Support\ProfileAccess;
use BCC\Trust\Core\Support\UserSlugResolver;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class UserAlbumsEndpoint
{
    private const ROUTE_NAMESPACE = 'bcc/v1';
    private const UNAVAILABLE     = 'Albums are temporarily unavailable. Please try again.';

    public static function register(): void
    {
        $instance = new self();

        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/users/(?P<slug>' . UsersEndpoint::HANDLE_PATTERN . ')/albums',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$instance, 'getList'],
                'permission_callback' => '__return_true',
                'args' => [
                    'slug' => ['required' => true, 'sanitize_callback' => 'sanitize_user'],
                ],
            ]
        );
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function getList(WP_REST_Request $request): WP_REST_Response
    {
        $slug     = (string) $request->get_param('slug');
        $targetId = UserSlugResolver::resolve($slug);
        if ($targetId === 0) {
            return ApiResponse::error('bcc_not_found', 'User not found.', 404);
        }

        // §F-02 profile-wide gate, which STACKS WITH the per-album gate
        // below rather than replacing it. The two answer different
        // questions: this one is "may the viewer see this person at all",
        // PeepSoAlbumAccess::canView is "may they see this album". A
        // PUBLIC album belonging to an "only me" profile was reachable
        // before precisely because only the second question was asked.
        if (!ProfileAccess::canViewProfile($targetId)) {
            return ProfileAccess::forbidden();
        }

        $viewerId = get_current_user_id();
        $isSelf   = ($viewerId > 0 && $viewerId === $targetId);
        $isFriend = PeepSoFriendGate::areFriends($viewerId, $targetId);

        $rows = PeepSoAlbumRepository::getAlbumsByOwnerOrUnknown($targetId);
        if ($rows === null) {
            Logger::warning('[UserAlbumsEndpoint] albums unreadable; answering 503', ['owner_id' => $targetId]);
            return FeedUnavailable::response(self::UNAVAILABLE);
        }
        if ($rows === []) {
            return $this->respond([]);
        }

        $albums = [];
        foreach ($rows as $row) {
            $acc = (int) ($row->pho_album_acc ?? 0);
            if (PeepSoAlbumAccess::canView($acc, $viewerId, $isSelf, $isFriend)) {
                $albums[] = $row;
            }
        }
        if ($albums === []) {
            return $this->respond([]);
        }

        $items = [];
        if ($isSelf) {
            foreach ($albums as $row) {
                $items[] = $this->composeItem($row, (int) ($row->photo_count ?? 0), $this->resolveCoverUrl($row, $targetId));
            }

            return $this->respond($items);
        }

        // ⚠ The row's own `photo_count` and cover columns count every photo,
        // so they are the owner's. Anyone else's come from the photos their
        // posts let this viewer see. null = a read did not run: "try
        // again", never a count or a cover that looks complete.
        $sources   = PeepSoAlbumAccess::sourcePostIdsFor($targetId, $viewerId);
        $photoRepo = new PhotoRepository();
        $counts    = $sources === null ? null : $photoRepo->countVisibleByAlbum($targetId, $sources);
        $covers    = $sources === null ? null : $photoRepo->findVisibleByIds(
            array_map(static fn (object $row): int => (int) ($row->pho_cover ?? 0), $albums),
            $targetId,
            $sources
        );
        if ($counts === null || $covers === null) {
            if ($sources !== null) {
                // An unreadable audience is logged where it is read.
                Logger::warning('[UserAlbumsEndpoint] photo counts or covers unreadable; answering 503', ['owner_id' => $targetId]);
            }
            return FeedUnavailable::response(self::UNAVAILABLE);
        }

        foreach ($albums as $row) {
            $cover   = $covers[(int) ($row->pho_cover ?? 0)] ?? null;
            $items[] = $this->composeItem(
                $row,
                $counts[(int) ($row->pho_album_id ?? 0)] ?? 0,
                $cover === null ? '' : PhotoRepository::resolvePhotoUrl($cover)
            );
        }

        return $this->respond($items);
    }

    /**
     * @param list<array<string, mixed>> $items
     */
    private function respond(array $items): WP_REST_Response
    {
        $response = ApiResponse::ok(['items' => $items]);
        // Same caching posture as UserGroupsEndpoint — short private TTL
        // and a Vary on the credential, because the row set is viewer-aware
        // (per-album visibility).
        $response->header('Cache-Control', 'private, max-age=30');
        $response->header('Vary', 'Authorization, Cookie');
        return $response;
    }

    /**
     * Build the view-model row the frontend renders verbatim. Order
     * mirrors the rest of /bcc/v1 — IDs first, display strings next,
     * counts/derived fields last.
     *
     * @param int    $photoCount the photos this viewer may see
     * @param string $coverUrl   '' when there is no cover they may see
     * @return array<string, mixed>
     */
    private function composeItem(object $row, int $photoCount, string $coverUrl): array
    {
        $albumId  = (int) ($row->pho_album_id ?? 0);
        $isSystem = ((int) ($row->pho_system_album ?? 0)) === 1;
        $title    = $this->remapTitle((string) ($row->pho_album_name ?? ''), $isSystem);

        return [
            'id'              => $albumId,
            'title'           => $title,
            'description'     => $this->nullableString($row->pho_album_desc ?? null),
            'photo_count'     => $photoCount,
            'cover_url'       => $coverUrl,
            'privacy'         => $this->privacySlug((int) ($row->pho_album_acc ?? 0)),
            'privacy_label'   => $this->privacyLabel((int) ($row->pho_album_acc ?? 0)),
            'is_system_album' => $isSystem,
            'created_at'      => (string) ($row->pho_created ?? ''),
        ];
    }

    /**
     * BCC-vocabulary rename for PeepSo's default system album titles.
     * "Stream Photos" → "Floor Photos" so the surface stays in BCC's
     * floor / shop / file metaphor instead of PeepSo's social-stream
     * vocabulary. Only applies to system albums (pho_system_album=1)
     * so user-created albums named "Stream Photos" by coincidence
     * keep their title.
     *
     * Filterable via `bcc_album_title_remap` for future system names
     * (Profile, Cover, etc.) without a code change.
     */
    private function remapTitle(string $title, bool $isSystem): string
    {
        if (!$isSystem) {
            return $title;
        }
        $defaults = [
            'Stream Photos' => 'Floor Photos',
        ];

        /** @var array<string, string> $map */
        $map = apply_filters('bcc_album_title_remap', $defaults);
        return $map[$title] ?? $title;
    }

    /**
     * Build a synthetic PhotoRow object so PhotoRepository's S3-aware
     * URL resolver can do the work. Keeps the local-storage convention
     * + the future S3 path in one place rather than re-implementing.
     */
    private function resolveCoverUrl(object $row, int $ownerId): string
    {
        $filename = $this->nullableString($row->cover_filesystem_name ?? null);
        if ($filename === null || $filename === '') {
            return '';
        }

        $synthetic = (object) [
            'pho_owner_id'        => $ownerId,
            'pho_filesystem_name' => $filename,
            'pho_stored'          => $row->cover_stored ?? 0,
            'pho_token'           => $row->cover_token ?? null,
        ];

        /** @phpstan-ignore-next-line — synthetic object satisfies PhotoRow shape */
        return PhotoRepository::resolvePhotoUrl($synthetic);
    }

    /**
     * Stable enum the frontend keys on. Matches the rest of the §3.1
     * privacy vocabulary (`public` / `site_members` / `friends_only`
     * / `only_me`) so MemberPrivacy and album privacy share copy.
     *
     * ⚠ `friends_only` is part of that vocabulary but is NO LONGER
     * EMITTED by this endpoint — see the note on level 30 below. The enum
     * the frontend must handle is unchanged; one of its values has simply
     * stopped occurring here, which is why this is additive for clients
     * rather than a breaking narrowing.
     */
    private function privacySlug(int $access): string
    {
        return match ($access) {
            PeepSoAlbumAccess::ACCESS_PUBLIC  => 'public',
            PeepSoAlbumAccess::ACCESS_MEMBERS => 'site_members',
            // ⚠ 30 reports as `only_me`, NOT `friends_only`, and that is
            // deliberate rather than a mis-mapping.
            //
            // BCC has no friends feature — peepso-friends was removed from
            // production (F-178) — so `PeepSoAlbumAccess::canView()` resolves
            // level 30 to owner-only, with no admin exemption either (the
            // user's choice, recorded in that class). Reporting
            // `friends_only` therefore described an audience that cannot
            // exist, and because the frontend renders the server's slug and
            // label verbatim per §A2, an owner saw a "FRIENDS" chip on an
            // album only they could open.
            //
            // The SLUG changes, the BEHAVIOUR does not: level 30 was already
            // owner-only before this, and still is.
            PeepSoAlbumAccess::ACCESS_FRIENDS => 'only_me',
            PeepSoAlbumAccess::ACCESS_PRIVATE => 'only_me',
            default                           => 'only_me',
        };
    }

    /**
     * Server-authoritative display label. Frontend renders verbatim
     * per §A2 / §S — no client-side enum→label mapping. Filterable
     * via `bcc_album_privacy_label` so the copy stays editable
     * without a frontend release.
     */
    private function privacyLabel(int $access): string
    {
        $defaults = [
            PeepSoAlbumAccess::ACCESS_PUBLIC  => 'Public',
            PeepSoAlbumAccess::ACCESS_MEMBERS => 'Members',
            // ⚠ Matches 40's label for the same reason the slug does: with
            // no friends feature, level 30 IS owner-only, so "Friends"
            // named an audience that cannot exist. See privacySlug().
            PeepSoAlbumAccess::ACCESS_FRIENDS => 'Private',
            PeepSoAlbumAccess::ACCESS_PRIVATE => 'Private',
        ];
        $label = $defaults[$access] ?? 'Private';

        /** @var string $filtered */
        $filtered = apply_filters('bcc_album_privacy_label', $label, $access);
        return (string) $filtered;
    }

    /**
     * Normalize PeepSo's nullable VARCHAR columns. Returns null only
     * when the column is actually null; preserves empty strings so the
     * frontend can distinguish "no description set" from "set to ''".
     */
    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        return (string) $value;
    }
}
