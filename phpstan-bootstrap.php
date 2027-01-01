<?php
/**
 * PHPStan bootstrap — makes runtime constants and optional-plugin stubs
 * available during static analysis.
 *
 * Config files guard with `if (!defined('ABSPATH')) exit;` so ABSPATH is
 * defined here to allow them to execute during analysis.
 */

if (!defined('ABSPATH')) {
    define('ABSPATH', dirname(__DIR__, 4) . '/');
}
if (!defined('WPINC')) {
    define('WPINC', 'wp-includes');
}
if (!defined('DB_NAME')) {
    define('DB_NAME', 'phpstan_stub');
}

// ── Plugin-level constants normally set in the main plugin file ──────────

if (!defined('BCC_TRUST_VERSION')) {
    define('BCC_TRUST_VERSION', '1.2.0');
}
if (!defined('BCC_TRUST_PATH')) {
    define('BCC_TRUST_PATH', __DIR__ . '/');
}
if (!defined('BCC_TRUST_URL')) {
    define('BCC_TRUST_URL', '/wp-content/plugins/bcc-trust/');
}

// Onchain signal-score caps + cache ttl + total-bonus cap.
if (!defined('BCC_ONCHAIN_MAX_AGE_SCORE'))      { define('BCC_ONCHAIN_MAX_AGE_SCORE',      8); }
if (!defined('BCC_ONCHAIN_MAX_DEPTH_SCORE'))    { define('BCC_ONCHAIN_MAX_DEPTH_SCORE',    7); }
if (!defined('BCC_ONCHAIN_MAX_CONTRACT_SCORE')) { define('BCC_ONCHAIN_MAX_CONTRACT_SCORE', 4.8); }
if (!defined('BCC_ONCHAIN_CACHE_HOURS'))        { define('BCC_ONCHAIN_CACHE_HOURS',        24); }
if (!defined('BCC_ONCHAIN_MAX_TOTAL_BONUS'))    { define('BCC_ONCHAIN_MAX_TOTAL_BONUS',    20); }

// Disputes domain limits.
if (!defined('BCC_DISPUTES_MAX_PER_PAGE'))        { define('BCC_DISPUTES_MAX_PER_PAGE',        3); }
if (!defined('BCC_DISPUTES_REPORTER_MAX_ACTIVE')) { define('BCC_DISPUTES_REPORTER_MAX_ACTIVE', 5); }
if (!defined('BCC_DISPUTES_MIN_REASON_LENGTH'))   { define('BCC_DISPUTES_MIN_REASON_LENGTH',   20); }
if (!defined('BCC_DISPUTES_MAX_REASON_LENGTH'))   { define('BCC_DISPUTES_MAX_REASON_LENGTH',   1000); }
if (!defined('BCC_DISPUTES_MIN_DETAIL_LENGTH'))   { define('BCC_DISPUTES_MIN_DETAIL_LENGTH',   10); }
if (!defined('BCC_DISPUTES_MAX_REOPEN_ATTEMPTS')) { define('BCC_DISPUTES_MAX_REOPEN_ATTEMPTS', 10); }

// ── Load config files (they define all BCC_TRUST_*, BCC_QUEST_* constants) ──

$configDir = __DIR__ . '/includes/config/';
$configs = [
    'tiers.php',
    'ranks.php',
    'scoring.php',
    'contribution.php',
    'trust-weights.php',
    'attestation.php',
    'fraud-detection.php',
    'limits.php',
    'behavioral.php',
    'quest-rewards.php',
    'stoke.php',
];

foreach ($configs as $file) {
    $path = $configDir . $file;
    if (file_exists($path)) {
        require_once $path;
    }
}

// ── ActionScheduler stub (optional WooCommerce dependency) ──────────────

if (!class_exists('ActionScheduler_Store')) {
    class ActionScheduler_Store {
        const STATUS_PENDING = 'pending';
        const STATUS_RUNNING = 'in-progress';
        const STATUS_COMPLETE = 'complete';
        const STATUS_CANCELED = 'canceled';
        const STATUS_FAILED = 'failed';
    }
}

// ── PeepSo class stubs (optional dependency) ────────────────────────────

if (!class_exists('PeepSo')) {
    class PeepSo {
        public const ACCESS_PUBLIC = 10;
        public const ACCESS_MEMBERS = 20;
        public const ACCESS_PRIVATE = 40;
        public const PERM_COMMENT = 'comment';
        /** PeepSo's permission gate (peepso.php); false = refused. */
        public static function check_permissions(int $owner, string $action, int $author, bool $allow_logged_out = false, mixed $post = null): bool { return true; }
        public static function get_page(string $page = ''): string { return ''; }
        /**
         * PeepSo's working directory and its URL — both `public static`
         * and read-only (a static cache, an option, and a filter).
         * `get_peepso_dir()` ENDS IN A DIRECTORY SEPARATOR and
         * `get_peepso_uri()` in a slash, which is why callers append
         * `pages/{id}/` without one.
         *
         * ⚠ Both are untyped in the real class (peepso.php:5431, :5451)
         * and the value finally passes through a filter, so a caller that
         * cares casts — `PhotoRepository` already does. Typed `string`
         * here to match this stub's existing convention.
         */
        public static function get_peepso_dir(): string { return ''; }
        public static function get_peepso_uri(): string { return ''; }
        public static function get_asset(string $asset): string { return ''; }
        /**
         * @param mixed $default
         * @return mixed
         */
        public static function get_option(string $key, $default = null) { return $default; }
        /** @return mixed */
        public static function get_option_new(string $key) { return null; }
        /**
         * PeepSo's admin test — `user_can($userId, 'manage_options')`,
         * falling back to the current user when $userId is null. This is
         * the check `PeepSoUser::is_accessible_static()` uses for its
         * admin exemption, so a caller re-applying that exemption for a
         * batched read must use the SAME predicate rather than its own
         * `current_user_can()`, or the two drift.
         */
        public static function is_admin(?int $user_id = null): bool { return false; }
        public static function get_instance(): self { return new self(); }
        /** PeepSo's hashtag maintenance: scan up to $limit unscanned posts for tags; returns the count scanned. */
        public function hashtags_build_posts(int $limit = 10): int { return 0; }
        /** PeepSo's hashtag maintenance: recount up to $limit stale tags; returns the count processed. */
        public function hashtags_build_hashtags(int $limit = 10): int { return 0; }
    }
}

if (!class_exists('PeepSo3_Mayfly')) {
    class PeepSo3_Mayfly {
        /**
         * PeepSo's expiring key/value store purge: expired entries by
         * default, every entry when $all is true.
         *
         * @param string|false $like
         */
        public static function clr(bool $all = false, $like = false): ?int { return 0; }
    }
}

if (!class_exists('PeepSoRegisterAvatarAjax')) {
    class PeepSoRegisterAvatarAjax {
        /** Remove registration-avatar workspaces older than $ttl seconds; returns the count removed. */
        public static function purge_old(int $ttl): int { return 0; }
    }
}

if (!class_exists('PeepSoUserSearch')) {
    class PeepSoUserSearch {
        /** @var list<int|numeric-string> */
        public array $results = [];
        public int $total = 0;
        /**
         * @param array<string, mixed> $args
         */
        public function __construct(array $args = [], ?int $user_id = null, string $search = '') {}
    }
}

if (!class_exists('PeepSoProfileFields')) {
    class PeepSoProfileFields {
        /** @var array<string, mixed>|null */
        public $profile_fields_stats = null;
        /** @var array<string, PeepSoField> */
        public $profile_fields = [];
        /**
         * @param array<string, mixed> $args
         * @return array<string, PeepSoField>
         */
        public function load_fields(array $args = [], ?string $context = null): array { return []; }
        /** @return array<string, PeepSoField> */
        public function get_fields(): array { return []; }
    }
}

if (!class_exists('PeepSoField')) {
    class PeepSoField {
        public const USER_META_FIELD_KEY = 'peepso_user_field_';
        public int $id = 0;
        public string $key = '';
        public string $title = '';
        public string $desc = '';
        public int $published = 0;
        /** @var mixed */
        public $value = null;
        public int $acc = 20;
        public int $can_acc = 0;
        public ?string $data_type = null;
        /** @var \stdClass */
        public $meta;
        /** @var array<string, mixed> */
        public array $validation_errors = [];

        public function __construct() {
            $this->meta = new \stdClass();
        }

        /**
         * @param int|string $id
         * @return static|null
         */
        public static function get_field_by_id($id, ?int $user_id = null): ?self { return null; }
        public static function user_meta_key_add(string $key): string { return self::USER_META_FIELD_KEY . $key; }
        public static function user_meta_key_trim(string $key): string { return str_ireplace(self::USER_META_FIELD_KEY, '', $key); }

        /** @param mixed $value */
        public function save($value, bool $validate_only = false): bool { return true; }
        public function save_acc(int $acc): bool { return true; }
        /**
         * @param mixed $value
         * @return bool|int|WP_Error
         */
        public function set_user_field(string $key, $value) { return true; }
        /**
         * @param string|null $key1
         * @param string|null $key2
         * @return mixed
         */
        public function prop(string $key, $key1 = null, $key2 = null) { return null; }
    }
}

if (!class_exists('PeepSoUser')) {
    class PeepSoUser {
        public int $id = 0;
        public PeepSoProfileFields $profile_fields;
        public function __construct(int $id = 0) {
            $this->id = $id;
            $this->profile_fields = new PeepSoProfileFields();
        }
        public static function get_instance(int $id = 0): self { return new self($id); }
        public function get_id(): int { return $this->id; }
        public function get_avatar(string $suffix = 'full'): string { return ''; }
        public function get_fullname(): string { return ''; }
        public function get_profileurl(): string { return ''; }
        public function has_cover(): bool { return false; }
        public function get_cover(int $size = 0): string { return ''; }
        public function move_avatar_file(string $src_file, bool $delete = false): void {}
        public function finalize_move_avatar_file(bool $add_to_stream = true): void {}
        public function get_image_dir(): string { return ''; }
        public function delete_avatar(): void {}
        public function move_cover_file(string $src_file, bool $add_to_stream = true): void {}
        public function delete_cover_photo(string $cover_hash = ''): bool { return false; }
        /** @return int|string */
        public function get_profile_accessibility() { return 10; }
        /** @return int|string */
        public function get_profile_post_accessibility() { return 20; }
        /**
         * The profile-visibility ladder — owner exempt, admin exempt,
         * 0/10 public, 20 signed-in, 40 deny — ending in
         * `apply_filters('peepso_user_is_accessible', ...)`, which is
         * where peepso-friends grants level 30.
         *
         * ⚠ `mixed`, not `bool`, and that is faithful rather than lazy:
         * the real method RETURNS THE FILTER RESULT, so any plugin on
         * that hook decides the type. peepso-friends itself hands back
         * `are_friends()`, which is an `fnd_id` INT on success rather
         * than true. Callers must cast — see
         * {@see \BCC\Trust\Core\Support\ProfileAccess::canViewProfile()}.
         *
         * @param int|string $acc
         * @return mixed
         */
        public static function is_accessible_static($acc, int $user_id) { return false; }
        /** @var array<string, mixed>|null the row as read once per request */
        public $peepso_user = null;
        // No update_peepso_user() here on purpose: it writes every column as
        // read. One setting = one column, in a repository.
        /** peepso_users.usr_role: user|member|moderator|admin|ban|register */
        public function get_user_role(): string { return 'member'; }
    }
}

if (!class_exists('PeepSoUrlSegments')) {
    class PeepSoUrlSegments {
        public static function get_instance(): self { return new self(); }
        public function get(int $index): ?string { return null; }
        public static function get_view_id(int $userId = 0): int { return 0; }
    }
}

// F-299: the page-membership model PeepSoIntegration uses to record a
// claimer as the page's `member_owner` (peepso-pages classes/models/pageuser.php).
if (!class_exists('PeepSoPageUser')) {
    class PeepSoPageUser {
        /** @var string|false */
        public $role = false;
        /** @var bool */
        public $is_member = false;
        /** @var bool */
        public $is_owner = false;
        public function __construct(int $page_id, ?int $user_id = null) {}
        // Both re-read the row and reset $role / $is_member / $is_owner (PeepSo's _init()).
        /** @phpstan-impure */
        public function member_join(): bool { return true; }
        /** @phpstan-impure */
        public function member_modify(string $role): bool { return true; }
    }
}

if (!class_exists('PeepSoPagesShortcode')) {
    class PeepSoPagesShortcode {
        /** @var int|false */
        public $page_id = false;
        public static function get_instance(): self { return new self(); }
    }
}

if (!class_exists('PeepSoPage')) {
    /**
     * ⚠ CORRECTED 2026-11-24. This stub said
     * `__construct(string $slug = '')`, which the real class has never
     * had: peepso-pages/classes/models/page.php:92 is
     * `__construct($id = NULL, $data = NULL)` — an ID. The wrong
     * signature made PHPStan reject a CORRECT `new PeepSoPage($post_id)`
     * and, worse, would have accepted an incorrect slug call.
     *
     * ⚠⚠ A stub is an assertion about someone else's code. An inaccurate
     * one does not merely fail to catch mistakes, it invents them and
     * blesses the real ones — so only members that have been READ in the
     * plugin source belong here, with their real shapes.
     */
    class PeepSoPage {
        public int $id = 0;

        /**
         * @param int|string|null                 $id
         * @param array<string, mixed>|object|null $data
         */
        public function __construct($id = null, $data = null) {}

        /**
         * ⚠ NEVER EMPTY: with no avatar file the real one answers
         * `get_default_avatar_url()` (page.php:502-520). Callers that
         * need to know whether a page HAS an avatar must check the
         * `peepso_page_avatar_hash` meta instead.
         *
         * ⚠⚠ UNTYPED ON PURPOSE, and `mixed` rather than `string`.
         * The real one is `get_avatar_url($full = TRUE)` with NO return
         * type (page.php:502), and the value it returns is assembled
         * from `get_image_dir()` / `get_image_url()` (page.php:889, :901),
         * which are untyped too. PeepSo's docblock says string; nothing
         * in the code enforces it.
         *
         * Declaring `: string` here asserted a guarantee the plugin does
         * not make, and PHPStan then reported a caller's `is_string()`
         * guard as always-true — i.e. the wrong stub was arguing for the
         * removal of a guard that protects a `string` return from a
         * TypeError under `strict_types`. `mixed` states what is
         * actually known.
         *
         * @param mixed $full
         * @return mixed
         */
        public function get_avatar_url($full = true) { return ''; }

        /**
         * ⚠ NEVER EMPTY either: it starts from `get_cover_default()` and
         * overwrites it only when `page_cover_photo` is set
         * (page.php:722-732). Read that meta to tell a real cover from
         * the default.
         *
         * Also untyped in the real class (`get_cover_url()`, page.php:722)
         * — same reasoning as the avatar accessor above.
         *
         * @return mixed
         */
        public function get_cover_url() { return ''; }
    }
}

if (!class_exists('PeepSoPageCategories')) {
    class PeepSoPageCategories {
        /**
         * @return array<int, object>
         */
        public static function get_page_categories(int $page_id): array { return []; }
    }
}

// ── PeepSo function stubs ───────────────────────────────────────────────

if (!function_exists('peepso_get_option')) {
    /** @param mixed $default @return mixed */
    function peepso_get_option(string $key, $default = null) { return $default; }
}

if (!class_exists('PeepSoProfileShortcode')) {
    class PeepSoProfileShortcode {
        public static function get_instance(): self { return new self(); }
        public function get_view_user_id(): int { return 0; }
    }
}

if (!class_exists('PeepSoTemplate')) {
    class PeepSoTemplate {
        public static function exec_template(string $template, mixed ...$args): void {}
    }
}

// ── ActionScheduler function stubs ──────────────────────────────────────

if (!function_exists('as_has_scheduled_action')) {
    /**
     * @param array<mixed>|null $args
     */
    function as_has_scheduled_action(string $hook, ?array $args = null, string $group = ''): bool { return false; }
}

if (!function_exists('as_enqueue_async_action')) {
    /**
     * @param array<mixed> $args
     */
    function as_enqueue_async_action(string $hook, array $args = [], string $group = ''): int { return 0; }
}