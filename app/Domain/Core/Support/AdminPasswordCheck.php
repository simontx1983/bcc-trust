<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

use BCC\Trust\Core\REST\AccountCredentialCheck;
use BCC\Trust\Core\Security\RateLimiter;
use BCC\Trust\Core\Services\AccountRecoveryService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * An administrator's current password, asked again before one admin action.
 *
 * The one rule, also for the validator step-up's password leg, in this order:
 *  1. an account known to have no password is refused, nothing is compared;
 *  2. a password must be sent, as text;
 *  3. the caller's rate limit;
 *  4. the password itself. Only the password counts, never a wallet.
 *
 * @package BCC\Trust\Core\Support
 */
final class AdminPasswordCheck
{
    public const NOT_SET       = 'password_not_set';
    public const MISSING       = 'password_missing';
    public const RATE_LIMITED  = 'rate_limited';
    public const WRONG         = 'password';
    /** Wrong, and it isn't known whether the account has a password at all. */
    public const WRONG_UNKNOWN = 'password_unknown';

    /** Attempts per admin, per action, per window (the validator step-up's numbers). */
    public const LIMIT  = 10;
    public const WINDOW = 900;

    /**
     * @param \WP_REST_Request<array<string, mixed>> $request   carries `current_password`
     * @param string                                 $limitName the action's own limit; counted per administrator
     * @return self::NOT_SET|self::MISSING|self::RATE_LIMITED|self::WRONG|self::WRONG_UNKNOWN|null null = the password is right
     */
    public static function check(\WP_REST_Request $request, int $adminId, string $limitName, int $limit, int $window): ?string
    {
        $hasPassword = AccountRecoveryService::hasPassword($adminId);
        if ($hasPassword === false) {
            return self::NOT_SET;
        }
        $password = $request->get_param('current_password');
        if (!is_string($password) || $password === '') {
            return self::MISSING;
        }
        if (!RateLimiter::allowByKey($limitName . ':' . $adminId, $limit, $window)) {
            return self::RATE_LIMITED;
        }

        // 'verify' / 'password': AccountCredentialCheck::PURPOSE_VERIFY and BY_PASSWORD.
        if (AccountCredentialCheck::confirm($request, $adminId, 'verify') === 'password') {
            return null;
        }

        return $hasPassword === null ? self::WRONG_UNKNOWN : self::WRONG;
    }

    /**
     * @param \WP_REST_Request<array<string, mixed>> $request   carries `current_password`
     * @param string                                 $limitName the action's own limit, e.g. `hall_archive_password`
     * @param string                                 $message   what a missing or wrong password answers
     * @return array{error: string, message: string, data: array<string, int|string>}|null null = the password is right
     */
    public static function refusal(\WP_REST_Request $request, int $adminId, string $limitName, string $message): ?array
    {
        $refused = self::check($request, $adminId, $limitName, self::LIMIT, self::WINDOW);

        return match ($refused) {
            null               => null,
            self::RATE_LIMITED => [
                'error'   => 'bcc_rate_limited',
                'message' => 'Too many attempts. Try again later.',
                'data'    => ['retry_after' => max(1, RateLimiter::retryAfterByKey($limitName . ':' . $adminId, self::LIMIT, self::WINDOW))],
            ],
            default            => [
                'error'   => 'bcc_step_up_failed',
                'message' => $message,
                'data'    => ['reason' => $refused === self::MISSING ? self::WRONG : $refused],
            ],
        };
    }
}
