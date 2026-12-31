<?php
/**
 * PeepSo's `peepso_user_is_accessible` filter as peepso-friends answers it:
 * level 30 follows the friendship, every other level passes through. Friends
 * from $GLOBALS['__bcc_friends_of_viewer']. Declared in ProfileAccess's own
 * namespace; only for a suite that runs in its own processes.
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Support {
    if (!\function_exists('BCC\Trust\Core\Support\apply_filters')) {
        /** @param mixed $value @param mixed ...$args @return mixed */
        function apply_filters(string $hook, $value, ...$args)
        {
            if ($hook !== 'peepso_user_is_accessible' || $args[0] !== 30) {
                return $value;
            }
            return \in_array($args[1], $GLOBALS['__bcc_friends_of_viewer'] ?? [], true);
        }
    }
}
