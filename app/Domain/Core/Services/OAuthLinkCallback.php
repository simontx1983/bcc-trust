<?php
/**
 * The GitHub / X callback, as a function of its inputs.
 *
 * The provider sends the browser here with no bearer. So the callback never
 * links anything: it consumes the state (which names the member), exchanges
 * the code while it is still fresh, parks the result under that member, and
 * redirects the returning browser to the fixed return page with a one-time
 * ticket in the URL FRAGMENT. `complete` finishes the link with the member's
 * bearer and that ticket.
 *
 * Returns the redirect target and headers instead of redirecting, so the
 * whole decision is testable; `send()` is the only place that exits.
 *
 * Every outcome carries `Cache-Control: no-store` and `Referrer-Policy:
 * no-referrer`. Failure redirects carry a FIXED reason code only: never
 * provider text, never an exception message.
 *
 * @package BCC\Trust\Core\Services
 */

namespace BCC\Trust\Core\Services;

use BCC\Trust\Core\Exceptions\AccountAlreadyLinkedException;
use BCC\Trust\Core\Exceptions\OAuthLinkException;
use BCC\Trust\Core\Security\IpResolver;
use BCC\Trust\Core\Security\RateLimiter;
use BCC\Trust\Core\Support\FrontendRedirect;

if (!defined('ABSPATH')) {
    exit;
}

final class OAuthLinkCallback
{
    /** The page the link flow lands on. Chosen here, never by the client. */
    public const RETURN_PATH = '/connect/return';

    /**
     * Callbacks per minute per client subnet. The state is 128 random bits, so
     * the old guess-throttling reason for 5/min is gone; the bucket stays so
     * one client cannot hammer the exchange, but a shared subnet is not locked out.
     */
    public const RATE_LIMIT = 30;
    public const RATE_WINDOW = 60;

    /**
     * @param callable(int, string, ?string): array{access_token:string, refresh_token:?string, expires_in:?int, profile:array<string, mixed>} $exchange
     *        (userId, code, pkceVerifier) → the exchanged result; throws OAuthLinkException(NO_ACCOUNT) for "no real account".
     * @return array{url:string, headers:array<string,string>}
     */
    public static function resolve(
        string $provider,
        ?string $code,
        ?string $state,
        callable $exchange,
        ?OAuthLinkState $links = null,
        ?bool $allowed = null
    ): array {
        $links ??= new OAuthLinkState();
        $allowed ??= self::allowed($provider);

        if (!$allowed) {
            return self::refuse($provider, null, 'rate_limited');
        }
        if ($code === null || $code === '' || $state === null || $state === '') {
            return self::refuse($provider, null, 'error', 'missing_parameter');
        }

        $consumed = $links->consumeState($provider, $state);
        if ($consumed === null) {
            return self::refuse($provider, null, OAuthLinkException::INVALID_STATE);
        }

        $userId = $consumed['user_id'];
        $origin = $consumed['origin'];
        try {
            $result = $exchange($userId, $code, $consumed['verifier']);
            $ticket = $links->park($provider, $userId, $result);
        } catch (\Throwable $e) {
            // Class and code only: provider exception text can echo request
            // details (codes, tokens, URLs, response bodies).
            \BCC\Core\Log\Logger::error('[bcc-trust] OAuth link callback error', [
                'provider'  => $provider,
                'exception' => get_class($e),
                'code'      => $e->getCode(),
                'reason'    => $e instanceof OAuthLinkException ? $e->reason : 'error',
                'user_id'   => $userId,
            ]);
            $reason = $e instanceof OAuthLinkException && $e->reason === OAuthLinkException::NO_ACCOUNT
                ? OAuthLinkException::NO_ACCOUNT
                : OAuthLinkException::ERROR;
            return self::failure($provider, $origin, $reason);
        }

        return [
            'url'     => self::returnPage($origin) . '?' . $provider . '_link=ready#bcc_link=' . $ticket,
            'headers' => self::headers(),
        ];
    }

    /**
     * @return array{url:string, headers:array<string,string>}
     */
    public static function failure(string $provider, ?string $origin, string $reason): array
    {
        return [
            'url'     => self::returnPage($origin) . '?' . http_build_query([$provider . '_link' => 'error', 'reason' => $reason]),
            'headers' => self::headers(),
        ];
    }

    /**
     * A refused callback: log the fixed reason (never the code, state or any
     * provider text) and redirect with it.
     *
     * @return array{url:string, headers:array<string,string>}
     */
    private static function refuse(string $provider, ?string $origin, string $reason, ?string $detail = null): array
    {
        $context = ['provider' => $provider, 'reason' => $reason];
        if ($detail !== null) {
            $context['detail'] = $detail;
        }
        \BCC\Core\Log\Logger::warning('[bcc-trust] OAuth link callback refused', $context);
        return self::failure($provider, $origin, $reason);
    }

    /** A refused `complete`: the fixed reason and the member only; never the ticket. */
    private static function logRefusal(string $provider, string $reason, int $userId): void
    {
        \BCC\Core\Log\Logger::warning('[bcc-trust] OAuth link complete refused', [
            'provider' => $provider,
            'reason'   => $reason,
            'user_id'  => $userId,
        ]);
    }

    /** @return array<string,string> */
    public static function headers(): array
    {
        return [
            'Cache-Control'   => 'no-store, max-age=0',
            'Referrer-Policy' => 'no-referrer',
        ];
    }

    /**
     * Send the redirect and stop. The only impure step.
     *
     * @param array{url:string, headers:array<string,string>} $outcome
     */
    public static function send(array $outcome): void
    {
        foreach ($outcome['headers'] as $name => $value) {
            header($name . ': ' . $value);
        }
        wp_safe_redirect($outcome['url']);
        exit;
    }

    private static function returnPage(?string $origin): string
    {
        if ($origin !== null) {
            return rtrim($origin, '/') . self::RETURN_PATH;
        }
        return FrontendRedirect::defaultReturn(self::RETURN_PATH);
    }

    /**
     * `POST /{provider}/complete`: finish the link for the BEARER's member with
     * the one-time ticket. Both are required and nothing else names a member.
     *
     * @param callable(int, array{access_token:string, refresh_token:?string, expires_in:?int, profile:array<string, mixed>}): array<string, mixed> $bind
     */
    public static function complete(
        string $provider,
        int $userId,
        mixed $ticket,
        callable $bind,
        ?OAuthLinkState $links = null,
        ?bool $allowed = null
    ): \WP_REST_Response|\WP_Error {
        $links ??= new OAuthLinkState();

        // The route's permission callback already turns a signed-out caller
        // away (core answers rest_forbidden). This guard keeps the function
        // fail-closed for any other caller and answers the same way.
        if ($userId <= 0) {
            self::logRefusal($provider, 'unauthorized', $userId);
            return new \WP_Error('rest_forbidden', 'Sign in to finish connecting.', ['status' => 401]);
        }
        $allowed ??= RateLimiter::allowByKey($provider . '_link_complete:' . $userId, 10, 60);
        if (!$allowed) {
            self::logRefusal($provider, 'rate_limited', $userId);
            return new \WP_Error('bcc_rate_limited', 'Too many attempts. Please wait a minute.', ['status' => 429]);
        }

        try {
            $parked = $links->claim($provider, $userId, is_string($ticket) ? $ticket : '');
            $result = $bind($userId, $parked);
        } catch (OAuthLinkException $e) {
            self::logRefusal($provider, $e->reason, $userId);
            return self::completeError($e->reason);
        } catch (AccountAlreadyLinkedException $e) {
            self::logRefusal($provider, 'conflict', $userId);
            return new \WP_Error('bcc_conflict', 'That account is already linked to another member.', ['status' => 409]);
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::error('[bcc-trust] OAuth link complete error', [
                'provider'  => $provider,
                'exception' => get_class($e),
                'code'      => $e->getCode(),
                'user_id'   => $userId,
            ]);
            return new \WP_Error('bcc_internal', 'An unexpected error occurred. Please try again.', ['status' => 500]);
        }

        return new \WP_REST_Response([
            'success' => true,
            'data'    => ['connected' => true, 'username' => (string) ($result['username'] ?? '')],
        ], 200);
    }

    private static function completeError(string $reason): \WP_Error
    {
        return match ($reason) {
            OAuthLinkException::INVALID_TICKET => new \WP_Error('bcc_invalid_ticket', 'That connection attempt is not valid.', ['status' => 400]),
            OAuthLinkException::NO_PENDING     => new \WP_Error('bcc_no_pending_link', 'That connection attempt has expired or was already used.', ['status' => 400]),
            OAuthLinkException::UNAVAILABLE     => new \WP_Error('bcc_unavailable', 'Connecting is unavailable right now. Please try again later.', ['status' => 503]),
            default                            => new \WP_Error('bcc_internal', 'An unexpected error occurred. Please try again.', ['status' => 500]),
        };
    }

    /** Per-subnet bucket, keyed on the resolved client address (IPv4 /24, IPv6 /48). */
    private static function allowed(string $provider): bool
    {
        $subnet = RateLimiter::normalizeIpToSubnet(IpResolver::getClientIp());
        return RateLimiter::allowByKey(
            $provider . '_callback_ip_' . $subnet,
            self::RATE_LIMIT,
            self::RATE_WINDOW
        );
    }
}
