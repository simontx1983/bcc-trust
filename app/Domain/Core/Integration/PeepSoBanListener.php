<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Integration;

use BCC\Trust\Core\Repositories\MemberBanRepository;
use BCC\Trust\Core\Support\JwtToken;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Makes a ban, or its end, count at once.
 *
 * {@see \BCC\Trust\Core\Application\TrustReadService::isSuspended()} finds a
 * ban by itself, but its answer is remembered for a minute. PeepSo reports
 * every change of a member's role, so what is remembered is dropped then.
 *
 * An end date left over from an earlier ban goes too, so that it cannot end
 * the next one ({@see MemberBanRepository::removeLeftoverEnd()}).
 *
 * On a ban the member's BCC sign-ins end too, as on a suspension. They may
 * sign in again, read-only.
 *
 * ⚠ WordPress sessions are left alone. PeepSo ends them itself where it bans
 * through its dialog, and an administrator who was banned by mistake must be
 * able to lift it in the wp-admin session they have open.
 */
final class PeepSoBanListener
{
    /** The member whose ban ran out and is being announced; see {@see announceRunOut()}. */
    private static int $ranOut = 0;

    public static function register(): void
    {
        add_action('peepso_action_user_role_change', [self::class, 'onRoleChange'], 10, 2);
    }

    /**
     * Tell everybody who listens to PeepSo that a ban ran out, as PeepSo does
     * after a change of role. Staff may set a new ban at the same moment, so
     * only an end that is reached goes then.
     */
    public static function announceRunOut(int $userId): void
    {
        self::$ranOut = $userId;
        try {
            do_action('peepso_action_user_role_change', $userId, 'member');
        } finally {
            self::$ranOut = 0;
        }
    }

    /**
     * @param mixed $userId
     * @param mixed $role
     */
    public static function onRoleChange($userId, $role): void
    {
        $userId = is_numeric($userId) ? (int) $userId : 0;
        if ($userId <= 0) {
            return;
        }

        $bans = new MemberBanRepository();
        if ($userId === self::$ranOut) {
            $bans->removeReachedEnd($userId);
        } else {
            $bans->removeLeftoverEnd($userId, $role === 'ban');
        }
        $bans->forget($userId);
        if ($role === 'ban') {
            JwtToken::revokeAllForUser($userId); // logs its own failure
        }
        do_action('bcc_user_suspension_changed', $userId);
    }
}
