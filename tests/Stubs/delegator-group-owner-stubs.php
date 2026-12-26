<?php
/**
 * DelegatorGroupOwnerAlignerIntegrationTest: PeepSo's group class with an owner
 * field that is really stored, as PeepSo stores it (post_author). Everything
 * else comes from delegator-group-stubs.php, whose own group class only creates
 * groups. Require this file FIRST, from setUp(), in a separate process.
 *
 * $GLOBALS['__bcc_on_count'] runs once when the member count is refreshed: after
 * bcc-core's owner row write, before its owner field write.
 */

declare(strict_types=1);

namespace {
    final class PeepSoGroup
    {
        private int $id = 0;
        private int $owner = 0;

        public function __construct(int $id)
        {
            $wpdb = $GLOBALS['wpdb'];
            $row  = $wpdb->get_row($wpdb->prepare(
                "SELECT ID, post_author FROM `{$wpdb->posts}` WHERE ID = %d AND post_type = 'peepso-group' AND post_status <> 'trash'",
                $id
            ));
            if ($row !== null) {
                $this->id    = (int) $row->ID;
                $this->owner = (int) $row->post_author;
            }
        }

        public function get(string $key): int
        {
            return $key === 'id' ? $this->id : $this->owner;
        }

        /** @param array{owner_id: int} $data */
        public function update(array $data): void
        {
            $wpdb = $GLOBALS['wpdb'];
            $wpdb->update($wpdb->posts, ['post_author' => $data['owner_id']], ['ID' => $this->id]);
        }
    }

    final class PeepSoGroupUsers
    {
        public function __construct(int $groupId)
        {
        }

        public function update_members_count(): void
        {
            $once = $GLOBALS['__bcc_on_count'] ?? null;
            $GLOBALS['__bcc_on_count'] = null;
            if (is_callable($once)) {
                $once();
            }
        }
    }

    if (!function_exists('clean_post_cache')) {
        function clean_post_cache($post): void
        {
        }
    }

    if (!function_exists('user_can')) {
        function user_can($user, string $capability, ...$args): bool
        {
            return false; // no administrator here
        }
    }

    require_once __DIR__ . '/delegator-group-stubs.php';
}
