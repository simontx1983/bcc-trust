<?php
/**
 * Stubs for StoredPictureRemovalTest.
 *
 * Loaded ONLY inside a PHPUnit subprocess (RunTestsInSeparateProcesses), so the
 * global functions and fake classes below cannot leak into other suites.
 *
 * A tiny in-memory WordPress, held in $GLOBALS['__bcc_spr']:
 *   posts     array<int, WP_Post>                 posts, comments and attachments
 *   meta      array<int, array<string, mixed>>    post meta
 *   files     array<int, string>                  attachment id => attached file path
 *   photos    list<array<string, mixed>>          peepso_photos rows
 *   alts      list<int>                           pho_ids whose alt row was deleted
 *   deleted   list<int>                           attachment ids passed to wp_delete_attachment
 *   fail      array<string, bool>                 'photos_read', 'usage_read' make that read fail
 *   logs      list<string>                        Logger messages
 *
 * Real code under test: StoredPictureRemovalService, PhotoRepository (the two new
 * methods), AttachmentUsageRepository, and bcc-core's MemberFileRemover.
 */

declare(strict_types=1);

namespace {
    if (!class_exists('WP_Post')) {
        class WP_Post
        {
            public int $ID = 0;
            public string $post_type = '';
            public int|string $post_author = 0;
            public int|string $post_parent = 0;
            public string $post_content = '';
            public string $post_excerpt = '';
        }
    }

    if (!defined('HOUR_IN_SECONDS')) {
        define('HOUR_IN_SECONDS', 3600);
    }

    if (!class_exists('wpdb')) {
    class wpdb {
        public string $prefix   = 'wp_';
        public string $postmeta = 'wp_postmeta';
        public string $posts    = 'wp_posts';
        public string $last_error = '';

        /** @param mixed ...$args */
        public function prepare(string $sql, ...$args): string
        {
            $i = 0;

            return (string) preg_replace_callback('/%[sd]/', static function (array $m) use (&$i, $args): string {
                $v = $args[$i++] ?? '';

                return $m[0] === '%d' ? (string) (int) $v : "'" . str_replace("'", "''", (string) $v) . "'";
            }, $sql);
        }

        public function esc_like(string $text): string
        {
            return addcslashes($text, '_%\\');
        }

        /** @return list<object>|null */
        public function get_results(string $sql)
        {
            $this->last_error = '';
            if (!empty($GLOBALS['__bcc_spr']['fail']['photos_read'])) {
                $this->last_error = 'simulated read failure';

                return null;
            }
            if (!preg_match('/pho_post_id (?:= (\d+)|IN \(([\d,]+)\))/', $sql, $m)) {
                return [];
            }
            $wanted = array_map('intval', explode(',', ($m[2] ?? '') !== '' ? $m[2] : $m[1]));
            $rows = [];
            foreach ($GLOBALS['__bcc_spr']['photos'] as $row) {
                if (in_array((int) $row['pho_post_id'], $wanted, true)) {
                    $rows[] = (object) $row;
                }
            }

            return $rows;
        }

        /** @return string|int|false */
        public function query(string $sql)
        {
            if (preg_match('/DELETE FROM \S+ WHERE pho_id IN \(([\d,]+)\)/', $sql, $m)) {
                $ids = array_map('intval', explode(',', $m[1]));
                $GLOBALS['__bcc_spr']['photos'] = array_values(array_filter(
                    $GLOBALS['__bcc_spr']['photos'],
                    static fn (array $r): bool => !in_array((int) $r['pho_id'], $ids, true)
                ));

                return count($ids);
            }

            return false;
        }

        /** @param array<string, mixed> $where @param array<int, string> $format @return int|false */
        public function delete(string $table, array $where, array $format = [])
        {
            if (isset($where['pho_id'])) {
                $GLOBALS['__bcc_spr']['alts'][] = (int) $where['pho_id'];
            }

            return 1;
        }

        public function get_var(string $sql): ?string
        {
            $this->last_error = '';
            if (!empty($GLOBALS['__bcc_spr']['fail']['usage_read'])) {
                $this->last_error = 'simulated read failure';

                return null;
            }
            $s    = $GLOBALS['__bcc_spr'];
            $unlike = static fn (string $v): string => str_replace(['\\_', '\\%', '\\\\'], ['_', '%', '\\'], $v);

            if (preg_match("/meta_key = '_thumbnail_id' AND meta_value = '(\d+)'/", $sql, $m)) {
                foreach ($s['meta'] as $postId => $meta) {
                    if ((string) ($meta['_thumbnail_id'] ?? '') === $m[1]) {
                        return (string) $postId;
                    }
                }

                return null;
            }
            if (preg_match("/meta_key = '_bcc_comment_media' AND \(meta_value LIKE '%(.+?)%' OR meta_value LIKE '%(.+?)%'\)/", $sql, $m)) {
                foreach ($s['meta'] as $postId => $meta) {
                    $blob = (string) ($meta['_bcc_comment_media'] ?? '');
                    if ($blob !== '' && (str_contains($blob, $unlike($m[1])) || str_contains($blob, $unlike($m[2])))) {
                        return (string) $postId;
                    }
                }

                return null;
            }
            if (preg_match("/post_content LIKE '%(.+?)%'/", $sql, $m)) {
                foreach ($s['posts'] as $id => $post) {
                    if ($post->post_type !== 'attachment' && str_contains($post->post_content, $unlike($m[1]))) {
                        return (string) $id;
                    }
                }

                return null;
            }
            if (preg_match('/logo_attachment_id = (\d+)/', $sql, $m)) {
                return in_array((int) $m[1], $s['logo_attachments'] ?? [], true) ? '1' : null;
            }
            if (preg_match("/FROM wp_bcc_disputes WHERE evidence_url LIKE '%(.+?)%' LIMIT 1/", $sql, $m)) {
                if (!empty($s['fail']['evidence_read'])) {
                    $this->last_error = 'simulated read failure';

                    return null;
                }
                foreach ($s['evidence_urls'] ?? [] as $id => $url) {
                    if (str_contains($url, $unlike($m[1]))) {
                        return (string) ($id + 1);
                    }
                }

                return null;
            }

            return null;
        }
    }
    }
    $GLOBALS['wpdb'] = new wpdb();

    if (!function_exists('get_post')) {
        function get_post($id)
        {
            return $GLOBALS['__bcc_spr']['posts'][(int) $id] ?? null;
        }
    }
    if (!function_exists('get_post_meta')) {
        function get_post_meta($id, $key = '', $single = false)
        {
            return $GLOBALS['__bcc_spr']['meta'][(int) $id][$key] ?? '';
        }
    }
    if (!function_exists('delete_post_meta')) {
        function delete_post_meta($id, $key)
        {
            unset($GLOBALS['__bcc_spr']['meta'][(int) $id][$key]);

            return true;
        }
    }
    if (!function_exists('get_post_thumbnail_id')) {
        function get_post_thumbnail_id($id)
        {
            return (int) ($GLOBALS['__bcc_spr']['meta'][(int) $id]['_thumbnail_id'] ?? 0);
        }
    }
    if (!function_exists('delete_post_thumbnail')) {
        function delete_post_thumbnail($id)
        {
            unset($GLOBALS['__bcc_spr']['meta'][(int) $id]['_thumbnail_id']);

            return true;
        }
    }
    if (!function_exists('get_attached_file')) {
        function get_attached_file($id)
        {
            return $GLOBALS['__bcc_spr']['files'][(int) $id] ?? false;
        }
    }
    if (!function_exists('wp_delete_attachment')) {
        function wp_delete_attachment($id, $force = false)
        {
            $GLOBALS['__bcc_spr']['deleted'][] = (int) $id;

            return $GLOBALS['__bcc_spr']['posts'][(int) $id] ?? false;
        }
    }
    if (!function_exists('wp_cache_incr')) {
        function wp_cache_incr($key, $offset = 1, $group = '')
        {
            return false;
        }
    }
    if (!function_exists('wp_cache_get')) {
        /** Nothing is ever cached here. */
        function wp_cache_get(string $key, string $group = '', bool $force = false): false
        {
            return false;
        }
    }
    if (!function_exists('wp_cache_set')) {
        function wp_cache_set($key, $data, $group = '', $expire = 0)
        {
            return true;
        }
    }
}

namespace BCC\Core\Log {
    if (!class_exists(Logger::class, false)) {
        final class Logger
        {
            /** @param array<string, mixed> $context */
            public static function warning(string $message, array $context = []): void
            {
                $GLOBALS['__bcc_spr']['logs'][] = 'warning: ' . $message . ' ' . json_encode($context);
            }

            /** @param array<string, mixed> $context */
            public static function audit(string $message, array $context = []): void
            {
                $GLOBALS['__bcc_spr']['logs'][] = 'audit: ' . $message . ' ' . json_encode($context);
            }

            /** @param array<string, mixed> $context */
            public static function error(string $message, array $context = []): void
            {
                $GLOBALS['__bcc_spr']['logs'][] = 'error: ' . $message . ' ' . json_encode($context);
            }
        }
    }
}
