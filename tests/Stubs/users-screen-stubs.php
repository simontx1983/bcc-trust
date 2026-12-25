<?php

declare(strict_types=1);

/**
 * WordPress, PeepSo and the two repositories for UsersScreenTest. Hooks are
 * kept in the order they were added. Load only in a separate process.
 */

namespace {
    final class UsersScreenWorld
    {
        /** @var array<string, list<array{0: mixed, 1: int}>> */
        public static array $hooks = [];
        /** @var array<string, int> */
        public static array $peepso = [];
        /** @var array<int, array<string, string>> */
        public static array $meta = [];
        /** @var array<int, WP_User> */
        public static array $users = [];
        public static bool $mayManage = true;
        /** @var array<string, int>|null */
        public static ?array $counts = ['all' => 1200, 'administrators' => 2, 'waiting' => 3, 'suspended' => 4, 'banned' => 5];
        /** @var array<int, array{suspended: bool, last_login: string|null}>|null */
        public static ?array $states = [];
        /** @var list<int>|null */
        public static ?array $banned = [];
        /** @var list<string> */
        public static array $reads = [];
    }

    class WP_User
    {
        /** @param list<string> $roles */
        public function __construct(
            public int $ID,
            public string $user_login,
            public string $display_name = '',
            public string $user_registered = '2026-04-02 03:00:00',
            public array $roles = ['subscriber']
        ) {
        }

        public function has_cap(string $capability): bool
        {
            return $capability === 'manage_options' && in_array('administrator', $this->roles, true);
        }
    }

    class WP_User_Query
    {
        public string $query_where = 'WHERE 1=1';

        /** @param array<string, mixed> $vars */
        public function __construct(public array $vars)
        {
        }

        public function get(string $name): mixed
        {
            return $this->vars[$name] ?? null;
        }

        public function set(string $name, mixed $value): void
        {
            $this->vars[$name] = $value;
        }
    }

    class WP_Error
    {
        /** @var array<string, string> */
        public array $errors = [];

        public function add(string $code, string $message): void
        {
            $this->errors[$code] = $message;
        }
    }

    class PeepSo
    {
        public static function get_option(string $name, mixed $default = null): mixed
        {
            return UsersScreenWorld::$peepso[$name] ?? $default;
        }
    }

    /** The three PeepSo classes, hooked as PeepSo 9.0.5.5 hooks them. */
    class PeepSoAdmin
    {
        private static ?self $instance = null;

        public static function get_instance(): self
        {
            return self::$instance ??= new self();
        }

        private function __construct()
        {
            add_filter('views_users', [$this, 'filter_user_views'], 100);
            add_filter('manage_users_custom_column', [$this, 'filter_custom_user_column'], 10);
            add_filter('user_row_actions', [$this, 'filter_user_actions'], 10);
            add_filter('manage_users_columns', [$this, 'filter_user_list_columns']);
            add_filter('restrict_manage_users', [$this, 'peepso_roles']);
            add_filter('current_screen', [$this, 'update_user_roles']);
        }
    }

    class PeepSoActivityStream
    {
        private static ?self $instance = null;

        public static function get_instance(): self
        {
            return self::$instance ??= new self();
        }

        private function __construct()
        {
            add_filter('manage_users_custom_column', [$this, 'filter_user_columns'], 20);
            add_filter('manage_users_columns', [$this, 'filter_user_list_columns']);
        }
    }

    class PeepSoVIP
    {
        private static ?self $instance = null;

        public static function get_instance(): self
        {
            return self::$instance ??= new self();
        }

        private function __construct()
        {
            add_filter('manage_users_columns', [$this, 'filter_user_list_columns']);
            add_filter('manage_users_custom_column', [$this, 'filter_custom_user_column'], 10);
        }
    }

    function add_filter(string $hook, mixed $callback, int $priority = 10, int $args = 1): bool
    {
        UsersScreenWorld::$hooks[$hook][] = [$callback, $priority];
        return true;
    }
    function add_action(string $hook, mixed $callback, int $priority = 10, int $args = 1): bool
    {
        return add_filter($hook, $callback, $priority, $args);
    }
    function remove_filter(string $hook, mixed $callback, int $priority = 10): bool
    {
        foreach (UsersScreenWorld::$hooks[$hook] ?? [] as $i => $hooked) {
            if ($hooked === [$callback, $priority]) {
                unset(UsersScreenWorld::$hooks[$hook][$i]);
                return true;
            }
        }
        return false;
    }
    function get_userdata(int $id): WP_User|false
    {
        return UsersScreenWorld::$users[$id] ?? false;
    }
    function get_user_meta(int $id, string $key, bool $single = false): string
    {
        return UsersScreenWorld::$meta[$id][$key] ?? '';
    }
    function current_user_can(string $capability): bool
    {
        return UsersScreenWorld::$mayManage;
    }
    function esc_attr(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
    function esc_html(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
    function esc_url(string $url): string
    {
        return htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
    }
    function admin_url(string $path): string
    {
        return 'https://bcc.test/wp-admin/' . $path;
    }
    function get_edit_user_link(int $id): string
    {
        return admin_url('user-edit.php?user_id=' . $id);
    }
    function sanitize_text_field(mixed $text): string
    {
        return is_scalar($text) ? trim(strip_tags((string) $text)) : '';
    }
    function sanitize_key(string $key): string
    {
        return (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower($key));
    }
    function number_format_i18n(int $number): string
    {
        return number_format($number);
    }
    function wp_date(string $format, int $time): string
    {
        return (new DateTimeImmutable('@' . $time))->setTimezone(new DateTimeZone('America/Chicago'))->format($format);
    }
    function wp_roles(): object
    {
        return (object) ['role_names' => ['administrator' => 'Administrator', 'editor' => 'Editor', 'subscriber' => 'Subscriber']];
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

namespace BCC\Trust\Core\Repositories {
    final class UsersScreenRepository
    {
        public const ADMINISTRATORS = 'administrators';
        public const WAITING        = 'waiting';
        public const SUSPENDED      = 'suspended';
        public const BANNED         = 'banned';
        public const KINDS          = [self::ADMINISTRATORS, self::WAITING, self::SUSPENDED, self::BANNED];

        /** @return array<string, int>|null */
        public static function counts(): ?array
        {
            \UsersScreenWorld::$reads[] = 'counts';
            return \UsersScreenWorld::$counts;
        }

        /**
         * @param list<int> $userIds
         * @return array<int, array{suspended: bool, last_login: string|null}>|null
         */
        public static function states(array $userIds): ?array
        {
            \UsersScreenWorld::$reads[] = 'states ' . implode(',', array_unique($userIds));
            return \UsersScreenWorld::$states;
        }

        public static function kindSql(string $kind): string
        {
            return "kind({$kind})";
        }

        public static function searchSql(string $term): string
        {
            return "search({$term})";
        }
    }

    final class MemberBanRepository
    {
        /**
         * @param list<int> $userIds
         * @return list<int>
         */
        public function bannedAmong(array $userIds): array
        {
            \UsersScreenWorld::$reads[] = 'bans ' . implode(',', array_unique($userIds));
            return \UsersScreenWorld::$banned ?? throw new \BCC\Trust\Core\Exceptions\RepositoryException('ban read failed');
        }
    }
}
