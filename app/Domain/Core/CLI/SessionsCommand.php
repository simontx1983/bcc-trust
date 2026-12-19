<?php
/**
 * `wp bcc-trust sessions revoke-all`: the breach switch (S2).
 *
 * Signs EVERY member out of every device, at once, without touching any
 * key: for a suspected copy of the database, or of a signing key, while
 * the keys themselves are being rotated (docs/operator-runbook.md §9).
 *
 * In this order, each step attempted whatever the one before did, EXCEPT
 * the first, which stops the run when it does not land:
 *   1. the site-wide session cut-off is raised to now
 *      (JwtToken::cutOffAllSessions()): every bearer token issued up to
 *      now is refused, refresh included;
 *   2. every WordPress cookie session is destroyed
 *      (WP_Session_Tokens::destroy_all_for_all_users());
 *   3. every application password is deleted, member by member, in batches;
 *   4. every push subscription is deleted, so a device cut off stops
 *      receiving pushes (as after sign-out-everywhere);
 *   5. the cut-off is raised AGAIN, to the clock's now, so a request that
 *      had passed its token check before step 1 and re-minted (refresh, or
 *      a continuation) during the run is cut off too;
 *   6. an audit row records the run and its operator. It is written in a
 *      `finally`: a step that throws after step 1 still leaves the row, with
 *      the steps reached and the class of what threw (never its message).
 * Each step is then checked by counting what is left (guarded reads), and
 * any step that left something, or a second raise that did not land (the
 * first stands: the cut-off never moves back), is reported and fails the
 * run (exit 3): run the dry run again, then apply again. A second run is
 * safe: the cut-off only ever rises.
 *
 * NOT covered (the runbook lists them with what to do): emailed sign-in
 * links and codes, password-reset links, OAuth hand-offs in flight, and
 * anything signed with a key that has not been rotated.
 *
 * THIS IS ITS ONLY ENTRY POINT: no REST route, cron hook, migration or
 * admin handler reaches it, and a deploy runs nothing. ApplyGuard's rules:
 *
 *     # Dry run: reads only, prints counts (never ids) and the token
 *     wp bcc-trust sessions revoke-all
 *
 *     # Apply: needs --apply, the exact token and an administrator
 *     wp bcc-trust sessions revoke-all --apply --confirm=<token> --user-id=<id>
 *
 * The token is bound to the environment and to the cut-off in force, so a
 * token printed before an earlier run, or on another site, is refused.
 * There is deliberately no time argument: the cut-off is always the
 * server's own "now".
 *
 * @package BCC\Trust\Core\CLI
 */

declare(strict_types=1);

namespace BCC\Trust\Core\CLI;

use BCC\Trust\Core\Repositories\PushSubscriptionRepository;
use BCC\Trust\Core\Repositories\TokenStateRepository;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Support\JwtToken;

if (!defined('ABSPATH')) {
    exit;
}

final class SessionsCommand
{
    /** Members whose application passwords are deleted per batch. */
    public const APP_PASSWORD_BATCH = 500;

    /** Batches at most per run (500 000 members); a re-run picks up the rest. */
    public const APP_PASSWORD_MAX_BATCHES = 1000;

    /**
     * Sign every member out of every device.
     *
     * ## OPTIONS
     *
     * [--apply]
     * : Apply. Without it nothing is written.
     *
     * [--confirm=<token>]
     * : The token the dry run printed. Required with --apply.
     *
     * [--user-id=<id>]
     * : The administrator running it. Required with --apply; must hold
     *   manage_options.
     *
     * @subcommand revoke-all
     *
     * @param list<string>         $args
     * @param array<string, mixed> $assoc
     */
    public function revokeAll(array $args, array $assoc): void
    {
        $parsed = ApplyGuard::parse($args, $assoc);
        if ($parsed['ok'] === false) {
            ApplyGuard::fail($parsed['error'], ApplyGuard::EXIT_INVALID_ARGS);
        }

        $plan = self::plan();
        if ($plan === null) {
            ApplyGuard::fail('A read failed; nothing was planned or written. Try again.', ApplyGuard::EXIT_FAILED);
        }

        $env   = ApplyGuard::environment();
        $token = self::token($env, $plan['cut_off']);
        \WP_CLI::log(sprintf('Environment: %s', $env));
        foreach (self::summary($plan) as $line) {
            \WP_CLI::log($line);
        }

        if (!$parsed['apply']) {
            \WP_CLI::log('');
            \WP_CLI::log('DRY RUN: nothing was written.');
            \WP_CLI::log('Applying signs EVERY member out of every device (bearer tokens, WordPress sessions,');
            \WP_CLI::log('application passwords) and removes every push subscription. Run it only on the yes');
            \WP_CLI::log('docs/operator-runbook.md section 9 names. To apply:');
            \WP_CLI::log(sprintf('  wp bcc-trust sessions revoke-all --apply --confirm=%s --user-id=<administrator-id>', $token));
            \WP_CLI::success('Plan computed.');
            return;
        }

        if ($parsed['confirm'] === null) {
            ApplyGuard::fail('--apply requires --confirm=' . $token . '. Run without --apply first and read the plan.', ApplyGuard::EXIT_INVALID_ARGS);
        }
        if (!hash_equals($token, $parsed['confirm'])) {
            ApplyGuard::fail(
                'Confirmation token does not match this environment and cut-off (expected --confirm=' . $token . '). '
                . 'A token from another environment, or from before an earlier run, is refused; never downgraded to a dry run.',
                ApplyGuard::EXIT_INVALID_ARGS
            );
        }
        $operatorId = ApplyGuard::requireOperator($parsed['user_id']);

        $result = self::apply($env, $plan, $operatorId);
        if ($result['cut_off'] === null) {
            ApplyGuard::fail('The session cut-off could not be recorded (logged). Nothing else was done. Try again.', ApplyGuard::EXIT_FAILED);
        }

        $inForce = max($result['cut_off'], $result['cut_off_again'] ?? 0);
        \WP_CLI::log(sprintf('Session cut-off in force: %s (every token issued at or before it is refused).', gmdate('Y-m-d H:i:s', $inForce) . ' UTC'));
        \WP_CLI::log(sprintf('Application passwords deleted: %d · push subscriptions deleted: %d', $result['app_passwords_deleted'], $result['push_deleted'] ?? 0));
        if ($result['audit'] === null) {
            \WP_CLI::warning('The audit row could not be written (logged); the run itself stands.');
        }
        if ($result['failed_steps'] !== []) {
            ApplyGuard::fail(
                'The cut-off is in force, but these steps left something behind or did not land: ' . implode(', ', $result['failed_steps'])
                . '. Run the dry run again, then apply again.',
                ApplyGuard::EXIT_FAILED
            );
        }
        \WP_CLI::success('Every member is signed out.');
    }

    /**
     * What is there now. Null when any read failed: an unknown plan is never
     * applied.
     *
     * @return array{cut_off: int, wp_session_members: int, app_password_members: int, push_subscriptions: int}|null
     */
    public static function plan(): ?array
    {
        $cutOff      = JwtToken::sessionCutOff();
        $wpSessions  = TokenStateRepository::countMembersHolding(TokenStateRepository::WP_SESSIONS_KEY);
        $appPassword = TokenStateRepository::countMembersHolding(TokenStateRepository::APP_PASSWORDS_KEY);
        $push        = (new PushSubscriptionRepository())->countAll();
        if ($cutOff === null || $wpSessions === null || $appPassword === null || $push === null) {
            return null;
        }
        return [
            'cut_off'              => $cutOff,
            'wp_session_members'   => $wpSessions,
            'app_password_members' => $appPassword,
            'push_subscriptions'   => $push,
        ];
    }

    /**
     * Counts only, never an id, so the output can be pasted anywhere.
     *
     * @param array{cut_off: int, wp_session_members: int, app_password_members: int, push_subscriptions: int} $plan
     * @return list<string>
     */
    public static function summary(array $plan): array
    {
        return [
            sprintf('Session cut-off in force: %s', $plan['cut_off'] > 0 ? gmdate('Y-m-d H:i:s', $plan['cut_off']) . ' UTC' : 'none'),
            sprintf('Members with WordPress sessions: %d', $plan['wp_session_members']),
            sprintf('Members with application passwords: %d', $plan['app_password_members']),
            sprintf('Push subscriptions: %d', $plan['push_subscriptions']),
            'Bearer tokens are not counted: the cut-off refuses every one issued up to the moment it is applied.',
        ];
    }

    /** Bound to the environment and to the cut-off in force when it was printed. */
    public static function token(string $env, int $cutOff): string
    {
        return ApplyGuard::token($env, ['sessions:revoke-all', 'cut_off:' . (string) $cutOff]);
    }

    /**
     * The steps. The cut-off first: when it does not land, nothing else runs
     * and nothing is audited (cut_off null). After it, each step runs whatever
     * the others did and is checked by counting what it left; then the
     * cut-off is raised again (a failed second raise fails the run, and the
     * first stands); then the audit row, in a `finally`, so a step that throws
     * still leaves it, and the throw goes on to WP-CLI.
     *
     * @param array{cut_off: int, wp_session_members: int, app_password_members: int, push_subscriptions: int} $plan
     * @return array{cut_off: int|null, cut_off_again: int|null, app_passwords_deleted: int, push_deleted: int|null, failed_steps: list<string>, audit: int|null}
     */
    public static function apply(string $env, array $plan, int $operatorId): array
    {
        $cutOff = JwtToken::cutOffAllSessions();
        if ($cutOff === null) {
            return [
                'cut_off'               => null,
                'cut_off_again'         => null,
                'app_passwords_deleted' => 0,
                'push_deleted'          => null,
                'failed_steps'          => ['cut-off'],
                'audit'                 => null,
            ];
        }

        $failed      = [];
        $deleted     = 0;
        $pushDeleted = null;
        $again       = null;
        $thrown      = null;
        $audit       = null;
        $step        = 'wordpress-sessions';
        try {
            \WP_Session_Tokens::destroy_all_for_all_users();
            if (TokenStateRepository::countMembersHolding(TokenStateRepository::WP_SESSIONS_KEY) !== 0) {
                $failed[] = 'wordpress-sessions';
            }

            $step = 'application-passwords';
            if (!self::deleteEveryApplicationPassword($deleted)
                || TokenStateRepository::countMembersHolding(TokenStateRepository::APP_PASSWORDS_KEY) !== 0
            ) {
                $failed[] = 'application-passwords';
            }

            $step        = 'push-subscriptions';
            $push        = new PushSubscriptionRepository();
            $pushDeleted = $push->deleteAll();
            if ($pushDeleted === null || $push->countAll() !== 0) {
                $failed[] = 'push-subscriptions';
            }

            // A request that passed its token check before the first raise
            // can re-mint (refresh, or a continuation) in a later second;
            // raising again to now cuts that token off too. The same guarded
            // raise and read-back; if it does not land, the first stands.
            $step  = 'cut-off-again';
            $again = JwtToken::cutOffAllSessions();
            if ($again === null) {
                $failed[] = 'cut-off-again';
            }
        } catch (\Throwable $e) {
            $failed[] = $step;
            $thrown   = ['step' => $step, 'class' => get_class($e)];
            throw $e;
        } finally {
            $audit = AuditLogger::logChecked('sessions_cut_off_all', null, [
                'environment'           => $env,
                'cut_off'               => $cutOff,
                'cut_off_again'         => $again,
                'wp_session_members'    => $plan['wp_session_members'],
                'app_password_members'  => $plan['app_password_members'],
                'app_passwords_deleted' => $deleted,
                'push_deleted'          => $pushDeleted,
                'failed_steps'          => $failed,
                'thrown'                => $thrown,
            ], 'system', $operatorId);
        }

        return [
            'cut_off'               => $cutOff,
            'cut_off_again'         => $again,
            'app_passwords_deleted' => $deleted,
            'push_deleted'          => $pushDeleted,
            'failed_steps'          => $failed,
            'audit'                 => $audit,
        ];
    }

    /**
     * Every member's application passwords, a batch of members at a time
     * (keyset by user id, so each holder is visited once). Bounded at
     * APP_PASSWORD_MAX_BATCHES batches; past it, or on a failed read or
     * delete, it is incomplete (false) and the run says so. $deleted counts
     * as it goes, so a throw part-way still leaves the count for the audit.
     */
    private static function deleteEveryApplicationPassword(int &$deleted): bool
    {
        $complete = true;
        $after    = 0;
        for ($batch = 0; $batch < self::APP_PASSWORD_MAX_BATCHES; $batch++) {
            $ids = TokenStateRepository::membersHolding(TokenStateRepository::APP_PASSWORDS_KEY, $after, self::APP_PASSWORD_BATCH);
            if ($ids === null) {
                return false;
            }
            foreach ($ids as $userId) {
                $result = \WP_Application_Passwords::delete_all_application_passwords($userId);
                if (is_int($result)) {
                    $deleted += $result;
                } else {
                    $complete = false;
                }
                $after = max($after, $userId);
            }
            if (count($ids) < self::APP_PASSWORD_BATCH) {
                return $complete;
            }
        }
        return false;
    }
}
