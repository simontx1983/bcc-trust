<?php
/**
 * Posts Endpoint
 *
 * Routes:
 *   - POST   /bcc/v1/posts                  — create a status post / review / blog
 *   - POST   /bcc/v1/posts/photo            — create a photo post (multipart)
 *   - POST   /bcc/v1/posts/gif              — create a GIF post (JSON, Giphy URL)
 *   - DELETE /bcc/v1/me/reviews/(?P<id>\d+) — remove the viewer's review on a page
 *   - DELETE /bcc/v1/feed/(?P<feed_id>[a-z0-9_]+) — delete a post (own, or any post for a site admin)
 *
 * V1 scope: status posts (open to all signed-in viewers), reviews
 * (gated on Apprentice+ AND reputation tier ≥ Neutral via
 * CapabilityResolver — the Rank Phase 5 final policy),
 * §D6 blog posts (open to all signed-in viewers; long-form content
 * with an excerpt that surfaces on the Floor and a full_text that
 * surfaces in the per-user blog tab), v1.5 photo posts (multipart;
 * single photo per post; optional caption), and v1.5 GIF posts (JSON
 * with a Giphy URL — wraps PeepSo's existing giphy plugin which owns
 * the API key + content rating + post_meta storage; BCC owns the
 * picker UI + activity surface). Disputes and post-as-entity remain
 * V1.5/V2 per §P1.
 *
 * Auth: required (401 anonymously). The body shape mirrors the
 * §D1 Composer's contract — `kind` is reserved for future expansion;
 * V1 only accepts 'status'.
 *
 * Response is intentionally minimal: a feed_id pointer + the wp_post
 * ID and act_id. The frontend invalidates its cached feed query and
 * refetches via FeedRankingService — that's the single source of the
 * fully-hydrated FeedItem (avoids duplicating reactions/permissions/
 * social_proof hydration here).
 *
 * @package BCC\Trust\Core\REST
 * @since V1 (2026-04, §D1 status composer)
 */

namespace BCC\Trust\Core\REST;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Support\MemberTargetAccess;
use BCC\Trust\Core\ValueObjects\BlogCategory;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class PostsEndpoint
{
    private const ROUTE_NAMESPACE = 'bcc/v1';

    public static function register(): void
    {
        $instance = new self();

        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/me/reviews/(?P<id>\d+)',
            [
                'methods'             => WP_REST_Server::DELETABLE,
                'callback'            => [$instance, 'removeReview'],
                'permission_callback' => '__return_true',
                'args' => [
                    'end_dispute' => [
                        'required' => false,
                        'type'     => 'boolean',
                        'default'  => false,
                    ],
                    'id' => [
                        'required'          => true,
                        'type'              => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                ],
            ]
        );

        // DELETE /bcc/v1/feed/{feed_id} — delete a post. Own post for any
        // signed-in viewer; any post for a site admin. Auth + ownership
        // are checked inside PostsService::deletePost, not here — same
        // '__return_true' + in-handler-check posture as
        // CommentsEndpoint::delete, so the response is a clean
        // bcc_unauthorized/bcc_forbidden envelope rather than WP's
        // generic rest_forbidden.
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/feed/(?P<feed_id>[a-z0-9_]+)',
            [
                'methods'             => WP_REST_Server::DELETABLE,
                'callback'            => [$instance, 'deleteFeedPost'],
                'permission_callback' => '__return_true',
                'args' => [
                    'end_dispute' => [
                        'required' => false,
                        'type'     => 'boolean',
                        'default'  => false,
                    ],
                    'feed_id' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ]
        );

        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/posts',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$instance, 'create'],
                'permission_callback' => '__return_true',
                'args' => [
                    'kind' => [
                        'required'          => false,
                        'type'              => 'string',
                        'sanitize_callback' => static function ($value): string {
                            return is_string($value) ? sanitize_key($value) : '';
                        },
                    ],
                    'content' => [
                        'required'          => true,
                        'type'              => 'string',
                        // No wp_kses here — let PeepSo's add_post handle
                        // escaping (it htmlspecialchars's content as part
                        // of its canonical write path). Sanitizing twice
                        // would double-encode user input.
                    ],
                    // Review fields, plus `target_page_id` on a status post
                    // (the validator page it is written for; the service
                    // gates on current operator status). The handler
                    // validates per-kind so these stay optional at the route
                    // level.
                    'target_page_id' => [
                        'required'          => false,
                        'type'              => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                    // Person-review target (Slice 2). When target_kind is
                    // 'user_profile' the handler resolves target_user_id to
                    // the member's self-page id; otherwise target_page_id
                    // (entity page) is used. Default omits both → entity path.
                    'target_kind' => [
                        'required'          => false,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_key',
                    ],
                    'target_user_id' => [
                        'required'          => false,
                        'type'              => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                    'grade' => [
                        'required'          => false,
                        'type'              => 'string',
                        'sanitize_callback' => static function ($value): string {
                            return is_string($value) ? sanitize_key($value) : '';
                        },
                    ],
                    // Blog-only field. `content` carries the full_text;
                    // `excerpt` is the Floor-context teaser. The service
                    // validates lengths per §D6.
                    'excerpt' => [
                        'required'          => false,
                        'type'              => 'string',
                    ],
                    // Optional group-wall target. When > 0 the post lands
                    // on the group's wall; the service gates on existence
                    // (404 — defense-in-depth, no existence leak) and
                    // active membership (403). Status / blog kinds both
                    // observe this; review kind ignores it (reviews are
                    // page-scoped, not wall-scoped).
                    //
                    // ONE-ORIGIN INVARIANT: a post targets zero-or-one
                    // group. The guarantee is SCALAR COERCION, not
                    // validation-rejection: empirically WP forwards a
                    // non-scalar group_id (`group_id[]=1&2`, object,
                    // "abc") to the handler rather than 400-ing it, but
                    // `absint` here + `(int)` in the handler collapse ANY
                    // shape to a single non-negative scalar (array → 1,
                    // non-numeric → 0, negative → 0). The service then
                    // treats <= 0 as the Floor path. A single int cannot
                    // name two groups, and PeepSoStatusWriter stamps
                    // exactly one `peepso_group_id`; `public_all` only sets
                    // `_bcc_post_visibility`, never a second group stream.
                    // Keep `type: integer` + `absint` — they ARE the
                    // collapse. (Adding an is_array reject here would be
                    // dead code: absint runs first, so the handler never
                    // sees a non-scalar.)
                    'group_id' => [
                        'required'          => false,
                        'type'              => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                    // Per-post visibility (group-scoped status posts only).
                    // Controls whether a group-tagged post syndicates to the
                    // GLOBAL feed. Only meaningful when group_id > 0; ignored
                    // for review / blog kinds (page-scoped / own-wall in V1).
                    // Absent ⇒ members_only (default).
                    'visibility' => [
                        'required'          => false,
                        'type'              => 'string',
                        'enum'              => ['members_only', 'public_group', 'public_all'],
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    // Rank Phase 7 (§21.3) — Hall feed-channel selector.
                    // 'ranked' targets the Hall's second feed (write gate:
                    // Journeyman+ AND Neutral+ AND Hall member); absent /
                    // 'main' is the ordinary group feed. Only meaningful
                    // when group_id targets a Hall — 'ranked' anywhere
                    // else is bcc_invalid_request. Status kind only.
                    'hall_feed' => [
                        'required'          => false,
                        'type'              => 'string',
                        'enum'              => ['main', 'ranked'],
                        'sanitize_callback' => 'sanitize_key',
                    ],
                    // ── §D6 crypto-blog composer (PR-A) fields ───────
                    //
                    // All optional at the REST layer; the service
                    // validates per-kind (the create() handler only
                    // forwards them when kind === 'blog'). Frontend
                    // enforces title as required; backend accepts a
                    // titleless blog for backward compat with the
                    // legacy 3-arg create-path.
                    'title' => [
                        'required' => false,
                        'type'     => 'string',
                        // No sanitize_callback — PostsService::createBlog
                        // runs sanitize_text_field inside, and adding
                        // it here would double-strip newlines that the
                        // length check needs to see.
                    ],
                    'category' => [
                        'required'          => false,
                        'type'              => 'string',
                        'sanitize_callback' => static function ($value): string {
                            return is_string($value) ? sanitize_key($value) : '';
                        },
                    ],
                    'tags' => [
                        'required' => false,
                        'type'     => 'array',
                        // Items are sanitized in PostsService::normalizeBlogTags;
                        // here we just unwrap the array shape. WP_REST_Request
                        // returns arrays as-is when content-type is JSON.
                    ],
                    // Chain tags are SLUGS over the wire (stable across
                    // chain-row id renumbering). The handler resolves
                    // each to its current id via ChainRepository::getBySlug
                    // before forwarding to the service.
                    'chain_tags' => [
                        'required' => false,
                        'type'     => 'array',
                    ],
                    'disclosure' => [
                        'required' => false,
                        'type'     => 'object',
                    ],
                    // Free-form numbered citations. Each entry is a
                    // raw string (URL or short reference). Cap, dedupe,
                    // and length enforced by PostsService::normalizeSources.
                    'sources' => [
                        'required' => false,
                        'type'     => 'array',
                    ],
                    'cover_image_id' => [
                        'required'          => false,
                        'type'              => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                    // 'draft' or 'publish'. Defaults to 'publish' at the
                    // service layer so a JSON body omitting the field
                    // continues to land as a published post (no behavior
                    // change for existing callers).
                    'status' => [
                        'required'          => false,
                        'type'              => 'string',
                        'sanitize_callback' => static function ($value): string {
                            return is_string($value) ? sanitize_key($value) : '';
                        },
                    ],
                ],
            ]
        );

        // v1.5 photo post — multipart (file + optional caption).
        // Separate route from /posts because multipart vs JSON
        // request shapes don't share validation cleanly: the file
        // arrives via $_FILES (read inside the handler), and the
        // caption is a plain text field. Trying to overload /posts
        // would mean two distinct content-type contracts on one
        // route — sludge.
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/posts/photo',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$instance, 'createPhoto'],
                'permission_callback' => '__return_true',
                'args' => [
                    'caption' => [
                        'required'          => false,
                        'type'              => 'string',
                        // PeepSo's add_post handles content escaping;
                        // we only trim/cap in the service layer.
                    ],
                    // Optional group-wall target — same semantics as on
                    // /posts (status). Multipart form field, so the
                    // wire shape is a string-coerced integer; absint
                    // sanitizes empty / non-numeric to 0.
                    'group_id' => [
                        'required'          => false,
                        'type'              => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                    // Per-post visibility — same semantics as on /posts.
                    // Only meaningful when group_id > 0. Absent ⇒ members_only.
                    'visibility' => [
                        'required'          => false,
                        'type'              => 'string',
                        'enum'              => ['members_only', 'public_group', 'public_all'],
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    // §21.3 Hall feed-channel selector — same semantics
                    // as on /posts (multipart form field here).
                    'hall_feed' => [
                        'required'          => false,
                        'type'              => 'string',
                        'enum'              => ['main', 'ranked'],
                        'sanitize_callback' => 'sanitize_key',
                    ],
                ],
            ]
        );

        // §D6 PR-C — owner edit-READ for blog posts (`?edit=<id>` cold
        // load / deep link).
        //
        // GET sibling of the PATCH below on the same /posts/{id} route.
        // WordPress merges the two register_rest_route() calls into one
        // route with two method endpoints (READABLE + EDITABLE) — the
        // second call array_merges its endpoint onto the first. Same
        // current_user_can('read') gate as the PATCH; the service
        // enforces post_author === viewer and returns bcc_forbidden
        // otherwise. This read deliberately returns the author's own
        // DRAFTS too — drafts have no peepso_activities row, so they
        // never surface on /users/:handle/blog; the cold-load edit path
        // is the only way to reach them.
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/posts/(?P<id>\d+)',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$instance, 'getBlogForEdit'],
                'permission_callback' => static function (): bool {
                    return current_user_can('read');
                },
                'args' => [
                    'id' => [
                        'required'          => true,
                        'type'              => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                ],
            ]
        );

        // §D6 PR-B — owner edit for blog posts (partial update).
        //
        // Methods: WP_REST_Server::EDITABLE = PATCH | PUT. Both verbs
        // share the same handler — the underlying semantics are
        // partial-update either way (the service merges; missing
        // fields stay unchanged).
        //
        // Auth gate is current_user_can('read') — any signed-in viewer
        // can hit the route; the service enforces post_author ===
        // viewer_id and returns bcc_forbidden otherwise. Permitting
        // 'read' rather than '__return_true' keeps anonymous traffic
        // from even reaching the handler — anonymous bots can't be
        // authors, so there's no value in serving them a 401 envelope
        // here vs. a 403 'rest_forbidden' from WP's auth layer.
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/posts/(?P<id>\d+)',
            [
                'methods'             => WP_REST_Server::EDITABLE,
                'callback'            => [$instance, 'updateBlog'],
                'permission_callback' => static function (): bool {
                    return current_user_can('read');
                },
                'args' => [
                    'id' => [
                        'required'          => true,
                        'type'              => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                    // All body fields are OPTIONAL — partial update.
                    // The service's null-means-unchanged contract
                    // requires the handler to distinguish "field was
                    // omitted" from "field was sent as null." We do
                    // that via $request->has_param() inside the
                    // handler — declaring `default => null` here
                    // would collapse those two states.
                    'title' => [
                        'required' => false,
                        'type'     => 'string',
                    ],
                    'excerpt' => [
                        'required' => false,
                        'type'     => 'string',
                    ],
                    // §D6 group blogs. Declared with NO default for the
                    // same reason as the fields above: absent must stay
                    // distinguishable from an explicit 0, which means
                    // "take this draft out of its group". The service
                    // refuses any CHANGE once the post is published.
                    'group_id' => [
                        'required'          => false,
                        'type'              => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                    'visibility' => [
                        'required' => false,
                        'type'     => 'string',
                        'enum'     => ['members_only', 'public_group', 'public_all'],
                    ],
                    'content' => [
                        'required' => false,
                        'type'     => 'string',
                    ],
                    'category' => [
                        'required'          => false,
                        'type'              => 'string',
                        'sanitize_callback' => static function ($value): string {
                            return is_string($value) ? sanitize_key($value) : '';
                        },
                    ],
                    'tags' => [
                        'required' => false,
                        'type'     => 'array',
                    ],
                    'chain_tags' => [
                        'required' => false,
                        'type'     => 'array',
                    ],
                    'disclosure' => [
                        'required' => false,
                        // type: object|null — `null` is a meaningful
                        // value (clear). We don't declare a JSON
                        // schema type because REST args validation
                        // would refuse a null body for an `object`
                        // type. The handler narrows manually.
                    ],
                    // Sources — null=unchanged, []=clear, non-empty=
                    // replace. Same three-state tunnel as tags /
                    // chain_tags. Caps + length enforced in service.
                    'sources' => [
                        'required' => false,
                        'type'     => 'array',
                    ],
                    'cover_image_id' => [
                        'required'          => false,
                        'type'              => 'integer',
                        // Use absint — 0 is a meaningful value (un-pin
                        // cover), so we want non-negative integers.
                        'sanitize_callback' => 'absint',
                    ],
                    'status' => [
                        'required'          => false,
                        'type'              => 'string',
                        'sanitize_callback' => static function ($value): string {
                            return is_string($value) ? sanitize_key($value) : '';
                        },
                    ],
                ],
            ]
        );

        // v1.5 GIF post — JSON body { url, caption? }. URL is a
        // Giphy CDN URL the BCC frontend's GIF picker selected.
        // PeepSo's existing giphy plugin owns the post_meta storage
        // (peepso/classes/giphy.php:409 after_add_post hook); BCC
        // drives PeepSo's flow via $_POST superglobals from the
        // PeepSoGifWriter. Honors the giphy_posts_enable admin
        // toggle on the integration-config side (see
        // IntegrationsEndpoint) — by the time the request lands here
        // the frontend should already have hidden the GIF button.
        // Server-side we still validate the URL contains 'giphy.com'
        // (mirrors PeepSo's own check); the integration-toggle is
        // not re-checked at write time because PeepSo's hook only
        // fires when its own `giphy_posts_enable` is true OR is not
        // gated on this server-side path (admins disabling GIF posts
        // for the *picker UI* in PeepSo's own postbox don't lock
        // the underlying API).
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/posts/gif',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$instance, 'createGif'],
                'permission_callback' => '__return_true',
                'args' => [
                    'url' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'esc_url_raw',
                    ],
                    'caption' => [
                        'required'          => false,
                        'type'              => 'string',
                    ],
                    // Optional group-wall target — same semantics as on
                    // /posts (status) and /posts/photo.
                    'group_id' => [
                        'required'          => false,
                        'type'              => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                    // Per-post visibility — same semantics as on /posts.
                    // Only meaningful when group_id > 0. Absent ⇒ members_only.
                    'visibility' => [
                        'required'          => false,
                        'type'              => 'string',
                        'enum'              => ['members_only', 'public_group', 'public_all'],
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    // §21.3 Hall feed-channel selector — same semantics
                    // as on /posts and /posts/photo.
                    'hall_feed' => [
                        'required'          => false,
                        'type'              => 'string',
                        'enum'              => ['main', 'ranked'],
                        'sanitize_callback' => 'sanitize_key',
                    ],
                ],
            ]
        );
    }

    public function create(WP_REST_Request $request): WP_REST_Response
    {
        $viewerId = get_current_user_id();
        if ($viewerId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        $kind = (string) ($request->get_param('kind') ?? 'status');
        if ($kind === '') {
            $kind = 'status';
        }

        $content = (string) $request->get_param('content');
        $groupId = (int) ($request->get_param('group_id') ?? 0);
        // Per-post visibility — threaded for kind=status AND kind=blog
        // (reviews stay page-scoped). Only matters when group_id > 0; the
        // service validates the value set and owns the public_all policy
        // gate, so both kinds get the identical rule.
        $visibility = (string) ($request->get_param('visibility') ?? 'members_only');
        // §21.3 Hall feed-channel — status kind only; the service
        // normalizes (anything but 'ranked' collapses to 'main').
        $hallFeed = (string) ($request->get_param('hall_feed') ?? 'main');
        $service = Plugin::instance()->postsService();

        if ($kind === 'status') {
            $targetPageId = (int) ($request->get_param('target_page_id') ?? 0);
            $result       = $service->createStatus($viewerId, $content, $groupId, $visibility, $hallFeed, $targetPageId);
        } elseif ($kind === 'review') {
            // Reviews are page-scoped, not wall-scoped — group_id is
            // ignored here on purpose. Surfacing it would create a
            // semantic conflict with target_page_id.
            //
            // A review can target an entity page (target_page_id) OR a
            // member (target_kind=user_profile + target_user_id). For a
            // member we resolve their self-page id server-side (Slice 2,
            // Architecture A) — the self-page scheme stays a backend
            // detail and the rest of createReview's security pipeline is
            // identical. ensureSelfPage is lazy + idempotent.
            $grade        = (string) ($request->get_param('grade') ?? '');
            $byMember     = (string) $request->get_param('target_kind') === 'user_profile';
            $targetPageId = (int) $request->get_param('target_page_id');
            // A member's self-page id names that member just as
            // target_user_id does, so both are asked the same question.
            $targetUserId = $byMember
                ? (int) $request->get_param('target_user_id')
                : MemberSelfPageService::ownerOfSelfPage($targetPageId);

            if ($byMember && $targetUserId <= 0) {
                $result = ['error' => 'bcc_invalid_request', 'message' => 'A valid member is required.'];
            } else {
                // BEFORE provisioning a self-page, so a refused or unknown
                // target_user_id can't seed neutral score rows.
                $result = $targetUserId > 0 ? self::memberReviewRefusal($viewerId, $targetUserId) : null;
            }
            if ($result === null && $byMember) {
                $targetPageId = Plugin::instance()->memberSelfPageService()->ensureSelfPage($targetUserId);
                if ($targetPageId <= 0) {
                    $result = ['error' => 'bcc_unavailable', 'message' => 'This member cannot be reviewed yet.'];
                }
            }
            $result ??= $service->createReview($viewerId, $targetPageId, $grade, $content);
        } elseif ($kind === 'blog') {
            // §D6 — `content` carries the full_text; `excerpt` is the
            // Floor-context teaser. Service enforces length bounds.
            //
            // `group_id` is now accepted (§D6 group blogs). The fence that
            // used to stand here — "Blog posts cannot target a group wall
            // in V1" — was a deliberate scope decision from d44e6a1
            // (2026-05-09), never a technical limit; it is gone, and the
            // service runs the SAME `gateGroupPost` a status post does, so
            // membership, closed/secret rules, posting permission and the
            // public_all policy are identical across kinds. `visibility`
            // is threaded for the same reason. A ranked Hall channel is
            // still refused for a blog — the service owns that error, so
            // it cannot differ between this route and a direct call.
            $excerpt = (string) ($request->get_param('excerpt') ?? '');

            // ── PR-A: crypto-blog composer fields ───────────────────
            //
            // Each field is optional; we forward `null` / `[]` defaults
            // for fields the caller omitted so the service's
            // signature defaults take over. Validation (length, FK,
            // shape) lives in the service — this handler's job is
            // only narrowing/parsing/resolving.

            $title = $request->get_param('title');
            $title = is_string($title) ? $title : null;

            $categoryRaw = $request->get_param('category');
            $categoryRaw = is_string($categoryRaw) ? $categoryRaw : null;
            $category    = null;
            if ($categoryRaw !== null && $categoryRaw !== '') {
                $category = BlogCategory::tryFromString($categoryRaw);
                if ($category === null) {
                    return ApiResponse::error(
                        'bcc_invalid_request',
                        'Unknown blog category.',
                        400,
                        ['category' => $categoryRaw]
                    );
                }
            }

            $tagsRaw = $request->get_param('tags');
            /** @var list<string> $tags */
            $tags = [];
            if (is_array($tagsRaw)) {
                foreach ($tagsRaw as $t) {
                    if (is_string($t)) {
                        $tags[] = $t;
                    }
                }
            }

            // Chain tags arrive as slugs (e.g. ["bitcoin","ethereum"]).
            // Resolve to chain ids here — unknown slugs return a clear
            // bcc_invalid_request envelope rather than silently dropping
            // the tag.
            $chainTagsRaw = $request->get_param('chain_tags');
            /** @var list<int> $chainIds */
            $chainIds = [];
            if (is_array($chainTagsRaw)) {
                foreach ($chainTagsRaw as $slug) {
                    if (!is_string($slug) || $slug === '') {
                        continue;
                    }
                    $chain = \BCC\Core\ServiceLocator::resolveChainRead()->getBySlug($slug);
                    if ($chain === null) {
                        return ApiResponse::error(
                            'bcc_invalid_request',
                            'Unknown chain tag.',
                            400,
                            ['chain_slug' => $slug]
                        );
                    }
                    $chainIds[] = (int) $chain->id;
                }
            }

            $disclosureRaw = $request->get_param('disclosure');
            /** @var array{tickers?: list<string>, note?: string}|null $disclosure */
            $disclosure = null;
            if (is_array($disclosureRaw)) {
                // Narrow to the expected shape; the service does the
                // full validation, but we pre-check the keys so PHPStan
                // sees the right type flowing into createBlog.
                $tickersRaw = $disclosureRaw['tickers'] ?? [];
                $noteRaw    = $disclosureRaw['note']    ?? '';
                /** @var list<string> $tickers */
                $tickers = [];
                if (is_array($tickersRaw)) {
                    foreach ($tickersRaw as $t) {
                        if (is_string($t)) {
                            $tickers[] = $t;
                        }
                    }
                }
                $disclosure = [
                    'tickers' => $tickers,
                    'note'    => is_string($noteRaw) ? $noteRaw : '',
                ];
            }

            $coverImageIdRaw = $request->get_param('cover_image_id');
            $coverImageId = null;
            if (is_int($coverImageIdRaw) && $coverImageIdRaw > 0) {
                $coverImageId = $coverImageIdRaw;
            } elseif (is_string($coverImageIdRaw) && $coverImageIdRaw !== '') {
                $tmp = (int) $coverImageIdRaw;
                if ($tmp > 0) {
                    $coverImageId = $tmp;
                }
            }

            $statusRaw = $request->get_param('status');
            $status    = is_string($statusRaw) && $statusRaw !== '' ? $statusRaw : 'publish';

            // Sources — free-form citation strings. Per-item length /
            // total count / dedupe are enforced inside
            // PostsService::normalizeSources; here we only unwrap the
            // array shape.
            $sourcesRaw = $request->get_param('sources');
            /** @var list<string> $sources */
            $sources = [];
            if (is_array($sourcesRaw)) {
                foreach ($sourcesRaw as $s) {
                    if (is_string($s)) {
                        $sources[] = $s;
                    }
                }
            }

            // Drafts don't count. Counted before the work, so that two
            // requests at the same time can't both take the last place.
            $counted = $status === 'publish';
            if ($counted && !self::takeNewArticle($viewerId)) {
                return self::newArticleRefusal();
            }

            $result = $service->createBlog(
                $viewerId,
                $excerpt,
                $content,
                $title,
                $category,
                $tags,
                $chainIds,
                $disclosure,
                $coverImageId,
                $status,
                $sources,
                $groupId,
                $visibility,
                $hallFeed
            );
            // Refused, not written, or kept as a draft.
            if ($counted && ($result['status'] ?? null) !== 'publish') {
                self::giveBackNewArticle($viewerId);
            }
        } else {
            // Disputes / post-as-entity are explicit V1.5/V2 work —
            // reject unknown kinds with a clear contract.
            return ApiResponse::error(
                'bcc_invalid_request',
                'Unsupported post kind. V1 accepts "status", "review", or "blog".',
                400
            );
        }

        if (isset($result['error'])) {
            return ApiResponse::fromServiceError($result);
        }

        $response = ApiResponse::ok($result);
        $response->header('Cache-Control', 'no-store');
        return $response;
    }

    /**
     * Why this viewer may not review this member, or null when they may.
     *
     * The rule and the two answers are a vouch's (MemberTargetAccess): a
     * member they may not review answers exactly as one who does not exist
     * (404), and an unreadable block table is a retryable 503.
     *
     * VoteEligibilityChecker asks the same question on every vote, whoever
     * calls it; it is asked here first for the answer's status, and so that
     * nothing is written for a refused target.
     *
     * @return array{error: string, message: string}|null
     */
    private static function memberReviewRefusal(int $viewerId, int $memberId): ?array
    {
        $access = get_userdata($memberId) === false
            ? MemberTargetAccess::NOT_FOUND
            : MemberTargetAccess::check($viewerId, $memberId);

        return match ($access) {
            MemberTargetAccess::OPEN        => null,
            MemberTargetAccess::UNAVAILABLE => ['error' => 'bcc_unavailable', 'message' => MemberTargetAccess::UNAVAILABLE_MESSAGE],
            MemberTargetAccess::NOT_FOUND   => ['error' => 'bcc_not_found', 'message' => MemberTargetAccess::NOT_FOUND_MESSAGE],
        };
    }

    /**
     * Multipart handler for /bcc/v1/posts/photo.
     *
     * Accepts a single file under the `photo` field + an optional
     * `caption` text field. File validation (mime, size cap) lives
     * inside `PeepSoPhotoWriter::createSelfPhotoPost` so a future
     * cross-endpoint refactor that extracts a shared multipart
     * validator only has to wire the writer's response codes.
     *
     * The validator pattern + size caps mirror MyProfileEndpoint's
     * extractFile flow (avatar/cover) but inline here rather than
     * lifted to a shared helper: the photo path's failure modes
     * differ enough (mime allowlist, GIF special case, the writer's
     * own staging steps) that a generic helper would have to grow
     * branches anyway. Separate slice if patterns multiply.
     */
    public function createPhoto(WP_REST_Request $request): WP_REST_Response
    {
        $viewerId = get_current_user_id();
        if ($viewerId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        // WP_REST_Request->get_file_params() returns the $_FILES array
        // for this request. Extract the `photo` field; reject early
        // when missing so the writer never sees an empty struct.
        $files = $request->get_file_params();
        $file  = is_array($files) && isset($files['photo']) ? $files['photo'] : null;
        if (!is_array($file)) {
            return ApiResponse::error(
                'bcc_invalid_request',
                'Photo file is required (multipart field "photo").',
                400
            );
        }

        // Multi-photo posts are V2 — when a request sends multiple
        // files (PHP populates the array fields with arrays) reject
        // early rather than silently dropping the extras.
        if (isset($file['name']) && is_array($file['name'])) {
            return ApiResponse::error(
                'bcc_invalid_request',
                'Single photo per post in V1.',
                400
            );
        }

        $caption    = (string) ($request->get_param('caption') ?? '');
        $groupId    = (int) ($request->get_param('group_id') ?? 0);
        $visibility = (string) ($request->get_param('visibility') ?? 'members_only');
        $hallFeed   = (string) ($request->get_param('hall_feed') ?? 'main');
        $result     = Plugin::instance()->postsService()->createPhotoPost($viewerId, $file, $caption, $groupId, $visibility, $hallFeed);

        if (isset($result['error'])) {
            return ApiResponse::fromServiceError($result);
        }

        $response = ApiResponse::ok($result);
        $response->header('Cache-Control', 'no-store');
        return $response;
    }

    /**
     * JSON handler for /bcc/v1/posts/gif.
     *
     * Accepts a Giphy URL + optional caption text. URL validation
     * (must contain `giphy.com`) lives inside `PeepSoGifWriter` so
     * a stricter regex never diverges from PeepSo's own check.
     *
     * No multipart, no file handling — the GIF stays on Giphy's
     * CDN; we persist only the URL via PeepSo's existing
     * `peepso_giphy` post_meta surface.
     */
    public function createGif(WP_REST_Request $request): WP_REST_Response
    {
        $viewerId = get_current_user_id();
        if ($viewerId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        $url        = (string) $request->get_param('url');
        $caption    = (string) ($request->get_param('caption') ?? '');
        $groupId    = (int) ($request->get_param('group_id') ?? 0);
        $visibility = (string) ($request->get_param('visibility') ?? 'members_only');
        $hallFeed   = (string) ($request->get_param('hall_feed') ?? 'main');

        $result = Plugin::instance()->postsService()->createGifPost($viewerId, $url, $caption, $groupId, $visibility, $hallFeed);
        if (isset($result['error'])) {
            return ApiResponse::fromServiceError($result);
        }

        $response = ApiResponse::ok($result);
        $response->header('Cache-Control', 'no-store');
        return $response;
    }

    /**
     * §D6 PR-B — partial-update handler for /bcc/v1/posts/{id}.
     *
     * Mirrors the create-path `kind=blog` branch but every body field
     * is optional. The service's "null = unchanged" contract requires
     * us to distinguish "field omitted" from "field sent as null":
     *
     *   - `has_param('foo') === false` → forward null (unchanged)
     *   - `has_param('foo') === true`  → forward the parsed value
     *                                    (which may itself be null for
     *                                    fields whose contract treats
     *                                    null as a clear, like
     *                                    `disclosure`)
     *
     * The single exception to the null-means-unchanged convention is
     * `disclosure`, which the service treats as `null → clear` and
     * `struct → replace` (no "unchanged" state). When the caller
     * doesn't include `disclosure` in the body, we forward the
     * service's internal `__noop__` sentinel so the existing meta
     * survives the request unchanged. The sentinel never escapes the
     * service boundary.
     */
    /**
     * GET /posts/{id} — owner-only edit-read for the §D6 blog composer's
     * `?edit=<id>` cold-load / deep-link path.
     *
     * Returns the blog-edit view-model (body fields + `status`) so the
     * frontend can hydrate the composer without the post already being
     * in the per-user blog feed cache. Drafts included (author only).
     * Ownership + type guards live in {@see BlogService::getBlogForEdit};
     * this handler only resolves the viewer and forwards.
     */
    public function getBlogForEdit(WP_REST_Request $request): WP_REST_Response
    {
        $viewerId = get_current_user_id();
        if ($viewerId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        $postId = (int) $request->get_param('id');
        $result = Plugin::instance()->blogService()->getBlogForEdit($postId, $viewerId);

        if (isset($result['error'])) {
            return ApiResponse::fromServiceError($result);
        }

        $response = ApiResponse::ok($result);
        $response->header('Cache-Control', 'no-store');
        return $response;
    }

    public function updateBlog(WP_REST_Request $request): WP_REST_Response
    {
        $viewerId = get_current_user_id();
        if ($viewerId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }
        // Per account and before any work. The minute comes first, so a
        // refused burst does not spend the hour.
        if (!\BCC\Core\Security\Throttle::allow('blog_edit', BCC_TRUST_RATE_LIMIT_BLOG_EDIT, BCC_TRUST_RATE_WINDOW_BLOG_EDIT, 'blog_edit:' . $viewerId)) {
            return ApiResponse::error('bcc_rate_limited', 'You are saving very often. Please try again in a moment.', 429);
        }
        if (!\BCC\Core\Security\Throttle::allow('blog_edit_hourly', BCC_TRUST_RATE_LIMIT_BLOG_EDIT_HOURLY, BCC_TRUST_RATE_WINDOW_BLOG_EDIT_HOURLY, 'blog_edit_hourly:' . $viewerId)) {
            return ApiResponse::error('bcc_rate_limited', 'You have saved very often in the last hour. Please try again later.', 429);
        }

        $postId = (int) $request->get_param('id');
        if ($postId <= 0) {
            return ApiResponse::error('bcc_not_found', 'Blog post not found.', 404);
        }

        // ── Partial-update plumbing ──────────────────────────────────
        //
        // For each field: if the caller didn't include it, forward
        // null (unchanged). If they did, parse + narrow.

        $title = null;
        if ($request->has_param('title')) {
            $raw   = $request->get_param('title');
            $title = is_string($raw) ? $raw : '';
        }

        $excerpt = null;
        if ($request->has_param('excerpt')) {
            $raw     = $request->get_param('excerpt');
            $excerpt = is_string($raw) ? $raw : '';
        }

        $content = null;
        if ($request->has_param('content')) {
            $raw     = $request->get_param('content');
            $content = is_string($raw) ? $raw : '';
        }

        $category = null;
        if ($request->has_param('category')) {
            $raw = $request->get_param('category');
            if (is_string($raw) && $raw !== '') {
                $parsed = BlogCategory::tryFromString($raw);
                if ($parsed === null) {
                    return ApiResponse::error(
                        'bcc_invalid_request',
                        'Unknown blog category.',
                        400,
                        ['category' => $raw]
                    );
                }
                $category = $parsed;
            }
            // Empty string for category is treated as "no category
            // change" — there's no semantic for "clear the category"
            // in V1.5 since category is required at create. If a
            // future contract needs clearing, add a dedicated
            // `clear_category=true` flag rather than overloading
            // the empty string.
        }

        $tags = null;
        if ($request->has_param('tags')) {
            $raw = $request->get_param('tags');
            /** @var list<string> $tagsList */
            $tagsList = [];
            if (is_array($raw)) {
                foreach ($raw as $t) {
                    if (is_string($t)) {
                        $tagsList[] = $t;
                    }
                }
            }
            $tags = $tagsList; // []=clear, non-empty=replace
        }

        $chainIds = null;
        if ($request->has_param('chain_tags')) {
            $raw = $request->get_param('chain_tags');
            /** @var list<int> $chainIdsList */
            $chainIdsList = [];
            if (is_array($raw)) {
                foreach ($raw as $slug) {
                    if (!is_string($slug) || $slug === '') {
                        continue;
                    }
                    $chain = \BCC\Core\ServiceLocator::resolveChainRead()->getBySlug($slug);
                    if ($chain === null) {
                        return ApiResponse::error(
                            'bcc_invalid_request',
                            'Unknown chain tag.',
                            400,
                            ['chain_slug' => $slug]
                        );
                    }
                    $chainIdsList[] = (int) $chain->id;
                }
            }
            $chainIds = $chainIdsList; // []=clear, non-empty=replace
        }

        // Disclosure — the exception to null-means-unchanged. When
        // omitted entirely, forward the service's internal no-op
        // sentinel so existing meta survives. When supplied as null,
        // forward null (= clear). When supplied as an object, narrow
        // to the expected shape.
        $disclosure = ['__noop__' => true];
        if ($request->has_param('disclosure')) {
            $raw = $request->get_param('disclosure');
            if ($raw === null) {
                $disclosure = null; // clear
            } elseif (is_array($raw)) {
                $tickersRaw = $raw['tickers'] ?? [];
                $noteRaw    = $raw['note']    ?? '';
                /** @var list<string> $tickers */
                $tickers = [];
                if (is_array($tickersRaw)) {
                    foreach ($tickersRaw as $t) {
                        if (is_string($t)) {
                            $tickers[] = $t;
                        }
                    }
                }
                $disclosure = [
                    'tickers' => $tickers,
                    'note'    => is_string($noteRaw) ? $noteRaw : '',
                ];
            } else {
                return ApiResponse::error(
                    'bcc_invalid_request',
                    'Disclosure must be an object or null.',
                    400
                );
            }
        }

        $coverImageId = null;
        if ($request->has_param('cover_image_id')) {
            $raw = $request->get_param('cover_image_id');
            if (is_int($raw)) {
                $coverImageId = $raw;
            } elseif (is_string($raw) && $raw !== '') {
                $coverImageId = (int) $raw;
            } else {
                // null / empty string / unexpected type — fall back to
                // 0 (un-pin) only if the field was explicitly present.
                $coverImageId = 0;
            }
        }

        $status = null;
        if ($request->has_param('status')) {
            $raw = $request->get_param('status');
            if (is_string($raw) && $raw !== '') {
                $status = $raw; // service validates value set
            }
        }

        $sources = null;
        if ($request->has_param('sources')) {
            $raw = $request->get_param('sources');
            /** @var list<string> $sourcesList */
            $sourcesList = [];
            if (is_array($raw)) {
                foreach ($raw as $s) {
                    if (is_string($s)) {
                        $sourcesList[] = $s;
                    }
                }
            }
            $sources = $sourcesList; // []=clear, non-empty=replace
        }

        // Publishing an article for the first time takes one of the day's
        // places. Refused before anything is written: the draft stays as it is.
        $counted = false;
        if ($status === 'publish') {
            $first = Plugin::instance()->blogService()->isFirstPublication($postId, $viewerId);
            if ($first === null) {
                return ApiResponse::error('bcc_unavailable', "We couldn't check this article just now. Please try again in a moment.", 503);
            }
            if ($first && !self::takeNewArticle($viewerId)) {
                return self::newArticleRefusal();
            }
            $counted = $first;
        }

        $result = Plugin::instance()->postsService()->updateBlog(
            $postId,
            $viewerId,
            $title,
            $excerpt,
            $content,
            $category,
            $tags,
            $chainIds,
            $disclosure,
            $coverImageId,
            $status,
            $sources,
            // §D6 group blogs — null means "field absent, leave the target
            // alone", which is NOT the same as 0 ("take it out of its
            // group"). has_param distinguishes the two; a plain get_param
            // would collapse an explicit 0 into "absent" and silently
            // ignore a caller asking to un-group a draft.
            $request->has_param('group_id') ? (int) $request->get_param('group_id') : null,
            $request->has_param('visibility') ? (string) $request->get_param('visibility') : null
        );

        if (isset($result['error'])) {
            // Asked again, because an article can be published although the
            // answer is an error. Only one that certainly isn't gives its
            // place back.
            if ($counted && Plugin::instance()->blogService()->isFirstPublication($postId, $viewerId) === true) {
                self::giveBackNewArticle($viewerId);
            }
            return ApiResponse::fromServiceError($result);
        }

        $response = ApiResponse::ok($result);
        $response->header('Cache-Control', 'no-store');
        return $response;
    }

    /**
     * Take one of the member's places for new articles, false when the day
     * is full. A refused try isn't counted, so trying again doesn't make the
     * wait longer.
     *
     * "A day" is the limiter's rolling window: never more than the limit
     * between two midnights UTC, and after a full day the places come back
     * one by one through the next.
     */
    private static function takeNewArticle(int $viewerId): bool
    {
        return \BCC\Core\Security\Throttle::allow(
            'blog_publish_daily',
            BCC_TRUST_RATE_LIMIT_BLOG_PUBLISH_DAILY,
            BCC_TRUST_RATE_WINDOW_BLOG_PUBLISH_DAILY,
            'blog_publish_daily:' . $viewerId,
            false
        );
    }

    /** Give the place back: the article was not published after all. */
    private static function giveBackNewArticle(int $viewerId): void
    {
        \BCC\Core\Security\Throttle::release('blog_publish_daily', BCC_TRUST_RATE_WINDOW_BLOG_PUBLISH_DAILY, 'blog_publish_daily:' . $viewerId);
    }

    private static function newArticleRefusal(): WP_REST_Response
    {
        return ApiResponse::error(
            'bcc_rate_limited',
            sprintf('You can publish %d new articles a day. Keep this one as a draft and publish it later.', BCC_TRUST_RATE_LIMIT_BLOG_PUBLISH_DAILY),
            429
        );
    }

    /**
     * DELETE /bcc/v1/feed/{feed_id} — delete a post. See
     * PostsService::deletePost for the authorization + deletion detail.
     */
    public function deleteFeedPost(WP_REST_Request $request): WP_REST_Response
    {
        $viewerId = get_current_user_id();
        if ($viewerId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        $feedId = (string) $request->get_param('feed_id');
        $result = Plugin::instance()->postsService()->deletePost($feedId, $viewerId, (bool) $request->get_param('end_dispute'));

        if (isset($result['error'])) {
            return ApiResponse::fromServiceError($result);
        }

        $response = ApiResponse::ok($result);
        $response->header('Cache-Control', 'no-store');
        return $response;
    }

    public function removeReview(WP_REST_Request $request): WP_REST_Response
    {
        $viewerId = get_current_user_id();
        if ($viewerId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        // Per-ACCOUNT limit on cheap self-scoped writes (F-134).
        if (!\BCC\Core\Security\Throttle::allow('me_write', \BCC\Trust\Core\REST\Auth\AuthSupport::ME_WRITE_RATE_LIMIT, 60, 'me_write:' . $viewerId)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests. Please slow down.', 429);
        }

        $pageId = (int) $request->get_param('id');
        $result = Plugin::instance()->postsService()->removeReview($viewerId, $pageId, (bool) $request->get_param('end_dispute'));

        if (isset($result['error'])) {
            return ApiResponse::fromServiceError($result);
        }

        $response = ApiResponse::ok($result);
        $response->header('Cache-Control', 'no-store');
        return $response;
    }
}
