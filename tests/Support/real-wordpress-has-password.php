<?php
/**
 * Child process of WordPressHasPasswordRecordTest: boots a REAL WordPress core
 * (no plugins) on a throwaway database, runs the account sequences, and prints
 * what the has-a-password record holds as JSON on the last line.
 *
 * Environment: BCC_TEST_WP_ROOT (a WordPress directory, read only),
 * BCC_TEST_WP_DB (a database that may be dropped and refilled),
 * BCC_TEST_DB_HOST / _PORT / _USER / _PASS.
 */

declare(strict_types=1);

require __DIR__ . '/real-wordpress-boot.php';

use BCC\Trust\Core\Services\AccountRecoveryService as Recovery;
use BCC\Trust\Core\Services\UserLifecycleService;

// The hook the plugin registers for a set password.
$lifecycle = (new ReflectionClass(UserLifecycleService::class))->newInstanceWithoutConstructor();
add_action('wp_set_password', [$lifecycle, 'onPasswordSet'], 10, 2);

global $wpdb;
$rows = static fn (int $id): array => array_map(
    static fn ($r) => (string) $r->meta_value,
    $wpdb->get_results($wpdb->prepare("SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s ORDER BY umeta_id", $id, Recovery::META_HAS_PASSWORD))
);
$read = static fn (int $id): array => ['rows' => $rows($id), 'has' => Recovery::hasPassword($id)];
$make = static function (string $label, bool $chosen) use ($read): int {
    $id = Recovery::createAccount([
        'user_login' => $label . '-' . uniqid(), 'user_email' => $label . uniqid() . '@example.test',
        'user_pass'  => wp_generate_password(32), 'role' => 'subscriber', 'meta_input' => ['bcc_handle' => $label],
    ], $chosen);
    if (is_wp_error($id)) {
        throw new RuntimeException($id->get_error_message());
    }

    return (int) $id;
};

$out = ['wp' => get_bloginfo('version')];

// The routes. Wallet, Google, X and GitHub sign-ups all create with a random password.
foreach (['password' => true, 'wallet' => false, 'google_or_x' => false, 'github' => false] as $label => $chosen) {
    $id = $make($label, $chosen);
    $created = $read($id);
    wp_set_password('a-password-the-member-set', $id);
    $out['created'][$label] = $created;
    $out['after_set_password'][$label] = $read($id);
}

// Each way a password is set later.
foreach ([
    'wp_set_password'     => static fn (int $id) => wp_set_password('p-one-1234', $id),
    'wp_update_user'      => static fn (int $id) => wp_update_user(['ID' => $id, 'user_pass' => 'p-two-1234']),
    'reset_password'      => static fn (int $id) => reset_password(get_userdata($id), 'p-three-1234'),
    'mark_has_password'   => static fn (int $id) => Recovery::markHasPassword($id),
] as $label => $set) {
    $id = $make('later', false);
    $set($id);
    $out['later'][$label] = $read($id);
}

// An existing member made the OLD way: a wallet-style sign-up through core's own
// path with the record in meta_input (the second row behind core's '1').
$old = wp_insert_user(['user_login' => 'old-' . uniqid(), 'user_email' => 'old' . uniqid() . '@example.test',
    'user_pass' => wp_generate_password(32), 'role' => 'subscriber', 'meta_input' => [Recovery::META_HAS_PASSWORD => '0']]);
$out['old_member_before'] = $read((int) $old);
wp_update_user(['ID' => (int) $old, 'user_pass' => 'now-they-set-one']);
$out['old_member_after'] = $read((int) $old);

echo "\nRESULT:" . json_encode($out) . "\n";
