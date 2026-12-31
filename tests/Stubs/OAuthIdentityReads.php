<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Stubs;

/**
 * The look-ups of OAuthIdentityRepository for a $wpdb double, over the
 * in-memory members of account-prehijack-stubs.php ($GLOBALS['__bcc_ph']):
 *   meta          who has a provider's sign-in link
 *   conn_holders  members whose connection carries the bound marker
 *   conn_rows     members with any active connection
 *   conn_former   the member who disconnected the account
 *   link_error    the read of the sign-in links fails
 *   conn_error    the reads of the connections fail
 *   conn_reads    counts the reads of the connections
 *   released      the former members whose disconnected row gave up the id
 *   release_error that write fails
 *
 * Every other statement goes to the double's own __call().
 */
trait OAuthIdentityReads
{
    public string $prefix = 'wp_';
    public string $users = 'wp_users';
    public string $usermeta = 'wp_usermeta';
    public string $last_error = '';
    /** @var list<object> */
    public array $last_result = [];

    /** @param mixed ...$args */
    public function prepare(string $sql, ...$args): string
    {
        return (string) preg_replace_callback(
            '/%[sdf]/',
            static function (array $m) use (&$args): string {
                $value = array_shift($args);
                return $m[0] === '%s' ? "'" . $value . "'" : (string) $value;
            },
            $sql
        );
    }

    public function query(string $sql): mixed
    {
        $world = &$GLOBALS['__bcc_ph'];
        if (str_contains($sql, 'FROM wp_users u')) {
            $error = !empty($world['link_error']);
            preg_match("/meta_key = '([^']*)'\s+AND m\.meta_value = '([^']*)'.*LIMIT (\d+)/s", $sql, $m);
            $ids = get_users(['meta_key' => $m[1], 'meta_value' => $m[2], 'orderby' => 'ID', 'number' => $m[3]]);
        } elseif (preg_match('/^\s*SELECT (v\.)?user_id\s+FROM \S*trust_user_verifications/', $sql) === 1) {
            $world['conn_reads'] = ($world['conn_reads'] ?? 0) + 1;
            $error = !empty($world['conn_error']);
            $ids   = $world[match (true) {
                str_contains($sql, 'JOIN')               => 'conn_holders',
                str_contains($sql, "status = 'revoked'") => 'conn_former',
                default                                  => 'conn_rows',
            }] ?? [];
        } elseif (preg_match('/^\s*UPDATE \S*trust_user_verifications\s+SET provider_id = NULL.*WHERE user_id = (\d+)/s', $sql, $m) === 1) {
            if (!empty($world['release_error'])) {
                $this->last_error = 'simulated write failure';
                return false;
            }
            $world['released'][] = (int) $m[1];
            return 1;
        } else {
            return $this->__call('query', [$sql]);
        }

        $this->last_error  = $error ? 'simulated read failure' : '';
        $this->last_result = $error ? [] : array_map(static fn ($id): object => (object) ['user_id' => (string) $id], $ids);
        return $error ? false : count($this->last_result);
    }
}
