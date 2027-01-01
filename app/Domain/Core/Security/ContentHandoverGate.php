<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Security;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Support\BearerAuth;
use BCC\Trust\Onchain\Repositories\ClaimRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The content of a deleted account can't be handed to another account: a
 * member's words stay their own, and a page follows its claim.
 *
 * The choice is on WordPress's Users screen ("Attribute all content to"), in
 * WP-CLI (`--reassign`) and on its own REST route. Refused for every member,
 * and for an administrator who holds an owner claim or is still the author
 * of a page they owned through one. Any other administrator can hand over.
 *
 * All three end in wp_delete_user(), which fires `delete_user` before it
 * reads or writes anything. The Users screen deletes several accounts one
 * after the other, so there the whole selection is looked at first.
 */
final class ContentHandoverGate
{
    private const REFUSED     = "This account's content can't be handed to another user.";
    private const ON_THE_PAGE = " Choose 'Delete all content'.";
    private const IN_WP_CLI   = ' Leave out --reassign.';
    private const UNKNOWN     = 'This account was not deleted, and nothing about it was changed. Try again.';

    public static function register(): void
    {
        // Before every other callback: those already remove things.
        add_action('delete_user', [self::class, 'onDeleteUser'], PHP_INT_MIN, 2);
        add_action('load-users.php', [self::class, 'onUsersScreen']);
    }

    /**
     * @param mixed $reassign null: the content is deleted. Everything else
     *                        moves it, also 0, which gives it to nobody.
     */
    public static function onDeleteUser(int $userId, mixed $reassign = null): void
    {
        if ($reassign !== null) {
            self::check([$userId]);
        }
    }

    /** The request that deletes the chosen accounts, before WordPress takes the first one. */
    public static function onUsersScreen(): void
    {
        // Reads only. Who may not delete accounts gets WordPress's own answer.
        if (($_REQUEST['action'] ?? '') === 'dodelete'
            && ($_REQUEST['delete_option'] ?? '') === 'reassign'
            && current_user_can('delete_users')
        ) {
            self::check(array_map('intval', (array) ($_REQUEST['users'] ?? [])));
        }
    }

    /** @param array<int> $userIds */
    private static function check(array $userIds): void
    {
        foreach ($userIds as $userId) {
            try {
                $free = BearerAuth::userIsAdmin($userId)
                    && ClaimRepository::verifiedEntityClaimIdsBatch($userId, 1) === []
                    && !ClaimRepository::isAuthorOfAPageTheyOwned($userId);
            } catch (\Throwable $e) {
                Logger::error('[bcc-trust] an account was not deleted: its claims could not be read', ['error' => $e->getMessage()]);
                self::stop(self::UNKNOWN, self::UNKNOWN, 503);

                return;
            }
            if (!$free) {
                self::stop(self::REFUSED . self::ON_THE_PAGE, self::REFUSED . self::IN_WP_CLI, 400);

                return;
            }
        }
    }

    /** Ends the request. */
    private static function stop(string $onThePage, string $inWpCli, int $status): void
    {
        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::error($inWpCli);
        }
        // Our own sentences, nothing to escape. Escaped, the REST route's JSON
        // answer would show &#039; for the apostrophe.
        wp_die($onThePage, '', ['response' => $status, 'back_link' => true]);
    }
}
