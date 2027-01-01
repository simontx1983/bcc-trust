<?php
/**
 * Stubs for ContentReportBellTest. Subprocess-only.
 *
 * $GLOBALS['__crb']:
 *   admins    list<int>       accounts with the administrator role
 *   capable   list<int>       accounts that may open the reports queue
 *   filed     int|null        the reporter's reports in 24 hours; null = the read fails
 *   unread    list<int>|null  administrators with an unread bell about the thing; null = the read fails
 *   comments  list<int>       act ids that are comments
 *   throws    bool            get_users() throws
 *   primed    list<list<int>> each cache_users() call
 *   hooks     list<array{string, callable, int, int}>  each add_action() call
 *
 * $GLOBALS['__bcc_mna']['bell_write_throws_for'] int  the bell for this member throws
 */

declare(strict_types=1);

namespace BCC\Core\PeepSo {
    final class PeepSoNotificationWriter
    {
        /** @return array{ok: bool} */
        public static function addNotification(int $from, int $to, string $message, string $type, int $moduleId, int $externalId, int $actId): array
        {
            if (($GLOBALS['__bcc_mna']['bell_write_throws_for'] ?? 0) === $to) {
                throw new \RuntimeException('simulated');
            }
            $GLOBALS['__bcc_mna']['bells'][] = ['to' => $to, 'from' => $from, 'type' => $type, 'external_id' => $externalId, 'act_id' => $actId, 'message' => $message];

            return ['ok' => true];
        }
    }
}

namespace {
    require_once __DIR__ . '/mention-audience-stubs.php';

    /** @return list<string> */
    function get_users(array $args = []): array
    {
        if (!empty($GLOBALS['__crb']['throws'])) {
            throw new \RuntimeException('simulated');
        }

        return ($args['role'] ?? '') === 'administrator' ? array_map('strval', $GLOBALS['__crb']['admins']) : [];
    }

    function user_can(int $userId, string $capability): bool
    {
        return $capability === 'manage_options' && in_array($userId, $GLOBALS['__crb']['capable'], true);
    }

    /** @param list<int> $ids */
    function cache_users(array $ids): void
    {
        $GLOBALS['__crb']['primed'][] = $ids;
    }

    function add_action(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): bool
    {
        $GLOBALS['__crb']['hooks'][] = [$hook, $callback, $priority, $acceptedArgs];

        return true;
    }

    if (!function_exists('current_time')) {
        function current_time(string $type): string
        {
            return gmdate('Y-m-d H:i:s');
        }
    }

    final class ReportBellWpdb
    {
        public string $prefix = 'wp_';
        public string $posts = 'wp_posts';
        public string $last_error = '';
        /** @var list<object> */
        public array $last_result = [];

        public function prepare(string $sql, mixed ...$args): string
        {
            return vsprintf(str_replace('%s', "'%s'", $sql), $args);
        }

        public function query(string $sql): int|false
        {
            $answer = str_contains($sql, 'content_reports') ? $GLOBALS['__crb']['filed'] : $GLOBALS['__crb']['unread'];
            if ($answer === null) {
                $this->last_error = 'simulated';

                return false;
            }
            $this->last_result = is_int($answer)
                ? [(object) ['n' => (string) $answer]]
                : array_map(static fn (int $id): object => (object) ['not_user_id' => (string) $id], $answer);

            return count($this->last_result);
        }

        public function get_row(string $sql): ?object
        {
            preg_match('/a\.act_id = (\d+)/', $sql, $m);

            return in_array((int) ($m[1] ?? 0), $GLOBALS['__crb']['comments'], true) ? (object) ['act_id' => $m[1]] : null;
        }
    }
}
