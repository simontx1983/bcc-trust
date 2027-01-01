<?php

declare(strict_types=1);

/**
 * WordPress for RetentionLimitsIntegrationTest, on the real wp_users and
 * wp_usermeta. Load only in a separate process.
 */

final class RetentionHalt extends \Exception
{
}

final class WP_User
{
    /** @param list<string> $roles */
    public function __construct(public int $ID, public string $user_email, public string $user_registered, public array $roles)
    {
    }
}

final class WP_CLI
{
    /** @var list<string> */
    public static array $out = [];

    public static function log(string $m): void { self::$out[] = $m; }
    public static function success(string $m): void { self::$out[] = $m; }
    public static function error(string $m, bool $exit = true): void { self::$out[] = $m; }
    public static function halt(int $code): never { throw new RetentionHalt('halt', $code); }
}

function get_userdata(int $userId): WP_User|false
{
    global $wpdb;
    $row = $wpdb->get_row($wpdb->prepare('SELECT user_email, user_registered FROM wp_users WHERE ID = %d', $userId));

    return $row === null ? false : new WP_User($userId, (string) $row->user_email, (string) $row->user_registered, $GLOBALS['__roles'][$userId] ?? ['subscriber']);
}

function user_can(int $userId, string $capability): bool
{
    return in_array('administrator', $GLOBALS['__roles'][$userId] ?? [], true) || in_array($userId, $GLOBALS['__may_manage'] ?? [], true);
}

function get_user_meta(int $userId, string $key = '', bool $single = false): mixed
{
    global $wpdb;
    $all = [];
    foreach ($wpdb->get_results($wpdb->prepare('SELECT meta_key, meta_value FROM wp_usermeta WHERE user_id = %d ORDER BY umeta_id', $userId)) as $row) {
        $all[$row->meta_key][] = $row->meta_value;
    }
    if ($key === '') {
        return $all;
    }

    return $single ? ($all[$key][0] ?? '') : ($all[$key] ?? []);
}

function clean_user_cache(int $userId): void
{
}

function wp_delete_user(int $userId): bool
{
    global $wpdb;
    $GLOBALS['__deleted'][] = $userId;
    $wpdb->query($wpdb->prepare('DELETE FROM wp_usermeta WHERE user_id = %d', $userId));

    return (int) $wpdb->query($wpdb->prepare('DELETE FROM wp_users WHERE ID = %d', $userId)) === 1;
}

function delete_metadata(string $type, int $objectId, string $key, mixed $value = '', bool $deleteAll = false): bool
{
    global $wpdb;
    if ($type !== 'user' || $objectId !== 0 || !$deleteAll) {
        throw new \LogicException('not the call this test knows');
    }

    return (int) $wpdb->query($wpdb->prepare('DELETE FROM wp_usermeta WHERE meta_key = %s', $key)) > 0;
}
