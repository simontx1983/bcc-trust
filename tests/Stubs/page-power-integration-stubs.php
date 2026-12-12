<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Security;

// The real ambiguity observer uses the same actor shim as the canonical
// resolver producer suite, including when this fixture runs independently.
if (!function_exists(__NAMESPACE__ . '\\get_current_user_id')) {
    function get_current_user_id(): int
    {
        return $GLOBALS['bcc_itest_current_user'] ?? 0;
    }
}
