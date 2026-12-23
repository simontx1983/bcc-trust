<?php
/**
 * Stubs for HashtagsLeftOutOfTheFeedsTest and TrendingCountsOneAtATimeTest: the reads HashtagsEndpoint
 * composes are doubled, the REAL endpoint runs.
 *
 * ⚠ FOR A PROCESS-ISOLATED TEST ONLY: a double under the container's name.
 */

declare(strict_types=1);

namespace BCC\Trust\Core {
    final class Plugin
    {
        /** @var list<int>|null null = the suspension read failed */
        public static ?array $suspended = [];

        /** @var list<int>|null null = the limited-reach read failed */
        public static ?array $limited = [7, 8];

        /** @var list<int>|null null = the hidden-post read failed */
        public static ?array $hidden = [41, 42];

        /** @var list<bool> how the two cached lists were asked for */
        public static array $fresh = [];

        public static function instance(): self
        {
            return new self();
        }

        public function reputationRepository(): object
        {
            return new class {
                /** @return list<int>|null */
                public function cautionAndRiskyUserIdsOrUnknown(bool $fresh = false): ?array
                {
                    Plugin::$fresh[] = $fresh;
                    return Plugin::$limited;
                }
            };
        }

        public function hiddenActivityRepository(): object
        {
            return new class {
                /** @return list<int>|null */
                public function allHiddenIdsOrUnknown(bool $fresh = false): ?array
                {
                    Plugin::$fresh[] = $fresh;
                    return Plugin::$hidden;
                }
            };
        }

        public function userInfoRepository(): object
        {
            return new class {
                /** @return list<int>|null */
                public function allSuspendedOrUnknown(): ?array
                {
                    return Plugin::$suspended;
                }
            };
        }
    }
}

namespace BCC\Trust\Core\Repositories {
    final class PublicExclusionRepository
    {
        /** @var list<int>|null null = the list could not be read */
        public static ?array $offPublic = [];

        /** @return list<int>|null */
        public static function excludedAuthorIds(): ?array
        {
            return self::$offPublic;
        }
    }
}

namespace BCC\Core\Repositories {
    /** bcc-core's side: a stored ranking, or a count that asks the rule. */
    final class PeepSoHashtagRepository
    {
        /** @var list<object>|null a ranking that may be served without a count */
        public static ?array $stored = null;

        /** @var list<object>|null the last ranking, when a count fails and it may still be served */
        public static ?array $last = null;

        /** @var list<object> what a count finds */
        public static array $found = [];

        public static ?\Closure $whileCounting = null;

        public static int $counts = 0;

        /** @return list<object> */
        public static function getTrendingPubliclyVisible(int $limit, ?callable $exclusions = null): array
        {
            if (self::$stored !== null) {
                return self::$stored;
            }
            if ($exclusions === null || $exclusions() === null) {
                return self::$last ?? [];
            }
            self::$counts++;
            if (self::$whileCounting !== null) {
                (self::$whileCounting)();
            }

            return self::$found;
        }
    }
}

namespace BCC\Trust\Core\REST {
    /** Two requests share this store; `$cacheDown` takes nothing and holds nothing. */
    final class TrendingTestCache
    {
        /** @var array<string, int> key => TTL */
        public static array $locks = [];
        public static bool $cacheDown = false;
    }

    function wp_cache_add(string $key, mixed $value, string $group = '', int $expire = 0): bool
    {
        if (TrendingTestCache::$cacheDown || isset(TrendingTestCache::$locks["{$group}:{$key}"])) {
            return false;
        }
        TrendingTestCache::$locks["{$group}:{$key}"] = $expire;

        return true;
    }

    function wp_cache_get(string $key, string $group = '', bool $force = false): mixed
    {
        return $force && isset(TrendingTestCache::$locks["{$group}:{$key}"]) ? 1 : false;
    }

    function wp_cache_delete(string $key, string $group = ''): bool
    {
        unset(TrendingTestCache::$locks["{$group}:{$key}"]);

        return true;
    }
}

namespace BCC\Trust\Core\Support {
    final class ReactionTypeRegistry
    {
        /** @return array<string, int|null> */
        public static function all(): array
        {
            return [];
        }
    }
}

namespace {
    class WP_REST_Request
    {
        public function get_param(string $key): mixed
        {
            return $key === 'limit' ? 8 : null;
        }
    }

    class WP_REST_Response
    {
        /** @var array<string, string> */
        private array $headers = [];

        public function __construct(private mixed $data = null, private int $status = 200)
        {
        }

        public function header(string $name, string $value): void
        {
            $this->headers[$name] = $value;
        }

        /** @return array<string, string> */
        public function get_headers(): array
        {
            return $this->headers;
        }

        public function get_data(): mixed
        {
            return $this->data;
        }

        public function get_status(): int
        {
            return $this->status;
        }
    }
}
