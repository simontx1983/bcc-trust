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
 * Same checks, in the same order, as the validator step-up's password leg:
 * an account known to have a password and a non-empty `current_password`,
 * then the per-admin rate limit, then the password itself.
 *
 * @package BCC\Trust\Core\Support
 */
final class AdminPasswordCheck
{
    /** Attempts per admin, per action, per window (the validator step-up's numbers). */
    public const LIMIT  = 10;
    public const WINDOW = 900;

    /**
     * @param \WP_REST_Request<array<string, mixed>> $request   carries `current_password`
     * @param string                                 $limitName the action's own limit, e.g. `hall_archive_password`
     * @param string                                 $message   what a missing or wrong password answers
     * @return array{error: string, message: string, data: array<string, int|string>}|null null = the password is right
     */
    public static function refusal(\WP_REST_Request $request, int $adminId, string $limitName, string $message): ?array
    {
        $refused = [
            'error'   => 'bcc_step_up_failed',
            'message' => $message,
            'data'    => ['reason' => 'password'],
        ];

        $password = $request->get_param('current_password');
        if (AccountRecoveryService::hasPassword($adminId) !== true || !is_string($password) || $password === '') {
            return $refused;
        }

        $key = $limitName . ':' . $adminId;
        if (!RateLimiter::allowByKey($key, self::LIMIT, self::WINDOW)) {
            return [
                'error'   => 'bcc_rate_limited',
                'message' => 'Too many attempts. Try again later.',
                'data'    => ['retry_after' => max(1, RateLimiter::retryAfterByKey($key, self::LIMIT, self::WINDOW))],
            ];
        }

        // 'verify' / 'password': AccountCredentialCheck::PURPOSE_VERIFY and
        // BY_PASSWORD, spelled as ValidatorStepUpService spells them.
        return AccountCredentialCheck::confirm($request, $adminId, 'verify') === 'password' ? null : $refused;
    }
}
