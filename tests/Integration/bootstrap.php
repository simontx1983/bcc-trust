<?php
/**
 * Integration-test bootstrap.
 *
 * Connects to a real MySQL and (re)creates a THROWAWAY `bcc_test` database from
 * scratch on every run — it never touches the dev `local` DB. Tests in a process
 * of their own load this file again; they get the same state from a master copy
 * (PreparedDatabase, which also uses `bcc_test_master`). Installs the BCC
 * schema via the real installer functions (with a thin dbDelta + Logger stub)
 * and exposes a mysqli-backed $wpdb shim as the global $wpdb, so repositories
 * run their genuine SQL against a genuine database.
 *
 * Connection is env-driven (CI sets these to a service container); the defaults
 * point at Local-by-Flywheel's MySQL.
 *
 *   BCC_TEST_DB_HOST  (default 127.0.0.1)
 *   BCC_TEST_DB_PORT  (default 10005)
 *   BCC_TEST_DB_USER  (default root)
 *   BCC_TEST_DB_PASS  (default root)
 *   BCC_TEST_DB_NAME  (default bcc_test)
 */

declare(strict_types=1);

use BCC\Trust\Tests\Integration\MysqliWpdb;
use BCC\Trust\Tests\Integration\PreparedConnection;
use BCC\Trust\Tests\Integration\PreparedDatabase;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/MysqliWpdb.php';
require_once __DIR__ . '/PreparedDatabase.php';

// WP core row-format constants for `$wpdb->get_results()`.
//
// ⚠ ADDED FOR S9b, AND THEY CLOSE A REAL FIDELITY GAP. A dozen production
// repositories pass `ARRAY_A`, and `SHOW CREATE TABLE` is read as `ARRAY_N`.
// `MysqliWpdb::get_results()` took only `$sql` until now, and PHP silently
// IGNORES a surplus argument to a user-defined method — so those calls were
// not erroring, they were quietly getting objects here and arrays in
// production. The double now honours the argument, and these are the names
// it is passed by. WordPress's own values are these exact strings.
if (!defined('OBJECT')) {
    define('OBJECT', 'OBJECT');
}
if (!defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}
if (!defined('ARRAY_N')) {
    define('ARRAY_N', 'ARRAY_N');
}

// Point ABSPATH at a tiny stub tree so the schema installers'
// `require_once ABSPATH . 'wp-admin/includes/upgrade.php'` resolves to an empty
// file (dbDelta is stubbed below) instead of pulling in WordPress core.
if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/wp-stubs/');
}

// WP core time constants. Some production classes use these in CONSTANT
// EXPRESSIONS (e.g. TableRegistry::EXISTS_CACHE_TTL = HOUR_IN_SECONDS), which
// PHP resolves lazily at first class use — so a missing one is not a load
// error, it is a fatal thrown from whichever test first touches that class.
// Same values as wp-includes/default-constants.php.
if (!defined('MINUTE_IN_SECONDS')) {
    define('MINUTE_IN_SECONDS', 60);
    define('HOUR_IN_SECONDS', 60 * MINUTE_IN_SECONDS);
    define('DAY_IN_SECONDS', 24 * HOUR_IN_SECONDS);
    define('WEEK_IN_SECONDS', 7 * DAY_IN_SECONDS);
    define('MONTH_IN_SECONDS', 30 * DAY_IN_SECONDS);
    define('YEAR_IN_SECONDS', 365 * DAY_IN_SECONDS);
}

// bcc-trust.php defines these; the harness does not load it. Same values.
// Opening the owner's card needs them, whichever suite does it.
foreach (['BCC_DISPUTES_MAX_PER_PAGE' => 3, 'BCC_DISPUTES_REPORTER_MAX_ACTIVE' => 5] as $name => $value) {
    if (!defined($name)) {
        define($name, $value);
    }
}
unset($name, $value);

// ── Connect + recreate the throwaway DB ─────────────────────────────────────

$host = getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('BCC_TEST_DB_PORT') ?: 10005);
$user = getenv('BCC_TEST_DB_USER') ?: 'root';
$pass = getenv('BCC_TEST_DB_PASS') ?: 'root';
$name = getenv('BCC_TEST_DB_NAME') ?: 'bcc_test';

mysqli_report(MYSQLI_REPORT_OFF);
$conn = @new PreparedConnection($host, $user, $pass, '', $port);
if ($conn->connect_errno !== 0) {
    fwrite(STDERR, "\n[integration] Cannot reach MySQL at {$host}:{$port} — is the DB running?\n");
    fwrite(STDERR, '[integration] ' . mysqli_connect_error() . "\n");
    exit(1);
}

// Guard: refuse to run against an obviously-real DB name.
if (in_array(strtolower($name), ['local', 'wordpress', 'production', 'prod'], true)) {
    fwrite(STDERR, "\n[integration] Refusing to use database '{$name}' — set BCC_TEST_DB_NAME to a throwaway.\n");
    exit(1);
}

if (!PreparedDatabase::restore($conn, $name)) {
    $conn->query("DROP DATABASE IF EXISTS `{$name}`");
    if (!$conn->query("CREATE DATABASE `{$name}` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")) {
        fwrite(STDERR, "\n[integration] Cannot create test DB: " . $conn->error . "\n");
        exit(1);
    }
}
$conn->select_db($name);

// ── $wpdb shim + minimal WP stubs the schema installers need ────────────────

$GLOBALS['wpdb'] = new MysqliWpdb($conn, 'wp_');

// Real schema installers call dbDelta() + Logger. Stub both: dbDelta just runs
// the CREATE TABLE through the shim; Logger no-ops.
if (!function_exists('dbDelta')) {
    /** @param string|array<int,string> $queries */
    function dbDelta($queries): array
    {
        global $wpdb;
        foreach ((array) $queries as $sql) {
            $wpdb->query($sql);
            if ($wpdb->last_error !== '') {
                fwrite(STDERR, "[integration] schema error: {$wpdb->last_error}\n");
            }
        }
        return [];
    }
}
// RECORDING stub, not a silent one. Several repository behaviours are only
// observable through the log — a guarded read that failed returns the same
// empty shape a successful empty read does, and the ERROR line is the whole
// difference. A no-op Logger makes that untestable.
if (!class_exists('BCC\\Core\\Log\\Logger')) {
    eval('namespace BCC\\Core\\Log; final class Logger {
        /** @var list<array{level: string, message: string, context: array<string,mixed>}> */
        public static array $lines = [];
        public static function reset(): void { self::$lines = []; }
        public static function info(string $m, array $c = []): void { self::$lines[] = ["level" => "info", "message" => $m, "context" => $c]; }
        public static function warning(string $m, array $c = []): void { self::$lines[] = ["level" => "warning", "message" => $m, "context" => $c]; }
        public static function error(string $m, array $c = []): void { self::$lines[] = ["level" => "error", "message" => $m, "context" => $c]; }
        public static function audit(string $m, array $c = []): void { self::$lines[] = ["level" => "audit", "message" => $m, "context" => $c]; }
    }');
}

// ── Capability shim ──────────────────────────────────────────────────────
//
// bcc-core's REAL Permissions::is_admin() is `current_user_can('manage_options')`
// and nothing here defined that function, so any integration test reaching
// it died with "Call to undefined function" — a fatal, not an assertion.
//
// ⚠ It arrived via §F-02: the posts gate asks
// ProfileAccess::viewerIsExemptFromVisibility() on every feed and blog read,
// so a capability check that used to be reached only by admin-screen tests is
// now on the hot read path of the whole suite. The shim belongs in the
// bootstrap rather than in one test's stubs for exactly that reason.
//
// Default FALSE — a test that wants the admin path says so by listing the
// capability. Defaulting true would silently exempt every integration test
// from every capability gate, which is the shape of bug that makes a suite
// prove the opposite of what it claims.
if (!function_exists('current_user_can')) {
    /**
     * @param mixed ...$args Extra object-id args WP allows; ignored here.
     */
    function current_user_can(string $capability, ...$args): bool
    {
        unset($args);
        $caps = $GLOBALS['__bcc_test_caps'] ?? [];

        return is_array($caps) && in_array($capability, $caps, true);
    }
}

// Minimal WP option + sanitizer stubs used by schema migrations + repositories.
if (!function_exists('get_option')) {
    /** @param mixed $default @return mixed */
    function get_option(string $key, $default = false)
    {
        // Round-trips update_option (an empty store still returns $default,
        // so this stays backward-compatible with tests that never set it).
        return $GLOBALS['__bcc_test_options'][$key] ?? $default;
    }
    /** @param mixed $value */
    function update_option(string $key, $value, $autoload = null): bool
    {
        // ── MODELLING A POISONED PERSISTENT OBJECT CACHE ────────────────
        // When `__bcc_test_options_frozen` is set, the write REPORTS SUCCESS
        // and the subsequent read still returns the old value. That is not a
        // contrived shape: it is exactly what a stale `redis-cache` drop-in
        // does to `update_option`/`get_option`, and it is the one failure
        // mode a "did the write stick?" re-read exists to catch. Without a
        // way to reproduce it, that re-read is untested code.
        if (!empty($GLOBALS['__bcc_test_options_frozen'])) {
            return true;
        }

        $GLOBALS['__bcc_test_options'][$key] = $value;
        return true;
    }
    /** @param mixed $value */
    function add_option(string $key, $value = '', $deprecated = '', $autoload = 'yes'): bool
    {
        if (!isset($GLOBALS['__bcc_test_options'][$key])) {
            $GLOBALS['__bcc_test_options'][$key] = $value;
        }
        return true;
    }

    /**
     * ⚠ DELIBERATELY WRITES THROUGH TO THE REAL `wp_options` TABLE.
     *
     * The other three stubs above are array-backed, but this bootstrap also
     * creates a genuine `wp_options` (see the rate-limiter note below), and
     * the scanner-schema drop migration reads the option NAMES it sweeps
     * straight out of `{$wpdb->options}` with a LIKE, then deletes each one
     * through `delete_option()`. An array-only stub would let that sweep
     * report success while every row it was meant to remove stayed in the
     * table — the sweep would be structurally untestable.
     *
     * So this deletes from both representations, which is also the only way
     * the two cannot disagree. Nothing called `delete_option()` in the
     * integration suite before this, so there is no prior behaviour to change.
     *
     * @see bcc_trust_drop_scanner_schema()
     */
    function delete_option(string $key): bool
    {
        $existed = isset($GLOBALS['__bcc_test_options'][$key]);
        unset($GLOBALS['__bcc_test_options'][$key]);

        global $wpdb;
        // NOT `instanceof wpdb` - the integration harness runs on the
        // MysqliWpdb double, which is deliberately not a subclass.
        if (is_object($wpdb) && isset($wpdb->options)) {
            $deleted = $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name = %s",
                $key
            ));
            if (is_int($deleted) && $deleted > 0) {
                return true;
            }
        }

        return $existed;
    }
    // ── PR 7.2: the i18n surface an operator-facing service reaches for ──
    //
    // `DiscoveryScanProgress` builds the sentence that tells an operator
    // whether a chain scan is finished, so its wording is under test — and
    // wording goes through WordPress's translation functions. These are
    // identity/format shims, not translations: the integration harness has
    // no text domain and none is wanted, the assertions are about WHICH
    // sentence is chosen.
    if (!function_exists('__')) {
        function __(string $text, string $domain = 'default'): string
        {
            return $text;
        }
    }
    if (!function_exists('_n')) {
        function _n(string $single, string $plural, int $number, string $domain = 'default'): string
        {
            return $number === 1 ? $single : $plural;
        }
    }
    if (!function_exists('number_format_i18n')) {
        function number_format_i18n(float $number, int $decimals = 0): string
        {
            return number_format($number, $decimals);
        }
    }
    if (!function_exists('esc_html')) {
        function esc_html(string $text): string
        {
            return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        }
    }

    function sanitize_text_field(string $s): string
    {
        return trim((string) preg_replace('/[\r\n\t]+/', ' ', $s));
    }
    function sanitize_textarea_field(string $s): string
    {
        return trim($s);
    }
}

// Guarded on its OWN name rather than riding the get_option() block above:
// that block is skipped wholesale once get_option exists, which would leave
// this undefined, and it would redeclare this one if the reverse happened.
if (!function_exists('esc_url_raw')) {
    /**
     * Enough of WP's URL sanitiser for repository writes to run: strip
     * control characters and pass the rest through. CollectionRepository
     * runs image_url through this before persisting.
     */
    function esc_url_raw(string $url): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]/', '', $url));
    }
}

if (!function_exists('absint')) {
    /** @param mixed $v */
    function absint($v): int
    {
        return abs((int) $v);
    }
}

// Guarded on its own name, as esc_url_raw() above is.
if (!function_exists('content_url')) {
    /**
     * The content directory's URL, matching this harness's
     * `https://example.test` origin.
     *
     * ⚠⚠ PageCoverUrl REBASES a stored cover URL onto this value and
     * refuses anything whose path does not sit under its PATH, so the
     * `/wp-content` segment is load-bearing: a bare origin here would
     * make the rule refuse every cover (it fails closed when the content
     * path is empty) and a cover test would pass for the wrong reason.
     */
    function content_url(string $path = ''): string
    {
        $base = 'https://example.test/wp-content';

        return $path === '' ? $base : $base . '/' . ltrim($path, '/');
    }
}

// ── Admin-view shims ────────────────────────────────────────────────────
//
// Enough of WP's escaping and admin-form helpers for an ADMIN VIEW to be
// rendered under the integration harness. Added for
// DiscoveryScanPanelControlIntegrationTest, which exists because the panel's
// control branch had NO render coverage at all: PR 7.2 verified
// DiscoveryScanProgress::actionLabel() as a pure function, and the label it
// returned never reached the screen. Asserting on a view's real output is
// the only thing that would have caught that.
//
// ⚠ These deliberately mirror WP's ESCAPING BEHAVIOUR, not just its
// signatures. A shim that returned its input unchanged would let an
// escaping regression pass here and fail in production.
if (!function_exists('esc_html__')) {
    function esc_html__(string $text, string $domain = 'default'): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('esc_attr')) {
    function esc_attr(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('esc_url')) {
    function esc_url(string $url): string
    {
        return htmlspecialchars(esc_url_raw($url), ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('admin_url')) {
    function admin_url(string $path = ''): string
    {
        return 'https://example.test/wp-admin/' . ltrim($path, '/');
    }
}

// ── Cron / async-dispatch shims ─────────────────────────────────────────
//
// bcc-core's AsyncDispatcher falls back to `wp_schedule_single_event()` when
// Action Scheduler is absent, which it is here. Without these the discovery
// MAINTENANCE SWEEP fatals the moment it tries to re-dispatch a run — and
// the test that proves the sweep can never CREATE a run has to be able to
// run the sweep.
//
// ⚠ RECORDED, NOT SWALLOWED. A shim that returned true and forgot would let
// "nothing was dispatched" pass vacuously. `$GLOBALS['bcc_scheduled']` is
// the list a test asserts on.
if (!isset($GLOBALS['bcc_scheduled'])) {
    $GLOBALS['bcc_scheduled'] = [];
}

if (!function_exists('wp_schedule_single_event')) {
    /** @param array<int, mixed> $args */
    function wp_schedule_single_event(int $timestamp, string $hook, array $args = [], bool $wpError = false): bool
    {
        $GLOBALS['bcc_scheduled'][] = ['hook' => $hook, 'args' => $args, 'ts' => $timestamp];

        return true;
    }
}

// ⚠ NO `wp_next_scheduled()` SHIM HERE, DELIBERATELY.
// DiscoveryMaintenanceCronIntegrationTest defines its own cron functions over
// a real `wp_options` cron array, and a bootstrap-level definition wins on
// load order — which silently broke four of its tests. A shim that only ONE
// test needs does not belong in the shared bootstrap; this file provides the
// single function bcc-core's AsyncDispatcher falls back to, and nothing more.
if (!function_exists('wp_nonce_field')) {
    /**
     * ⚠ Emits a field whose NAME matches WP's, so a test can assert the
     * form carries a nonce. It is not a real nonce and proves nothing about
     * nonce verification — that is DiscoveryScanActions' own coverage.
     */
    function wp_nonce_field(string $action = '-1', string $name = '_wpnonce', bool $referer = true, bool $display = true): string
    {
        $field = '<input type="hidden" name="' . esc_attr($name) . '" value="test-nonce-' . md5($action) . '">';

        if ($display) {
            echo $field;
        }

        return $field;
    }
}

// Plugin config constants (vote weights, fraud thresholds, cleanup horizons,
// tiers, scoring) some repos read in their constructor. The aggregator is a
// pure set of define()s.
require_once dirname(__DIR__, 2) . '/includes/config.php';

// current_time('mysql') is used by some repositories (e.g. VoteRepository).
//
// The 'Y-m-d' arm is not decoration: ChainCheckpointRepository stamps
// `cu_budget_reset_at` (a DATE column) with current_time('Y-m-d', true) and
// then compares the stored value back against it to decide whether the daily
// CU counter has rolled over. Returning a full datetime here made that
// comparison NEVER match, so every increment looked like a new day.
if (!function_exists('current_time')) {
    /**
     * `$gmt` is `int|bool` as in core WordPress: strict-typed callers
     * (RankPendingRepository::resolve passes `true`) TypeError against an
     * `int`-only stub.
     *
     * @return string|int
     */
    function current_time(string $type, int|bool $gmt = 0)
    {
        // F-87: opt-in site UTC offset (seconds), the way core applies
        // gmt_offset — PHP's default zone stays UTC, as WordPress pins it,
        // and only the "site-local" answers move. Unset = 0, so every suite
        // written before it sees the same values as before.
        $offset = $gmt ? 0 : (int) ($GLOBALS['__bcc_test_site_utc_offset'] ?? 0);
        if ($type === 'timestamp' || $type === 'U') {
            return time() + ($type === 'timestamp' ? $offset : 0);
        }
        if ($type === 'Y-m-d') {
            return $offset !== 0 ? gmdate('Y-m-d', time() + $offset) : ($gmt ? gmdate('Y-m-d') : date('Y-m-d'));
        }
        return $offset !== 0
            ? gmdate('Y-m-d H:i:s', time() + $offset)
            : ($gmt ? gmdate('Y-m-d H:i:s') : date('Y-m-d H:i:s'));
    }
}

// F-181: CollectionRepository's controllable clock (namespaced time() /
// current_time(); a pass-through until a test sets __bcc_collection_clock).
// ⚠ It MUST be declared here, before any test runs: PHP binds an unqualified
// call site to the namespaced or the global function ONCE per process, on its
// first execution. Required from a test's setUp(), it is silently ignored
// whenever an earlier test in the same process already ran upsert().
require_once __DIR__ . '/collection-clock-stubs.php';

// Used by ChainCheckpointRepository when it re-encodes the bounded block
// progression history.
if (!function_exists('wp_json_encode')) {
    /**
     * @param  mixed $data
     * @return string|false
     */
    function wp_json_encode($data, int $options = 0, int $depth = 512)
    {
        return json_encode($data, $options, $depth);
    }
}

// WP_Error + is_wp_error, added for PR 5b.
//
// bcc-core's SafeHttpClient returns a WP_Error rather than throwing when a
// request is refused — including its SSRF guard, which rejects a private or
// reserved IP before opening any socket. A test that points a fetcher at
// 127.0.0.1 to prove "a provider call WAS attempted" therefore needs this
// class to exist, or it fails with a missing-class error that looks like a
// production bug and is not one.
if (!class_exists('WP_Error')) {
    class WP_Error
    {
        /** @var array<string, list<string>> */
        private array $errors = [];

        /** @var mixed */
        private $data;

        /** @param mixed $data */
        public function __construct(string $code = '', string $message = '', $data = null)
        {
            $this->data = $data;
            if ($code !== '') {
                $this->errors[$code][] = $message;
            }
        }

        /** @return mixed */
        public function get_error_data(string $code = '')
        {
            return $this->data;
        }

        public function get_error_code(): string
        {
            $codes = array_keys($this->errors);

            return $codes === [] ? '' : (string) $codes[0];
        }

        public function get_error_message(string $code = ''): string
        {
            $code = $code !== '' ? $code : $this->get_error_code();

            return $this->errors[$code][0] ?? '';
        }
    }
}

if (!function_exists('is_wp_error')) {
    /** @param mixed $thing */
    function is_wp_error($thing): bool
    {
        return $thing instanceof \WP_Error;
    }
}

// Post-meta shims, added for PR 5b: holder-gate configuration lives
// entirely in post meta, so GatedGroupRepository cannot run without them.
//
// These read and write the REAL `wp_postmeta` table rather than an
// in-memory array. That is the whole point of this suite: an array-backed
// stub would return whatever the fixture queued regardless of what the
// repair actually wrote, so "the gate meta was updated" would be a claim
// about the stub. Here it is a claim about MySQL.
if (!function_exists('get_post_meta')) {
    /**
     * @return mixed Single value when $single, else a list.
     */
    function get_post_meta(int $postId, string $key = '', bool $single = false)
    {
        $wpdb = $GLOBALS['wpdb'];

        $values = $wpdb->get_col($wpdb->prepare(
            "SELECT meta_value FROM `{$wpdb->postmeta}` WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC",
            $postId,
            $key
        ));

        if ($single) {
            // WP returns '' (not null) for a missing key — callers cast to
            // int/string and rely on that, so the shim must match.
            return $values === [] ? '' : (string) $values[0];
        }

        return array_map('strval', $values);
    }
}

if (!function_exists('update_post_meta')) {
    /**
     * @param  mixed $value
     * @return bool
     */
    function update_post_meta(int $postId, string $key, $value): bool
    {
        $wpdb = $GLOBALS['wpdb'];

        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT meta_id FROM `{$wpdb->postmeta}` WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1",
            $postId,
            $key
        ));

        if ($existing === null) {
            return $wpdb->query($wpdb->prepare(
                "INSERT INTO `{$wpdb->postmeta}` (post_id, meta_key, meta_value) VALUES (%d, %s, %s)",
                $postId,
                $key,
                (string) $value
            )) !== false;
        }

        return $wpdb->query($wpdb->prepare(
            "UPDATE `{$wpdb->postmeta}` SET meta_value = %s WHERE meta_id = %d",
            (string) $value,
            (int) $existing
        )) !== false;
    }
}

if (!function_exists('update_meta_cache')) {
    /**
     * No-op: `get_post_meta()` above always reads the database, so there is
     * no cache for a batch warm-up to fill. Declared because
     * GatedGroupRepository::findManyByGroupIds() calls it unconditionally.
     *
     * @param  int[] $objectIds
     * @return array<int, mixed>
     */
    function update_meta_cache(string $metaType, array $objectIds): array
    {
        return [];
    }
}

// Filter shim. ChainRepository::ttl() runs its cache TTL through
// `bcc_chains_cache_ttl` on EVERY cached read, so getActive() cannot execute
// at all without this. Pass-through (no filters registered) — which is also
// what a stock WP install does, so the TTL under test is the real default.
if (!function_exists('apply_filters')) {
    /**
     * @param  mixed $value
     * @param  mixed ...$args
     * @return mixed
     */
    function apply_filters(string $hook, $value, ...$args)
    {
        return $value;
    }
}

// Object-cache stubs — repositories bump §5 generation counters via
// wp_cache_* after a write commits (e.g. NftHoldingsRepository::ingestBatch →
// bumpWalletGeneration). A tiny in-memory store keeps those functional so the
// write path doesn't fatal. Read paths under test query MySQL directly, so
// this cache never masks real DB state.
if (!function_exists('wp_cache_get')) {
    $GLOBALS['__bcc_test_object_cache'] = [];

    // NOTE: `$key` is `int|string`, matching WordPress. It is NOT merely
    // `string`: object ids are passed as integers throughout core and by
    // BCC callers (`wp_cache_delete($postId, 'post_meta')`), so a
    // string-only shim is STRICTER than the thing it stands in for — it
    // would TypeError on a call that works perfectly in production, which
    // is a test-harness bug masquerading as a code bug.
    /**
     * @param int|string $key
     * @param bool $found
     * @return mixed
     */
    function wp_cache_get($key, string $group = '', bool $force = false, &$found = null)
    {
        $hit   = isset($GLOBALS['__bcc_test_object_cache'][$group][$key]);
        $found = $hit;
        return $hit ? $GLOBALS['__bcc_test_object_cache'][$group][$key] : false;
    }
    /**
     * @param int|string $key
     * @param mixed      $value
     */
    function wp_cache_set($key, $value, string $group = '', int $expire = 0): bool
    {
        $GLOBALS['__bcc_test_object_cache'][$group][$key] = $value;
        return true;
    }
    /**
     * @param int|string $key
     * @param mixed      $value
     */
    function wp_cache_add($key, $value, string $group = '', int $expire = 0): bool
    {
        // ⚠ Injectable write failure. A real external object cache can refuse
        // a write (backend down, memory pressure, connection reset), and the
        // production fallbacks that exist for exactly that are otherwise
        // UNREACHABLE from a test: with the honest stub below, wp_cache_add
        // only fails when the key already exists, in which case wp_cache_incr
        // succeeds and the transient branch never runs.
        //
        // Default is off, so every existing suite takes the same path it took
        // before this hook existed.
        if (!empty($GLOBALS['__bcc_test_object_cache_write_fails'])) {
            return false;
        }
        if (isset($GLOBALS['__bcc_test_object_cache'][$group][$key])) {
            return false;
        }
        $GLOBALS['__bcc_test_object_cache'][$group][$key] = $value;
        return true;
    }
    /** @param int|string $key */
    function wp_cache_delete($key, string $group = ''): bool
    {
        unset($GLOBALS['__bcc_test_object_cache'][$group][$key]);
        return true;
    }
    /**
     * @param  int|string $key
     * @return int|false
     */
    function wp_cache_incr($key, int $offset = 1, string $group = '')
    {
        if (!empty($GLOBALS['__bcc_test_object_cache_write_fails'])) {
            return false;   // see wp_cache_add() for why this hook exists
        }
        if (!isset($GLOBALS['__bcc_test_object_cache'][$group][$key])) {
            // F-87: opt-in Redis semantics. Redis Object Cache's increment()
            // is INCRBY, which CREATES a missing key at the offset instead of
            // failing. Core's fallback (the default here) returns false.
            if (empty($GLOBALS['__bcc_test_object_cache_incr_creates'])) {
                return false;
            }
            $GLOBALS['__bcc_test_object_cache'][$group][$key] = 0;
        }
        return $GLOBALS['__bcc_test_object_cache'][$group][$key] += $offset;
    }
    /**
     * Repositories branch on this to choose an invalidation strategy (a real
     * persistent cache gets a generation bump; the built-in array cache is
     * per-request and needs none). The in-memory store above is NOT an
     * external object cache, so answering false is the honest answer and
     * keeps the branch that runs here the same one a plain WP install takes.
     *
     * ⚠ FALSE REMAINS THE DEFAULT, deliberately: staging has no
     * object-cache.php, so false is what this deployment actually does, and
     * every suite written before this hook keeps the branch it was written
     * against.
     *
     * A test may set $GLOBALS['__bcc_test_ext_object_cache'] = true to
     * exercise the OTHER branch. That matters because the
     * object-cache-then-transient fallback in PushMetrics is the pattern the
     * vote-ring storage proposal copies, and half of it — the half that runs
     * on a host WITH a persistent cache — cannot be reached at all while this
     * function is a hard-coded false. A fallback whose preferred path is
     * never executed in any test is not a tested fallback.
     */
    function wp_using_ext_object_cache(): bool
    {
        return !empty($GLOBALS['__bcc_test_ext_object_cache']);
    }
}

// ── Install the schema(s) the integration tests touch ───────────────────────

require_once dirname(__DIR__, 2) . '/includes/database/schema-content-reports.php';
bcc_trust_create_content_reports_table();

require_once dirname(__DIR__, 2) . '/includes/database/schema-stokes.php';
bcc_trust_create_stokes_table();

require_once dirname(__DIR__, 2) . '/includes/database/schema-helpful-marks.php';
bcc_trust_create_helpful_marks_table();

// Apprentice confirmation clock — RankPendingRestartIntegrationTest (F-71).
require_once dirname(__DIR__, 2) . '/includes/database/schema-rank-pending.php';
bcc_trust_create_rank_pending_table();

// Rank state — RankSweepKeysetIntegrationTest (F-13): the daily evaluate
// sweep's keyset read.
require_once dirname(__DIR__, 2) . '/includes/database/schema-rank-state.php';
bcc_trust_create_rank_state_table();

// F-618 digest send ledger — DigestDuplicateSendIntegrationTest. The unit
// suite's $wpdb double implements the INSERT IGNORE and conditional-UPDATE
// semantics ITSELF, so only a real MySQL can pin that the PK collision and
// the claim condition are what refuse a second send.
require_once dirname(__DIR__, 2) . '/includes/database/schema-digest-sends.php';
bcc_trust_create_digest_sends_table();

// Handles of deleted accounts: every check whether a handle is free reads it.
require_once dirname(__DIR__, 2) . '/includes/database/schema-gone-handles.php';
bcc_trust_create_gone_handles_table();

// The page "Do not contact me again".
require_once dirname(__DIR__, 2) . '/includes/database/schema-no-more-messages.php';
bcc_trust_create_no_more_messages_table();

// The feedback form.
require_once dirname(__DIR__, 2) . '/includes/database/schema-feedback.php';
bcc_trust_create_feedback_table();

// Requests to remove a picture.
require_once dirname(__DIR__, 2) . '/includes/database/schema-removal-requests.php';
bcc_trust_create_removal_requests_table();
require_once dirname(__DIR__, 2) . '/includes/database/schema-blocked-files.php';
bcc_trust_create_blocked_files_table();
require_once dirname(__DIR__, 2) . '/includes/database/schema-removal-request-log.php';
bcc_trust_create_removal_request_log_table();

// WordPress core wp_options (the rate limiter is option-backed via $wpdb->options).
$GLOBALS['wpdb']->query(
    "CREATE TABLE `wp_options` (
        option_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        option_name VARCHAR(191) NOT NULL DEFAULT '',
        option_value LONGTEXT NOT NULL,
        autoload VARCHAR(20) NOT NULL DEFAULT 'yes',
        PRIMARY KEY (option_id),
        UNIQUE KEY option_name (option_name)
    ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
);

// WordPress core wp_users. Only the columns the BCC read paths join against:
// VoteRepository::getVoteAggregatesForPage() LEFT JOINs it for user_registered
// to compute the confidence-diversity "mature voter" term.
//
// user_registered is NULLable here where WP core declares
// `NOT NULL DEFAULT '0000-00-00 00:00:00'`: MySQL 8 runs with NO_ZERO_DATE, so
// the core default is rejected and the CREATE fails. The aggregate already
// treats a NULL registration as "not mature", so the semantics match.
$created = $GLOBALS['wpdb']->query(
    "CREATE TABLE `wp_users` (
        ID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        user_login VARCHAR(60) NOT NULL DEFAULT '',
        user_email VARCHAR(100) NOT NULL DEFAULT '',
        user_registered DATETIME NULL DEFAULT NULL,
        display_name VARCHAR(250) NOT NULL DEFAULT '',
        PRIMARY KEY (ID)
    ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
);
if ($created === false) {
    fwrite(STDERR, "FATAL: could not create wp_users: " . $GLOBALS['wpdb']->last_error . "\n");
    exit(1);
}

// WordPress core wp_usermeta, which production always has. PrivacySettings
// reads the §K2 flags from it through bcc-core's guarded UserMetaRepository,
// and that read answers "unknown" (every flag hidden) when the table is
// missing. So every suite that renders a member name needs it, including
// suites that back the rest of user meta with a get_user_meta() stub (those
// stubs never reach this table). Suites that seed it keep their own
// CREATE TABLE IF NOT EXISTS, a no-op now; the DDL matches theirs.
$created = $GLOBALS['wpdb']->query(
    "CREATE TABLE IF NOT EXISTS `wp_usermeta` (
        umeta_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        meta_key VARCHAR(255) NULL DEFAULT NULL,
        meta_value LONGTEXT NULL,
        PRIMARY KEY (umeta_id),
        KEY user_id (user_id),
        KEY meta_key (meta_key(191))
    ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
);
if ($created === false) {
    fwrite(STDERR, "FATAL: could not create wp_usermeta: " . $GLOBALS['wpdb']->last_error . "\n");
    exit(1);
}

// WordPress core wp_posts + wp_postmeta. Added for PR 5b: holder-gate
// configuration lives entirely in post meta on `peepso-group` posts, so the
// gate-identity repair cannot be exercised without them.
//
// ENGINE=InnoDB is load-bearing, not decoration. The repair runs inside
// TransactionManager::run() and takes `SELECT … FOR UPDATE` row locks; on
// MyISAM the transaction would silently do nothing and every rollback
// assertion in the suite would pass while proving the opposite of what it
// claims. Only the columns the gate paths actually touch are declared.
// EVERY column carries a default, and `post_title` is VARCHAR rather than
// core's TEXT (MySQL forbids a default on TEXT). That divergence is
// deliberate: this table is now SHARED. HallRepositoryIntegrationTest
// creates its own three-column `wp_posts` with `CREATE TABLE IF NOT
// EXISTS`, which silently becomes a no-op now that the bootstrap gets
// there first — so its inserts, which name only (ID, post_type,
// post_status), must still succeed. With a defaultless NOT NULL column
// they fail under STRICT mode, the insert is rejected, and the test reads
// an empty table as a repository bug. A shared harness table has to accept
// every legitimate subset its users write.
$created = $GLOBALS['wpdb']->query(
    "CREATE TABLE `wp_posts` (
        ID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        post_title VARCHAR(255) NOT NULL DEFAULT '',
        post_name VARCHAR(200) NOT NULL DEFAULT '',
        post_content LONGTEXT NULL,
        post_author BIGINT UNSIGNED NOT NULL DEFAULT 0,
        post_type VARCHAR(20) NOT NULL DEFAULT 'post',
        post_status VARCHAR(20) NOT NULL DEFAULT 'publish',
        PRIMARY KEY (ID),
        KEY type_status (post_type, post_status)
    ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
);
if ($created === false) {
    fwrite(STDERR, "FATAL: could not create wp_posts: " . $GLOBALS['wpdb']->last_error . "\n");
    exit(1);
}

$created = $GLOBALS['wpdb']->query(
    "CREATE TABLE `wp_postmeta` (
        meta_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        meta_key VARCHAR(255) DEFAULT NULL,
        meta_value LONGTEXT,
        PRIMARY KEY (meta_id),
        KEY post_id (post_id),
        KEY meta_key (meta_key(191))
    ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
);
if ($created === false) {
    fwrite(STDERR, "FATAL: could not create wp_postmeta: " . $GLOBALS['wpdb']->last_error . "\n");
    exit(1);
}

// Core tables (votes, scores, endorsements, …) via the real installer; its
// endorsement migration uses get_option/update_option (stubbed above).
require_once dirname(__DIR__, 2) . '/includes/database/schema-core.php';
bcc_trust_create_core_tables();

// user_info via its real installer — the aggregate query LEFT JOINs it for
// fraud_score (the retroactive fraud discount).
require_once dirname(__DIR__, 2) . '/includes/database/schema-user-info.php';
bcc_trust_create_user_info_table();

// On-chain claim-resolution tables (claims / validators / collections /
// wallet_links) — exercised by UserVerifiedClaimOnPageIntegrationTest.
// Their table-name helpers resolve via bcc-core's DB::table(); CI checks
// out bcc-core adjacent to this plugin (see .github/workflows/ci.yml), and
// local dev has it at the same relative path.
// PSR-4 autoload for bcc-core (BCC\Core\*) from the adjacent checkout. The
// harness used to manually require only DB.php; the validator-message queue
// worker/repos pull in more bcc-core classes (DegradationMetrics, AdvisoryLock,
// AsyncDispatcher, PeepSoMessageWriter). Registered AFTER the Logger stub above
// so the stub wins (class_exists short-circuits before this autoloader runs).
spl_autoload_register(static function (string $class): void {
    $prefix = 'BCC\\Core\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $rel  = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = dirname(__DIR__, 2) . '/../bcc-core/src/' . $rel . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

if (!class_exists(\BCC\Core\DB\DB::class)) {
    require_once dirname(__DIR__, 2) . '/../bcc-core/src/DB/DB.php';
}

require_once dirname(__DIR__, 2) . '/includes/database/schema-claims.php';
bcc_onchain_create_claims_table();

require_once dirname(__DIR__, 2) . '/includes/database/schema-validator-relationship-log.php';
bcc_trust_create_validator_relationship_log_table();

require_once dirname(__DIR__, 2) . '/includes/database/schema-validator-step-ups.php';
bcc_trust_create_validator_step_ups_table();

require_once dirname(__DIR__, 2) . '/includes/database/schema-validators.php';
bcc_onchain_create_validators_table();

require_once dirname(__DIR__, 2) . '/includes/database/schema-solana-votes.php';
bcc_onchain_create_solana_votes_table();
require_once dirname(__DIR__, 2) . '/includes/database/schema-claim-holds.php';
bcc_onchain_create_claim_holds_table();

require_once dirname(__DIR__, 2) . '/includes/database/schema-former-addresses.php';
bcc_onchain_create_former_addresses_table();

require_once dirname(__DIR__, 2) . '/includes/database/schema-collections.php';
bcc_onchain_create_collections_table();

// The schema-version completion gate. Lives in its own file precisely so it
// can be required here — it used to be an anonymous `plugins_loaded` closure
// in bcc-trust.php, where the rule deciding whether a failed migration is
// ever retried could not be reached by a test at all.
require_once dirname(__DIR__, 2) . '/includes/database/schema-completion.php';

require_once dirname(__DIR__, 2) . '/includes/database/schema-wallets.php';
bcc_onchain_create_wallet_links_table();

// Shared operator branding plus optional per-validator-page overrides.
//
// Required here rather than fixtured per-test so the REAL installer builds
// the REAL schema: `bio TEXT NOT NULL` carries no default (MySQL forbids one
// on TEXT), so a hand-rolled fixture table with a nullable bio would accept
// writes that production rejects under STRICT_TRANS_TABLES and the suite
// would prove the opposite of what it claims.
//
// Load order matters: TableRegistry::exists() MEMOIZES its answer per
// process, so a `false` recorded before these tables exist would make every
// repository call in the run take the table-missing branch and return
// empty — silently, with no failure. Creating them during bootstrap means
// no test can observe the pre-creation state.
require_once dirname(__DIR__, 2) . '/includes/database/schema-operator-profiles.php';
bcc_onchain_create_operator_profiles_table();

require_once dirname(__DIR__, 2) . '/includes/database/schema-nft-holdings.php';
bcc_onchain_create_nft_holdings_table();

// NFT piece cache + showcase selections — NftImageWriteRulesIntegrationTest
// (F-165): the image write paths.
require_once dirname(__DIR__, 2) . '/includes/database/schema-collection-pieces.php';
bcc_onchain_create_collection_pieces_table();
require_once dirname(__DIR__, 2) . '/includes/database/schema-nft-selections.php';
bcc_onchain_create_user_nft_selections_table();

// CosmWasm CW-721 discovery. These four are what
// CosmwasmRepositoryIntegrationTest runs its REAL SQL against — the unit
// suite's `$wpdb` double returns queued fixtures regardless of the query
// text, so it structurally cannot catch a malformed clause (an `ORDER BY 0`
// shipped past 1,048 green unit tests). Only a real MySQL can.
require_once dirname(__DIR__, 2) . '/includes/database/schema-chain-checkpoints.php';
bcc_onchain_create_chain_checkpoints_table();

require_once dirname(__DIR__, 2) . '/includes/database/schema-nft-spam-contracts.php';
bcc_onchain_create_nft_spam_contracts_table();

// ⚠ S9b REMOVED THREE require_once LINES HERE, and removing the CREATE calls
// without them is what turned both integration jobs red on f530bd82:
// `schema-cosmwasm-code-families.php`, `schema-cosmwasm-contracts.php` and
// `schema-discovery-runs.php` are deleted, so the bootstrap died on
// `Failed opening required …` before a single test ran.
//
// Nothing re-creates those tables now. `ScannerSchemaDropIntegrationTest`
// builds its own faithful-enough copies in setUp(), because the migration
// only ever DROPs them, and drops them again in tearDown().



// ── Stubs the validator-message-queue worker/repo need ──────────────────────
if (!function_exists('wp_generate_uuid4')) {
    // Deterministic unique id — tests need uniqueness, not randomness.
    function wp_generate_uuid4(): string
    {
        static $n = 0;
        $n++;
        return sprintf('%08x-0000-4000-8000-%012x', $n, $n);
    }
}
// WordPress's option-value (un)serialisers, which bcc-core's
// ChallengeRepository writes and reads `wp_options` rows with. Arrays and
// objects are serialised; a string that unserialises is unserialised.
if (!function_exists('maybe_serialize')) {
    /**
     * @param mixed $data
     * @return mixed
     */
    function maybe_serialize($data)
    {
        return is_array($data) || is_object($data) ? serialize($data) : $data;
    }
}
if (!function_exists('maybe_unserialize')) {
    /**
     * @param mixed $data
     * @return mixed
     */
    function maybe_unserialize($data)
    {
        if (!is_string($data)) {
            return $data;
        }
        $value = @unserialize(trim($data), ['allowed_classes' => false]);

        return $value === false && trim($data) !== 'b:0;' ? $data : $value;
    }
}

// Transient stubs backing the worker's unsupported-context cooldown. Static
// array with an expiry timestamp so cooldown behaviour is actually exercised.
if (!function_exists('get_transient')) {
    function get_transient(string $key)
    {
        $store = $GLOBALS['__bcc_test_transients'] ?? [];
        if (!isset($store[$key])) {
            return false;
        }
        [$value, $expiresAt] = $store[$key];
        if ($expiresAt !== 0 && $expiresAt < time()) {
            unset($GLOBALS['__bcc_test_transients'][$key]);
            return false;
        }
        return $value;
    }
    function set_transient(string $key, $value, int $ttl = 0): bool
    {
        $GLOBALS['__bcc_test_transients'][$key] = [$value, $ttl > 0 ? time() + $ttl : 0];
        return true;
    }
    function delete_transient(string $key): bool
    {
        unset($GLOBALS['__bcc_test_transients'][$key]);
        return true;
    }
}

// ── validator-message queue + activation tables ─────────────────────────────
require_once dirname(__DIR__, 2) . '/includes/database/schema-validator-msg-queue.php';
bcc_create_validator_msg_queue_table();
require_once dirname(__DIR__, 2) . '/includes/database/schema-validator-msg-activation.php';
bcc_create_validator_msg_activation_table();

// ── the chain registry ──────────────────────────────────────────────────────
//
// `bcc_onchain_collections.chain_id` points here, and EVERY real read of a
// collection (findManyByIds, listVerified, …) INNER JOINs this table for the
// slug + chain_type. Installing collections without chains means those queries
// simply cannot be executed against a real server — which is the gap a
// keyed-vs-list return-shape defect in findManyByIds() slipped through.
//
// Deliberately LAST, not next to schema-collections.php: the installer seeds
// the default chain rows and then calls ChainRepository::clearCache(), which
// needs the delete_transient() stub defined above. Table creation order is
// free — the collections schema declares no FOREIGN KEY, only a chain_id
// column and an index.
require_once dirname(__DIR__, 2) . '/includes/database/schema-chains.php';
bcc_onchain_create_chains_table();

// Per-chain NFT driver overrides. Created AFTER the chains table because
// its rows are keyed by chain_id (no FOREIGN KEY is declared, but the
// capability tests resolve real chain ids, so the registry has to exist).
//
// The ALTER migration runs here too, immediately after the CREATE TABLE that
// already carries both columns — deliberately, because that is exactly the
// no-op an EXISTING install performs on upgrade, and it is the path that
// must not disturb anything. A migration that only ever ran against a table
// missing its columns would never exercise the branch real sites take.
require_once dirname(__DIR__, 2) . '/includes/database/schema-chain-nft-capabilities.php';
bcc_onchain_add_chains_nft_capability_columns();
bcc_onchain_create_chain_nft_capabilities_table();

// PR 5a canonical collection identity. Runs LAST of the collection-related
// installers, and specifically AFTER the chains table exists: the backfill
// joins collections to chains to learn each row's family, so running it
// earlier would silently backfill nothing and look like success.
//
// In production this sits inside bcc_onchain_ensure_schema() right after
// bcc_onchain_create_collections_table(); the ordering constraint is the
// same one, since ensure_schema() creates chains first.
//
// (schema-collections.php is already required above — the migration lives
// alongside the CREATE TABLE it amends.)
bcc_onchain_add_collections_canonical_identifier();

// PR 6 provisioning intent. Runs after the canonical-identity migration for
// the same reason production does: its backfill reasons about live gates, and
// a gate is only meaningful once identity is settled.
//
// Note this runs against a table that has just been created, so the backfill
// marks nothing — which is correct, and is also why the migration's OWN
// integration test re-runs it against seeded gates rather than relying on
// this bootstrap pass to prove the backfill works.
bcc_onchain_add_collections_provisioning_state();

// PR 7 community metadata: four bounded columns plus the empty-image and
// retired-market normalizations. Same note as above — this pass runs against a
// freshly created table, so the normalizations match nothing here. Their OWN
// integration test seeds the production shapes (`image_url = ''`, a hardcoded
// `floor_currency = 'SOL'`) and re-runs them, because a normalization proved
// only against an empty table is proved against nothing.
bcc_onchain_add_collections_community_metadata();

// PR E metadata state: `metadata_state` + `metadata_checked_at` (DECISION 13).
// Manual intake writes both on every accepted add, so a schema without them
// fails the INSERT outright — which is how the integration suite catches a
// migration that was written but never wired into the boot path.
bcc_onchain_add_collections_metadata_state();

// Every process after this one starts from here instead of building it again.
PreparedDatabase::keep($conn, $name);
