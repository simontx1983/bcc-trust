<?php

declare(strict_types=1);

/**
 * The WordPress around ValidatorTeamEndpoint::leave() for
 * ValidatorTeamServiceIntegrationTest: the signed-in member is
 * $GLOBALS['__bcc_viewer'], and get_post() reads wp_posts. Load only in a
 * separate process, from the test itself.
 */

if (!class_exists('WP_Post', false)) {
    class WP_Post
    {
        public int $ID = 0;
        public int $post_author = 0;
    }
}
if (!class_exists('WP_REST_Request', false)) {
    class WP_REST_Request
    {
        /** @param array<string, string> $url */
        public function __construct(private array $url = [], private mixed $json = [])
        {
        }

        /** @return array<string, string> */
        public function get_url_params(): array
        {
            return $this->url;
        }

        public function get_json_params(): mixed
        {
            return $this->json;
        }
    }
}
if (!class_exists('WP_REST_Response', false)) {
    class WP_REST_Response
    {
        public function __construct(private mixed $data = null, private int $status = 200)
        {
        }

        public function header(string $name, string $value): void
        {
        }

        public function get_data(): mixed
        {
            return $this->data;
        }

        public function get_status(): int
        {
            return $this->status;
        }
    }
}
if (!function_exists('get_current_user_id')) {
    function get_current_user_id(): int
    {
        return $GLOBALS['__bcc_viewer'];
    }
}
if (!function_exists('get_post')) {
    function get_post(int $id): ?WP_Post
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT ID, post_author FROM {$wpdb->posts} WHERE ID = %d", $id));
        if ($row === null) {
            return null;
        }
        $post              = new WP_Post();
        $post->ID          = (int) $row->ID;
        $post->post_author = (int) $row->post_author;

        return $post;
    }
}
