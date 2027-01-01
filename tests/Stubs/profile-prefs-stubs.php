<?php
/**
 * Doubles for driving the real MyProfilePrefsEndpoint::patch() (F-97).
 *
 * Every write the endpoint can make is RECORDED in $GLOBALS['__bcc_prefs_writes']
 * as [kind, key, value]: user meta, the PeepSo profile row and the mentor
 * opt-in. "No write" is therefore an assertable claim, which is the whole
 * point of an all-or-nothing PATCH.
 *
 * Required from setUp() of a #[RunTestsInSeparateProcesses] class, never at
 * file scope: PHPUnit loads test files in the parent process too.
 *
 * PeepSoUser is NOT declared here. A test that needs PeepSo active requires
 * profile-prefs-peepso-stub.php, so "PeepSo missing" is the default.
 */

declare(strict_types=1);

namespace {
    // The default post audience comes from bcc-core's REAL reader, which reads
    // user meta through the double in user-meta-repository-double.php.
    require_once \BCC\Trust\Tests\Support\CoreSibling::require('src/Feed/PostVisibilityLevel.php');
    require_once \BCC\Trust\Tests\Support\CoreSibling::require('src/PeepSo/DefaultPostAudience.php');

    if (!function_exists('do_action')) {
        /** Recorded, so "the endpoint announced a change" is assertable. */
        function do_action(string $hook, mixed ...$args): void
        {
            $GLOBALS['__bcc_prefs_actions'][] = [$hook, ...$args];
        }
    }

    /**
     * Every recorded write goes through here (M1 fault injection). When
     * $GLOBALS['__bcc_prefs_fail_on'] is N, the Nth write fails the way a
     * real DB error does: $wpdb->last_error is set and nothing is persisted.
     *
     * @param array{0: string, 1: string, 2: mixed} $write
     */
    function bcc_prefs_write(array $write): void
    {
        $GLOBALS['__bcc_prefs_write_count'] = ($GLOBALS['__bcc_prefs_write_count'] ?? 0) + 1;
        if ($GLOBALS['__bcc_prefs_write_count'] === ($GLOBALS['__bcc_prefs_fail_on'] ?? 0)) {
            $GLOBALS['wpdb']->last_error = 'Deadlock found when trying to get lock (simulated)';
            return;
        }
        $GLOBALS['__bcc_prefs_writes'][] = $write;
    }

    // The checked-write signal the endpoint reads (M1).
    $GLOBALS['wpdb'] = new class {
        public string $last_error = '';

        public string $prefix = 'wp_';

        /**
         * One statement on PeepSo's member row: all of its columns or none.
         *
         * @param array<string, mixed>          $data
         * @param array<string, mixed>          $where
         * @param list<string>|string|null      $format
         * @param list<string>|string|null      $whereFormat
         * @return int|false
         */
        public function update(string $table, array $data, array $where, $format = null, $whereFormat = null)
        {
            if ($table !== 'wp_peepso_users' || $where !== ['usr_id' => $GLOBALS['__bcc_prefs_user']]) {
                throw new \LogicException('not the member\'s own row: ' . $table);
            }
            $this->last_error = '';
            if (($GLOBALS['__bcc_prefs_lose_update'] ?? false) === true) {
                return false; // lost without an error text, as when the connection is gone
            }
            \bcc_prefs_write(['peepso', 'usr_profile_acc', $data['usr_profile_acc']]);
            if ($this->last_error !== '') {
                return false;
            }
            $GLOBALS['__bcc_prefs_profile_acc'] = $data['usr_profile_acc'];
            if (isset($data['usr_role'])) {
                $GLOBALS['__bcc_prefs_role'] = $data['usr_role'];
            }

            return 1;
        }
    };

    if (!class_exists('WP_REST_Request', false)) {
        class WP_REST_Request
        {
            /** @param array<string, mixed> $params */
            public function __construct(private array $params = [])
            {
            }

            /** @return mixed */
            public function get_param(string $key)
            {
                return $this->params[$key] ?? null;
            }
        }
    }

    if (!class_exists('WP_REST_Response', false)) {
        class WP_REST_Response
        {
            /** @var array<string, string> */
            public array $headers = [];

            /** @param mixed $data */
            public function __construct(private $data = null, private int $status = 200)
            {
            }

            /** @return mixed */
            public function get_data()
            {
                return $this->data;
            }

            public function get_status(): int
            {
                return $this->status;
            }

            public function header(string $key, string $value, bool $replace = true): void
            {
                $this->headers[$key] = $value;
            }
        }
    }
}

namespace BCC\Trust\Core\REST {
    if (!function_exists(__NAMESPACE__ . '\get_current_user_id')) {
        function get_current_user_id(): int
        {
            return (int) ($GLOBALS['__bcc_prefs_user'] ?? 0);
        }
    }

    if (!function_exists(__NAMESPACE__ . '\get_user_meta')) {
        /** @return mixed */
        function get_user_meta(int $userId, string $key = '', bool $single = false)
        {
            $value = $GLOBALS['__bcc_prefs_meta'][$userId][$key] ?? '';

            // ⚠⚠ AN ARRAY IS RETURNED SERIALIZED, as the database holds it.
            // WordPress stores an array meta value through maybe_serialize(),
            // and since F-610 the per-Hall hide list is read through the
            // guarded reader, which sees raw column text. Returning the array
            // itself made the repository double stringify it to '' -- it keeps
            // only scalars -- so every stored-hide-list case read as empty and
            // the assertions proved nothing.
            //
            // Scalars pass through untouched, which is every other key here.
            return is_array($value) ? serialize($value) : $value;
        }
    }

    if (!function_exists(__NAMESPACE__ . '\update_user_meta')) {
        /** @param mixed $value */
        function update_user_meta(int $userId, string $key, $value): bool
        {
            // Like WordPress: an UNCHANGED value is not written and returns
            // false, which is NOT an error (M1 must not read it as one).
            // Like wpdb::query(), which flush()es last_error on every
            // statement: update_metadata() always runs at least one, so a
            // failed write before this one leaves no error behind it.
            $GLOBALS['wpdb']->last_error = '';
            if (($GLOBALS['__bcc_prefs_meta'][$userId][$key] ?? null) === $value) {
                return false;
            }
            \bcc_prefs_write(['meta', $key, $value]);
            if ($GLOBALS['wpdb']->last_error !== '') {
                return false;
            }
            $GLOBALS['__bcc_prefs_meta'][$userId][$key] = $value;

            return true;
        }
    }
}

namespace BCC\Trust\Core\Services {
    // F-333: HandleService::nextChangeAt() (profile-prefs `handle_next_change_at`)
    // reads the cooldown meta from this namespace; same store as above.
    if (!function_exists(__NAMESPACE__ . '\get_user_meta')) {
        /** @return mixed */
        function get_user_meta(int $userId, string $key = '', bool $single = false)
        {
            return $GLOBALS['__bcc_prefs_meta'][$userId][$key] ?? '';
        }
    }
}

namespace BCC\Trust\Core\Support {
    // ⚠ F-341: /me/profile-prefs now reads and writes the §K2 flags through
    // PrivacySettings, which lives in THIS namespace — so its unqualified
    // meta calls resolve here, not in BCC\Trust\Core\REST. Without these
    // shims the whole suite fatals with "Call to undefined function".
    //
    // Deliberately backed by the SAME `__bcc_prefs_meta` fixture as the
    // REST-namespace pair above, so a PrivacySettings write (e.g.
    // `bcc_privacy_reviews_hidden`) lands where this suite already looks
    // and the two namespaces cannot disagree about stored state.
    if (!function_exists(__NAMESPACE__ . '\get_user_meta')) {
        /** @return mixed */
        function get_user_meta(int $userId, string $key = '', bool $single = false)
        {
            unset($single);

            $value = $GLOBALS['__bcc_prefs_meta'][$userId][$key] ?? '';

            // ⚠⚠ AN ARRAY IS RETURNED SERIALIZED, as the database holds it.
            // WordPress stores an array meta value through maybe_serialize(),
            // and since F-610 the per-Hall hide list is read through the
            // guarded reader, which sees raw column text. Returning the array
            // itself made the repository double stringify it to '' -- it keeps
            // only scalars -- so every stored-hide-list case read as empty and
            // the assertions proved nothing.
            //
            // Scalars pass through untouched, which is every other key here.
            return is_array($value) ? serialize($value) : $value;
        }
    }

    if (!function_exists(__NAMESPACE__ . '\update_user_meta')) {
        /** @param mixed $value */
        function update_user_meta(int $userId, string $key, $value): bool
        {
            // Same semantics as the REST shim: an UNCHANGED value is not
            // written and returns false, which is NOT an error — DbWriteCheck
            // must not read it as one.
            // Like wpdb::query(), which flush()es last_error on every
            // statement: update_metadata() always runs at least one, so a
            // failed write before this one leaves no error behind it.
            $GLOBALS['wpdb']->last_error = '';
            if (($GLOBALS['__bcc_prefs_meta'][$userId][$key] ?? null) === $value) {
                return false;
            }
            \bcc_prefs_write(['meta', $key, $value]);
            if ($GLOBALS['wpdb']->last_error !== '') {
                return false;
            }
            $GLOBALS['__bcc_prefs_meta'][$userId][$key] = $value;

            return true;
        }
    }

    // ⚠ F-270: the groups switch reads through ProfileAccess, whose gate
    // resolves the §F-02 exemption FOR THE VIEWER BEING SERVED -- so both
    // of these are now reachable from this namespace. Neither existed
    // here in any namespace, so the call fatalled rather than answering.
    //
    // Modelled on profile-section-visibility-stubs.php, which carries the
    // same pair for the same reason. Minimal on purpose: NO request user
    // and NO admin, so no suite gains a privileged viewer it did not
    // already have. A suite that wants one shadows these itself.
    if (!function_exists(__NAMESPACE__ . '\get_current_user_id')) {
        function get_current_user_id(): int
        {
            return 0;
        }
    }

    if (!function_exists(__NAMESPACE__ . '\user_can')) {
        /** @param mixed $user */
        function user_can($user, string $capability, ...$args): bool
        {
            unset($user, $capability, $args);

            return false;
        }
    }

    if (!function_exists(__NAMESPACE__ . '\get_option')) {
        /**
         * @param  mixed $default
         * @return mixed
         */
        function get_option(string $key, $default = false)
        {
            // F-519: a suite may set an option (the F-257 fold's done-marker)
            // in `__bcc_prefs_options` and see which were read in
            // `__bcc_prefs_option_reads`. An empty store returns $default,
            // as before.
            $GLOBALS['__bcc_prefs_option_reads'][] = $key;

            return $GLOBALS['__bcc_prefs_options'][$key] ?? $default;
        }
    }
}

namespace BCC\Core\Security {
    // MyProfilePrefsEndpoint::patch takes the per-account 'me_write' bucket
    // (F-134) before validating; these tests are about atomicity, so it
    // always allows. Guarded, and declared before the endpoint class loads.
    if (!class_exists(Throttle::class, false)) {
        final class Throttle
        {
            public static function allow(string $action, int $limit = 10, int $window = 60, ?string $key = null): bool
            {
                return true;
            }
        }
    }
}

namespace BCC\Core\Log {
    // M1: a failed write is logged; record it instead.
    if (!class_exists(Logger::class, false)) {
        final class Logger
        {
            /** @param array<string, mixed> $context */
            public static function error(string $message, array $context = []): void
            {
                $GLOBALS['__bcc_prefs_logs'][] = [$message, $context];
                // Core's logger reads an option, and wpdb clears the last
                // error with every query.
                $GLOBALS['wpdb']->last_error = '';
            }
        }
    }
}
