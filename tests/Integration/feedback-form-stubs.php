<?php

/**
 * FeedbackFormIntegrationTest: the WordPress around the feedback route, its
 * mail and its staff page. State lives in $GLOBALS['__fb']. Load only in a
 * separate process.
 */

declare(strict_types=1);

namespace BCC\Core\Security {
    /** Counts per bucket without a clock. */
    final class Throttle
    {
        public static function allow(string $action, int $limit = 10, int $window = 60, ?string $key = null, bool $countDenied = true): bool
        {
            $GLOBALS['__fb']['limits'][$action] = [$limit, $window, $key];
            if ($GLOBALS['__fb']['store_away'] || $GLOBALS['__fb']['deny'] === $action) {
                return false;
            }
            ($GLOBALS['__fb']['meanwhile'][$action] ?? static fn () => null)();
            $bucket = (string) $key;
            $GLOBALS['__fb']['used'][$bucket] = ($GLOBALS['__fb']['used'][$bucket] ?? 0) + 1;

            return $GLOBALS['__fb']['used'][$bucket] <= $limit;
        }

        public static function isDegraded(): bool
        {
            return $GLOBALS['__fb']['store_away'];
        }
    }
}

namespace {
    function as_enqueue_async_action(string $hook, array $args = [], string $group = ''): int
    {
        if ($GLOBALS['__fb']['queue_away']) {
            return 0;
        }
        $GLOBALS['__fb']['jobs'][] = [$hook, $args, $group];

        return count($GLOBALS['__fb']['jobs']);
    }

    /** @param list<string> $headers */
    function wp_mail(string $to, string $subject, string $body, array $headers = []): bool
    {
        if ($GLOBALS['__fb']['mail'] === 'throws') {
            throw new \RuntimeException('no mail server');
        }
        if ($GLOBALS['__fb']['mail'] === 'fails') {
            return false;
        }
        $GLOBALS['__fb']['sent'][] = compact('to', 'subject', 'body', 'headers');

        return true;
    }

    function is_email(string $email): string|false
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL);
    }

    function get_bloginfo(string $show = ''): string
    {
        return 'BCC';
    }

    if (!function_exists('get_current_user_id')) {
        function get_current_user_id(): int
        {
            return $GLOBALS['__fb']['user'];
        }
    }

    if (!function_exists('wp_unslash')) {
        function wp_unslash(mixed $value): mixed
        {
            return is_string($value) ? stripslashes($value) : $value;
        }
    }

    /** @param list<int> $ids */
    function cache_users(array $ids): void
    {
        $GLOBALS['__fb']['users_read'][] = $ids;
    }

    if (!function_exists('get_user_meta')) {
        function get_user_meta(int $userId, string $key = '', bool $single = false): mixed
        {
            return $GLOBALS['__fb']['handles'][$userId] ?? '';
        }
    }

    function wp_die(string $message = '', string $title = '', mixed $args = []): never
    {
        throw new \RuntimeException('refused: ' . $message);
    }

    function check_admin_referer(string $action, string $field = '_wpnonce'): int
    {
        if (($_POST[$field] ?? '') !== 'test-nonce-' . md5($action)) {
            wp_die('nonce');
        }

        return 1;
    }

    function wp_safe_redirect(string $url, int $status = 302): never
    {
        throw new \RuntimeException('went to: ' . $url);
    }

    if (!function_exists('add_query_arg')) {
        /** @param array<string, int|string> $args */
        function add_query_arg(array $args, string $url): string
        {
            return $url . '?' . http_build_query($args);
        }
    }

    class WP_REST_Server
    {
        public const CREATABLE = 'POST';
    }

    class WP_REST_Request
    {
        /** @param array<string, mixed> $params */
        public function __construct(private array $params)
        {
        }

        public function get_param(string $key): mixed
        {
            return $this->params[$key] ?? null;
        }
    }

    class WP_REST_Response
    {
        /** @var array<string, string> */
        public array $headers = [];

        public function __construct(public mixed $data = null, public int $status = 200)
        {
        }

        public function header(string $name, string $value): void
        {
            $this->headers[$name] = $value;
        }
    }

    class WP_List_Table
    {
        /** @var list<object> */
        public $items = [];
        /** @var array<int, mixed> */
        protected $_column_headers = [];

        /** @param array<string, mixed> $args */
        public function __construct(array $args = [])
        {
        }

        public function get_pagenum(): int
        {
            return max(1, (int) ($_REQUEST['paged'] ?? 1));
        }

        /** @param array<string, int> $args */
        protected function set_pagination_args(array $args): void
        {
            $GLOBALS['__fb']['total'] = $args['total_items'];
        }

        public function display(): void
        {
            if ($this->items === []) {
                $this->no_items();
            }
            foreach ($this->items as $item) {
                echo '<tr>';
                foreach (array_keys($this->get_columns()) as $column) {
                    echo '<td class="' . $column . '">' . $this->column_default($item, $column) . '</td>';
                }
                echo '</tr>';
            }
        }
    }
}
