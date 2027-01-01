<?php

declare(strict_types=1);

/**
 * WordPress and a database that answers by the shape of the question, for
 * CommunitiesTabTest and PageKindsTest. bcc-core's group repository is the
 * real one. Load only in a separate process.
 */

namespace {
    final class CommunitiesWorld
    {
        /** @var array<string, int> by kind, as the database answers: a kind nobody has is missing */
        public static array $counts = [];
        /** @var list<array<string, string>> */
        public static array $rows = [];
        /** @var array<int, int|null> group => the account its owner pointer finds */
        public static array $owners = [];
        /** @var array<int, string> account => handle */
        public static array $handles = [];
        /** @var list<int> */
        public static array $administrators = [];
        /** @var list<list<int>> */
        public static array $cached = [];
        /** @var list<string> what the person who looks may do */
        public static array $rights = [];
    }

    final class CommunitiesWpdb
    {
        public string $prefix = 'wp_';
        public string $posts = 'wp_posts';
        public string $postmeta = 'wp_postmeta';
        public string $users = 'wp_users';
        public string $last_error = '';
        /** @var list<object> */
        public array $last_result = [];
        /** @var list<string> */
        public array $log = [];
        public string $failOn = '';

        public function prepare(string $sql, mixed ...$args): string
        {
            $args = count($args) === 1 && is_array($args[0]) ? $args[0] : $args;

            return (string) preg_replace_callback('/%[sd]/', static function (array $m) use (&$args): string {
                $arg = array_shift($args);
                return $m[0] === '%d' ? (string) (int) $arg : "'" . addslashes((string) $arg) . "'";
            }, $sql);
        }

        public function esc_like(string $text): string
        {
            return addcslashes($text, '_%\\');
        }

        public function query(string $sql): int|false
        {
            $sql               = (string) preg_replace('/\s+/', ' ', $sql);
            $this->log[]       = $sql;
            $this->last_error  = '';
            $this->last_result = [];
            if ($this->failOn !== '' && str_contains($sql, $this->failOn)) {
                $this->last_error = 'no answer';
                return false;
            }
            $rows = match (true) {
                str_contains($sql, 'AS member_count')   => CommunitiesWorld::$rows,
                str_contains($sql, 'COUNT(*) AS n')     => array_map(
                    static fn (string $kind, int $n): array => ['kind' => $kind, 'n' => (string) $n],
                    array_keys(CommunitiesWorld::$counts),
                    CommunitiesWorld::$counts
                ),
                str_contains($sql, 'AS owner_id')       => array_map(
                    static fn (int $id, ?int $owner): array => ['id' => (string) $id, 'owner_id' => $owner === null ? null : (string) $owner],
                    array_keys(CommunitiesWorld::$owners),
                    CommunitiesWorld::$owners
                ),
                str_contains($sql, "'member_owner'")    => [],
                str_contains($sql, 'bcc_chains')        => [['id' => '7', 'name' => 'Cosmos <Hub>'], ['id' => '9', 'name' => 'Solana']],
                default                                 => throw new \LogicException('unexpected query: ' . $sql),
            };
            $this->last_result = array_map(static fn (array $row): object => (object) $row, $rows);

            return count($rows);
        }

        /** @return list<object> */
        public function get_results(string $sql): array
        {
            $this->query($sql);

            return $this->last_result;
        }
    }

    function esc_html(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
    function esc_attr(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
    function esc_url(string $url): string
    {
        return htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
    }
    function sanitize_text_field(string $text): string
    {
        return trim(strip_tags($text));
    }
    function wp_unslash(string $text): string
    {
        return stripslashes($text);
    }
    function admin_url(string $path): string
    {
        return 'https://bcc.test/wp-admin/' . $path;
    }
    /** @param string|array<string, string> $key */
    function add_query_arg(string|array $key, string $value, string $url = ''): string
    {
        if (is_array($key)) { // (args, address)
            return $value . '&' . http_build_query($key);
        }

        return $url . '&' . $key . '=' . $value;
    }
    function number_format_i18n(int $number): string
    {
        return number_format($number);
    }
    /** @param array{base: string, total: int, current: int} $args */
    function paginate_links(array $args): string
    {
        return "[page {$args['current']} of {$args['total']} at {$args['base']}]";
    }
    /** @param list<int> $ids */
    function cache_users(array $ids): void
    {
        CommunitiesWorld::$cached[] = $ids;
    }
    function get_user_meta(int $id, string $key, bool $single = false): string
    {
        return $key === 'bcc_handle' ? CommunitiesWorld::$handles[$id] ?? '' : '';
    }
    function user_can(int $id, string $capability): bool
    {
        return $capability === 'manage_options' && in_array($id, CommunitiesWorld::$administrators, true);
    }
}

namespace BCC\Core\Admin {
    final class AdminUi
    {
        public static function badge(string $label, string $tone = ''): string
        {
            return '[' . esc_html($label) . ']';
        }
    }
}

namespace BCC\Trust\Core\Support {
    final class FrontendOrigin
    {
        public static ?string $origin = 'https://site.test';

        public static function canonical(): ?string
        {
            return self::$origin;
        }
    }
}

namespace {
    /** wp_die() ends the request. */
    final class CommunitiesStop extends \RuntimeException
    {
    }

    /** What moderation.php and moderation-pages.php need on top. */
    function current_user_can(string $capability): bool
    {
        return in_array($capability, CommunitiesWorld::$rights, true);
    }
    function wp_die(string $message = ''): never
    {
        throw new CommunitiesStop($message);
    }
    function add_action(string $hook, mixed $callback, int $priority = 10, int $args = 1): bool
    {
        return true;
    }
    function esc_html_e(string $text, string $domain): void
    {
        echo esc_html($text);
    }
    function __(string $text): string
    {
        return $text;
    }
    function sanitize_key(string $key): string
    {
        return (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower($key));
    }
    function selected(string $one, string $other): void
    {
        echo $one === $other ? 'selected' : '';
    }
}

namespace BCC\Trust\Core {
    final class Plugin
    {
        public static ?object $pages = null;

        public static function instance(): self
        {
            return new self();
        }

        /** Asked for on every view of the screen; a view calls nothing on it. */
        public function moderationService(): object
        {
            return new \stdClass();
        }

        public function adminDashboardRepository(): ?object
        {
            return self::$pages;
        }
    }
}
