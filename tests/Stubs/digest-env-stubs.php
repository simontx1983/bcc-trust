<?php

declare(strict_types=1);

/**
 * Environment for the digest unit tests (separate process only).
 *
 *   $GLOBALS['__dg_options']  array<string, mixed>       wp_options
 *   $GLOBALS['__dg_optins']   list<int>                  email_digest = 1 user ids
 *   $GLOBALS['__dg_unread']   array<int, list<object>>   unread rows per user
 *   $GLOBALS['__dg_users']    array<int, string>         user id => email
 *   $GLOBALS['__dg_banned']   list<int>                  PeepSo role 'ban'
 *   $GLOBALS['__dg_mail']     list<array{to: string, subject: string, body: string, headers: list<string>}>
 *   $GLOBALS['__dg_mail_ok']  bool                       wp_mail() return value
 *   $GLOBALS['__dg_cron']     array<string, int>         hook => next timestamp
 *
 *   F-618:
 *   $GLOBALS['__dg_ledger']   array<string, string>      'uid|window' => sent_at
 *   $GLOBALS['__dg_cache']    array<string, mixed>       object cache
 *   $GLOBALS['__dg_no_table'] bool                       digest_sends missing
 *   $GLOBALS['__dg_db_fail']  string                     SQL fragment to fail on
 *
 *   F-649 (the per-member opt-in re-read, bcc-core's probed user-meta read):
 *   $GLOBALS['__dg_gate_fail'] bool   a driver error: false, last_error set
 *   $GLOBALS['__dg_gate_bail'] bool   a bail before flush(): false, last_error
 *                                      untouched, last_result = the PREVIOUS query's rows
 */

$GLOBALS['__dg_options'] = [];
$GLOBALS['__dg_optins']  = [];
$GLOBALS['__dg_unread']  = [];
$GLOBALS['__dg_users']   = [];
$GLOBALS['__dg_banned']  = [];
$GLOBALS['__dg_mail']    = [];
$GLOBALS['__dg_mail_ok'] = true;
$GLOBALS['__dg_cron']    = [];
$GLOBALS['__dg_digest_prefs'] = [];
$GLOBALS['__dg_ledger']  = [];
$GLOBALS['__dg_cache']   = [];
$GLOBALS['__dg_no_table'] = false;
$GLOBALS['__dg_db_fail'] = '';
$GLOBALS['__dg_gate_fail'] = false;
$GLOBALS['__dg_gate_bail'] = false;

// F-649: the digest re-reads each member's opt-in through bcc-core's REAL
// probed user-meta read, so these suites load it before anything can
// autoload the get_user_meta()-backed double from tests/bootstrap.php — that
// double cannot express a failed or stale read. DigestFakeWpdb answers the
// read through the same wpdb double the other real-reader suites use.
require_once __DIR__ . '/../Support/UserMetaWpdb.php';
\BCC\Trust\Tests\Support\UserMetaWpdb::loadCore();

if (!defined('MINUTE_IN_SECONDS')) {
    define('MINUTE_IN_SECONDS', 60);
}
if (!defined('HOUR_IN_SECONDS')) {
    define('HOUR_IN_SECONDS', 3600);
}
if (!defined('DAY_IN_SECONDS')) {
    define('DAY_IN_SECONDS', 86400);
}
if (!defined('WEEK_IN_SECONDS')) {
    define('WEEK_IN_SECONDS', 604800);
}

if (!class_exists('WP_User', false)) {
    class WP_User
    {
        public int $ID = 0;
        public string $user_login = '';
        public string $user_email = '';
    }
}

if (!class_exists('WP_REST_Request', false)) {
    class WP_REST_Request
    {
        public function __construct(private array $params)
        {
        }

        public function get_param(string $key): mixed
        {
            return $this->params[$key] ?? null;
        }
    }
}

if (!class_exists('WP_REST_Response', false)) {
    class WP_REST_Response
    {
        public array $headers = [];

        public function __construct(mixed $data, public int $status)
        {
        }

        public function header(string $key, string $value): void
        {
            $this->headers[$key] = $value;
        }
    }
}

if (!function_exists('current_action')) {
    function current_action(): string|false
    {
        return false; // called directly, not by a hook
    }
}

if (!function_exists('add_filter')) {
    function add_filter(string $hook, callable $callback): void
    {
    }
}

if (!function_exists('esc_html')) {
    function esc_html(string $text): string
    {
        return htmlspecialchars($text);
    }
}

if (!class_exists('DigestFakeWpdb')) {
    final class DigestFakeWpdb
    {
        public string $prefix   = 'wp_';
        public string $usermeta = 'wp_usermeta';
        public string $options  = 'wp_options';
        public string $last_error = '';
        /** @var list<mixed> */
        private array $args = [];
        /** @var list<string> */
        public array $queries = [];

        /** F-649: answers the opt-in re-read, see userMetaRead(). */
        private \BCC\Trust\Tests\Support\UserMetaWpdb $userMeta;

        public function __construct()
        {
            $this->userMeta = new \BCC\Trust\Tests\Support\UserMetaWpdb();
        }

        public function prepare(string $sql, ...$args): string
        {
            $this->args = $args;
            $this->userMeta->prepare($sql, ...$args);
            return $sql;
        }

        /** @return list<string> */
        public function get_col(string $sql): array
        {
            $this->queries[] = $sql;

            // findUserIdsByMetaFlag: (metaKey, '1', afterUserId, limit)
            $after = (int) ($this->args[2] ?? 0);
            $limit = (int) ($this->args[3] ?? 0);
            $ids   = array_values(array_filter($GLOBALS['__dg_optins'], static fn (int $id) => $id > $after));
            if (str_contains($sql, 'SELECT DISTINCT user_id')) {
                $ids = array_values(array_unique($ids));
            }
            sort($ids);
            return array_map('strval', array_slice($ids, 0, $limit));
        }

        /** @var mixed */
        public $last_result = [];

        /**
         * F-649: bcc-core's user-meta read, answered from __dg_digest_prefs
         * by the same double the other real-reader suites use, so that the
         * two ways a wpdb read fails are modelled as wpdb fails them. On a
         * bail nothing on this object moves: `last_error` stays as the
         * probe cleared it and `last_result` still holds the previous
         * query's rows — the case a `last_error` check cannot see.
         */
        private function userMetaRead(string $sql): int|false
        {
            $this->userMeta->meta            = $GLOBALS['__dg_digest_prefs'] ?? [];
            $this->userMeta->failRead        = !empty($GLOBALS['__dg_gate_fail']);
            $this->userMeta->bailBeforeFlush = !empty($GLOBALS['__dg_gate_bail']);
            $result = $this->userMeta->query($sql);
            if ($this->userMeta->bailBeforeFlush) {
                return $result;
            }
            $this->last_error  = $this->userMeta->last_error;
            $this->last_result = $this->userMeta->last_result;
            return $result;
        }

        /**
         * F-296: NotificationRepository's block reads (query() + last_result).
         * No blocks in these digest tests.
         *
         * @return int|false
         */
        public function query(string $sql)
        {
            $this->queries[] = $sql;
            if (str_contains($sql, 'SELECT user_id, meta_key, meta_value') && str_contains($sql, 'FROM wp_usermeta')) {
                return $this->userMetaRead($sql);
            }
            $this->last_error  = '';
            $this->last_result = [];

            $fail = (string) ($GLOBALS['__dg_db_fail'] ?? '');
            if ($fail !== '' && str_contains($sql, $fail)) {
                $this->last_error = 'simulated failure';
                return false;
            }

            if (str_contains($sql, 'COUNT(*) AS n FROM wp_bcc_trust_digest_sends')) {
                $this->last_result = [(object) ['n' => count($GLOBALS['__dg_ledger'])]];
                return 1;
            }

            if (str_contains($sql, 'SHOW TABLES LIKE')) {
                $table = (string) ($this->args[0] ?? '');
                if (!empty($GLOBALS['__dg_no_table']) && str_contains($table, 'digest_sends')) {
                    return 0; // ran, listed nothing
                }
                $this->last_result = [(object) ['name' => $table]];
                return 1;
            }

            if (str_contains($sql, 'INSERT IGNORE INTO wp_bcc_trust_digest_sends')) {
                $key = (int) ($this->args[0] ?? 0) . '|' . (string) ($this->args[1] ?? '');
                if (isset($GLOBALS['__dg_ledger'][$key])) {
                    return 0; // PK collision == already sent
                }
                $GLOBALS['__dg_ledger'][$key] = (string) ($this->args[2] ?? '');
                return 1;
            }

            if (str_contains($sql, 'DELETE FROM wp_bcc_trust_digest_sends')) {
                $isAge = str_contains($sql, 'window_start < %s');
                $cutoff = $isAge ? (string) ($this->args[0] ?? '') : '';
                $limit  = (int) ($this->args[$isAge ? 1 : 0] ?? 0);
                $gone   = 0;
                $keys   = array_keys($GLOBALS['__dg_ledger']);
                if (!$isAge) {
                    sort($keys);
                }
                foreach ($keys as $key) {
                    if ($gone >= $limit) {
                        break;
                    }
                    $window = (string) substr((string) $key, strpos((string) $key, '|') + 1);
                    if ($isAge && $window >= $cutoff) {
                        continue;
                    }
                    unset($GLOBALS['__dg_ledger'][$key]);
                    $gone++;
                }
                return $gone;
            }

            // F-618 item 5. ⚠ This re-implements the WHERE clause in PHP,
            // so a mutation of the REAL SQL is invisible to the unit suite
            // (the same blind spot the cooldown's CAST had). The unit tests
            // using it pin the ORCHESTRATION; the statement itself is
            // pinned by DigestDuplicateSendIntegrationTest against MySQL
            // and MariaDB.
            if (str_contains($sql, 'SELECT DISTINCT user_id FROM wp_bcc_trust_digest_sends')) {
                $since = (string) ($this->args[0] ?? '');
                $ids   = array_map('intval', array_slice($this->args, 1));
                $hits  = [];
                foreach ($GLOBALS['__dg_ledger'] as $key => $sentAt) {
                    $uid = (int) explode('|', (string) $key, 2)[0];
                    if (!in_array($uid, $ids, true)) {
                        continue;
                    }
                    if ((string) $sentAt < $since) {
                        continue;
                    }
                    $hits[$uid] = true;
                }
                $this->last_result = array_map(
                    static fn (int $uid): object => (object) ['user_id' => $uid],
                    array_keys($hits)
                );
                return count($hits);
            }

            if (str_contains($sql, 'INSERT IGNORE INTO wp_options')) {
                $name = (string) ($this->args[0] ?? '');
                if (array_key_exists($name, $GLOBALS['__dg_options'])) {
                    return 0;
                }
                $GLOBALS['__dg_options'][$name] = (string) ($this->args[1] ?? '');
                return 1;
            }

            if (str_contains($sql, 'UPDATE wp_options SET option_value')) {
                $value     = (string) ($this->args[0] ?? '');
                $name      = (string) ($this->args[1] ?? '');
                $threshold = (int) ($this->args[2] ?? 0);
                if (!array_key_exists($name, $GLOBALS['__dg_options'])) {
                    return 0;
                }
                if ((int) $GLOBALS['__dg_options'][$name] > $threshold) {
                    return 0; // still inside the window
                }
                if ((string) $GLOBALS['__dg_options'][$name] === $value) {
                    return 0; // MySQL reports 0 changed rows for an identical write
                }
                $GLOBALS['__dg_options'][$name] = $value;
                return 1;
            }

            return 0;
        }

        /** @param array<string, mixed> $where */
        public function delete(string $table, array $where, array $formats = [])
        {
            if (str_contains($table, 'digest_sends')) {
                $key = (int) ($where['user_id'] ?? 0) . '|' . (string) ($where['window_start'] ?? '');
                if (!isset($GLOBALS['__dg_ledger'][$key])) {
                    return 0;
                }
                unset($GLOBALS['__dg_ledger'][$key]);
                return 1;
            }
            if (str_contains($table, 'options')) {
                $name = (string) ($where['option_name'] ?? '');
                if (!array_key_exists($name, $GLOBALS['__dg_options'])) {
                    return 0;
                }
                unset($GLOBALS['__dg_options'][$name]);
                return 1;
            }
            return 0;
        }

        /** @return list<object> */
        public function get_results(string $sql): array
        {
            $userId = (int) ($this->args[0] ?? 0);
            $limit  = (int) ($this->args[count($this->args) - 1] ?? 0);
            return array_slice($GLOBALS['__dg_unread'][$userId] ?? [], 0, $limit);
        }

        public function get_var(string $sql)
        {
            $fail = (string) ($GLOBALS['__dg_db_fail'] ?? '');
            if ($fail !== '' && str_contains($sql, $fail)) {
                $this->last_error = 'simulated failure';
                return null;
            }

            if (str_contains($sql, 'COUNT(*) FROM wp_bcc_trust_digest_sends')) {
                return (string) count($GLOBALS['__dg_ledger']);
            }

            if (str_contains($sql, 'SELECT option_value FROM wp_options')) {
                $name = (string) ($this->args[0] ?? '');
                return $GLOBALS['__dg_options'][$name] ?? null;
            }

            if (!empty($GLOBALS['__dg_count_fail'])) {
                $this->last_error = 'simulated read failure';
                return null;
            }
            return (string) count(str_contains($sql, 'COUNT(DISTINCT user_id)')
                ? array_unique($GLOBALS['__dg_optins'])
                : $GLOBALS['__dg_optins']);
        }
    }
}

if (!function_exists('get_option')) {
    function get_option(string $key, $default = false)
    {
        return array_key_exists($key, $GLOBALS['__dg_options']) ? $GLOBALS['__dg_options'][$key] : $default;
    }
}
if (!function_exists('update_option')) {
    function update_option(string $key, $value, $autoload = null): bool
    {
        $GLOBALS['__dg_options'][$key] = $value;
        return true;
    }
}
if (!function_exists('wp_timezone')) {
    function wp_timezone(): \DateTimeZone
    {
        return new \DateTimeZone('America/Chicago');
    }
}
if (!function_exists('get_userdata')) {
    function get_userdata(int $id)
    {
        if (!isset($GLOBALS['__dg_users'][$id])) {
            return false;
        }
        $u = new \WP_User();
        $u->ID = $id;
        $u->user_login = 'login' . $id;
        $u->user_email = $GLOBALS['__dg_users'][$id];
        return $u;
    }
}
if (!function_exists('get_user_meta')) {
    function get_user_meta(int $id, string $key = '', bool $single = false)
    {
        if ($key === 'bcc_handle') {
            return 'handle' . $id;
        }
        $values = $GLOBALS['__dg_digest_prefs'][$id][$key] ?? [];
        return $single ? ($values[0] ?? '') : $values;
    }
}
if (!function_exists('update_user_meta')) {
    function update_user_meta(int $id, string $key, string $value): bool
    {
        $values = $GLOBALS['__dg_digest_prefs'][$id][$key] ?? [];
        if (!empty($GLOBALS['__dg_preference_write_fails']) || array_values(array_unique($values)) === [$value]) {
            return false;
        }
        $GLOBALS['__dg_digest_prefs'][$id][$key] = array_fill(0, max(1, count($values)), $value);
        if ($key === 'bcc_notif_pref_email_digest' && $value === '0') {
            $GLOBALS['__dg_optins'] = array_values(array_filter($GLOBALS['__dg_optins'], static fn (int $candidate): bool => $candidate !== $id));
        }
        return true;
    }
}
if (!function_exists('wp_mail')) {
    /** @param list<string> $headers */
    function wp_mail(string $to, string $subject, string $body, $headers = []): bool
    {
        $GLOBALS['__dg_mail'][] = ['to' => $to, 'subject' => $subject, 'body' => $body, 'headers' => (array) $headers];
        if (isset($GLOBALS['__dg_after_mail'])) {
            ($GLOBALS['__dg_after_mail'])();
        }
        return $GLOBALS['__dg_mail_ok'];
    }
}
if (!function_exists('wp_strip_all_tags')) {
    function wp_strip_all_tags(string $s): string
    {
        return strip_tags($s);
    }
}
if (!function_exists('current_time')) {
    function current_time(string $type, bool $gmt = false)
    {
        return gmdate('Y-m-d H:i:s');
    }
}
if (!function_exists('wp_cache_get')) {
    function wp_cache_get(string $key, string $group = '', bool $force = false, &$found = null)
    {
        $found = array_key_exists($group . '|' . $key, $GLOBALS['__dg_cache']);
        return $found ? $GLOBALS['__dg_cache'][$group . '|' . $key] : false;
    }
}
if (!function_exists('wp_cache_set')) {
    function wp_cache_set(string $key, $value, string $group = '', int $expire = 0): bool
    {
        $GLOBALS['__dg_cache'][$group . '|' . $key] = $value;
        return true;
    }
}
if (!function_exists('wp_cache_delete')) {
    function wp_cache_delete(string $key, string $group = ''): bool
    {
        unset($GLOBALS['__dg_cache'][$group . '|' . $key]);
        return true;
    }
}
if (!function_exists('wp_using_ext_object_cache')) {
    function wp_using_ext_object_cache(): bool
    {
        return false;
    }
}
if (!function_exists('wp_schedule_single_event')) {
    function wp_schedule_single_event(int $ts, string $hook, array $args = [])
    {
        if (!empty($GLOBALS['__dg_enqueue_fail'])) {
            return false;
        }
        $GLOBALS['__dg_cron'][$hook] = $ts;
        return true;
    }
}
if (!function_exists('wp_salt')) {
    function wp_salt(string $scheme = 'auth'): string
    {
        return 'test-salt';
    }
}
if (!function_exists('rest_url')) {
    function rest_url(string $path = ''): string
    {
        return !empty($GLOBALS['__dg_query_url'])
            ? 'https://example.test/?rest_route=/' . ltrim($path, '/')
            : 'https://example.test/wp-json/' . ltrim($path, '/');
    }
}
if (!function_exists('add_query_arg')) {
    function add_query_arg(array $args, string $url): string
    {
        return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($args);
    }
}
if (!function_exists('home_url')) {
    function home_url(string $path = ''): string
    {
        return 'https://example.test' . $path;
    }
}
if (!function_exists('wp_next_scheduled')) {
    function wp_next_scheduled(string $hook, array $args = [])
    {
        return $GLOBALS['__dg_cron'][$hook] ?? false;
    }
}
if (!function_exists('wp_schedule_event')) {
    function wp_schedule_event(int $ts, string $recurrence, string $hook, array $args = []): bool
    {
        $GLOBALS['__dg_cron'][$hook] = $ts;
        return true;
    }
}
if (!function_exists('wp_clear_scheduled_hook')) {
    function wp_clear_scheduled_hook(string $hook, array $args = []): int
    {
        $had = isset($GLOBALS['__dg_cron'][$hook]);
        unset($GLOBALS['__dg_cron'][$hook]);
        return $had ? 1 : 0;
    }
}

if (!class_exists('PeepSoUser')) {
    final class PeepSoUser
    {
        private function __construct(private int $id)
        {
        }

        public static function get_instance(int $id): self
        {
            return new self($id);
        }

        public function get_user_role(): string
        {
            return in_array($this->id, $GLOBALS['__dg_banned'], true) ? 'ban' : 'member';
        }
    }
}
