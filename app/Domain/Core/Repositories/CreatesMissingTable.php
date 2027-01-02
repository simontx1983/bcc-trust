<?php
/**
 * For a repository whose table may not exist yet, because a request can
 * arrive before the schema step of a deploy: create it, so that the caller
 * can run its statement again.
 *
 * @package BCC\Trust\Core\Repositories
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Repositories;

use BCC\Core\Log\Logger;

if (!defined('ABSPATH')) {
    exit;
}

trait CreatesMissingTable
{
    private static bool $createTried = false;

    /**
     * Create the table if $dbError says it is missing. Once per request.
     *
     * @param string $creator the schema file's function
     */
    private static function createMissingTable(string $dbError, string $creator): bool
    {
        if (self::$createTried || stripos($dbError, "doesn't exist") === false || !is_callable($creator)) {
            return false;
        }
        self::$createTried = true;
        Logger::warning('[bcc-trust] a table was missing; creating it', ['creator' => $creator]);
        $creator();

        return true;
    }
}
