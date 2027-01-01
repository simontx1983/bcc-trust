<?php
/**
 * User meta for the "18 or older, and the Terms" record: WordPress's writes
 * with the filters that can refuse one, several rows per key, and bcc-core's
 * reader with its copy per request, which a write of this request or `fresh`
 * goes past. Like the real one it answers "unknown" from five rows per key on.
 * Load it before account-prehijack-stubs.php, which supplies the rest
 * (requests, answers, locks, switches, throttle).
 *
 * $GLOBALS['__bcc_tc'] = [
 *   'db'        => [userId => [key => [values…]]],   the table
 *   'memo'      => what this request has read
 *   'fail_read' => bool   the next reads of the table answer nothing
 *   'fail_add'  => bool   writes of the record fail
 *   'filters'   => [hook => [callable…]]
 *   'user'      => int    the signed-in member
 * ]
 */

declare(strict_types=1);

namespace BCC\Core\Repositories {
    final class UserMetaRepository
    {
        /**
         * @param list<int> $userIds
         * @param list<string> $keys
         * @return array<int, array<string, list<string>>>|null
         */
        public static function valuesOrUnknown(array $userIds, array $keys, bool $fresh = false): ?array
        {
            [$id, $key] = [$userIds[0], $keys[0]];
            if (!$fresh && isset($GLOBALS['__bcc_tc']['memo'][$id][$key])) {
                return [$id => $GLOBALS['__bcc_tc']['memo'][$id]];
            }
            if (!empty($GLOBALS['__bcc_tc']['fail_read'])) {
                return null;
            }
            $values = [$key => $GLOBALS['__bcc_tc']['db'][$id][$key] ?? []];
            if (count($values[$key]) >= 5) {
                return null;
            }
            if (!$fresh) {
                $GLOBALS['__bcc_tc']['memo'][$id] = $values;
            }

            return [$id => $values];
        }
    }
}

namespace {
final class WP_Error
{
    public function __construct(private string $code = '', private string $message = '')
    {
    }

    public function get_error_code(): string
    {
        return $this->code;
    }
}

function add_filter(string $hook, callable $fn, int $priority = 10, int $args = 1): bool
{
    $GLOBALS['__bcc_tc']['filters'][$hook][] = $fn;
    $GLOBALS['__bcc_tc']['priorities'][$hook][] = $priority;

    return true;
}

/** @param mixed ...$args */
function bcc_tc_refused(string $hook, ...$args): bool
{
    $check = null;
    foreach ($GLOBALS['__bcc_tc']['filters'][$hook] ?? [] as $fn) {
        $check = $fn($check, ...array_slice($args, 0, 2));
    }

    return $check !== null;
}

/** @param mixed $value */
function add_user_meta(int $userId, string $key, $value, bool $unique = false): int|false
{
    if (bcc_tc_refused('add_user_metadata', $userId, $key)) {
        return false;
    }
    $GLOBALS['__bcc_tc']['db'][$userId][$key][] = $value;
    unset($GLOBALS['__bcc_tc']['memo'][$userId]);

    return 1;
}

/** @param mixed $value */
function update_user_meta(int $userId, string $key, $value): int|bool
{
    if (bcc_tc_refused('update_user_metadata', $userId, $key)
        || (!empty($GLOBALS['__bcc_tc']['fail_add']) && $key === '_bcc_terms_confirmation')
    ) {
        return false;
    }
    $GLOBALS['__bcc_tc']['db'][$userId][$key] = [$value];
    unset($GLOBALS['__bcc_tc']['memo'][$userId]);

    return true;
}

function get_user_meta(int $userId, string $key = '', bool $single = false): mixed
{
    return $GLOBALS['__bcc_tc']['db'][$userId][$key][0] ?? $GLOBALS['__bcc_ph']['meta'][$userId][$key] ?? '';
}

function delete_user_meta(int $userId, string $key): bool
{
    if (bcc_tc_refused('delete_user_metadata', $userId, $key)) {
        return false;
    }
    unset($GLOBALS['__bcc_tc']['db'][$userId][$key], $GLOBALS['__bcc_tc']['memo'][$userId]);

    return true;
}

function get_current_user_id(): int
{
    return $GLOBALS['__bcc_tc']['user'] ?? 0;
}

/** Only what createAccount() needs: the account's own meta, then meta_input. */
function wp_insert_user(array $data): int
{
    $id = 900 + count($GLOBALS['__bcc_tc']['db']);
    $GLOBALS['__bcc_tc']['db'][$id] = ['nickname' => ['new']];
    foreach ((array) ($data['meta_input'] ?? []) as $key => $value) {
        update_user_meta($id, (string) $key, $value);
    }

    return $id;
}
}
