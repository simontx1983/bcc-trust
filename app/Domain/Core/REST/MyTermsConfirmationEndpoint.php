<?php

declare(strict_types=1);

namespace BCC\Trust\Core\REST;

use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\Services\TermsConfirmation;
use BCC\Trust\Core\Support\ApiResponse;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * POST /bcc/v1/me/terms-confirmation → { ok: true }
 *   { age_and_terms_confirmed: true, terms_version: "2027-01-01", privacy_version: "2027-01-01" }
 *
 * A signed-in member's answer to the question their sign-in carries as
 * `terms_pending`. The versions are the ones the page showed; one the server
 * does not know is refused. The time is the server's. Answering again changes
 * nothing. A suspended member may answer, and stays suspended.
 */
final class MyTermsConfirmationEndpoint
{
    public static function register(): void
    {
        register_rest_route(
            'bcc/v1',
            '/me/terms-confirmation',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [new self(), 'confirm'],
                // The handler answers 401 itself, in BCC's own envelope. No
                // `args`: WordPress would turn "true" and 1 into a tick.
                'permission_callback' => '__return_true',
            ]
        );
    }

    public function confirm(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }
        if (!TermsConfirmation::isSaving()) {
            return ApiResponse::error('bcc_not_found', 'Not found.', 404);
        }
        if (!\BCC\Core\Security\Throttle::allow('me_write', AuthSupport::ME_WRITE_RATE_LIMIT, 60, 'me_write:' . $userId)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests. Please slow down.', 429);
        }
        if (!TermsConfirmation::confirmedIn($request)) {
            return TermsConfirmation::notConfirmed();
        }
        // An answer to an older text would leave the question open.
        $shown = TermsConfirmation::shownIn($request, TermsConfirmation::TERMS_NEW_YES_SINCE);
        if ($shown === null) {
            return TermsConfirmation::changed();
        }
        if (!TermsConfirmation::confirm($userId, $shown)) {
            return ApiResponse::error('bcc_unavailable', 'Your answer could not be saved. Please try again in a moment.', 503);
        }

        $response = ApiResponse::ok(['ok' => true]);
        $response->header('Cache-Control', 'no-store');

        return $response;
    }
}
