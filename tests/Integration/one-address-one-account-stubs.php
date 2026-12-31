<?php
/**
 * For OneAddressOneAccountIntegrationTest (its own process): WordPress's user
 * functions over the real wp_users and wp_usermeta. email_exists() and the
 * two writers tell the test when they run, so it can act as the other request.
 */

declare(strict_types=1);

use BCC\Trust\Tests\Integration\OneAddressOneAccountIntegrationTest as Test;

if (!class_exists('WP_User', false)) {
    class WP_User
    {
        public function __construct(public int $ID = 0, public string $user_email = '')
        {
        }
    }
}
if (!class_exists('WP_Error', false)) {
    class WP_Error
    {
        public function __construct(private string $code = '', private string $message = '')
        {
        }

        public function get_error_code(): string
        {
            return $this->code;
        }
    }
}

if (!function_exists('is_wp_error')) {
    function is_wp_error(mixed $thing): bool
    {
        return $thing instanceof WP_Error;
    }
}
if (!function_exists('is_email')) {
    function is_email(string $email): string|false
    {
        return str_contains($email, '@') ? $email : false;
    }
}
if (!function_exists('add_filter')) {
    function add_filter(string $name, mixed $fn, int $priority = 10, int $args = 1): bool
    {
        return true;
    }
}
if (!function_exists('remove_filter')) {
    function remove_filter(string $name, mixed $fn, int $priority = 10): bool
    {
        return true;
    }
}

function email_exists(string $email): int|false
{
    global $wpdb;
    $id = (int) $wpdb->get_var($wpdb->prepare('SELECT ID FROM wp_users WHERE user_email = %s LIMIT 1', $email));
    (Test::$meanwhile['look'] ?? static fn () => null)();

    return $id > 0 ? $id : false;
}

function get_userdata(int $userId): WP_User|false
{
    global $wpdb;
    $email = $wpdb->get_var($wpdb->prepare('SELECT user_email FROM wp_users WHERE ID = %d', $userId));

    return $email === null ? false : new WP_User($userId, (string) $email);
}

/** @param array<string, mixed> $data */
function wp_update_user(array $data): int|WP_Error
{
    global $wpdb;
    (Test::$meanwhile['write'] ?? static fn () => null)();
    $wpdb->update('wp_users', ['user_email' => $data['user_email']], ['ID' => $data['ID']]);

    return (int) $data['ID'];
}

/** @param array<string, mixed> $data */
function wp_insert_user(array $data): int|WP_Error
{
    global $wpdb;
    if (email_exists((string) $data['user_email']) !== false) {
        return new WP_Error('existing_user_email');
    }
    (Test::$meanwhile['write'] ?? static fn () => null)();
    $wpdb->insert('wp_users', ['user_login' => $data['user_login'], 'user_email' => $data['user_email']]);

    return (int) $wpdb->insert_id;
}

if (!function_exists('get_user_meta')) {
    function get_user_meta(int $userId, string $key = '', bool $single = false): mixed
    {
        global $wpdb;
        $rows = $wpdb->get_col($wpdb->prepare('SELECT meta_value FROM wp_usermeta WHERE user_id = %d AND meta_key = %s ORDER BY umeta_id', $userId, $key));

        return $single ? ($rows[0] ?? '') : $rows;
    }
}
if (!function_exists('delete_user_meta')) {
    function delete_user_meta(int $userId, string $key): bool
    {
        global $wpdb;

        return (int) $wpdb->query($wpdb->prepare('DELETE FROM wp_usermeta WHERE user_id = %d AND meta_key = %s', $userId, $key)) > 0;
    }
}
if (!function_exists('update_user_meta')) {
    function update_user_meta(int $userId, string $key, mixed $value): bool
    {
        global $wpdb;
        delete_user_meta($userId, $key);

        return (bool) $wpdb->insert('wp_usermeta', ['user_id' => $userId, 'meta_key' => $key, 'meta_value' => (string) $value]);
    }
}
