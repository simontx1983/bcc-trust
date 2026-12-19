<?php
/**
 * Users Endpoint — handles /bcc/v1/users/:handle/* routes.
 *
 * Phase 1 routes registered:
 *   - GET /users/:handle/shift-log      — 52-week activity grid (§4.4)
 *   - GET /users/:handle/blog           — §D6 long-form posts, paginated
 *   - GET /users/:handle/reviews        — §V1.5 reviews-on-file, paginated
 *   - GET /users/:handle/disputes       — §V1.5 disputes-signed, paginated
 *   - GET /users/:handle/activity       — per-user wall (PeepSo "stream"), cursor
 *   - GET /users/:handle/endorsements   — pages this user has endorsed (§J6 given)
 *   - GET /members                      — paginated member directory (offset)
 *   - GET /users/mention-search         — §3.3.12 composer @-mention picker
 *
 * Future Phase 1 routes (will register here when they land):
 *   - GET /users/:handle — full User view-model (§4.4)
 *
 * Handle resolution: bcc_handle is stored in wp_usermeta (per §B6).
 * Resolved via WP's get_users() with a meta query — bounded to a
 * single result.
 *
 * @package BCC\Trust\Core\REST
 * @since V1 (2026-04)
 */

namespace BCC\Trust\Core\REST;

use BCC\Core\Contracts\ActivityReadFailedException;
use BCC\Core\Repositories\PeepSoPageRepository;
use BCC\Core\Security\Throttle;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\GitHubRepository;
use BCC\Trust\Core\Repositories\XRepository;
use BCC\Trust\Core\Services\Mentions\MentionSearchService;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Support\BoundedIntParam;
use BCC\Trust\Core\Support\FeedUnavailable;
use BCC\Trust\Core\Support\MemberCardPrefetcher;
use BCC\Trust\Core\Support\ProfileAccess;
use BCC\Trust\Core\Support\UserSlugResolver;
use BCC\Trust\Infrastructure\EdgeCache;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class UsersEndpoint
{
    private const ROUTE_NAMESPACE = 'bcc/v1';
    /**
     * Canonical handle pattern — lowercase alphanumeric + hyphens,
     * 3–20 chars, must start and end with alphanumeric. Public so other
     * REST endpoints (e.g. UserGroupsEndpoint) can route on the same
     * shape; a single source of truth prevents accept-here-reject-there
     * drift.
     */
    public const HANDLE_PATTERN  = '[a-z0-9][a-z0-9-]{1,18}[a-z0-9]';
    private const DEFAULT_WEEKS   = 52;
    private const MAX_WEEKS       = 104;

    /** §D6 blog tab — same cursor cap as the Floor feed. */
    private const BLOG_DEFAULT_LIMIT = 20;
    private const BLOG_MAX_LIMIT     = 50;

    /** §V1.5 reviews/disputes — offset pagination (directory-style). */
    private const LIST_DEFAULT_PER_PAGE = 20;
    private const LIST_MAX_PER_PAGE     = 50;

    /** Activity wall — cursor pagination, mirrors the Floor feed. */
    private const ACTIVITY_DEFAULT_LIMIT = 20;

    /**
     * ⚠ Were inline literals in the route schema. Named so the handler
     * and the declaration cannot drift apart — the whole failure mode
     * this change exists to close is a declared bound that nothing
     * enforces.
     */
    private const ENDORSEMENTS_DEFAULT_LIMIT = 20;
    private const ENDORSEMENTS_MAX_LIMIT     = 50;
    private const ACTIVITY_MAX_LIMIT     = 50;

    /**
     * §3.3.12 — composer mention-picker throttle.
     *
     * Keystroke autocomplete is a high-frequency endpoint; the cap
     * is loose enough to absorb a typing burst (3–6 chars typed in
     * a second) but tight enough that a script can't enumerate the
     * directory through repeated 1-char prefix queries.
     */
    private const MENTION_SEARCH_RATE_LIMIT  = 60;  // requests per window
    private const MENTION_SEARCH_RATE_WINDOW = 60;  // seconds

    public static function register(): void
    {
        // GET /users/mention-search — §3.3.12 composer @-mention picker.
        //
        // Registered BEFORE the `/users/:handle` catch-all because the
        // handle pattern (`[a-z0-9][a-z0-9-]{1,18}[a-z0-9]`) accepts
        // the literal `mention-search` as a valid handle shape. WP
        // dispatches the first matching route in registration order, so
        // an out-of-order registration here routes /users/mention-search
        // into getUser('mention-search') → 404.
        //
        // Slim prefix-search backing the autocomplete dropdown. Distinct
        // from /members because keystroke autocomplete needs a tighter
        // privacy filter (no leak of hidden/banned/blocked users), a
        // smaller payload (8 rows × 4 fields), and a higher hit rate.
        // Routes through PeepSoUserSearch — the same privacy-aware
        // wrapper bcc-search's UserSearchRepository uses (since the
        // search#4 remediation; an older revision of that repository
        // ran a privacy-blind wp_users LIKE, which is why this endpoint
        // deliberately doesn't share code with it).
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/users/mention-search',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [new self(), 'mentionSearch'],
                'permission_callback' => '__return_true',
                'args'                => [
                    'q' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'limit' => [
                        'required'          => false,
                        'type'              => 'integer',
                        'default'           => MentionSearchService::DEFAULT_LIMIT,
                        'minimum'           => 1,
                        'maximum'           => MentionSearchService::MAX_LIMIT,
                        'sanitize_callback' => 'absint',
                    ],
                ],
            ]
        );

        // GET /users/:handle — full User view-model (§4.4)
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/users/(?P<handle>' . self::HANDLE_PATTERN . ')',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [new self(), 'getUser'],
                'permission_callback' => '__return_true',
                'args' => [
                    'handle' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ]
        );

        // GET /users/:handle/shift-log — 52-week activity grid (§4.4)
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/users/(?P<handle>' . self::HANDLE_PATTERN . ')/shift-log',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [new self(), 'shiftLog'],
                'permission_callback' => '__return_true',
                'args' => [
                    'handle' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'weeks' => [
                        'required'          => false,
                        'type'              => 'integer',
                        'default'           => self::DEFAULT_WEEKS,
                        'minimum'           => 1,
                        'maximum'           => self::MAX_WEEKS,
                        // ⚠ NOT absint — see BoundedIntParam. absint rewrites
                        // invalid input into valid input, and a declared bound
                        // beside any sanitizer does not bind at all. The handler
                        // enforces this maximum.
                        'sanitize_callback' => [BoundedIntParam::class, 'keepScalar'],
                    ],
                ],
            ]
        );

        // GET /users/:handle/blog — §D6 long-form posts, cursor paginated
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/users/(?P<handle>' . self::HANDLE_PATTERN . ')/blog',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [new self(), 'blog'],
                'permission_callback' => '__return_true',
                'args' => [
                    'handle' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'cursor' => [
                        'required'          => false,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'limit' => [
                        'required'          => false,
                        'type'              => 'integer',
                        'default'           => self::BLOG_DEFAULT_LIMIT,
                        'minimum'           => 1,
                        'maximum'           => self::BLOG_MAX_LIMIT,
                        // ⚠ NOT absint — see BoundedIntParam. absint rewrites
                        // invalid input into valid input, and a declared bound
                        // beside any sanitizer does not bind at all. The handler
                        // enforces this maximum.
                        'sanitize_callback' => [BoundedIntParam::class, 'keepScalar'],
                    ],
                ],
            ]
        );

        // GET /users/:handle/reviews — §V1.5 reviews-on-file (offset)
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/users/(?P<handle>' . self::HANDLE_PATTERN . ')/reviews',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [new self(), 'reviews'],
                'permission_callback' => '__return_true',
                'args'                => self::listArgsSchema(),
            ]
        );

        // GET /users/:handle/disputes — §V1.5 disputes-signed (offset)
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/users/(?P<handle>' . self::HANDLE_PATTERN . ')/disputes',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [new self(), 'disputes'],
                'permission_callback' => '__return_true',
                'args'                => self::listArgsSchema(),
            ]
        );

        // GET /users/:handle/activity — per-user wall (PeepSo "stream"
        // for one author). Cursor paginated, mirrors /feed/hot's shape.
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/users/(?P<handle>' . self::HANDLE_PATTERN . ')/activity',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [new self(), 'activity'],
                'permission_callback' => '__return_true',
                'args'                => [
                    'handle' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'cursor' => [
                        'required'          => false,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'limit' => [
                        'required'          => false,
                        'type'              => 'integer',
                        'default'           => self::ACTIVITY_DEFAULT_LIMIT,
                        'minimum'           => 1,
                        'maximum'           => self::ACTIVITY_MAX_LIMIT,
                        // ⚠ NOT absint — see BoundedIntParam. absint rewrites
                        // invalid input into valid input, and a declared bound
                        // beside any sanitizer does not bind at all. The handler
                        // enforces this maximum.
                        'sanitize_callback' => [BoundedIntParam::class, 'keepScalar'],
                    ],
                ],
            ]
        );

        // GET /users/:handle/endorsements — pages this user has endorsed
        // (§J.6 given-direction; the inverse of the attestation roster
        // which shows received). Anonymous-readable per §J trust-graph
        // doctrine: attestation data is public-by-design.
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/users/(?P<handle>' . self::HANDLE_PATTERN . ')/endorsements',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [new self(), 'endorsements'],
                'permission_callback' => '__return_true',
                'args'                => [
                    'handle' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'limit' => [
                        'required'          => false,
                        'type'              => 'integer',
                        'default'           => self::ENDORSEMENTS_DEFAULT_LIMIT,
                        'minimum'           => 1,
                        'maximum'           => self::ENDORSEMENTS_MAX_LIMIT,
                        // ⚠ NOT absint — see BoundedIntParam.
                        'sanitize_callback' => [BoundedIntParam::class, 'keepScalar'],
                    ],
                ],
            ]
        );

        // GET /members — paginated directory of human members.
        // Sibling to /directory (entity cards: validator/project/creator).
        // Slim summary shape per UserViewService::getSummary; click-through
        // to /u/:handle for the full profile.
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/members',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [new self(), 'members'],
                'permission_callback' => '__return_true',
                'args'                => [
                    // ⚠⚠ `sanitize_callback` is DELIBERATELY NOT `absint`
                    // on these two. `absint` rewrites invalid input into
                    // valid input — `absint('-5') === 5` — so a parser
                    // running after it has already lost what it needs to
                    // refuse. `keepScalar` preserves the caller's text for
                    // {@see BoundedIntParam::parse()} in the handler.
                    //
                    // ⚠ The argument must still declare SOME
                    // `sanitize_callback`: WordPress substitutes
                    // `rest_parse_request_arg` only for an argument that
                    // declares none, and that path answers
                    // `rest_invalid_param`, discarding the contract's own
                    // error code. `minimum`/`maximum` below are therefore
                    // documentation of the bound; the handler is where it
                    // binds. See BoundedIntParam's class docblock.
                    'page' => [
                        'required'          => false,
                        'type'              => 'integer',
                        'default'           => 1,
                        'minimum'           => 1,
                        'sanitize_callback' => [BoundedIntParam::class, 'keepScalar'],
                    ],
                    'per_page' => [
                        'required'          => false,
                        'type'              => 'integer',
                        'default'           => self::LIST_DEFAULT_PER_PAGE,
                        'minimum'           => 1,
                        'maximum'           => self::LIST_MAX_PER_PAGE,
                        'sanitize_callback' => [BoundedIntParam::class, 'keepScalar'],
                    ],
                    'q' => [
                        'required'          => false,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'type' => [
                        'required'          => false,
                        'type'              => 'string',
                        'enum'              => ['validator', 'project', 'nft', 'dao'],
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'verified' => [
                        'required' => false,
                        'type'     => 'array',
                        // CSV-or-array body shape. Each entry is one
                        // verification-axis slug; multiple entries combine
                        // with AND semantics ("X AND GitHub verified").
                        'items'    => [
                            'type' => 'string',
                            'enum' => ['x', 'github', 'wallet'],
                        ],
                    ],
                    // Rank Phase 7 (§21.4) — restrict to ACTIVELY LISTED
                    // mentors: explicit opt-in AND the live
                    // list_as_mentor capability (Veteran + Trusted+ +
                    // no recovery + not suspended). Composes with the
                    // other filter axes via the same AND-intersection.
                    'mentors' => [
                        'required' => false,
                        'type'     => 'boolean',
                    ],
                ],
            ]
        );
    }

    /**
     * Shared route args for the offset-paginated list endpoints.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function listArgsSchema(): array
    {
        return [
            'handle' => [
                'required'          => true,
                'type'              => 'string',
                'sanitize_callback' => 'sanitize_text_field',
            ],
            // ⚠ NOT absint on either — see BoundedIntParam. These args are
            // shared by /users/:handle/reviews and /users/:handle/disputes,
            // so both routes are enforced at the one site in
            // handleListEndpoint().
            'page' => [
                'required'          => false,
                'type'              => 'integer',
                'default'           => 1,
                'minimum'           => 1,
                'sanitize_callback' => [BoundedIntParam::class, 'keepScalar'],
            ],
            'per_page' => [
                'required'          => false,
                'type'              => 'integer',
                'default'           => self::LIST_DEFAULT_PER_PAGE,
                'minimum'           => 1,
                'maximum'           => self::LIST_MAX_PER_PAGE,
                'sanitize_callback' => [BoundedIntParam::class, 'keepScalar'],
            ],
        ];
    }

    public function getUser(WP_REST_Request $request): WP_REST_Response
    {
        $handle = (string) $request->get_param('handle');

        $userId = UserSlugResolver::resolve($handle);
        if ($userId === 0) {
            return ApiResponse::error('bcc_not_found', 'Handle not found.', 404);
        }

        // §F-02 profile-wide visibility. Runs on EVERY per-user route, not
        // just the ones that looked risky: a "friends"/"only me" profile
        // whose endorsements were gated but whose main payload was not is
        // not private, it is inconsistent. See ProfileAccess for why the
        // ladder is PeepSo's and why every uncertain path denies.
        if (!ProfileAccess::canViewProfile($userId)) {
            return ProfileAccess::forbidden();
        }

        $viewerId = get_current_user_id();
        // Rich shape per the §3.1 extension — wraps the canonical User
        // view-model with the profile-page additions (card, standing,
        // identity_meta, stats, shift_log, activity_breakdown,
        // live_shift, tabs). Other surfaces that only need the basic
        // User view-model still call userViewService()->getUser directly.
        $payload  = Plugin::instance()->memberProfileComposer()->compose($userId, $viewerId);

        if ($payload === null) {
            return ApiResponse::error('bcc_not_found', 'User not found.', 404);
        }

        $isSelf   = $viewerId > 0 && $viewerId === $userId;
        $cacheCtl = $isSelf ? 'no-store' : 'private, max-age=30';

        $response = ApiResponse::ok($payload);
        $response->header('Cache-Control', $cacheCtl);
        // Cache key MUST include the auth signal — if a single browser
        // switches accounts, the per-viewer payload (wallet.address gated
        // on $isSelf, etc.) would otherwise be served cross-user from
        // local cache. `private` prevents shared caches; `Vary` prevents
        // browser-local cross-account leaks.
        $response->header('Vary', 'Authorization, Cookie');

        return $response;
    }

    public function blog(WP_REST_Request $request): WP_REST_Response
    {
        // ⚠⚠ THE BOUND IS CHECKED BEFORE THE HANDLE LOOKUP, which is a
        // deliberate change of precedence: a request carrying BOTH an
        // unknown handle and an out-of-range limit now answers 400 where
        // it used to answer 404. The reason is that
        // `UserSlugResolver::resolve()` is a database read, and a refused
        // request should not pay for one.
        $limit = BoundedIntParam::parse($request->get_param('limit'), 1, self::BLOG_MAX_LIMIT);
        if ($limit === null) {
            return self::badLimit(self::BLOG_MAX_LIMIT);
        }

        $handle = (string) $request->get_param('handle');

        $userId = UserSlugResolver::resolve($handle);
        if ($userId === 0) {
            return ApiResponse::error('bcc_not_found', 'Handle not found.', 404);
        }

        // §F-02 profile-wide visibility. Runs on EVERY per-user route, not
        // just the ones that looked risky: a "friends"/"only me" profile
        // whose endorsements were gated but whose main payload was not is
        // not private, it is inconsistent. See ProfileAccess for why the
        // ladder is PeepSo's and why every uncertain path denies.
        if (!ProfileAccess::canViewProfile($userId)) {
            return ProfileAccess::forbidden();
        }

        $cursorParam = $request->get_param('cursor');
        $cursor      = is_string($cursorParam) && $cursorParam !== '' ? $cursorParam : null;

        $viewerId = get_current_user_id();

        // ⚠ F-341's Blogs-section gate lives in BlogService::getUserBlog(),
        // NOT here. It is a property of "who may read this member's blog",
        // so it belongs with the read rather than with one route — a gate
        // here would be bypassed the moment a second caller appeared, which
        // is exactly the F-283 failure.
        try {
            $payload = Plugin::instance()->blogService()->getUserBlog($userId, $viewerId, $cursor, $limit);
        } catch (ActivityReadFailedException) {
            // F-275: a read that did not run is "try again", never an
            // empty Blog tab ("this member has written nothing").
            return FeedUnavailable::response();
        }

        $response = ApiResponse::ok($payload);
        // Same posture as /feed — per-viewer + scope-filtered, short shared
        // cache to absorb tab switches but not stale enough to confuse a
        // user who just published.
        $response->header('Cache-Control', 'private, max-age=15');
        $response->header('Vary', 'Authorization, Cookie');

        return $response;
    }

    public function activity(WP_REST_Request $request): WP_REST_Response
    {
        // Bound before the handle lookup — see blog() for the precedence note.
        $limit = BoundedIntParam::parse($request->get_param('limit'), 1, self::ACTIVITY_MAX_LIMIT);
        if ($limit === null) {
            return self::badLimit(self::ACTIVITY_MAX_LIMIT);
        }

        $handle = (string) $request->get_param('handle');

        $userId = UserSlugResolver::resolve($handle);
        if ($userId === 0) {
            return ApiResponse::error('bcc_not_found', 'Handle not found.', 404);
        }

        // §F-02 profile-wide visibility. Runs on EVERY per-user route, not
        // just the ones that looked risky: a "friends"/"only me" profile
        // whose endorsements were gated but whose main payload was not is
        // not private, it is inconsistent. See ProfileAccess for why the
        // ladder is PeepSo's and why every uncertain path denies.
        if (!ProfileAccess::canViewProfile($userId)) {
            return ProfileAccess::forbidden();
        }

        $cursorParam = $request->get_param('cursor');
        $cursor      = is_string($cursorParam) && $cursorParam !== '' ? $cursorParam : null;

        $viewerId = get_current_user_id();
        try {
            $payload = Plugin::instance()->feedRankingService()->getActivityForAuthor(
                $userId,
                $viewerId,
                $cursor,
                $limit
            );
        } catch (ActivityReadFailedException) {
            // F-275: a read that did not run, never an empty Activity tab.
            return FeedUnavailable::response();
        }

        $response = ApiResponse::ok($payload);
        // Same posture as /feed and the blog tab — per-viewer (block list,
        // viewer reactions, follow badges all vary), short shared cache to
        // absorb tab toggles without stalling on fresh activity.
        $response->header('Cache-Control', 'private, max-age=15');
        $response->header('Vary', 'Authorization, Cookie');

        return $response;
    }

    public function endorsements(WP_REST_Request $request): WP_REST_Response
    {
        // ⚠ ONE SHARED BUCKET, not per handle. The action string carries
        // no handle and no `$key`, so every caller of every handle counts
        // against the same 30/60; and the route is public
        // (`__return_true` at registration), so a signed-out caller falls
        // back to Throttle's anonymous key, which is an IP subnet.
        // Server-side reads from the frontend therefore arrive from one
        // address and share a single bucket between them.
        //
        // ⛔ It does NOT match /endorsements/mine, which is where that
        // claim came from. The identical three arguments ARE per-user
        // there, because that route requires `is_user_logged_in()`, so
        // `get_current_user_id()` is never 0. The same call shape means
        // different things on an authenticated route and a public one,
        // which is how this comment came to be wrong.
        //
        // The figure is unchanged here: sizing a shared bucket is a
        // decision, not a comment fix (F-624 part 2).
        if (!Throttle::allow('users_endorsements', 30, 60)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests.', 429);
        }

        // ⚠ The bound is checked AFTER the throttle and BEFORE the handle
        // lookup. The throttle stays first on purpose — it is the guard
        // against a hot profile starving the namespace, and a malformed
        // request should not get a free pass around it. So this route is
        // the one where a refusal is not literally zero reads: it pays the
        // pre-existing rate-limit check and nothing else.
        $limit = BoundedIntParam::parse($request->get_param('limit'), 1, self::ENDORSEMENTS_MAX_LIMIT);
        if ($limit === null) {
            return self::badLimit(self::ENDORSEMENTS_MAX_LIMIT);
        }

        $handle = (string) $request->get_param('handle');

        $userId = UserSlugResolver::resolve($handle);
        if ($userId === 0) {
            return ApiResponse::error('bcc_not_found', 'Handle not found.', 404);
        }

        // §F-02 profile-wide visibility. Runs on EVERY per-user route, not
        // just the ones that looked risky: a "friends"/"only me" profile
        // whose endorsements were gated but whose main payload was not is
        // not private, it is inconsistent. See ProfileAccess for why the
        // ladder is PeepSo's and why every uncertain path denies.
        if (!ProfileAccess::canViewProfile($userId)) {
            return ProfileAccess::forbidden();
        }

        $service = Plugin::instance()->endorsementService();
        try {
            // The viewer is the request's user: PageAccess reads their
            // admin exemption (F-528).
            $endorsements = $service->getUserEndorsements($userId, $limit, get_current_user_id());
        } catch (RepositoryReadFailure) {
            // F-421: a read that did not run is not "hasn't vouched for any
            // pages yet". The 503 is answered `private, no-store`, never
            // under the max-age below.
            return UserEndorsementsEndpoint::unavailable();
        }
        $items = $service->hydrateEndorsementItems($endorsements);

        $response = ApiResponse::ok([
            'items' => $items,
            'total' => count($items),
        ]);
        // ⚠ PRIVATE, not public — this answer is now VIEWER-DEPENDENT.
        //
        // §F-02 added the profile gate above, so whether this route
        // returns a payload or a 403 depends on who is asking (owner,
        // admin, friend, signed-in member, stranger). A shared cache
        // holding one viewer's 200 would serve it to a viewer the gate
        // refused — which is a worse leak than the ungated read the gate
        // was added to close. `Vary: Authorization` alone is NOT enough:
        // the owner/admin/friend distinctions turn on the SESSION, and
        // two different signed-in viewers can send byte-identical
        // Authorization headers from a shared-cache point of view.
        //
        // The gate and this header MUST move together. Flipping the gate
        // on while leaving `public` here would have been a regression.
        $response->header('Cache-Control', 'private, max-age=15');
        $response->header('Vary', 'Authorization, Cookie');

        return $response;
    }

    public function members(WP_REST_Request $request): WP_REST_Response
    {
        // ⚠⚠ THIS IS THE FIRST STATEMENT FOR A REASON. §4's `/members`
        // entry promises an error for an invalid `page` / `per_page`, and
        // a refusal is only worth anything if it lands before the work.
        //
        // Below this block the route performs a global type-count query and
        // then `MemberSummaryPrefetcher::primeFor` — eleven batched maps
        // whose cost scales with `$perPage`. A request that asked for
        // 100,000 rows must not pay for any of it, and before this change
        // it did: measured on WordPress 6.7.2, `?per_page=100000` answered
        // 200 and issued a real `LIMIT 100000`.
        //
        // The old code clamped the LOWER bound only — `$perPage < 1` became
        // the default — so there was no upper bound anywhere in the
        // request path, and the declared `'maximum' => 50` bound nothing.
        $page    = BoundedIntParam::parse($request->get_param('page'), 1, null);
        $perPage = BoundedIntParam::parse($request->get_param('per_page'), 1, self::LIST_MAX_PER_PAGE);

        if ($page === null || $perPage === null) {
            // One message for both, and it states the bounds rather than
            // echoing what was sent — the caller knows what they sent.
            return ApiResponse::error(
                'bcc_invalid_request',
                'page must be a whole number >= 1; per_page must be a whole number between 1 and '
                    . self::LIST_MAX_PER_PAGE . '.',
                400
            );
        }

        $qParam = $request->get_param('q');
        $q      = is_string($qParam) ? trim($qParam) : '';

        $typeParam = $request->get_param('type');
        $type      = is_string($typeParam) && PeepSoPageRepository::isValidType($typeParam)
            ? $typeParam
            : '';

        // Optional verifications filter — multi-select with AND semantics.
        // The route schema accepts an array of {x, github, wallet}; we
        // re-validate here so direct callers + REST `verified[]=x&verified[]=…`
        // bodies + CSV `verified=x,github` shapes all converge on the same
        // canonical set.
        $verifiedParam = $request->get_param('verified');
        $verifiedAxes  = self::normaliseVerifiedAxes($verifiedParam);

        $viewerId = get_current_user_id();

        // Type-counts (independent of `q` / `type` filters) ride on every
        // /members response so the frontend's chip strip can render
        // `VALIDATORS · 5` without a second roundtrip. Counted for THIS
        // viewer through the list's own privacy filter, so a chip equals
        // the list's total for that type (MemberDirectoryTypeCounts). The
        // counts also survive the empty-result short-circuit below — a
        // filter-specific empty state still needs them to suggest
        // alternative chips with non-zero results.
        $typeCounts = \BCC\Trust\Core\Support\MemberDirectoryTypeCounts::live()->forViewer($viewerId);

        // Each filter axis pre-resolves to a list<int> of user_ids that
        // satisfy that axis. We collect every axis's list, then INTERSECT
        // across axes to produce a single `include` set passed to
        // WP_User_Query. Any axis returning an empty list short-circuits
        // the whole response to no rows (an unsatisfiable AND).
        //
        // Axes that aren't being filtered contribute nothing to the
        // intersection — null sentinel means "no constraint from this
        // axis." Pattern matches the existing $typeRestrictedIds shape
        // documented in this method since v1.5.
        $restrictedSets = [];

        if ($type !== '') {
            $typeIds = PeepSoPageRepository::getUserIdsOwningPagesOfType($type);
            if ($typeIds === []) {
                // Nobody owns a listable page of this type, whatever the other filters: its chip is 0.
                return self::membersEmptyResponse($page, $perPage, \BCC\Trust\Core\Support\MemberDirectoryTypeCounts::withListedTotal($typeCounts, $type, 0));
            }
            $restrictedSets[] = $typeIds;
        }

        foreach ($verifiedAxes as $axis) {
            $axisIds = match ($axis) {
                'x'      => (new XRepository())->getVerifiedUserIds(),
                'github' => (new GitHubRepository())->getVerifiedUserIds(),
                'wallet' => WalletRepository::getVerifiedUserIds(),
                default  => [],
            };
            if ($axisIds === []) {
                return self::membersEmptyResponse($page, $perPage, $typeCounts);
            }
            $restrictedSets[] = $axisIds;
        }

        // §21.4 mentors axis — the actively-listed set (opt-in AND live
        // eligibility) is computed once here and reused below for the
        // per-row is_mentor emission, so filter + badge can't drift.
        $mentorFilter    = (bool) $request->get_param('mentors');
        $activeMentorIds = null;
        if ($mentorFilter) {
            $activeMentorIds = Plugin::instance()->mentorListingService()->activeMentorIds();
            if ($activeMentorIds === []) {
                return self::membersEmptyResponse($page, $perPage, $typeCounts);
            }
            $restrictedSets[] = $activeMentorIds;
        }

        // Intersect all restricted sets. `array_intersect` over int lists
        // is O(n*m) but the lists are bounded at 5000 each per repository
        // contract; the directory's realistic sizes keep this trivial.
        $typeRestrictedIds = null;
        if ($restrictedSets !== []) {
            $first = array_shift($restrictedSets);
            $intersected = $first;
            foreach ($restrictedSets as $set) {
                $intersected = array_values(array_intersect($intersected, $set));
                if ($intersected === []) {
                    break;
                }
            }
            if ($intersected === []) {
                return self::membersEmptyResponse($page, $perPage, $typeCounts);
            }
            $typeRestrictedIds = $intersected;
        }

        // ⚠ `q` matches DISPLAY NAMES and @HANDLES (the bcc_handle meta)
        // ONLY (F-175, a product decision), for every caller, signed in or
        // not. It used to match user_login, which on this anonymous route
        // made it a login-name existence oracle: guess a login, and a hit
        // confirms an account to attack. user_nicename is not matched
        // either, because WordPress derives it from the login. Email never
        // was.
        $args = [
            'number'  => $perPage,
            'offset'  => ($page - 1) * $perPage,
            'orderby' => 'registered',
            'order'   => 'DESC',
            'fields'  => 'ID',
            'count_total' => true,
        ];
        if ($typeRestrictedIds !== null) {
            $args['include'] = $typeRestrictedIds;
        }
        if ($q !== '') {
            // WP_User_Query ANDs `search` with `meta_query`, so "display
            // name OR handle" cannot be one query. The two matches are
            // resolved as a bounded candidate set and passed as `include`.
            // PeepSoUserSearch below still applies privacy, order and the
            // exact total INSIDE its query, over that set.
            $candidates = \BCC\Trust\Core\Support\MemberSearchCandidates::ids(mb_substr($q, 0, 64));
            if ($typeRestrictedIds !== null) {
                $candidates = array_values(array_intersect($candidates, $typeRestrictedIds));
            }
            if ($candidates === []) {
                return self::membersEmptyResponse($page, $perPage, $typeCounts);
            }
            $args['include'] = $candidates;
        }

        // ⚠⚠ ROUTED THROUGH PeepSoUserSearch, NOT a bare WP_User_Query.
        //
        // The bare query bypassed PeepSo's privacy filter set entirely, so
        // this directory — and its `q` search — listed members at
        // `usr_profile_acc` 20, 30 and 40 to anyone. The single-profile
        // routes were gated in v1.91 while the list that links to them was
        // not, which made the gate a speed bump rather than a boundary.
        //
        // PeepSoUserSearch applies the SAME SQL PeepSo uses on its own
        // surfaces, IN THE QUERY. That is the load-bearing part: a
        // post-filter over the returned page would under-fill it (ask for
        // 20, get 14) and leave `total` counting rows the viewer may not
        // see. Filtering inside the query keeps both exact.
        //
        // It also honours three things this endpoint never implemented:
        // banned and unvalidated accounts are excluded (`usr_role`), blocks
        // are respected in both directions (PeepSo gates that on
        // `user_blocking_enable`, which PrivacySettings pins ON, F-295), and
        // `hide_from_search` finally works — the contract has
        // promised since v1.64 that it "excludes the user from directory +
        // member search", and nothing enforced it. ⚠ So member COUNTS can
        // legitimately drop with this change; that is the setting starting
        // to work, not data loss.
        //
        // ── Why the args keep working, verified rather than assumed ─────
        //
        // ORDER: `pre_user_query` overwrites `query_orderby` with a
        // name-based CASE, but a block below it honours `orderby` + `order`
        // and maps `'registered'` to `user_registered`. Both are passed
        // above, so `registered DESC` survives.
        //
        // SEARCH: the third constructor argument is deliberately EMPTY and
        // must stay so. PeepSo's own search clause is `if (!empty($search))`,
        // so an empty string skips it and the `include` candidate set above
        // (MemberSearchCandidates::ids) does the matching. ⛔ Do NOT pass `$q` here:
        // PeepSo searches a first/last-name concat plus `user_login` (the
        // F-175 oracle), and optionally `user_email` behind the
        // `members_email_searchable` option, which would widen this route to
        // email fragments the contract deliberately excludes.
        //
        // TOTAL: `pre_user_query` smuggles a `GROUP BY` into
        // `query_orderby`. That is not a typo of theirs to work around —
        // WP builds the statement as
        // `SELECT {fields} {from} {where} {orderby} {limit}` with
        // `SQL_CALC_FOUND_ROWS` in `{fields}` and reads the count back via
        // `SELECT FOUND_ROWS()`, so the GROUP BY is inside the counted
        // statement and the total is of GROUPED rows. Exact.
        //
        // ⚠ Side effect, accepted knowingly: the constructor calls
        // `remove_all_filters('pre_get_users')` for the rest of the
        // request. Neither bcc-trust nor bcc-core registers anything on
        // that hook, so nothing of ours breaks — but a future feature that
        // did would silently lose it on this route.
        if (class_exists('\\PeepSoUserSearch')) {
            $search  = new \PeepSoUserSearch($args, $viewerId > 0 ? $viewerId : null, '');
            /** @var list<int|numeric-string> $rawIds */
            $rawIds = $search->results;
            $total  = (int) $search->total;
        } else {
            // ⚠ Fail CLOSED. No PeepSo means no privacy filter, so there
            // is no safe way to list members — an empty directory is
            // recoverable, a leaked one is not. Same posture as
            // ProfileAccess and MentionPolicy.
            $rawIds = [];
            $total  = 0;
        }
        $userIds = array_map('intval', $rawIds);

        // Prefetch everything the member-card rows read — the eleven
        // summary signals PLUS the card-level reads (reputation rows,
        // WP users/usermeta, participation bonus counts, viewer
        // attestations). Each batch is one SQL keyed on `IN (userIds)`,
        // so the query budget is bounded regardless of `per_page`.
        $prefetched = MemberCardPrefetcher::primeFor($userIds, $viewerId);

        // §21.4 — actively-listed mentors on THIS page. Reuses the
        // filter's set when mentors=1 ran; otherwise one bounded opt-in
        // enumeration intersected with the page (typically empty).
        $mentorBadges = $activeMentorIds !== null
            ? array_fill_keys(array_values(array_intersect($activeMentorIds, $userIds)), true)
            : Plugin::instance()->mentorListingService()->listedAmong($userIds);

        $cardView = Plugin::instance()->cardViewService();
        $items    = [];
        foreach ($userIds as $userId) {
            $card = $cardView->getMemberCardForList($userId, $viewerId, $prefetched);
            if ($card !== null) {
                // Additive §21.4 badge — emitted ONLY for actively
                // listed mentors, at the endpoint (not the golden-
                // pinned card emitter), so mentorless fixtures stay
                // byte-identical.
                if (isset($mentorBadges[$userId])) {
                    $card['is_mentor'] = true;
                }
                $items[] = $card;
            }
        }

        // $total was set alongside the id query above — it comes from
        // PeepSoUserSearch's own `total`, which is WP's FOUND_ROWS() over
        // the privacy-filtered, GROUP BY'd statement. It therefore counts
        // exactly the rows this viewer could page through, so `total` and
        // `total_pages` agree with what the pages actually contain.
        //
        // ⚠ Do NOT reintroduce a second count here. Counting separately
        // from the id query is how a filtered list ends up advertising
        // more members than it will ever show.
        //
        // $perPage is guaranteed >= 1 by the bounds-check above.
        $totalPages = (int) ceil($total / $perPage);

        $payload = [
            'items'      => $items,
            'pagination' => [
                'page'        => $page,
                'per_page'    => $perPage,
                'total'       => $total,
                'total_pages' => max(1, $totalPages),
            ],
            // The listed type's chip is this list's live total when nothing else narrowed it.
            'type_counts' => \BCC\Trust\Core\Support\MemberDirectoryTypeCounts::withListedTotal($typeCounts, $type, ($q === '' && $verifiedAxes === [] && !$mentorFilter) ? $total : null),
        ];

        $response = ApiResponse::ok($payload);
        // Same posture as /directory + per-user list endpoints — short
        // shared cache that absorbs tab toggles without locking out
        // a fresh signup from showing up promptly.
        $response->header('Cache-Control', 'private, max-age=15');
        $response->header('Vary', 'Authorization, Cookie');
        // The header above only governs browsers — the anon LiteSpeed
        // edge tier would cache this response under LSCWP's cache-ttl_rest.
        // Pin the edge TTL to the same 15s and tag the entry so user
        // delete / suspend can purge it (see EdgeCache).
        //
        // ANONYMOUS REQUESTS ONLY. This payload is viewer-varying —
        // getMemberCardByUserId emits viewer_attestation,
        // viewer_has_reviewed and permissions derived from $viewerId —
        // but LiteSpeed's REST cache key varies on Cookie, NOT on
        // Authorization, and the frontend client sends
        // `credentials: "omit"`, so every authenticated request looks
        // cookie-less to the edge and lands in the SAME bucket as
        // anonymous traffic. Tagging an authenticated response therefore
        // published one viewer's personalised payload to everyone for the
        // TTL. `Vary: Authorization` does not save us: the REST tier is
        // governed by cache-ttl_rest, not the response header.
        // See docs/wallet-privacy-policy.md (cache boundary).
        //
        // ⚠ INERT TODAY. EdgeCache::init() keeps every /bcc/v1 response out
        // of the edge (policy 2026-08-06), so this response is never stored
        // there and the tag and TTL below do nothing. They stay so the
        // purges work again if that exclusion is lifted; see
        // EdgeCache::TAG_MEMBERS.
        if (get_current_user_id() === 0) {
            EdgeCache::tag(EdgeCache::TAG_MEMBERS);
        }

        return $response;
    }

    /**
     * Empty `/members` response shared between the type-restricted, rank-
     * restricted, and verified-restricted short-circuit paths. Keeps the
     * `type_counts` payload + cache headers identical regardless of which
     * filter axis produced the empty intersection so the frontend's chip
     * strip can still suggest non-zero alternatives.
     *
     * @param array<string, int> $typeCounts
     */
    private static function membersEmptyResponse(int $page, int $perPage, array $typeCounts): WP_REST_Response
    {
        $resp = ApiResponse::ok([
            'items'      => [],
            'pagination' => [
                'page'        => $page,
                'per_page'    => $perPage,
                'total'       => 0,
                'total_pages' => 1,
            ],
            'type_counts' => $typeCounts,
        ]);
        $resp->header('Cache-Control', 'private, max-age=15');
        $resp->header('Vary', 'Authorization, Cookie');
        // Same edge posture as the populated branch — the empty payload
        // is just as cacheable and must expire/purge on the same events,
        // and is likewise tagged for ANONYMOUS requests only (the
        // populated branch explains why).
        // ⚠ Inert today, like the populated branch's tag (see there).
        if (get_current_user_id() === 0) {
            EdgeCache::tag(EdgeCache::TAG_MEMBERS);
        }
        return $resp;
    }

    /**
     * Normalise the `verified` query param to a deduped, allowlist-
     * filtered list of axis slugs. Accepts:
     *   - WP REST array form: `verified[]=x&verified[]=github`
     *   - CSV: `verified=x,github`
     *   - single string: `verified=x`
     *
     * Unknown axes are silently dropped (consistent with the route
     * schema's `enum`); empty / non-stringy inputs collapse to `[]`.
     *
     * @param mixed $raw
     * @return list<string>
     */
    private static function normaliseVerifiedAxes($raw): array
    {
        if (is_string($raw)) {
            $parts = array_map('trim', explode(',', $raw));
        } elseif (is_array($raw)) {
            $parts = array_map(static fn ($v): string => is_string($v) ? trim($v) : '', $raw);
        } else {
            return [];
        }

        $allowed = ['x', 'github', 'wallet'];
        $seen    = [];
        $out     = [];
        foreach ($parts as $p) {
            if ($p === '' || isset($seen[$p]) || !in_array($p, $allowed, true)) {
                continue;
            }
            $seen[$p] = true;
            $out[]    = $p;
        }
        return $out;
    }

    /**
     * §3.3.12 / §4.4 — composer @-mention picker.
     *
     * Auth-gated: anonymous → 401. The mention picker is a composer-
     * only surface and the composer is auth-gated, so the endpoint
     * is too. (The picker MUST NOT be a directory-discovery surface
     * for unauthed scrapers.)
     *
     * Per-viewer throttle (60/60s) bounds enumeration via repeated
     * 1-char prefix queries.
     */
    public function mentionSearch(WP_REST_Request $request): WP_REST_Response
    {
        $viewerId = get_current_user_id();
        if ($viewerId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        $qParam = $request->get_param('q');
        $q      = is_string($qParam) ? trim($qParam) : '';
        if ($q === '') {
            return ApiResponse::error(
                'bcc_invalid_request',
                'Query parameter "q" is required.',
                400
            );
        }
        if (mb_strlen($q) > MentionSearchService::MAX_QUERY_LEN) {
            return ApiResponse::error(
                'bcc_invalid_request',
                sprintf(
                    'Query caps at %d characters.',
                    MentionSearchService::MAX_QUERY_LEN
                ),
                400
            );
        }

        // Throttle key is per-viewer, not per-(viewer + q) — a typing
        // burst across changing prefixes (`a`, `al`, `alic`, `alice`)
        // is the normal case. The cap counts *requests*, not unique
        // prefixes, which is what we want for enumeration defense.
        $throttleKey = "mention_search:{$viewerId}";
        if (!Throttle::allow(
            $throttleKey,
            self::MENTION_SEARCH_RATE_LIMIT,
            self::MENTION_SEARCH_RATE_WINDOW
        )) {
            return ApiResponse::error(
                'bcc_rate_limited',
                'Too many requests. Slow down.',
                429
            );
        }

        $limit = (int) $request->get_param('limit');
        if ($limit < 1) {
            $limit = MentionSearchService::DEFAULT_LIMIT;
        }
        if ($limit > MentionSearchService::MAX_LIMIT) {
            $limit = MentionSearchService::MAX_LIMIT;
        }

        $items = Plugin::instance()->mentionSearchService()->search($viewerId, $q, $limit);

        $response = ApiResponse::ok(['items' => $items]);
        // Short TTL: long enough to absorb a typing burst at the
        // steady-state prefix, short enough that a recent join /
        // ban / block visibility update lands within a session.
        $response->header('Cache-Control', 'private, max-age=10');
        $response->header('Vary', 'Authorization, Cookie');
        return $response;
    }

    public function reviews(WP_REST_Request $request): WP_REST_Response
    {
        return $this->handleListEndpoint($request, static function (
            int $userId,
            int $viewerId,
            int $page,
            int $perPage
        ): array {
            return Plugin::instance()->userReviewsService()->getReviews(
                $userId, $viewerId, $page, $perPage
            );
        });
    }

    public function disputes(WP_REST_Request $request): WP_REST_Response
    {
        return $this->handleListEndpoint($request, static function (
            int $userId,
            int $viewerId,
            int $page,
            int $perPage
        ): array {
            return Plugin::instance()->userDisputesService()->getDisputes(
                $userId, $viewerId, $page, $perPage
            );
        });
    }

    /**
     * Shared handler shape for both reviews + disputes — same handle
     * resolution, pagination read, cache headers. The kind-specific
     * service call is injected via $compose.
     *
     * @param callable(int, int, int, int): array<string, mixed> $compose
     */
    /**
     * The refusals for an out-of-range bound.
     *
     * ⚠ Three producers rather than one, because each states the bound it
     * actually enforced. A single generic message would be the quiet way
     * to let `weeks`' cap of 104 and the lists' cap of 50 drift into
     * sounding like the same rule.
     *
     * ⚠ `bcc_invalid_request` is the house validation code (used across
     * this file already). §4's `/members` entry previously named
     * `bcc_validation`, which has no producer anywhere; the contract
     * correction for that is a separate docs change.
     */
    private static function badLimit(int $max): WP_REST_Response
    {
        return ApiResponse::error(
            'bcc_invalid_request',
            'limit must be a whole number between 1 and ' . $max . '.',
            400
        );
    }

    private static function badBound(string $param, int $max): WP_REST_Response
    {
        return ApiResponse::error(
            'bcc_invalid_request',
            $param . ' must be a whole number between 1 and ' . $max . '.',
            400
        );
    }

    private static function badPagination(int $maxPerPage): WP_REST_Response
    {
        return ApiResponse::error(
            'bcc_invalid_request',
            'page must be a whole number >= 1; per_page must be a whole number between 1 and '
                . $maxPerPage . '.',
            400
        );
    }

    private function handleListEndpoint(WP_REST_Request $request, callable $compose): WP_REST_Response
    {
        // ⚠⚠ ONE SITE, TWO ROUTES. Both /users/:handle/reviews and
        // /users/:handle/disputes come through here, so this is the only
        // place either one's pagination is bounded — and before the
        // handle lookup, so a refused request performs no read.
        $page    = BoundedIntParam::parse($request->get_param('page'), 1, null);
        $perPage = BoundedIntParam::parse($request->get_param('per_page'), 1, self::LIST_MAX_PER_PAGE);
        if ($page === null || $perPage === null) {
            return self::badPagination(self::LIST_MAX_PER_PAGE);
        }

        $handle = (string) $request->get_param('handle');

        $userId = UserSlugResolver::resolve($handle);
        if ($userId === 0) {
            return ApiResponse::error('bcc_not_found', 'Handle not found.', 404);
        }

        // §F-02 profile-wide visibility. Runs on EVERY per-user route, not
        // just the ones that looked risky: a "friends"/"only me" profile
        // whose endorsements were gated but whose main payload was not is
        // not private, it is inconsistent. See ProfileAccess for why the
        // ladder is PeepSo's and why every uncertain path denies.
        if (!ProfileAccess::canViewProfile($userId)) {
            return ProfileAccess::forbidden();
        }

        $viewerId = get_current_user_id();
        try {
            $payload = $compose($userId, $viewerId, $page, $perPage);
        } catch (RepositoryReadFailure) {
            // F-528: the list could not tell which pages this viewer may
            // see. That is not "no reviews" or "no disputes", and showing
            // the list unfiltered is not an option. `no-store`, never the
            // cache header below.
            $response = ApiResponse::error('bcc_unavailable', 'This list is temporarily unavailable. Please try again.', 503);
            $response->header('Cache-Control', 'private, no-store');
            return $response;
        }

        $response = ApiResponse::ok($payload);
        // Same posture as /feed and /users/:handle/blog — per-viewer
        // (privacy can flip the result), short shared cache to absorb
        // tab toggles but not so stale a fresh post never lands.
        $response->header('Cache-Control', 'private, max-age=15');
        $response->header('Vary', 'Authorization, Cookie');

        return $response;
    }

    public function shiftLog(WP_REST_Request $request): WP_REST_Response
    {
        // ⚠ `weeks` has its OWN documented cap — 104, not the 50 the other
        // routes carry. Enforcing one shared number here would silently
        // halve a documented two-year window.
        $weeks = BoundedIntParam::parse($request->get_param('weeks'), 1, self::MAX_WEEKS);
        if ($weeks === null) {
            return self::badBound('weeks', self::MAX_WEEKS);
        }

        $handle = (string) $request->get_param('handle');

        $userId = UserSlugResolver::resolve($handle);
        if ($userId === 0) {
            return ApiResponse::error('bcc_not_found', 'Handle not found.', 404);
        }

        // §F-02 profile-wide visibility. Runs on EVERY per-user route, not
        // just the ones that looked risky: a "friends"/"only me" profile
        // whose endorsements were gated but whose main payload was not is
        // not private, it is inconsistent. See ProfileAccess for why the
        // ladder is PeepSo's and why every uncertain path denies.
        if (!ProfileAccess::canViewProfile($userId)) {
            return ProfileAccess::forbidden();
        }

        $payload = Plugin::instance()->shiftLogService()->getShiftLog($userId, $weeks);

        $response = ApiResponse::ok($payload);
        // ⚠ PRIVATE, not public — viewer-dependent since §F-02 added the
        // profile gate above. Same reasoning as endorsements(); the long
        // 300s shared window made this the worst of the three to leave
        // public, because a single cached 200 would have been replayed to
        // refused viewers for five minutes.
        //
        // ⚠ This CHANGES a value the contract pins in §4.4, so the
        // contract note must land with it.
        $response->header('Cache-Control', 'private, max-age=300');
        $response->header('Vary', 'Authorization, Cookie');

        return $response;
    }

}
