<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

use WP_REST_Request;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Proves that a request comes from our own website's server.
 *
 * The website signs the time and the raw body with a key made for ONE
 * purpose: HMAC-SHA256(BCC_OAUTH_BRIDGE_SECRET, purpose). The shared secret
 * itself signs nothing here, so a signature made for one purpose is refused
 * for every other one, and at the sign-in bridge (OAuthController::
 * oauthBridgeGate(), which signs with the secret itself).
 *
 * There is no single-use number: use it only where the same request sent
 * twice changes nothing.
 */
final class SiteRequestSignature
{
    /** A page to stop messages: POST /bcc/v1/no-more-messages. */
    public const NO_MORE_MESSAGES = 'bcc:no-more-messages:request:v1';

    public const TIMESTAMP_HEADER = 'x-bcc-site-timestamp';
    public const SIGNATURE_HEADER = 'x-bcc-site-signature';

    /** The same window as the sign-in bridge. */
    public const MAX_SKEW_SECONDS = 300;

    public static function isConfigured(): bool
    {
        return self::secret() !== '';
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public static function isValid(string $purpose, WP_REST_Request $request): bool
    {
        $secret    = self::secret();
        $timestamp = (string) $request->get_header(self::TIMESTAMP_HEADER);
        $signature = (string) $request->get_header(self::SIGNATURE_HEADER);

        if ($secret === ''
            || !ctype_digit($timestamp)
            || abs(time() - (int) $timestamp) > self::MAX_SKEW_SECONDS
        ) {
            return false;
        }

        $expected = hash_hmac(
            'sha256',
            $timestamp . "\n" . $request->get_body(),
            hash_hmac('sha256', $purpose, $secret)
        );

        return hash_equals($expected, $signature);
    }

    private static function secret(): string
    {
        return defined('BCC_OAUTH_BRIDGE_SECRET') ? (string) constant('BCC_OAUTH_BRIDGE_SECRET') : '';
    }
}
