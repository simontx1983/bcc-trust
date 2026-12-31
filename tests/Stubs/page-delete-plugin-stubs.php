<?php

/**
 * PageWatchesDeletionIntegrationTest: what UserLifecycleService::onPageDelete()
 * takes from the plugin beside the tables it empties itself. Load only in a
 * separate process.
 */

declare(strict_types=1);

namespace BCC\Trust\Core {
    final class Plugin
    {
        public static function instance(): self
        {
            return new self();
        }

        /** Every repository asked for here is one that says yes to everything. */
        public function __call(string $repository, array $args): object
        {
            return new class {
                public function __call(string $method, array $args): int
                {
                    return 0;
                }
            };
        }
    }
}

namespace {
    function get_post(int $postId): ?object
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT ID, post_type FROM {$wpdb->posts} WHERE ID = %d", $postId));

        return is_object($row) ? $row : null;
    }
}
