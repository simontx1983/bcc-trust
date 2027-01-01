<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

if (!defined('ABSPATH')) {
    exit;
}

/** The form with which anybody can ask for a picture to be removed. Off unless switched on. */
final class RemovalRequestSettings
{
    /** wp_options row: '1' = the form takes requests. */
    public const OPTION = 'bcc_removal_requests_open';

    public static function isOpen(): bool
    {
        return in_array(get_option(self::OPTION, false), ['1', 1, true], true);
    }
}
