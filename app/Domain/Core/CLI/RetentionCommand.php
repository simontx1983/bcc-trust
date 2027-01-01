<?php
/**
 * `wp bcc-trust retention <name>` — counts what one end date would take, and
 * switches its daily clean-up on ({@see \BCC\Trust\Core\Services\RetentionLimits}).
 *
 * THIS IS ITS ONLY ENTRY POINT: no REST route, migration or admin handler
 * switches one on, and a deploy switches nothing. ApplyGuard's rules:
 *
 *     # Count only: reads, prints numbers and one date (never an id, a name
 *     # or an address) and the token.
 *     wp bcc-trust retention review-addresses
 *
 *     # Switch on: needs the exact token and an administrator. The next daily
 *     # clean-up does the work. There is no way back for what is gone.
 *     wp bcc-trust retention review-addresses --apply --confirm=<token> --user-id=<id>
 *
 *     # Switch all of them off again.
 *     wp option delete bcc_trust_retention_on
 *
 * `device-details` has no daily clean-up: nothing new is stored, so its --apply
 * deletes the old details at once.
 *
 * The token is bound to the count, so a count that changed has to be read again.
 *
 * @package BCC\Trust\Core\CLI
 */

declare(strict_types=1);

namespace BCC\Trust\Core\CLI;

use BCC\Trust\Core\Repositories\StoredDetailsRepository;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Services\RetentionLimits;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorRelationshipLogRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class RetentionCommand
{
    /**
     * What the browser said about itself at a member's last device check. It
     * is not stored any more; this deletes what is still there, once.
     *
     * ## OPTIONS
     *
     * [--apply]
     * : Delete all of it now. Without it nothing is changed.
     *
     * [--confirm=<token>]
     * : The token the count printed. Required with --apply.
     *
     * [--user-id=<id>]
     * : The administrator doing this. Required with --apply; must hold manage_options.
     *
     * @subcommand device-details
     *
     * @param list<string>         $args
     * @param array<string, mixed> $assoc
     */
    public function deviceDetails(array $args, array $assoc): void
    {
        $parsed = self::parsed($args, $assoc);
        $stored = new StoredDetailsRepository();
        $count  = self::read(static fn (): int => $stored->countDeviceDetails());
        $env    = ApplyGuard::environment();
        $token  = ApplyGuard::token($env, ['device-details', (string) $count]);
        \WP_CLI::log(sprintf('Environment: %s', $env));
        \WP_CLI::log(sprintf('Members whose device details are still stored: %d', $count));

        if (!$parsed['apply']) {
            self::countedOnly($count > 0 ? 'device-details' : null, $token, 'delete all of it now');

            return;
        }
        $operatorId = self::confirmed($parsed, $token);

        $stored->deleteDeviceDetails();
        $left = self::read(static fn (): int => $stored->countDeviceDetails());
        AuditLogger::log('admin_device_details_deleted', null, ['environment' => $env, 'count' => $count, 'left' => $left], 'system', $operatorId);
        if ($left > 0) {
            ApplyGuard::fail(sprintf('Not finished: %d are still stored. Count again and repeat.', $left), ApplyGuard::EXIT_FAILED);
        }
        \WP_CLI::success(sprintf('Deleted: %d.', $count));
    }

    /**
     * The IP address stored with a review. The review itself stays as it is.
     *
     * ## OPTIONS
     *
     * [--apply]
     * : Switch the daily clean-up on. Without it nothing is changed.
     *
     * [--confirm=<token>]
     * : The token the count printed. Required with --apply.
     *
     * [--user-id=<id>]
     * : The administrator doing this. Required with --apply; must hold manage_options.
     *
     * @subcommand review-addresses
     *
     * @param list<string>         $args
     * @param array<string, mixed> $assoc
     */
    public function reviewAddresses(array $args, array $assoc): void
    {
        self::handle(RetentionLimits::REVIEW_ADDRESSES, sprintf('Reviews older than %d months that still hold an IP address', BCC_TRUST_CLEANUP_REVIEW_ADDRESS_MONTHS), $args, $assoc);
    }

    /**
     * Who last tried to claim a page on hold, and when. The hold itself stays.
     *
     * ## OPTIONS
     *
     * [--apply]
     * : Switch the daily clean-up on. Without it nothing is changed.
     *
     * [--confirm=<token>]
     * : The token the count printed. Required with --apply.
     *
     * [--user-id=<id>]
     * : The administrator doing this. Required with --apply; must hold manage_options.
     *
     * @subcommand hold-attempts
     *
     * @param list<string>         $args
     * @param array<string, mixed> $assoc
     */
    public function holdAttempts(array $args, array $assoc): void
    {
        self::handle(RetentionLimits::HOLD_ATTEMPTS, sprintf('Holds with a last attempt older than %d months', BCC_TRUST_CLEANUP_HOLD_ATTEMPT_MONTHS), $args, $assoc);
    }

    /**
     * Accounts made by email whose address was never confirmed.
     *
     * ## OPTIONS
     *
     * [--apply]
     * : Switch the daily clean-up on. Without it nothing is changed.
     *
     * [--confirm=<token>]
     * : The token the count printed. Required with --apply.
     *
     * [--user-id=<id>]
     * : The administrator doing this. Required with --apply; must hold manage_options.
     *
     * @subcommand unconfirmed-signups
     *
     * @param list<string>         $args
     * @param array<string, mixed> $assoc
     */
    public function unconfirmedSignups(array $args, array $assoc): void
    {
        self::handle(RetentionLimits::UNCONFIRMED_SIGNUPS, sprintf('Accounts never confirmed, older than %d days, that would be deleted', BCC_TRUST_CLEANUP_UNCONFIRMED_SIGNUPS), $args, $assoc);
    }

    /**
     * @param list<string>         $args
     * @param array<string, mixed> $assoc
     */
    private static function handle(string $name, string $label, array $args, array $assoc): void
    {
        $parsed = self::parsed($args, $assoc);
        $found  = self::read(static fn (): array => RetentionLimits::create()->look($name));
        $env    = ApplyGuard::environment();
        $on     = RetentionLimits::isOn($name);
        $token  = ApplyGuard::token($env, $found['keys']);
        \WP_CLI::log(sprintf('Environment: %s', $env));
        \WP_CLI::log(sprintf('Daily clean-up: %s', $on ? 'on' : 'off'));
        \WP_CLI::log(sprintf('%s: %d', $label, $found['count']));
        \WP_CLI::log(sprintf('The oldest: %s', $found['oldest'] === null ? '-' : substr($found['oldest'], 0, 10)));
        if ($name === RetentionLimits::UNCONFIRMED_SIGNUPS) {
            \WP_CLI::log(sprintf('Kept, because they signed in or have something here: %d', $found['kept']));
            \WP_CLI::log(sprintf('Kept, because they could not be checked: %d', $found['unchecked']));
            \WP_CLI::log(sprintf('Older accounts without the sign-up mark, never deleted: %d', $found['without_mark']));
        }
        if ($name === RetentionLimits::HOLD_ATTEMPTS) {
            \WP_CLI::log(sprintf('Attempts in the page history, which keeps every row: %d', self::read(static fn (): int => ValidatorRelationshipLogRepository::countClaimHoldTries())));
        }

        if (!$parsed['apply']) {
            self::countedOnly($on ? null : $name, $token, 'switch it on');

            return;
        }
        $operatorId = self::confirmed($parsed, $token);

        if (!RetentionLimits::set($name, true)) {
            ApplyGuard::fail('The switch could not be stored. Nothing was changed.', ApplyGuard::EXIT_FAILED);
        }
        AuditLogger::log('admin_retention_switched_on', null, ['environment' => $env, 'limit' => $name, 'count' => $found['count']], 'system', $operatorId);
        \WP_CLI::success('Switched on. The next daily clean-up does the work.');
    }

    /**
     * @param list<string>         $args
     * @param array<string, mixed> $assoc
     * @return array{ok: true, apply: bool, confirm: string|null, user_id: string|null}
     */
    private static function parsed(array $args, array $assoc): array
    {
        $parsed = ApplyGuard::parse($args, $assoc);
        if ($parsed['ok'] === false) {
            ApplyGuard::fail($parsed['error'], ApplyGuard::EXIT_INVALID_ARGS);
        }

        return $parsed;
    }

    /**
     * @template T
     * @param \Closure(): T $read
     * @return T
     */
    private static function read(\Closure $read): mixed
    {
        try {
            return $read();
        } catch (RepositoryReadFailure) {
            ApplyGuard::fail('The count could not be read. Count again.', ApplyGuard::EXIT_FAILED);
        }
    }

    /** @param array{ok: true, apply: bool, confirm: string|null, user_id: string|null} $parsed */
    private static function confirmed(array $parsed, string $token): int
    {
        if ($parsed['confirm'] === null || !hash_equals($token, $parsed['confirm'])) {
            ApplyGuard::fail('--apply needs --confirm=<token> from a count on this environment that still holds. Count again.', ApplyGuard::EXIT_INVALID_ARGS);
        }

        return ApplyGuard::requireOperator($parsed['user_id']);
    }

    /** @param string|null $name null: there is nothing to apply */
    private static function countedOnly(?string $name, string $token, string $what): void
    {
        \WP_CLI::log('');
        \WP_CLI::log('COUNT ONLY — nothing was changed.');
        if ($name !== null) {
            \WP_CLI::log(sprintf('There is no way back for what it takes. To %s:', $what));
            \WP_CLI::log(sprintf('  wp bcc-trust retention %s --apply --confirm=%s --user-id=<administrator-id>', $name, $token));
        }
        \WP_CLI::success('Counted.');
    }
}
