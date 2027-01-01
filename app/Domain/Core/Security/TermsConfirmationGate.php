<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Security;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Services\TermsConfirmation;
use BCC\Trust\Core\Support\ApiResponse;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * While members are asked to confirm that they are 18 or older and agree to
 * the Terms ({@see TermsConfirmation::isAsking()}), a member who has not
 * answered yet reads everything and writes nothing.
 *
 * Open all the same:
 *   - what a suspended member may do (SuspendedWriteGate's ALLOW list: signing
 *     in and out, the password, privacy and notification settings, blocking,
 *     and the answer itself);
 *   - protecting the account: the email and recovery email address;
 *   - reporting;
 *   - taking away what is one's own: every DELETE (the account, a post, a
 *     comment, a picture, a review, a wallet), disconnecting X or GitHub,
 *     leaving a group or team, cancelling one's own request to join, and
 *     archiving an announcement of one's own page;
 *   - tidying up: marking notifications as read, and declining an invitation.
 * Each route still checks whose it is. Every other write, also one added
 * later, waits: it adds something.
 *
 * Held: 403 `bcc_forbidden`, `reason_code: terms_pending`. When the member's
 * record can't be read: 503 "try again", on held routes only.
 *
 * Runs right after SuspendedWriteGate, so a suspended member hears about the
 * suspension first. Administrators are asked like everybody else. Signed-out
 * requests pass (the route answers them).
 */
final class TermsConfirmationGate
{
    public const REASON = 'terms_pending';

    /** Open beside SuspendedWriteGate's ALLOW list and every DELETE. */
    private const ALSO_OPEN = [
        '/me/account/email',
        '/me/account/email/verify',
        '/me/account/recovery-email',
        '/me/account/recovery-email/verify',
        '/me/notifications/mark-read',
        '/me/reports',
        '/report-user',
        '/github/disconnect',
        '/x/disconnect',
    ];

    /**
     * Leaving a group, holder group or validator group, or a page's team;
     * cancelling a request to join; declining an invitation to a group or team;
     * archiving an announcement.
     */
    private const LEAVING = '#^(?:/me/(?:'
        . '(?:groups|holder-groups|validator-groups)/\d+/leave|validator-pages/\d+/team/leave'
        . '|groups/\d+/(?:request-join/cancel|invite/decline)|team-invites/\d+/decline'
        . ')|/validators/\d+/announcements/\d+/archive)$#';

    public static function register(): void
    {
        add_filter('rest_pre_dispatch', [self::class, 'filter'], 21, 3);
    }

    /**
     * @param mixed $result
     * @param mixed $server
     * @param mixed $request
     * @return mixed
     */
    public static function filter($result, $server, $request)
    {
        if ($result !== null || !$request instanceof \WP_REST_Request) {
            return $result; // something earlier already answered
        }

        return self::decide(
            (string) $request->get_method(),
            (string) $request->get_route(),
            (int) get_current_user_id()
        ) ?? $result;
    }

    /** The refusal for one request, or null to let the route run. */
    public static function decide(string $method, string $route, int $userId): ?\WP_REST_Response
    {
        if ($userId <= 0 || !self::holds($method, $route)) {
            return null;
        }

        $pending = TermsConfirmation::isPending($userId);
        if ($pending === true) {
            return ApiResponse::error(
                'bcc_forbidden',
                TermsConfirmation::NOT_CONFIRMED_MESSAGE,
                403,
                ['reason_code' => self::REASON]
            );
        }
        if ($pending === null) {
            Logger::warning('[bcc-trust] terms confirmation could not be read; a write was answered "try again"');

            return ApiResponse::error(
                'bcc_unavailable',
                'We could not confirm your account status. Please try again in a moment.',
                503
            );
        }

        return null;
    }

    /** Is this a write that waits for the answer? From the method and route alone. */
    public static function holds(string $method, string $route): bool
    {
        $class = SuspendedWriteGate::classify($method, $route);
        if ($class === SuspendedWriteGate::NONE || $class === SuspendedWriteGate::ALLOW) {
            return false;
        }

        $path = (string) SuspendedWriteGate::bccPath($route);

        return strtoupper($method) !== 'DELETE'
            && !in_array($path, self::ALSO_OPEN, true)
            && preg_match(self::LEAVING, $path) !== 1;
    }
}
