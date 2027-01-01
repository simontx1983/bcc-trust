<?php
/**
 * The deletion of an account, from the first check to the last row.
 *
 * 1. Checks and a to-do row, before anything is touched.
 * 2. Their handles go on the list of gone handles.
 * 3. The steps that need the account (MemberErasureSteps::WHILE_IT_EXISTS).
 * 4. WordPress removes the account.
 * 5. The other steps, for a few seconds. MemberErasureJob does the rest.
 *
 * If 1 or 2 fails, the deletion stops and the account stays as it was. The
 * exception is an account that never came into use (discardSignup()): that
 * one goes in any case, because it would block the next try to sign up.
 *
 * Our own code deletes through deleteAccount() or discardSignup(). wp-admin,
 * WP-CLI and other plugins call WordPress directly: the same work hangs on
 * WordPress's `delete_user` and `deleted_user`, so they end up on the same
 * list.
 *
 * Nothing here writes a name, handle or email into the row or a log line.
 *
 * @package BCC\Trust\Core\Services
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\DB\AdvisoryLock;
use BCC\Core\Log\Logger;
use BCC\Trust\Core\Repositories\MemberErasureRepository;
use BCC\Trust\Core\Support\BearerAuth;
use BCC\Trust\Onchain\Services\ClaimService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-import-type ErasureRow from MemberErasureRepository
 */
final class MemberErasure
{
    /** How long all deletions of one request together may work on the list at once. */
    private const AT_ONCE_SECONDS = 3.0;

    /** The job leaves a row alone this long, unless the request says otherwise. */
    private const REQUEST_GRACE = 300;

    /** Next run when there is more to do. */
    private const NEXT_MINUTE = 60;

    /** Wait after the first, second and third failed try in a row; then daily, without giving up. */
    private const RETRY_AFTER = [300, 3600, 21600];
    private const RETRY_DAILY = 86400;

    /** How often the job looks whether staff have deleted a half deleted account. */
    private const LOOK_DAILY = 86400;

    private const LOCK_PREFIX = 'bcc_member_erasure_';

    /**
     * Deletions this request is in the middle of.
     *
     * @var array<int, array{started_by: string, open: array<string, string>, locked: bool, called: bool, gone: bool|null}>
     */
    private static array $running = [];

    private static float $spent = 0.0;

    /**
     * Delete an account. The one way in for our own code.
     *
     * @return bool false: "try again". The account is still there, or that
     *              could not be checked: then the job looks again.
     */
    public static function deleteAccount(int $userId): bool
    {
        return self::delete($userId, false);
    }

    /**
     * Remove an account that never came into use. Never refused.
     *
     * @return bool false when WordPress did not remove it
     */
    public static function discardSignup(int $userId): bool
    {
        return self::delete($userId, true);
    }

    /**
     * WordPress `delete_user`: the first thing it does, before it touches
     * anything.
     */
    public static function onDeleteUser(int $userId): void
    {
        if (!self::begin($userId, false)) {
            self::refuse();

            return;
        }

        MemberErasureSteps::removePostViews($userId);

        $run = self::$running[$userId];
        foreach (MemberErasureSteps::WHILE_IT_EXISTS as $step) {
            // No time limit here: the account can't go before these had their turn.
            $answer = MemberErasureSteps::run($step, $userId, $run['started_by'], INF);
            if ($answer === MemberErasureSteps::DONE) {
                unset($run['open'][$step]);
            } else {
                $run['open'][$step] = $answer;
            }
        }
        self::$running[$userId] = $run;
    }

    /** WordPress `deleted_user`: the account is gone, or should be. */
    public static function onDeletedUser(int $userId): void
    {
        $run = self::$running[$userId] ?? null;
        if ($run === null) {
            return;
        }

        try {
            // WordPress says "deleted" without looking. Only an account that
            // is really gone gets its data removed.
            $gone = !(new MemberErasureRepository())->accountExists($userId);
        } catch (\Throwable) {
            $gone = null; // unknown: the job looks again
        }
        self::$running[$userId]['gone'] = $gone;

        if ($gone === true) {
            $started = microtime(true);
            self::work($userId, $run['open'], 0, $run['started_by'], $started + max(0.0, self::AT_ONCE_SECONDS - self::$spent));
            self::$spent += microtime(true) - $started;
        } else {
            Logger::error('[bcc-trust] an account was not removed, or that could not be checked; the erasure waits', [
                'user_id' => $userId,
                'known'   => $gone === false,
            ]);
        }

        if (!$run['called']) {
            self::end($userId);
        }
    }

    /**
     * Go on with a row, for the job. Takes the member's lock first; if a
     * request holds it, the row is left alone.
     *
     * @return bool false when it was left alone
     */
    public static function resume(int $userId, float $deadline): bool
    {
        if (!AdvisoryLock::acquire(self::lockName($userId), 0)) {
            return false;
        }

        try {
            $repository = new MemberErasureRepository();
            // Read again under the lock: a request may have finished it, or
            // taken it over, since the job made its list.
            $row = $repository->find($userId);
            if ($row === null || $row['next_run_at'] === null || $row['next_run_at'] > self::utc(0)) {
                return false;
            }

            // Counted as failed until it isn't, so that a run that dies
            // halfway neither comes first again nor goes unseen.
            if (!$repository->save($userId, $row['open_steps'], $row['tries'] + 1, self::utc(self::waitAfter($row['tries'] + 1)))) {
                Logger::error('[bcc-trust] an erasure could not be started; the row was not written', ['user_id' => $userId]);

                return false;
            }

            if ($repository->accountExists($userId)) {
                self::undo($row);

                return true;
            }

            self::work($userId, $row['open_steps'], $row['tries'], $row['started_by'], $deadline);
        } catch (\Throwable $e) {
            // Unknown is neither "gone" nor "still there".
            Logger::error('[bcc-trust] an erasure could not go on; it will be tried again', [
                'user_id' => $userId,
                'error'   => $e->getMessage(),
            ]);
        } finally {
            AdvisoryLock::release(self::lockName($userId));
        }

        return true;
    }

    private static function delete(int $userId, bool $mustGo): bool
    {
        if (!self::begin($userId, $mustGo)) {
            return false;
        }
        self::$running[$userId] = ['called' => true] + self::$running[$userId];

        // REST requests don't have it loaded.
        if (!function_exists('wp_delete_user')) {
            require_once ABSPATH . 'wp-admin/includes/user.php';
        }

        try {
            $answer = wp_delete_user($userId) === true;
            $gone   = self::$running[$userId]['gone'] ?? null;

            // A member is only told "deleted" when it is known.
            return $answer && ($mustGo ? $gone !== false : $gone === true);
        } finally {
            self::end($userId);
        }
    }

    /**
     * The checks, the row and the handles. Nothing of the member's is
     * touched here.
     *
     * @return bool false: stop, "try again"
     */
    private static function begin(int $userId, bool $mustGo): bool
    {
        if (isset(self::$running[$userId])) {
            return true;
        }
        if ($userId <= 0) {
            return false;
        }

        // Two deletions of one member at once: the second is refused.
        $locked = AdvisoryLock::acquire(self::lockName($userId), 0);
        if (!$locked && !$mustGo) {
            return false;
        }

        [$startedBy] = ClaimService::initiatorFor($userId, get_current_user_id());
        $open        = array_fill_keys(MemberErasureSteps::all(), MemberErasureSteps::OPEN);

        if (!self::record($userId, $startedBy, $open, $mustGo)) {
            if ($locked) {
                AdvisoryLock::release(self::lockName($userId));
            }

            return false;
        }

        self::$running[$userId] = [
            'started_by' => $startedBy,
            'open'       => $open,
            'locked'     => $locked,
            'called'     => false,
            'gone'       => null,
        ];
        Logger::info('[bcc-trust] the deletion of an account starts', ['user_id' => $userId, 'started_by' => $startedBy]);

        return true;
    }

    /**
     * The to-do row, then the handles. From here on nobody can take them.
     *
     * If the handles fail, the row stays: the job finds a living account and
     * takes back what was done.
     *
     * @param array<string, string> $open
     * @return bool false: stop
     */
    private static function record(int $userId, string $startedBy, array $open, bool $mustGo): bool
    {
        $repository = new MemberErasureRepository();
        $error      = '';
        try {
            $written = $repository->accountExists($userId);
            if ($written) {
                // An earlier try may have left the account half deleted.
                if ($repository->isComplete($userId, HandleService::META_HANDLE)) {
                    $open[MemberErasureSteps::ACCOUNT] = MemberErasureSteps::OPEN;
                } elseif (isset($repository->find($userId)['open_steps'][MemberErasureSteps::ACCOUNT])) {
                    $open[MemberErasureSteps::ACCOUNT] = MemberErasureSteps::FAILED;
                }
            }
            $written = $written
                && $repository->open($userId, self::utc(0), $startedBy, BearerAuth::userIsAdmin($userId), $open, self::utc(self::REQUEST_GRACE));
        } catch (\Throwable $e) {
            $written = false;
            $error   = $e->getMessage();
        }
        if (!$written) {
            Logger::error('[bcc-trust] the to-do row of a deletion could not be written', [
                'user_id' => $userId,
                'error'   => $error,
            ]);
            if (!$mustGo) {
                return false;
            }
        }

        return GoneHandles::remember($userId) || $mustGo;
    }

    /**
     * Work through the open steps until the time is up, and store what is
     * left. Steps that failed last time come last, so that they can't keep
     * the others waiting.
     *
     * @param array<string, string> $open
     * @param int                   $tries failed runs in a row before this one
     */
    private static function work(int $userId, array $open, int $tries, string $startedBy, float $deadline): void
    {
        unset($open[MemberErasureSteps::ACCOUNT]); // it is gone
        $order = array_keys($open);
        usort($order, static fn (string $a, string $b): int => ($open[$a] === MemberErasureSteps::FAILED) <=> ($open[$b] === MemberErasureSteps::FAILED));

        $more = $failed = $started = false;
        foreach ($order as $step) {
            if ($started && microtime(true) >= $deadline) {
                $more = true;
                break;
            }
            $started = true;
            $answer  = MemberErasureSteps::run($step, $userId, $startedBy, $deadline);
            if ($answer === MemberErasureSteps::DONE) {
                unset($open[$step]);
                continue;
            }
            $open[$step] = $answer;
            $more        = $more || $answer === MemberErasureSteps::MORE;
            $failed      = $failed || $answer === MemberErasureSteps::FAILED;
        }

        if ($open === []) {
            [$tries, $next] = [0, null];
        } elseif ($more) {
            $next = self::utc(self::NEXT_MINUTE);
        } else {
            $tries++;
            $next = self::utc(self::waitAfter($tries));
        }

        if (!(new MemberErasureRepository())->save($userId, $open, $tries, $next)) {
            // The row still holds the older state: those steps run again,
            // which removes nothing twice.
            Logger::error('[bcc-trust] the state of an erasure could not be stored', ['user_id' => $userId]);
        }
        if ($open === []) {
            Logger::info('[bcc-trust] the data of a deleted account is removed', ['user_id' => $userId]);
        }
    }

    /**
     * The account was not deleted after all: its handles are its own again.
     * An account WordPress left half deleted is not taken back, see
     * waitForStaff().
     *
     * @param ErasureRow $row
     */
    private static function undo(array $row): void
    {
        $userId     = $row['user_id'];
        $repository = new MemberErasureRepository();
        if (isset($row['open_steps'][MemberErasureSteps::ACCOUNT]) && !$repository->isComplete($userId, HandleService::META_HANDLE)) {
            self::waitForStaff($row);

            return;
        }
        $undone = GoneHandles::forget($userId) && $repository->remove($userId);

        Logger::error('[bcc-trust] a deletion did not go through: the account still exists', [
            'user_id' => $userId,
            'undone'  => $undone,
        ]);
    }

    /**
     * WordPress deletes an account's details first and the account last. This
     * one lost details and is still there. Its member may not be able to sign
     * in any more, and the job never deletes an account that exists, so staff
     * have to delete it once more. System Health says so.
     *
     * The row stays until then with every step on it, and the handles stay
     * taken. Logged once.
     *
     * @param ErasureRow $row
     */
    private static function waitForStaff(array $row): void
    {
        $userId = $row['user_id'];
        $known = $row['open_steps'][MemberErasureSteps::ACCOUNT] === MemberErasureSteps::FAILED;
        $saved = (new MemberErasureRepository())->save(
            $userId,
            [MemberErasureSteps::ACCOUNT => MemberErasureSteps::FAILED] + $row['open_steps'],
            $row['tries'],
            self::utc(self::LOOK_DAILY)
        );
        if (!$known || !$saved) {
            Logger::error('[bcc-trust] an account is only half deleted; staff have to delete it once more', ['user_id' => $userId]);
        }
    }

    private static function end(int $userId): void
    {
        if (self::$running[$userId]['locked'] ?? false) {
            AdvisoryLock::release(self::lockName($userId));
        }
        unset(self::$running[$userId]);
    }

    /** Ends the request, for a deletion that did not come through our own code. */
    private static function refuse(): void
    {
        $message = 'This account was not deleted, and nothing about it was changed. Try again.'
            . ' If you chose several accounts: the ones before it may already be deleted, the ones after it are not.'
            . ' Look at the list before you go on.';

        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::error($message);
        }
        wp_die(esc_html($message), '', ['response' => 503, 'back_link' => true]);
    }

    private static function waitAfter(int $tries): int
    {
        return self::RETRY_AFTER[$tries - 1] ?? self::RETRY_DAILY;
    }

    private static function lockName(int $userId): string
    {
        return self::LOCK_PREFIX . $userId;
    }

    private static function utc(int $inSeconds): string
    {
        return gmdate('Y-m-d H:i:s', time() + $inSeconds);
    }
}
