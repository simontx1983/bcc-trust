<?php
/**
 * Child process of WordPressTermsConfirmationTest: the "18 or older, and the
 * Terms" record on a REAL WordPress core and database, with bcc-core's own
 * classes. Prints what it saw as JSON on the last line.
 */

declare(strict_types=1);

require __DIR__ . '/real-wordpress-boot.php';

use BCC\Trust\Core\REST\MyTermsConfirmationEndpoint;
use BCC\Trust\Core\Security\TermsConfirmationGate;
use BCC\Trust\Core\Services\AccountRecoveryService;
use BCC\Trust\Core\Services\TermsConfirmation;

const KEY = '_bcc_terms_confirmation';

global $wpdb;
$rows = static fn (int $id): array => $wpdb->get_results(
    $wpdb->prepare("SELECT umeta_id, meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s ORDER BY umeta_id", $id, KEY),
    ARRAY_A
);
$shown  = ['terms' => TermsConfirmation::TERMS_VERSIONS[0], 'privacy' => TermsConfirmation::PRIVACY_VERSIONS[0]];
$signUp = static fn (?array $shown): int|WP_Error => AccountRecoveryService::createAccount([
    'user_login' => 'm' . uniqid(), 'user_email' => 'm' . uniqid() . '@example.test', 'user_pass' => 'p-one-1234',
    'role' => 'subscriber', 'meta_input' => ['bcc_handle' => 'h'],
], true, $shown);
$member = static fn (): int => (int) wp_insert_user([
    'user_login' => 'old' . uniqid(), 'user_email' => 'old' . uniqid() . '@example.test', 'user_pass' => 'p', 'role' => 'subscriber',
]);
$only = static function (string ...$on): void {
    foreach ([TermsConfirmation::OPTION_SAVE, TermsConfirmation::OPTION_REQUIRE, TermsConfirmation::OPTION_ASK] as $option) {
        update_option($option, in_array($option, $on, true) ? '1' : '0');
    }
};
/** The database questions of one call, as [reads, writes]. */
$questions = static function (callable $work) use ($wpdb): array {
    $seen = [0, 0];
    $count = static function ($sql) use (&$seen) {
        preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)/i', (string) $sql) === 1 ? $seen[1]++ : $seen[0]++;

        return $sql;
    };
    add_filter('query', $count);
    $work();
    remove_filter('query', $count);

    return $seen;
};

TermsConfirmation::register();
TermsConfirmationGate::register();
add_action('rest_api_init', static function (): void {
    MyTermsConfirmationEndpoint::register();
    register_rest_route('bcc/v1', '/posts', ['methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => static fn () => ['posted' => true], 'allow_batch' => ['v1' => true]]);
    register_rest_route('bcc/v1', '/me/account', ['methods' => 'DELETE', 'permission_callback' => '__return_true', 'callback' => static fn () => ['deleted' => true]]);
});
$call = static function (string $method, string $route, ?string $json = null, array $form = [], array $query = []): array {
    $request = new WP_REST_Request($method, $route);
    if ($json !== null) {
        $request->set_header('Content-Type', 'application/json');
        $request->set_body($json);
    }
    $request->set_body_params($form);
    $request->set_query_params($query);
    $response = rest_do_request($request);
    $data     = $response->get_data();

    return [$response->get_status(), $data['error']['code'] ?? ''];
};
$out = ['wp' => get_bloginfo('version')];

// A sign-up.
$only(TermsConfirmation::OPTION_SAVE);
$signUp(null); // warm up
$out['sign_up_without'] = $questions(static fn () => $signUp(null));
$out['sign_up_with']    = $questions(static fn () => $signUp($shown));

$only(TermsConfirmation::OPTION_REQUIRE);
$users  = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users}");
$error  = $signUp(null);
$out['refused'] = [is_wp_error($error) ? $error->get_error_code() : 'made', (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users}") - $users];
$id     = $signUp($shown);
$stored = $rows((int) $id);
$out['record']  = [count($stored), json_decode($stored[0]['meta_value'] ?? '', true)[0] ?? null];

// Other code.
update_user_meta($id, KEY, 'x');
add_user_meta($id, KEY, 'x');
delete_user_meta($id, KEY);
delete_metadata('user', 0, KEY, '', true);
update_user_meta($id, '_BCC_terms_confirmation', 'x');
$out['after_other_code'] = $rows((int) $id) === $stored;

// An existing member.
$only(TermsConfirmation::OPTION_ASK);
$old = $member();
wp_set_current_user($old);
$out['asked_before'] = TermsConfirmation::isPending($old);
$out['held']         = $call('POST', '/bcc/v1/posts');
$out['held_in_other_letters'] = $call('POST', '/BCC/v1/Posts');
$out['delete_open']  = $call('DELETE', '/bcc/v1/me/account');
$batch = new WP_REST_Request('POST', '/batch/v1');
$batch->set_body_params(['requests' => [['method' => 'POST', 'path' => '/bcc/v1/posts']]]);
$out['held_in_a_batch'] = rest_do_request($batch)->get_data()['responses'][0]['status'] ?? null;

$versions = ['terms_version' => $shown['terms'], 'privacy_version' => $shown['privacy']];
$json     = static fn (mixed $tick): string => (string) json_encode(['age_and_terms_confirmed' => $tick] + $versions);
foreach (['text' => 'true', 'number' => 1, 'false' => false] as $what => $tick) {
    $out['not_a_tick'][$what] = $call('POST', '/bcc/v1/me/terms-confirmation', $json($tick));
}
$out['not_a_tick']['form']  = $call('POST', '/bcc/v1/me/terms-confirmation', null, ['age_and_terms_confirmed' => 'true'] + $versions);
$out['not_a_tick']['query'] = $call('POST', '/bcc/v1/me/terms-confirmation', null, [], ['age_and_terms_confirmed' => '1'] + $versions);
$out['nothing_saved'] = $rows($old) === [];
$out['answered']      = $call('POST', '/bcc/v1/me/terms-confirmation', $json(true));
$first                = $rows($old);
$out['answered_again'] = $call('POST', '/bcc/v1/me/terms-confirmation', $json(true));
$out['one_record']    = count($first) === 1 && $rows($old) === $first;
$out['free']          = $call('POST', '/bcc/v1/posts');

// Years later: seven yeses to earlier versions.
$many    = $member();
$earlier = array_map(static fn (int $month): array => [
    'age_18_or_older' => true, 'terms_version' => "2020-0{$month}-01", 'privacy_version' => '2020-01-01', 'confirmed_at' => '2020-01-01T00:00:00Z',
], range(1, 7));
$wpdb->insert($wpdb->usermeta, ['user_id' => $many, 'meta_key' => KEY, 'meta_value' => json_encode($earlier)]);
wp_set_current_user($many);
$out['many'] = [
    TermsConfirmation::isPending($many),
    $call('POST', '/bcc/v1/me/terms-confirmation', $json(true)),
    TermsConfirmation::isPending($many),
    count($rows($many)),
    array_column(json_decode($rows($many)[0]['meta_value'], true), 'terms_version'),
];
wp_set_current_user($old);

// The record can't be read: the table answers nothing.
$table = $wpdb->usermeta;
$wpdb->suppress_errors(true);
\BCC\Core\Repositories\UserMetaRepository::forget($old);
$wpdb->usermeta = $table . '_gone';
$out['unreadable'] = TermsConfirmation::isPending($old);
$wpdb->usermeta = $table;
$out['readable_again'] = TermsConfirmation::isPending($old);

// The account goes, and the record with it.
require_once ABSPATH . 'wp-admin/includes/user.php';
$out['deleted'] = [wp_delete_user($old), $rows($old)];

echo "\nRESULT:" . json_encode($out) . "\n";
