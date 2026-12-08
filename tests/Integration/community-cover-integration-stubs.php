<?php

/**
 * The only doubles CommunityCoverProducersIntegrationTest needs.
 *
 * Deliberately TINY, as blog-tab-visibility-integration-stubs.php is:
 * everything that decides the cover — the group rows, the
 * `group_cover_photo` rows, `content_url()`, the reader's SQL and both
 * producers' own code — is real. What is doubled here is only the WP
 * plumbing the harness has never had to provide, because no integration
 * suite had driven `GroupsDiscoveryEndpoint::getList()` or
 * `GroupsService::getGroup()` before.
 *
 * ⚠⚠ EVERY DECLARATION IS GUARDED, AND WHICHEVER LOADS FIRST WINS — which
 * is why the suite that loads this file is `#[RunTestsInSeparateProcesses]`.
 * Without that, THIS file's `get_post` won the guard in
 * `tests/Stubs/page-read-model-sync-stubs.php` and broke all 21 cases of
 * `PageReadModelSyncIntegrationTest`, which needs its own (it injects
 * `post_author` from a test-controlled map). The reason sits in the test's
 * docblock; do not load this file from a suite that is not isolated.
 *
 * ⚠ The suite ALSO asserts in setUp() that the `get_post` in effect reads
 * the real row (the control BlogTabGroupVisibilityIntegrationTest
 * established): a less faithful rival would hand back a fabricated post,
 * the resolver's `instanceof WP_Post` guard would pass, and the cover
 * assertions would still pass while proving nothing about the producers.
 */

declare(strict_types=1);

namespace {
    if (!function_exists('get_current_user_id')) {
        /** The house convention across the integration suites. */
        function get_current_user_id(): int
        {
            return (int) ($GLOBALS['__bcc_current_user'] ?? 0);
        }
    }

    if (!class_exists('WP_Post', false)) {
        class WP_Post
        {
            public int $ID = 0;
            public string $post_type = '';
            public string $post_status = '';
            public int $post_author = 0;
            public string $post_title = '';
            public string $post_name = '';
            public string $post_content = '';
            public string $post_excerpt = '';
            public string $post_date_gmt = '';
        }
    }

    if (!function_exists('get_post')) {
        /**
         * The REAL row, hydrated into a real WP_Post.
         *
         * ⚠ `GroupContextResolver::forGroup()` guards on
         * `instanceof \WP_Post` and on `post_type`, so a plain object or a
         * fabricated row is silently "not a group" and every context comes
         * back null — a cover test would then see an empty page and pass
         * for the wrong reason.
         *
         * @param int|object|null $id
         * @return WP_Post|null
         */
        function get_post($id = null)
        {
            global $wpdb;

            $postId = is_object($id) ? (int) ($id->ID ?? 0) : (int) $id;
            if ($postId <= 0) {
                return null;
            }

            // ⚠⚠ THE COLUMNS ARE PROBED, NOT ASSUMED. This harness's
            // `wp_posts` is seven columns (bootstrap.php: ID, post_title,
            // post_name, post_content, post_author, post_type,
            // post_status) and carries NO `post_excerpt` or
            // `post_date_gmt`. Naming a column the table lacks makes the
            // SELECT error, `get_row()` return null, and this read look
            // like "no such post" — which is exactly how this stub
            // failed first time round.
            //
            // ⚠ Probed rather than narrowed to seven, because these guards
            // mean this declaration may serve ANOTHER suite whose harness
            // has the wider table, and a silently empty `post_excerpt`
            // there would be a bug this file caused elsewhere. One
            // SHOW COLUMNS per process, then the intersection.
            static $cols = null;
            if ($cols === null) {
                $wanted = [
                    'ID', 'post_type', 'post_status', 'post_author',
                    'post_title', 'post_name', 'post_content',
                    'post_excerpt', 'post_date_gmt',
                ];
                $present = [];
                foreach ((array) $wpdb->get_results("SHOW COLUMNS FROM {$wpdb->posts}", ARRAY_N) as $col) {
                    $present[] = (string) (((array) $col)[0] ?? '');
                }
                $cols = array_values(array_intersect($wanted, $present));
            }

            $row = $wpdb->get_row($wpdb->prepare(
                'SELECT ' . implode(', ', $cols) . " FROM {$wpdb->posts} WHERE ID = %d LIMIT 1",
                $postId
            ));
            if ($row === null) {
                return null;
            }

            $post = new WP_Post();
            foreach (get_object_vars($row) as $key => $value) {
                if (!property_exists($post, $key)) {
                    continue;
                }
                $post->$key = in_array($key, ['ID', 'post_author'], true) ? (int) $value : (string) $value;
            }

            return $post;
        }
    }

    if (!function_exists('_prime_post_caches')) {
        /** No object cache here; every read goes to the engine. */
        function _prime_post_caches(array $ids, bool $updateTerm = true, bool $updateMeta = true): void
        {
        }
    }

    if (!class_exists('WP_REST_Request', false)) {
        class WP_REST_Request
        {
            /** @var array<string, mixed> */
            private array $params;

            /** @param array<string, mixed> $params */
            public function __construct(array $params = [])
            {
                $this->params = $params;
            }

            /** @return mixed */
            public function get_param(string $key)
            {
                return $this->params[$key] ?? null;
            }

            /** @param mixed $value */
            public function set_param(string $key, $value): void
            {
                $this->params[$key] = $value;
            }

            /** @return array<string, mixed> */
            public function get_params(): array
            {
                return $this->params;
            }
        }
    }

    if (!class_exists('WP_REST_Response', false)) {
        class WP_REST_Response
        {
            /** @var mixed */
            private $data;
            private int $status;
            /** @var array<string, string> */
            private array $headers = [];

            /** @param mixed $data */
            public function __construct($data = null, int $status = 200)
            {
                $this->data   = $data;
                $this->status = $status;
            }

            /** @return mixed */
            public function get_data()
            {
                return $this->data;
            }

            public function get_status(): int
            {
                return $this->status;
            }

            public function header(string $key, string $value): void
            {
                $this->headers[$key] = $value;
            }

            /** @return array<string, string> */
            public function get_headers(): array
            {
                return $this->headers;
            }
        }
    }
}
