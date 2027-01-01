<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\Repositories\UnconfirmedSignupRepository;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Support\BearerAuth;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\WalletRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Sign-ups by email that nobody ever confirmed, BCC_TRUST_CLEANUP_UNCONFIRMED_SIGNUPS
 * days after they were made.
 *
 * ⚠ Deleting an account can't be undone, so every doubt keeps it: a read that
 * failed, any sign-in, anything the account made, owns or got, any role but
 * the one a sign-up gives. Each account is judged again right before it goes.
 *
 * This is the rule of PasswordAuthController::isAbandonedEmailSignup()
 * (an unfinished sign-up with a password, nobody who manages the site) plus
 * the traces. That one runs when somebody wants the same handle or address
 * after 7 days; this one doesn't wait for that.
 */
final class UnconfirmedSignups
{
    /** What a sign-up gives; an account with another role is somebody's work. */
    private const SIGNUP_ROLES = ['subscriber'];

    private const PAGE = 200;

    public function __construct(private readonly UnconfirmedSignupRepository $repository)
    {
    }

    /**
     * Who would go now, and how many stay. Reads only.
     *
     * @return array{ids: list<int>, kept: int, unchecked: int, without_mark: int, oldest: string|null}
     * @throws RepositoryReadFailure
     */
    public function look(?int $now = null): array
    {
        $ids       = [];
        $kept      = 0;
        $unchecked = 0;
        $oldest    = null;
        foreach ($this->candidates($now) as $userId) {
            $mayGo = $this->mayGo($userId, $now);
            if ($mayGo !== true) {
                $kept      += $mayGo === false ? 1 : 0;
                $unchecked += $mayGo === null ? 1 : 0;
                continue;
            }
            $ids[] = $userId;
            $user  = get_userdata($userId);
            $made  = $user instanceof \WP_User ? (string) $user->user_registered : '';
            if ($made !== '' && ($oldest === null || $made < $oldest)) {
                $oldest = $made;
            }
        }

        return ['ids' => $ids, 'kept' => $kept, 'unchecked' => $unchecked, 'without_mark' => $this->repository->countWithoutMark(self::before($now)), 'oldest' => $oldest];
    }

    /**
     * Delete at most $limit of them, until $until. One that could not be
     * checked stays and counts as failed, so it is seen; it doesn't count
     * towards $limit, so those at the front never stop the ones behind them.
     *
     * @return array{deleted: int, failed: int, more: bool}
     * @throws RepositoryReadFailure when the candidates can't be read
     */
    public function deleteSome(int $limit, float $until, ?int $now = null): array
    {
        $done = ['deleted' => 0, 'failed' => 0, 'more' => false];
        foreach ($this->candidates($now) as $userId) {
            if ($done['deleted'] >= $limit || microtime(true) >= $until) {
                $done['more'] = true;
                break;
            }
            $mayGo = $this->mayGo($userId, $now);
            if ($mayGo !== true) {
                $done['failed'] += $mayGo === null ? 1 : 0;
                continue;
            }
            if (!function_exists('wp_delete_user')) {
                require_once ABSPATH . 'wp-admin/includes/user.php';
            }
            if (wp_delete_user($userId)) {
                $done['deleted']++;
                AuditLogger::log('unconfirmed_signup_deleted', $userId, [], 'user', 0);
            } else {
                $done['failed']++;
            }
        }

        return $done;
    }

    /** Every question is asked now, none is taken from the list. Null: could not be checked, so it stays. */
    private function mayGo(int $userId, ?int $now): ?bool
    {
        clean_user_cache($userId);
        $user = get_userdata($userId);
        if ($user instanceof \WP_User && (array) get_user_meta($userId) === []) {
            return null; // a candidate has its sign-up mark, so this read failed
        }
        if (!($user instanceof \WP_User) || array_values((array) $user->roles) !== self::SIGNUP_ROLES) {
            return false;
        }
        // user_registered is WordPress core's UTC column.
        $made = strtotime((string) $user->user_registered . ' UTC');
        if ($made === false || $made >= (int) strtotime(self::before($now) . ' UTC')) {
            return false;
        }

        try {
            // isUnfinishedSignup() says "no" when the wallets can't be read; asked here, that is told apart.
            WalletRepository::getForUserOrThrow($userId);

            return AuthSupport::isUnfinishedSignup($userId)
                && AccountRecoveryService::hasPassword($userId) === true
                && !BearerAuth::userIsAdmin($userId)
                && !$this->repository->hasSignedIn($userId)
                && !$this->repository->hasTrace($userId);
        } catch (RepositoryReadFailure) {
            return null; // logged by the repository
        }
    }

    /**
     * @return \Generator<int, int>
     * @throws RepositoryReadFailure
     */
    private function candidates(?int $now): \Generator
    {
        $afterId = 0;
        do {
            $page = $this->repository->candidates(self::before($now), $afterId, self::PAGE);
            foreach ($page as $userId) {
                $afterId = $userId;
                yield $userId;
            }
        } while (count($page) === self::PAGE);
    }

    private static function before(?int $now): string
    {
        return gmdate('Y-m-d H:i:s', ($now ?? time()) - BCC_TRUST_CLEANUP_UNCONFIRMED_SIGNUPS * 86400);
    }
}
