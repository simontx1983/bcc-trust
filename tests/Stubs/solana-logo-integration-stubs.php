<?php

/**
 * The network and the media library for SolanaValidatorLogoIntegrationTest,
 * faked. Loaded from its setUp(), so only its own process declares them: a
 * fake SafeHttpClient declared when the test file loads would replace the
 * real one for every other suite in the run.
 */

declare(strict_types=1);

namespace {
    if (!class_exists('WP_Post', false)) {
        class WP_Post
        {
            public int $ID = 0;
            public string $post_type = 'post';
            public int $post_parent = 0;
        }
    }

    // The wire. Answers by URL and records what was asked, with its arguments.
    if (!function_exists('wp_remote_get')) {
        function wp_remote_get(string $url, array $args = [])
        {
            $GLOBALS['__logo_requests'][] = [$url, $args];

            return $GLOBALS['__logo_wire'][$url] ?? new \WP_Error('http_request_failed', 'no answer');
        }
        function wp_remote_retrieve_response_code($response)
        {
            return is_array($response) ? (int) ($response['code'] ?? 0) : '';
        }
        function wp_remote_retrieve_header($response, string $header): string
        {
            return '';
        }
        function wp_remote_retrieve_body($response): string
        {
            return is_array($response) ? (string) ($response['body'] ?? '') : '';
        }
    }

    if (!function_exists('wp_upload_dir')) {
        function wp_upload_dir(): array
        {
            return ['baseurl' => 'https://site.test/u', 'basedir' => $GLOBALS['__logo_dir']];
        }
    }
}

namespace BCC\Core\Http {
    if (!class_exists(SafeHttpClient::class, false)) {
        /** Pass-through: the address rules under test are this plugin's own. */
        final class SafeHttpClient
        {
            public static function prepareArgs(string $url, array $args = [])
            {
                return $args;
            }
        }
    }
}

namespace BCC\Trust\Onchain\Services {
    // WordPress media calls are unqualified in ValidatorLogoService, so these
    // resolve first. A "library" is kept in memory, with real files on disk.
    if (!function_exists(__NAMESPACE__ . '\\media_handle_sideload')) {
        function wp_tempnam(string $name): string
        {
            return (string) tempnam(sys_get_temp_dir(), 'bcc');
        }
        function wp_check_filetype_and_ext(string $file, string $name): array
        {
            $types = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'];

            return ['type' => $types[pathinfo($name, PATHINFO_EXTENSION)] ?? false];
        }
        function wp_get_image_editor(string $file, array $args = [])
        {
            return str_contains((string) file_get_contents($file), 'UNDECODABLE')
                ? new \WP_Error('image_no_editor', 'cannot decode')
                : new \stdClass();
        }
        function media_handle_sideload(array $file, int $post, $desc = null, array $data = []): int
        {
            $id   = 100 + count($GLOBALS['__logo_media']) + count($GLOBALS['__logo_deleted']);
            $name = $file['name'];
            for ($n = 1; is_file($GLOBALS['__logo_dir'] . '/' . $name); $n++) {
                $name = preg_replace('/(\.\w+)$/', "-{$n}\$1", $file['name']);
            }
            rename($file['tmp_name'], $GLOBALS['__logo_dir'] . '/' . $name);
            $GLOBALS['__logo_media'][$id] = [
                'url'   => 'https://site.test/u/' . $name,
                'file'  => $GLOBALS['__logo_dir'] . '/' . $name,
                'title' => $data['post_title'] ?? null,
            ];

            return $id;
        }
        function wp_get_attachment_url(int $id)
        {
            return $GLOBALS['__logo_media'][$id]['url'] ?? false;
        }
        function wp_delete_attachment(int $id, bool $force = false)
        {
            @unlink($GLOBALS['__logo_media'][$id]['file']);
            unset($GLOBALS['__logo_media'][$id]);
            $GLOBALS['__logo_deleted'][] = $id;

            return true;
        }
        function attachment_url_to_postid(string $url): int
        {
            foreach ($GLOBALS['__logo_media'] as $id => $media) {
                if ($media['url'] === $url) {
                    return (int) $id;
                }
            }

            return 0;
        }
        function get_attached_file(int $id)
        {
            return $GLOBALS['__logo_media'][$id]['file'] ?? false;
        }
        function get_post(int $id): ?\WP_Post
        {
            if (!isset($GLOBALS['__logo_media'][$id])) {
                return null;
            }
            $post            = new \WP_Post();
            $post->ID        = $id;
            $post->post_type = 'attachment';

            return $post;
        }
    }
}
