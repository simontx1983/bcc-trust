<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The site-wide switch for posts on other members' profiles. Off until an
 * administrator turns it on (ProfilePostsPage).
 *
 * Off stops NEW posts only: what is already there stays readable and can
 * still be deleted.
 */
final class ProfilePostSettings
{
    public const OPTION = 'bcc_trust_profile_posts_enabled';

    /** Only the stored '1' is on: a missing or unreadable option is off. */
    public static function isOn(): bool
    {
        return (string) get_option(self::OPTION, '0') === '1';
    }

    /** False on a site where no administrator has ever saved the switch: there are no posts to look for. */
    public static function wasEverSaved(): bool
    {
        return get_option(self::OPTION, null) !== null;
    }

    public static function save(bool $on): void
    {
        update_option(self::OPTION, $on ? '1' : '0', false);
    }
}
