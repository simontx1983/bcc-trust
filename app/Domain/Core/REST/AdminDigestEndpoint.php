<?php
/**
 * AdminDigestEndpoint — admin-triggered manual run of the §I1 weekly
 * digest. Lets admins fire the cron handler from a browser session
 * without WP-CLI access (smoke-test convenience + post-incident
 * recovery when the scheduled run was missed).
 *
 * Route:
 *   - POST /admin/digest/run-now
 *
 * Auth:
 *   - Bearer token required (matches the rest of the admin surface)
 *   - Capability gate `manage_options` — V1 admins only
 *
 * Behaviour:
 *   - Synchronously invokes DigestService::sendWeeklyDigest()
 *   - Returns the count of emails dispatched by THIS call
 *   - Cap of one run per 5 minutes, claimed ATOMICALLY and BEFORE the
 *     send (F-618). It used to be read before and stamped after, so the
 *     whole length of a run stayed inside the window it was meant to
 *     close, and two callers could both pass the read.
 *
 * ⚠ `sent: 0` is not an error. It means this call dispatched nothing:
 * no opt-ins, nothing unread, every opted-in member already had this
 * week's digest, or a run was already in progress and this call correctly
 * declined to send a second copy. The `note` says which.
 *
 * NOT a cron replacement — the scheduled `bcc_trust_weekly_digest`
 * hook still fires weekly. This endpoint is for ad-hoc validation
 * and recovery only.
 *
 * @package BCC\Trust\Core\REST
 * @since V1.5 (§I1 admin digest trigger)
 */

declare(strict_types=1);

namespace BCC\Trust\Core\REST;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\OptionClaimRepository;
use BCC\Trust\Core\Support\ApiResponse;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class AdminDigestEndpoint
{
    private const ROUTE_NAMESPACE = 'bcc/v1';

    /**
     * Min seconds between manual runs across the whole instance. Shared
     * with the wp-admin Email Digest page's "Run now" button.
     */
    public const RUN_COOLDOWN_SECONDS = 300;

    /** wp_options key for last-run timestamp (shared, see above). */
    public const COOLDOWN_OPTION = 'bcc_admin_digest_last_run';

    public static function register(): void
    {
        $instance = new self();

        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/admin/digest/run-now',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$instance, 'runNow'],
                'permission_callback' => [\BCC\Trust\Core\Support\BearerAuth::class, 'requireAdmin'],
            ]
        );
    }

    public function runNow(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);

        $gate = self::adminGate();
        if ($gate !== null) {
            return $gate;
        }

        // F-618: claim the window BEFORE sending, in one atomic statement.
        // Previously this read the stamp, sent, and only then wrote it, so
        // every second of a long run was a second in which another caller
        // read a stale stamp and started a second run.
        if (!OptionClaimRepository::tryClaim(self::COOLDOWN_OPTION, self::RUN_COOLDOWN_SECONDS)) {
            return self::rateLimited();
        }

        $sent = Plugin::instance()->digestService()->sendWeeklyDigest(
            \BCC\Trust\Core\Services\DigestService::TRIGGER_MANUAL
        );

        $resp = ApiResponse::ok([
            'ok'    => true,
            'sent'  => $sent,
            'note'  => $sent === 0
                ? 'Dispatched nothing: no opt-ins, nothing unread, everyone had already '
                    . 'received this week\'s digest, or a run was already in progress.'
                : sprintf('Dispatched %d digest %s.', $sent, $sent === 1 ? 'email' : 'emails'),
        ]);
        $resp->header('Cache-Control', 'no-store');
        return $resp;
    }

    private static function adminGate(): ?WP_REST_Response
    {
        $viewerId = get_current_user_id();
        if ($viewerId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }
        if (!\BCC\Trust\Core\Support\BearerAuth::requireAdmin()) {
            return ApiResponse::error('bcc_forbidden', 'Admin access required.', 403);
        }
        return null;
    }

    /**
     * The 429 for a run refused by the cooldown. The weekly digest is meant
     * to fire weekly — running it 12 times an hour is almost always a stuck
     * refresh, not a real intent.
     *
     * The claim itself is made by OptionClaimRepository::tryClaim(); this
     * only phrases the refusal. The remaining seconds are read back for the
     * message and are advisory: the holder may be another request, and the
     * stamp can be unreadable, in which case the message simply omits the
     * number rather than inventing one.
     */
    private static function rateLimited(): WP_REST_Response
    {
        $lastRun = OptionClaimRepository::lastClaimAt(self::COOLDOWN_OPTION);
        $remaining = $lastRun === null
            ? 0
            : self::RUN_COOLDOWN_SECONDS - (time() - $lastRun);

        return ApiResponse::error(
            'bcc_rate_limited',
            $remaining > 0
                ? sprintf('Manual digest was just run. Wait %d seconds before retrying.', $remaining)
                : 'Manual digest was just run. Wait a moment before retrying.',
            429
        );
    }
}
