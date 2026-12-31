<?php
/**
 * bcc-core's Permissions, reduced to is_admin(): is the request's user a site
 * administrator (`manage_options`)? From $GLOBALS['__bcc_site_admin'].
 *
 * A class stub: only for a suite that runs in its own processes.
 */

declare(strict_types=1);

namespace BCC\Core\Permissions {
    if (!class_exists(Permissions::class, false)) {
        class Permissions
        {
            public static function is_admin(): bool
            {
                return ($GLOBALS['__bcc_site_admin'] ?? false) === true;
            }
        }
    }
}
