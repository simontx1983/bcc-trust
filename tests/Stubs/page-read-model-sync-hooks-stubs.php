<?php
/**
 * add_action() in PageReadModelSync's namespace, recording every call in
 * $GLOBALS['__bcc_rm_hooks']. The schedule functions are the shared ones of
 * cron-schedule-stubs.php. Separate processes only (PageReadModelSyncHooksTest).
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

function add_action(string $hook, callable $callback, int $priority = 10, int $args = 1): bool
{
    $GLOBALS['__bcc_rm_hooks'][$hook][] = [$callback, $priority, $args];

    return true;
}
