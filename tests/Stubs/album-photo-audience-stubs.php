<?php
/**
 * Doubles for AlbumPhotoAudienceIntegrationTest: PeepSo's runtime classes and
 * the WordPress helpers the two album routes call. Everything that decides an
 * audience (posts, activities, groups, memberships, blocks, profile levels,
 * the hidden list) is a real row.
 *
 * ⚠ Required from setUp() of a #[RunTestsInSeparateProcesses] class, never at
 * file scope. Declared BEFORE page-posts-stubs.php, whose doubles are guarded.
 */

declare(strict_types=1);

namespace {
    if (!class_exists('PeepSo', false)) {
        class PeepSo
        {
            public static function get_peepso_uri(): string
            {
                return 'https://example.test/peepso/';
            }

            public static function is_admin(?int $userId = null): bool
            {
                return in_array('manage_options', $GLOBALS['__bcc_test_caps'] ?? [], true);
            }
        }
    }

    if (!class_exists('PeepSoUser', false)) {
        /** The profile level is the real `peepso_users` row, 10 (the schema default) when absent. */
        class PeepSoUser
        {
            private function __construct(private int $id)
            {
            }

            public static function get_instance(int $id): self
            {
                return new self($id);
            }

            public function get_profile_accessibility(): string
            {
                global $wpdb;
                $level = $wpdb->get_var($wpdb->prepare(
                    "SELECT usr_profile_acc FROM {$wpdb->prefix}peepso_users WHERE usr_id = %d",
                    $this->id
                ));

                return $level === null ? '10' : (string) $level;
            }

            public function get_avatar(string $size = ''): string
            {
                return '';
            }

            public static function is_accessible_static(int $level, int $ownerId): bool
            {
                $viewer = get_current_user_id();
                if ($viewer === $ownerId || PeepSo::is_admin()) {
                    return true;
                }

                return $level <= 10 || ($level <= 20 && $viewer > 0);
            }
        }
    }

    if (!function_exists('_prime_post_caches')) {
        /** Records what was primed, so "one read for every source post" can be asserted. */
        function _prime_post_caches(array $ids, bool $updateTerm = true, bool $updateMeta = true): void
        {
            $GLOBALS['__bcc_primed_posts'][] = $ids;
        }
    }

    if (!function_exists('esc_sql')) {
        function esc_sql($data)
        {
            global $wpdb;

            return $wpdb->_real_escape((string) $data);
        }
    }

    if (!function_exists('get_permalink')) {
        function get_permalink($post = 0, bool $leavename = false): string
        {
            return 'https://example.test/?p=' . (int) $post;
        }
    }

    require_once __DIR__ . '/page-posts-stubs.php';
}
