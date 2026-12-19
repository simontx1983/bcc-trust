<?php
/**
 * S2: doubles for `wp bcc-trust sessions revoke-all` (SessionsCommand) and
 * for JwtToken with unsafe signing keys (SessionKeysTest).
 *
 * SUBPROCESS ONLY: every definition here is guarded, so a suite that loaded
 * its own first would keep it, and the assertions below read this file's
 * recordings. Both suites run each test in its own process and require
 * this file from setUp().
 *
 * Recordings, in $GLOBALS['__bcc_s2']:
 *   - out:   every WP_CLI line, as [level, text];
 *   - log:   every Logger call, as [level, message, context];
 *   - audit: every AuditLogger row, as [action, target, meta, type, user];
 *   - steps: the destructive calls in the order they ran (cut-off,
 *            wordpress-sessions, application-passwords:<id>, push-delete).
 * Switches, in the same array:
 *   - admins:              user ids holding manage_options;
 *   - audit_fails:         logChecked() answers null;
 *   - sessions_survive:    destroy_all_for_all_users() deletes nothing;
 *   - app_password_fails:  user ids whose delete answers a WP_Error;
 *   - app_password_survive: user ids whose delete answers a count but
 *                          leaves the list (a write that did not land);
 *   - app_password_error_after_write: user ids whose list is emptied but
 *                          whose delete still answers a WP_Error;
 *   - app_password_throws: user ids whose delete throws S2StepFailure (a
 *                          hook on the deletion failing).
 *
 * SessionsWpdb wraps the token-state double (tests/Stubs/
 * token-state-wpdb-stubs.php: usermeta, the cut-off option) and adds the
 * push-subscriptions table as a row count, with its own switches
 * ($pushCountFails, $pushDeleteFailsAt = the 1-based batch that fails,
 * $pushArrivesAfterDelete = rows a device registers once a delete has run),
 * $cutOffWriteFails (the 1-based cut-off write that fails, as a statement
 * error) and an $afterQuery hook.
 */

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/token-state-wpdb-stubs.php';

    if (!class_exists('S2CliHalt', false)) {
        /** WP_CLI::halt(): stops the command, as exit() would. */
        final class S2CliHalt extends \RuntimeException
        {
        }
    }

    if (!class_exists('S2StepFailure', false)) {
        /**
         * What a step throws (app_password_throws). Not a \RuntimeException,
         * so a test catching it can never swallow a PHPUnit failure.
         */
        final class S2StepFailure extends \Exception
        {
        }
    }

    if (!class_exists('WP_CLI', false)) {
        final class WP_CLI
        {
            public static function log(string $m): void { $GLOBALS['__bcc_s2']['out'][] = ['log', $m]; }
            public static function success(string $m): void { $GLOBALS['__bcc_s2']['out'][] = ['success', $m]; }
            public static function warning(string $m): void { $GLOBALS['__bcc_s2']['out'][] = ['warning', $m]; }
            public static function error(string $m, bool $exit = true): void
            {
                $GLOBALS['__bcc_s2']['out'][] = ['error', $m];
                if ($exit) {
                    throw new \S2CliHalt($m, 1);
                }
            }
            public static function halt(int $code): void { throw new \S2CliHalt('halt', $code); }
        }
    }

    if (!class_exists('WP_Error', false)) {
        final class WP_Error
        {
            public function __construct(public string $code = '', public string $message = '')
            {
            }
        }
    }

    if (!class_exists('WP_Session_Tokens', false)) {
        final class WP_Session_Tokens
        {
            /** As WP_User_Meta_Session_Tokens::drop_sessions(): every member's row goes. */
            public static function destroy_all_for_all_users(): void
            {
                $GLOBALS['__bcc_s2']['steps'][] = 'wordpress-sessions';
                if (!empty($GLOBALS['__bcc_s2']['sessions_survive'])) {
                    return;
                }
                $db = $GLOBALS['wpdb']->inner;
                $db->rows = array_values(array_filter($db->rows, static fn (array $r): bool => $r['meta_key'] !== 'session_tokens'));
            }
        }
    }

    if (!class_exists('WP_Application_Passwords', false)) {
        final class WP_Application_Passwords
        {
            /**
             * As core: empties the member's list (the row stays, as a
             * serialised empty array) and answers how many it held.
             *
             * @return int|\WP_Error
             */
            public static function delete_all_application_passwords(int $userId)
            {
                $GLOBALS['__bcc_s2']['steps'][] = 'application-passwords:' . $userId;
                if (in_array($userId, $GLOBALS['__bcc_s2']['app_password_throws'] ?? [], true)) {
                    throw new \S2StepFailure('a hook on the deletion failed');
                }
                if (in_array($userId, $GLOBALS['__bcc_s2']['app_password_fails'] ?? [], true)) {
                    return new \WP_Error('db_error', 'Could not delete application passwords.');
                }
                $errorAfterWrite = in_array($userId, $GLOBALS['__bcc_s2']['app_password_error_after_write'] ?? [], true);
                $db      = $GLOBALS['wpdb']->inner;
                $count   = 0;
                $survive = in_array($userId, $GLOBALS['__bcc_s2']['app_password_survive'] ?? [], true);
                foreach ($db->rows as $i => $row) {
                    if ($row['user_id'] === $userId && $row['meta_key'] === '_application_passwords') {
                        $list  = maybe_unserialize((string) $row['meta_value']);
                        $count = is_array($list) ? count($list) : 0;
                        if (!$survive) {
                            $db->rows[$i]['meta_value'] = serialize([]);
                        }
                    }
                }
                return $errorAfterWrite ? new \WP_Error('db_error', 'Could not delete application passwords.') : $count;
            }
        }
    }

    if (!function_exists('get_userdata')) {
        /** @return object|false */
        function get_userdata(int $userId)
        {
            return $userId > 0 ? (object) ['ID' => $userId] : false;
        }
    }

    if (!function_exists('user_can')) {
        function user_can(int $userId, string $capability): bool
        {
            return $capability === 'manage_options' && in_array($userId, $GLOBALS['__bcc_s2']['admins'] ?? [], true);
        }
    }

    if (!class_exists('SessionsWpdb', false)) {
        /** The token-state double, plus the push-subscriptions table. */
        final class SessionsWpdb
        {
            public \TokenStateWpdb $inner;
            public string $prefix = 'wp_';
            public string $usermeta = 'wp_usermeta';
            public string $options = 'wp_options';
            public string $last_error = '';
            /** @var mixed */
            public $last_result = [];
            /** @var list<string> every statement, in order */
            public array $queries = [];

            public int $push = 0;
            public bool $pushCountFails = false;
            public int $pushDeleteFailsAt = 0;
            public int $pushArrivesAfterDelete = 0;
            private int $pushBatches = 0;
            /** The 1-based cut-off write that fails as a statement error; 0 = none. */
            public int $cutOffWriteFails = 0;
            private int $cutOffWrites = 0;
            /**
             * Runs after each usermeta / options statement with its SQL:
             * another writer changing a row between this statement and the
             * next (a cut-off lost before its read-back).
             *
             * @var (callable(string): void)|null
             */
            public $afterQuery = null;

            public function __construct()
            {
                $this->inner = new \TokenStateWpdb();
            }

            /** @param mixed ...$args */
            public function prepare(string $query, ...$args): string
            {
                return $this->inner->prepare($query, ...$args);
            }

            /** @return int|false */
            public function query(string $sql)
            {
                $this->queries[] = $sql;
                if (str_contains($sql, 'wp_bcc_push_subscriptions')) {
                    return $this->push($sql);
                }
                if (preg_match('/^\s*INSERT INTO wp_options/', $sql) === 1) {
                    $GLOBALS['__bcc_s2']['steps'][] = 'cut-off';
                    $this->cutOffWrites++;
                    if ($this->cutOffWrites === $this->cutOffWriteFails) {
                        // The inner double reads its mode by position: this statement's.
                        $this->inner->modes[count($this->inner->queries)] = 'error';
                    }
                }
                $result            = $this->inner->query($sql);
                $this->last_error  = $this->inner->last_error;
                $this->last_result = $this->inner->last_result;
                if (is_callable($this->afterQuery)) {
                    ($this->afterQuery)($sql);
                }
                return $result;
            }

            /** @return int|false */
            private function push(string $sql)
            {
                $this->last_error  = '';
                $this->last_result = [];
                if (str_starts_with(trim($sql), 'SELECT COUNT(*) AS n FROM wp_bcc_push_subscriptions')) {
                    if ($this->pushCountFails) {
                        $this->last_error = 'Lost connection to MySQL server during query';
                        return false;
                    }
                    $this->last_result = [(object) ['n' => (string) $this->push]];
                    return 1;
                }
                if (preg_match('/^\s*DELETE FROM wp_bcc_push_subscriptions ORDER BY id ASC LIMIT (\d+)$/', trim($sql), $m) === 1) {
                    $this->pushBatches++;
                    $GLOBALS['__bcc_s2']['steps'][] = 'push-delete';
                    if ($this->pushDeleteFailsAt === $this->pushBatches) {
                        $this->last_error = 'Lock wait timeout exceeded';
                        return false;
                    }
                    $deleted     = min($this->push, (int) $m[1]);
                    $this->push -= $deleted;
                    if ($deleted < (int) $m[1]) {
                        // The last batch: a device registers just after it.
                        $this->push += $this->pushArrivesAfterDelete;
                        $this->pushArrivesAfterDelete = 0;
                    }
                    return $deleted;
                }
                throw new \LogicException('SessionsWpdb: unrecognised push statement: ' . $sql);
            }
        }
    }
}

namespace BCC\Core\Log {
    if (!class_exists(Logger::class, false)) {
        final class Logger
        {
            /** @param array<string, mixed> $c */
            public static function error(string $m, array $c = []): void { $GLOBALS['__bcc_s2']['log'][] = ['error', $m, $c]; }
            /** @param array<string, mixed> $c */
            public static function warning(string $m, array $c = []): void { $GLOBALS['__bcc_s2']['log'][] = ['warning', $m, $c]; }
            /** @param array<string, mixed> $c */
            public static function info(string $m, array $c = []): void { $GLOBALS['__bcc_s2']['log'][] = ['info', $m, $c]; }
            /** @param array<string, mixed> $c */
            public static function audit(string $m, array $c = []): void { $GLOBALS['__bcc_s2']['log'][] = ['audit', $m, $c]; }
        }
    }
}

namespace BCC\Trust\Core\Security {
    if (!class_exists(AuditLogger::class, false)) {
        final class AuditLogger
        {
            /** @param array<string, mixed> $meta */
            public static function logChecked(string $action, ?int $targetId = null, array $meta = [], ?string $targetType = null, ?int $userId = null): ?int
            {
                if (!empty($GLOBALS['__bcc_s2']['audit_fails'])) {
                    return null;
                }
                $GLOBALS['__bcc_s2']['audit'][] = [$action, $targetId, $meta, $targetType, $userId];
                return count($GLOBALS['__bcc_s2']['audit']);
            }
        }
    }
}

// JwtToken's WordPress calls (unqualified, so these win in its namespace).
namespace BCC\Trust\Core\Support {
    if (!function_exists(__NAMESPACE__ . '\\wp_salt')) {
        function wp_salt(string $scheme = 'auth'): string
        {
            return 'sessions-test-fixed-secret-0123456789abcdef';
        }
        function home_url(string $path = '/'): string
        {
            return 'https://bcc.test/' . ltrim($path, '/');
        }
        /** @param mixed $data */
        function wp_json_encode($data, int $options = 0, int $depth = 512): string
        {
            return (string) json_encode($data, $options, $depth);
        }
        function wp_generate_uuid4(): string
        {
            return '00000000-0000-4000-8000-000000000001';
        }
        /** @return mixed */
        function get_user_meta(int $userId, string $key, bool $single = false)
        {
            return 0;
        }
    }
}
