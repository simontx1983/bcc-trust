<?php
/**
 * Shared unit-test stubs for the Rank domain (Phase 5.1 R1 suite).
 *
 * Namespaced WP-function fakes intercept the Rank services' calls
 * (PHP resolves unqualified functions namespace-first), a guarded
 * global wp_cache_incr / wp_cache_set pair catches the calls that
 * CacheGeneration makes from its own namespace (F-603), and guarded
 * FQN class stubs stand in for bcc-core statics that the unit
 * bootstrap never loads. All guarded — first definition wins across
 * the suite (house convention: "fake-at-FQN, guarded").
 *
 * @package BCC\Trust\Tests
 */

declare(strict_types=1);

// ── Namespaced WP-function fakes for BCC\Trust\Rank\Services ─────────

namespace BCC\Trust\Rank\Services {
    if (!function_exists(__NAMESPACE__ . '\\get_post')) {
        /**
         * Registry-backed get_post fake. Tests seed
         * RankUnitWpFakes::$posts[id] with an object{post_status, post_author}.
         *
         * @return object|null
         */
        function get_post(int $id): ?object
        {
            return \BCC\Trust\Tests\Stubs\RankUnitWpFakes::$posts[$id] ?? null;
        }
    }

    if (!function_exists(__NAMESPACE__ . '\\do_action')) {
        /** Capture-only action fake. */
        function do_action(string $hook, mixed ...$args): void
        {
            \BCC\Trust\Tests\Stubs\RankUnitWpFakes::$actions[] = [$hook, $args];
        }
    }

    if (!function_exists(__NAMESPACE__ . '\\get_user_meta')) {
        /**
         * Registry-backed user-meta fake (Phase 8 decay-warning gate).
         * Mirrors WP's single=true contract: '' when absent.
         */
        function get_user_meta(int $userId, string $key, bool $single = false): mixed
        {
            unset($single);
            return \BCC\Trust\Tests\Stubs\RankUnitWpFakes::$userMeta[$userId][$key] ?? '';
        }
    }

    if (!function_exists(__NAMESPACE__ . '\\update_user_meta')) {
        function update_user_meta(int $userId, string $key, mixed $value): bool
        {
            \BCC\Trust\Tests\Stubs\RankUnitWpFakes::$userMeta[$userId][$key] = $value;
            return true;
        }
    }
}

// ── Namespaced WP-function fakes for BCC\Trust\Rank\Repositories ─────
// (generation-counter cache bumps in the real repositories)

namespace BCC\Trust\Rank\Repositories {
    if (!function_exists(__NAMESPACE__ . '\\wp_cache_incr')) {
        function wp_cache_incr(string $key, int $offset = 1, string $group = ''): int|false
        {
            unset($key, $offset, $group);
            return false; // route to the wp_cache_set fallback branch
        }
    }

    if (!function_exists(__NAMESPACE__ . '\\wp_cache_set')) {
        function wp_cache_set(string $key, mixed $value, string $group = '', int $expire = 0): bool
        {
            unset($key, $value, $group, $expire);
            return true;
        }
    }
}

// ── Global fallbacks for CacheGeneration (F-603) ─────────────────────
//
// The Rank repositories no longer call wp_cache_incr themselves:
// FindingsRepository::invalidateCache() goes through
// CacheGeneration::bump(), which lives in BCC\Trust\Core\Support and so
// resolves wp_cache_incr / wp_cache_set from THAT namespace — past the
// fakes above, down to the global functions. Run alone, a suite that
// reaches a bump died with "undefined function
// BCC\Trust\Core\Support\wp_cache_incr()" (FindingAppealGateTest); in the
// full run it passed only because an earlier file happened to define the
// global pair. Same guard shape as tests/Stubs/object-cache-stubs.php —
// first definition wins across the process. Miss-always, store-nothing,
// like the namespaced pair above: incr fails, so bump() takes its
// wp_cache_set branch.
namespace {
    if (!function_exists('wp_cache_incr')) {
        /** WP answers int|false; this fake only ever misses, so it says so. */
        function wp_cache_incr(string $key, int $offset = 1, string $group = ''): false
        {
            unset($key, $offset, $group);
            return false;
        }
    }

    if (!function_exists('wp_cache_get')) {
        /** Nothing is ever cached here. */
        function wp_cache_get(string $key, string $group = '', bool $force = false): false
        {
            return false;
        }
    }
    if (!function_exists('wp_cache_set')) {
        function wp_cache_set(string $key, mixed $value, string $group = '', int $expire = 0): bool
        {
            unset($key, $value, $group, $expire);
            return true;
        }
    }
}

// ── Registries the fakes read/write ──────────────────────────────────

namespace BCC\Trust\Tests\Stubs {
    /**
     * Query-recording $wpdb fake for the real (final)
     * ContentReportRepository: the upheld check is a VERIFIED read
     * (GuardsReadFailures::runRead: query() + last_error + last_result), so
     * `query` answers the configured upheld-report count as one row and
     * records every SQL string; `$fail = true` makes the read not run.
     */
    final class FakeReportWpdb
    {
        public string $prefix = 'wp_';

        /** @var list<string> */
        public array $queries = [];

        public int $upheldCount = 0;

        /** F-489: the read did not run (a driver error), as wpdb reports it. */
        public bool $fail = false;

        public string $last_error = '';

        /** @var list<object>|null */
        public ?array $last_result = null;

        public function prepare(string $sql, mixed ...$args): string
        {
            unset($args);
            return $sql;
        }

        public function query(string $sql): int|false
        {
            $this->queries[] = $sql;
            if ($this->fail) {
                $this->last_error  = 'forced read failure';
                $this->last_result = null;
                return false;
            }
            $this->last_result = [(object) ['count' => (string) $this->upheldCount]];
            return 1;
        }

        public function get_var(string $sql): string
        {
            $this->queries[] = $sql;
            return (string) $this->upheldCount;
        }
    }

    final class RankUnitWpFakes
    {
        /** @var array<int, object> */
        public static array $posts = [];

        /** @var list<array{0: string, 1: array<int, mixed>}> */
        public static array $actions = [];

        /** @var array<int, array<string, mixed>> user_id => key => value */
        public static array $userMeta = [];

        public static function reset(): void
        {
            self::$posts    = [];
            self::$actions  = [];
            self::$userMeta = [];
            // The Permissions fake's UNKNOWN-suspension list (see its
            // suspensionState()). Cleared here because these rank suites share
            // ONE process: a test that marks a user unknown must not leak it
            // into the next suite (RankFindingAssessmentTest uses the same id).
            $GLOBALS['__bcc_suspension_unknown'] = [];
        }

        /** @return list<string> Hook names fired, in order. */
        public static function firedHooks(): array
        {
            return array_map(static fn (array $a): string => $a[0], self::$actions);
        }
    }
}

// ── Guarded FQN stubs for bcc-core statics ───────────────────────────

namespace BCC\Core\Log {
    if (!class_exists(Logger::class, false)) {
        final class Logger
        {
            /** @param array<string, mixed> $c */
            public static function info(string $m, array $c = []): void {}
            /** @param array<string, mixed> $c */
            public static function warning(string $m, array $c = []): void {}
            /** @param array<string, mixed> $c */
            public static function error(string $m, array $c = []): void {}
            /** @param array<string, mixed> $c */
            public static function audit(string $m, array $c = []): void {}
        }
    }
}

namespace BCC\Core\Permissions {
    if (!class_exists(Permissions::class, false)) {
        // Shape-compatible with UserViewFlagsTest's guarded stub (the
        // suite's first-defined stub wins — all definitions must agree).
        final class Permissions
        {
            /** @var array<int, int> userIds currently suspended */
            public static array $suspended = [];

            public static function is_not_suspended(?int $userId = null, bool $allowAdminBypass = true): bool
            {
                unset($allowAdminBypass); // matches the WP-side signature; not consulted here
                if ($userId === null) {
                    return true;
                }
                return !in_array($userId, self::$suspended, true);
            }

            /**
             * Tri-state mirror of bcc-core Permissions::suspensionState() (#84):
             * TRUE suspended, FALSE not, NULL unknown. Ids listed in
             * $GLOBALS['__bcc_suspension_unknown'] read as UNKNOWN.
             */
            public static function suspensionState(?int $userId = null, bool $allowAdminBypass = true): ?bool
            {
                if (in_array($userId, $GLOBALS['__bcc_suspension_unknown'] ?? [], true)) {
                    return null;
                }
                return !self::is_not_suspended((int) $userId, $allowAdminBypass);
            }

            public static function owns_page(int $pageId, int $userId): bool
            {
                unset($pageId, $userId);
                return false;
            }
        }
    }
}
