<?php
/**
 * `wp bcc-trust nft-community-names rename|undo`: take the "Holders: " off the
 * stored names of NFT communities, or put it back (see NftCommunityRename).
 *
 * THIS IS ITS ONLY ENTRY POINT: no REST route, cron hook, migration or admin
 * handler reaches it.
 *
 *     # Dry run: reads only, prints every old and new name and the token
 *     wp bcc-trust nft-community-names rename
 *
 *     # Apply: needs --apply, the exact token and an administrator
 *     wp bcc-trust nft-community-names rename --apply --confirm=<token> --user-id=<id>
 *
 * The token is bound to BCC_ENV and to the exact list (ApplyGuard). A second
 * run finds nothing to rename.
 *
 * @package BCC\Trust\Onchain\CLI
 */

declare(strict_types=1);

namespace BCC\Trust\Onchain\CLI;

use BCC\Trust\Core\CLI\ApplyGuard;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Support\PlainTextFields;
use BCC\Trust\Onchain\Services\NftCommunityRename;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-import-type RenamePlan from NftCommunityRename
 */
final class NftCommunityNamesCommand
{
    /**
     * Give NFT communities the name of their collection, without "Holders: ".
     *
     * Web addresses stay. Names somebody changed by hand are listed and left
     * alone. A name that a community made by a member also has is marked >>>.
     *
     * ## OPTIONS
     *
     * [--apply]
     * : Write the names. Without it nothing is written.
     *
     * [--confirm=<token>]
     * : The token the dry run printed. Required with --apply.
     *
     * [--user-id=<id>]
     * : The administrator running it. Required with --apply; must hold
     *   manage_options.
     *
     * @param list<string>         $args
     * @param array<string, mixed> $assoc
     */
    public function rename(array $args, array $assoc): void
    {
        self::run(NftCommunityRename::RENAME, $args, $assoc);
    }

    /**
     * Put the old names back, wherever the name is still the one written here.
     *
     * ## OPTIONS
     *
     * [--apply]
     * : Write the names. Without it nothing is written.
     *
     * [--confirm=<token>]
     * : The token the dry run printed. Required with --apply.
     *
     * [--user-id=<id>]
     * : The administrator running it. Required with --apply; must hold
     *   manage_options.
     *
     * @param list<string>         $args
     * @param array<string, mixed> $assoc
     */
    public function undo(array $args, array $assoc): void
    {
        self::run(NftCommunityRename::UNDO, $args, $assoc);
    }

    /**
     * @param list<string>         $args
     * @param array<string, mixed> $assoc
     */
    private static function run(string $direction, array $args, array $assoc): void
    {
        $parsed = ApplyGuard::parse($args, $assoc);
        if ($parsed['ok'] === false) {
            ApplyGuard::fail($parsed['error'], ApplyGuard::EXIT_INVALID_ARGS);
        }

        $plan = $direction === NftCommunityRename::UNDO ? NftCommunityRename::planUndo() : NftCommunityRename::planRename();
        if ($plan === null) {
            ApplyGuard::fail('The communities could not all be read; nothing was planned or written. Try again.', ApplyGuard::EXIT_FAILED);
        }

        $env   = ApplyGuard::environment();
        $token = NftCommunityRename::token($env, $direction, $plan['renames']);
        \WP_CLI::log(sprintf('Environment: %s', $env));
        foreach (self::listing($plan) as $line) {
            \WP_CLI::log($line);
        }

        if (!$parsed['apply']) {
            \WP_CLI::log('');
            \WP_CLI::log('DRY RUN: nothing was written.');
            if ($plan['renames'] !== []) {
                \WP_CLI::log('To apply exactly this list:');
                \WP_CLI::log(sprintf('  wp bcc-trust nft-community-names %s --apply --confirm=%s --user-id=<administrator-id>', $direction, $token));
            }
            \WP_CLI::success('Plan computed.');
            return;
        }

        if ($parsed['confirm'] === null) {
            ApplyGuard::fail('--apply requires --confirm=<token>. Run without --apply first and read the list.', ApplyGuard::EXIT_INVALID_ARGS);
        }
        if (!hash_equals($token, $parsed['confirm'])) {
            ApplyGuard::fail(
                'The confirmation token does not match this environment and list. Something changed since the dry run, or the token is from another environment. Run without --apply and read the list again.',
                ApplyGuard::EXIT_INVALID_ARGS
            );
        }
        $operatorId = ApplyGuard::requireOperator($parsed['user_id']);

        $result = NftCommunityRename::apply($direction, $plan['renames']);
        AuditLogger::log('nft_community_names_' . $direction, null, ['environment' => $env] + $result, 'system', $operatorId);
        if ($result['written'] > 0) {
            // The signed-out Hot page holds community names above posts.
            Plugin::instance()->feedRankingService()->forgetHotFeed();
        }

        \WP_CLI::log('');
        \WP_CLI::log(sprintf(
            'Names written: %d · changed by somebody since the list: %d · failed: %d · not tried: %d',
            $result['written'],
            $result['changed'],
            $result['failed'],
            $result['not_tried']
        ));
        if ($result['failed'] > 0) {
            ApplyGuard::fail('Not every name was written. Run the dry run again, then apply again.', ApplyGuard::EXIT_FAILED);
        }
        \WP_CLI::success('Done.');
    }

    /**
     * @param RenamePlan $plan
     * @return list<string>
     */
    private static function listing(array $plan): array
    {
        $lines  = [sprintf('Names to write: %d', count($plan['renames']))];
        $marked = 0;
        foreach ($plan['renames'] as $rename) {
            $lines[] = sprintf('  #%d %s [%s]', $rename['id'], self::plain($rename['slug']), $rename['status']);
            $lines[] = '      old: ' . self::plain($rename['from']);
            $lines[] = '      new: ' . self::plain($rename['to']);

            $memberMade = false;
            foreach ($rename['same_name'] as $other) {
                $isMembers  = $other['kind'] === NftCommunityRename::MEMBER_MADE;
                $memberMade = $memberMade || $isMembers;
                $lines[]    = sprintf(
                    '%s #%d %s [%s]: %s',
                    $isMembers ? '  >>> CHECK, SAME NAME, MADE BY A MEMBER:' : '      same name (' . self::plain($other['kind']) . '):',
                    $other['id'],
                    self::plain($other['slug']),
                    $other['status'],
                    self::plain($other['name'])
                );
            }
            $marked += $memberMade ? 1 : 0;
        }

        if ($plan['left'] !== []) {
            $lines[] = sprintf('Left alone: %d', count($plan['left']));
            foreach ($plan['left'] as $left) {
                $lines[] = sprintf('  #%d %s: %s (%s)', $left['id'], self::plain($left['slug']), self::plain($left['name']), $left['reason']);
            }
        }
        if ($plan['without_prefix'] > 0) {
            $lines[] = sprintf('Already without "Holders: ": %d', $plan['without_prefix']);
        }
        if ($marked > 0) {
            $lines[] = sprintf('>>> Marked above: %d. A community made by a member has the same name. Decide on these before applying.', $marked);
        }

        return $lines;
    }

    /** One line for a terminal: as members see it, with control and invisible characters shown as "?". */
    private static function plain(string $text): string
    {
        return preg_replace('/\p{C}/u', '?', PlainTextFields::decode($text)) ?? '(unreadable text)';
    }
}
