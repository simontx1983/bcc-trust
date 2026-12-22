<?php
/**
 * Helpful-Mark Endpoint — the deliberate §9.2 "Mark helpful" endorsement
 * on member content (posts AND comments).
 *
 * Routes registered:
 *   - POST   /feed/{id}/helpful      — mark a post act helpful (idempotent)
 *   - DELETE /feed/{id}/helpful      — un-mark (idempotent)
 *   - POST   /comments/{id}/helpful  — mark a comment act helpful
 *   - DELETE /comments/{id}/helpful  — un-mark
 *
 * A Helpful mark is NOT a reaction-kind write. Unlike /reactions
 * (cosmetic, PeepSo-backed) and /stoke (cosmetic feed heat), it is the
 * sanctioned, credibility-gated Rank "helping" evidence route (§9.2):
 * a credible marker's mark credits the CONTENT AUTHOR's Rank helping
 * category (subscriber wiring in Plugin.php resolves author + gates
 * credibility off the emitted `bcc_helpful_mark_added` event). The mark
 * store is deliberately its own table (`bcc_trust_helpful_marks`) so the
 * §8.5 line stays sharp: cosmetic reactions carry no Rank weight; this
 * deliberate mark does.
 *
 * Both a post and a comment are `peepso_activities` rows with their own
 * act_id, and `bcc_trust_helpful_marks` keys on (act_id, user_id)
 * generically. The ONLY difference is the group gate: a post gates on
 * its own act (GroupInteractionGate::check); a comment's own wp_post
 * carries no `peepso_group_id`, so a comment gates on its PARENT post
 * (checkPost) — same split StokeEndpoint / CommentStokeEndpoint use.
 *
 * Both routes are auth-required + throttled. Response (all four): the
 * mark pair `{ helpful_count, viewer_has_marked }`. Cache: `no-store`.
 *
 * @package BCC\Trust\Core\REST
 * @since Rank redesign (helping emitters)
 */

namespace BCC\Trust\Core\REST;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Support\FeedItemGate;
use BCC\Trust\Core\Support\GroupInteractionGate;
use BCC\Trust\Core\Support\NoReactionsGate;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class HelpfulMarkEndpoint
{
    private const ROUTE_NAMESPACE = 'bcc/v1';

    /** Per-user-per-minute throttle. Mirrors the Stoke pair — deliberate, one-per-target-per-person. */
    private const MARK_RATE_LIMIT  = 60;
    private const MARK_RATE_WINDOW = 60;

    public static function register(): void
    {
        $instance = new self();

        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/feed/(?P<id>\d+)/helpful',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$instance, 'addPostMark'],
                'permission_callback' => '__return_true',
            ]
        );
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/feed/(?P<id>\d+)/helpful',
            [
                'methods'             => WP_REST_Server::DELETABLE,
                'callback'            => [$instance, 'removePostMark'],
                'permission_callback' => '__return_true',
            ]
        );

        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/comments/(?P<id>\d+)/helpful',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$instance, 'addCommentMark'],
                'permission_callback' => '__return_true',
            ]
        );
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/comments/(?P<id>\d+)/helpful',
            [
                'methods'             => WP_REST_Server::DELETABLE,
                'callback'            => [$instance, 'removeCommentMark'],
                'permission_callback' => '__return_true',
            ]
        );
    }

    public function addPostMark(WP_REST_Request $request): WP_REST_Response
    {
        return $this->handle($request, true, false);
    }

    public function removePostMark(WP_REST_Request $request): WP_REST_Response
    {
        return $this->handle($request, false, false);
    }

    public function addCommentMark(WP_REST_Request $request): WP_REST_Response
    {
        return $this->handle($request, true, true);
    }

    public function removeCommentMark(WP_REST_Request $request): WP_REST_Response
    {
        return $this->handle($request, false, true);
    }

    /**
     * Shared body — same auth, throttle, gate, write, event, and
     * response for all four routes; only the group-gate resolution
     * (post act vs comment parent) and the write verb differ.
     */
    private function handle(WP_REST_Request $request, bool $isAdd, bool $isComment): WP_REST_Response
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        if (!\BCC\Core\Security\Throttle::allow('helpful_mark', self::MARK_RATE_LIMIT, self::MARK_RATE_WINDOW)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many marks. Please wait.', 429);
        }

        // §M suspension-gate parity — participation writes opt out of
        // the suspension admin-bypass: a suspended member, admin
        // included, cannot mint a new Helpful mark (this is the §9.2
        // Rank-evidence route). Throttle stays FIRST (throttle-before-
        // credentials rule). The UN-mark path deliberately stays open:
        // a suspended member retracting their OWN prior endorsement
        // only removes a signal they gave — never mints evidence (the
        // removal event reverses it).
        if ($isAdd && !\BCC\Core\Permissions\Permissions::is_not_suspended($userId, false)) {
            return ApiResponse::error('bcc_forbidden', 'Your account is suspended.', 403);
        }

        $actId = (int) $request->get_param('id');
        if ($actId <= 0) {
            return ApiResponse::error('bcc_invalid_request', 'Invalid id.', 400);
        }

        // F-345: a POST target must be a FEED ITEM (FeedItemGate). A review
        // reply (module 206) takes no helpful marks; same 404 as an unknown
        // id. A comment target is a comment's own act, judged by
        // gateComment() below, so it is not asked here.
        if (!$isComment) {
            $notFeedItem = FeedItemGate::check($actId);
            if ($notFeedItem !== null) {
                return $notFeedItem;
            }
        }

        // A mark of one's own can be taken back while the post's author is
        // suspended.
        $repo      = Plugin::instance()->helpfulMarkRepository();
        $ownMark   = !$isAdd && $repo->viewerHasMarked($actId, $userId);
        $gateError = $isComment
            ? $this->gateComment($userId, $actId, $ownMark)
            : GroupInteractionGate::check($userId, $actId, $ownMark);
        if ($gateError !== null) {
            return $gateError;
        }

        // An announcement takes no engagement at all (contract §4.32.15),
        // and THIS endpoint is the reputation-bearing one: a helpful mark
        // mints rank evidence crediting the CONTENT AUTHOR, so leaving it
        // open would let an announcement move its own operator standing.
        //
        // Keyed on the POST act in both branches. For $isComment the id is
        // a comment id, and announcement comments are a separate system
        // (A5) that projects no activity — so the lookup finds no module
        // and the gate correctly declines to interfere. Passing it anyway
        // keeps one call site instead of two and cannot false-positive:
        // NoReactionsGate only refuses a module it can resolve.
        $noReactions = NoReactionsGate::check($actId);
        if ($noReactions !== null) {
            return $noReactions;
        }

        if ($isAdd) {
            $markId = $repo->addMark($actId, $userId);
            if ($markId <= 0) {
                return ApiResponse::error('bcc_internal_error', 'Failed to mark helpful.', 500);
            }
            // §A3-style event layered on the write. The Rank subscriber
            // (Plugin.php) resolves the content author, gates the marker's
            // §9.2 credibility, and mints helping evidence keyed on $markId.
            // Cosmetic / self / non-credible marks are recorded here but
            // mint NO Rank evidence — the gate lives in the subscriber.
            do_action('bcc_helpful_mark_added', $userId, $actId, $markId);
        } else {
            $markId = $repo->removeMark($actId, $userId);
            // Reverse only when a mark actually existed. A no-op un-mark
            // (markId 0) fires nothing — reversing a nonexistent source
            // would be harmless but pointless.
            if ($markId > 0) {
                do_action('bcc_helpful_mark_removed', $userId, $actId, $markId);
            }
        }

        $state = [
            'helpful_count'     => $repo->countForActivity($actId),
            'viewer_has_marked' => $repo->viewerHasMarked($actId, $userId),
        ];

        $response = ApiResponse::ok($state);
        $response->header('Cache-Control', 'no-store');
        return $response;
    }

    /**
     * Comment gate — the shared comment-route gate: the comment must be live
     * (F-265) and the parent's group membership must allow it. Same gate as
     * CommentStokeEndpoint ({@see GroupInteractionGate::checkComment()}).
     */
    private function gateComment(int $userId, int $commentActId, bool $takingBackOwn): ?WP_REST_Response
    {
        return GroupInteractionGate::checkComment($userId, $commentActId, $takingBackOwn);
    }
}
