<?php
/**
 * Boots a REAL WordPress core (no plugins) on a throwaway database, for the
 * child processes of the WordPress* integration tests, with the classes of
 * bcc-trust and of the bcc-core checked out next to it. Not for the suite's own
 * process: its bootstrap already owns ABSPATH.
 *
 * Environment: BCC_TEST_WP_ROOT (a WordPress directory, read only),
 * BCC_TEST_WP_DB (a database that may be dropped and refilled),
 * BCC_TEST_DB_HOST / _PORT / _USER / _PASS.
 */

declare(strict_types=1);

$root = rtrim((string) getenv('BCC_TEST_WP_ROOT'), '/\\') . '/';
$name = (string) getenv('BCC_TEST_WP_DB');
$host = (getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1') . ':' . (getenv('BCC_TEST_DB_PORT') ?: '3306');
$user = getenv('BCC_TEST_DB_USER') ?: 'root';
$pass = getenv('BCC_TEST_DB_PASS') ?: 'root';
if ($name === '' || !is_file($root . 'wp-settings.php')) {
    fwrite(STDERR, "no WordPress core or database named\n");
    exit(2);
}

// Start from an empty database: the sequences below need a clean one.
[$h, $p] = explode(':', $host);
$link = new mysqli($h, $user, $pass, '', (int) $p);
$link->query('DROP DATABASE IF EXISTS `' . $link->real_escape_string($name) . '`');
$link->query('CREATE DATABASE `' . $link->real_escape_string($name) . '`');
$link->close();

$content = sys_get_temp_dir() . '/bcc-wp-content-' . getmypid();
@mkdir($content . '/plugins', 0777, true);
@mkdir($content . '/mu-plugins', 0777, true);

define('DB_NAME', $name);
define('DB_USER', $user);
define('DB_PASSWORD', $pass);
define('DB_HOST', $host);
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');
foreach (['AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT'] as $k) {
    define($k, 'test-' . $k);
}
$table_prefix = 'wp_';
define('WP_CONTENT_DIR', $content);
define('WP_CONTENT_URL', 'http://wp.test/wp-content');
define('WP_DEBUG', false);
define('WP_INSTALLING', true);
define('DISABLE_WP_CRON', true);
define('ABSPATH', $root);
$_SERVER['HTTP_HOST']   = 'wp.test';
$_SERVER['REQUEST_URI'] = '/';

require ABSPATH . 'wp-settings.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
wp_install('wp test', 'admin', 'admin@example.test', true, '', 'admin-password');

require dirname(__DIR__, 2) . '/vendor/autoload.php';
spl_autoload_register(static function (string $class): void {
    $file = dirname(__DIR__, 3) . '/bcc-core/src/' . str_replace('\\', '/', substr($class, 9)) . '.php';
    if (str_starts_with($class, 'BCC\\Core\\') && is_file($file)) {
        require $file;
    }
});
