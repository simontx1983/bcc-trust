<?php
/**
 * A deleted account's handles stay taken, for everyone and for good.
 *
 * remember() runs at the start of an account's deletion, while its handles
 * can still be read; isTaken() is asked by HandleService::isAvailable(), the
 * one place that decides whether a handle is free. The list stores a
 * fingerprint instead of the handle. Somebody who can read the table can
 * test whether a given handle belonged to a deleted account; nothing else
 * is stored.
 *
 * @package BCC\Trust\Core\Services
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Repositories\GoneHandleRepository;
use BCC\Trust\Core\REST\Auth\AuthSupport;

if (!defined('ABSPATH')) {
    exit;
}

final class GoneHandles
{
    /** Part of every fingerprint. Never change it: the list would stop matching. */
    private const FINGERPRINT_PREFIX = 'bcc-gone-handle:v1:';

    /**
     * Did $handle belong to an account that is gone? A list that can't be
     * read answers yes: a handle is never given out on a guess.
     */
    public static function isTaken(string $handle): bool
    {
        if (self::isFallback($handle)) {
            return false;
        }

        try {
            return (new GoneHandleRepository())->has(self::fingerprint($handle));
        } catch (\Throwable $e) {
            Logger::error('[bcc-trust] the list of gone handles could not be read; handles answer "taken"', [
                'error' => $e->getMessage(),
            ]);

            return true;
        }
    }

    /**
     * Put a member's handles on the list: the current one, every retired one
     * and the first one, which is in their login (AuthSupport::deriveLogin()).
     * An account that never finished signing up leaves none.
     *
     * @return bool false when the list may be incomplete. Logged with the
     *              user id only, never a handle.
     */
    public static function remember(int $userId): bool
    {
        if ($userId <= 0 || AuthSupport::isUnfinishedSignup($userId)) {
            return true;
        }

        [$fingerprints, $read] = self::fingerprintsOf($userId);

        try {
            $complete = (new GoneHandleRepository())->add($fingerprints) && $read;
        } catch (\Throwable) {
            $complete = false;
        }
        if (!$complete) {
            Logger::error('[bcc-trust] a deleted account\'s handles could not all be put on the list of gone handles', [
                'user_id' => $userId,
            ]);
        }

        return $complete;
    }

    /**
     * Take a member's handles off the list again: their account was not
     * deleted after all.
     *
     * @return bool false when some may still be on it
     */
    public static function forget(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        [$fingerprints, $read] = self::fingerprintsOf($userId);

        return (new GoneHandleRepository())->remove($fingerprints) && $read;
    }

    /**
     * @return array{0: list<string>, 1: bool} the fingerprints, and false
     *         when only the first handle could be read
     */
    private static function fingerprintsOf(int $userId): array
    {
        $user    = get_userdata($userId);
        $handles = $user instanceof \WP_User ? [self::fromLogin((string) $user->user_login)] : [];
        try {
            $stored  = (new GoneHandleRepository())->handlesOf($userId, HandleService::META_HANDLE, HandleService::META_HANDLE_RETIRED);
            $handles = array_merge($handles, $stored);
            $read    = true;
        } catch (\Throwable) {
            $read = false; // the first handle is still worth keeping
        }

        $fingerprints = [];
        foreach ($handles as $handle) {
            if (trim($handle) !== '' && !self::isFallback($handle)) {
                $fingerprints[] = self::fingerprint($handle);
            }
        }

        return [array_values(array_unique($fingerprints)), $read];
    }

    /** What the list stores instead of the handle. */
    public static function fingerprint(string $handle): string
    {
        return hash('sha256', self::FINGERPRINT_PREFIX . self::normalize($handle));
    }

    /** The handle an account signed up with, or '' when its login isn't one of ours. */
    private static function fromLogin(string $login): string
    {
        $prefix = AuthSupport::deriveLogin('');

        return str_starts_with($login, $prefix) ? substr($login, strlen($prefix)) : '';
    }

    /** `member-<id>` is the system's name for one member id and never goes to another. */
    private static function isFallback(string $handle): bool
    {
        return preg_match('/^member-\d+$/', self::normalize($handle)) === 1;
    }

    private static function normalize(string $handle): string
    {
        return strtolower(trim($handle));
    }
}
