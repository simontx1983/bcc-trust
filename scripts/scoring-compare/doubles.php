<?php

/**
 * Stand-ins for everything the scoring classes read: WordPress functions, a
 * fixed clock, and repositories that answer from Answers::$values. Declared
 * before the plugin's autoloader, so the real repositories are never loaded.
 */

declare(strict_types=1);

namespace BCC\Trust\ScoringCompare {
    const NOW = 1_800_000_000;

    final class Answers
    {
        /** @var array<string, mixed> */
        public static array $values = [];

        public static function get(string $key, mixed $default = null): mixed
        {
            return array_key_exists($key, self::$values) ? self::$values[$key] : $default;
        }
    }
}

namespace BCC\Trust\Core\Services {
    function time(): int
    {
        return \BCC\Trust\ScoringCompare\NOW;
    }

    final class DivergenceStateClassifier
    {
        public function classify(string $kind, int $id): string
        {
            return 'none';
        }
    }

    final class ContestedStateExplainer
    {
        /** @return array<string, string> */
        public function explain(string $state): array
        {
            return [];
        }
    }
}

namespace BCC\Core\Security {
    final class Throttle
    {
        public static function allow(string $key, int $limit, int $window): bool
        {
            // Nothing after the throttle is of interest here.
            \BCC\Trust\ScoringCompare\Answers::$values['throttle'] = [$limit, $window];
            throw new \LogicException('stop');
        }
    }
}

namespace BCC\Core\Repositories {
    final class PeepSoActivityRepository
    {
        /** @return array<string, int> */
        public static function aggregateByModule(int $userId, string $since): array
        {
            // Activity grows with the period, so each period's length matters.
            // Or there are two posts: one from 60 days ago, and one this many days old.
            $days = (int) round((\BCC\Trust\ScoringCompare\NOW - (int) strtotime($since . ' UTC')) / 86400);

            $only = \BCC\Trust\ScoringCompare\Answers::get('only_post');

            return $only !== null ? ['blog' => ($only <= $days ? 1 : 0) + (60 <= $days ? 1 : 0)] : ['blog' => $days, 'review' => intdiv($days, 2)];
        }

        public static function getById(int $actId): object
        {
            return (object) ['act_external_id' => $actId];
        }
    }
}

namespace BCC\Core\Log {
    final class Logger
    {
        /** @param array<int, mixed> $args */
        public static function __callStatic(string $level, array $args): void
        {
        }
    }
}

namespace BCC\Core\Observability {
    final class DegradationMetrics
    {
        public static function record(string $area, string $reason): void
        {
        }
    }
}

namespace BCC\Trust\Core {
    final class Plugin
    {
        private static ?self $instance = null;
        private ?\BCC\Trust\Rank\Support\RankScoringConfig $config = null;

        public static function instance(): self
        {
            return self::$instance ??= new self();
        }

        public function rankScoringConfig(): \BCC\Trust\Rank\Support\RankScoringConfig
        {
            return $this->config ??= \BCC\Trust\Rank\Support\RankScoringConfig::fromDefaultFile();
        }
    }
}

namespace BCC\Trust\Core\Security {
    final class IpResolver
    {
        public static function getClientIp(): string
        {
            return '192.0.2.7';
        }
    }

    final class AuditLogger
    {
        /** @param array<string, mixed> $data */
        public static function log(string $what, ?int $id, array $data, string $by): void
        {
        }
    }

    function time(): int
    {
        return \BCC\Trust\ScoringCompare\NOW;
    }
}

namespace BCC\Trust\Onchain\Repositories {
    final class WalletRepository
    {
        public static function oldestVerifiedAt(int $userId): ?string
        {
            return \BCC\Trust\ScoringCompare\Answers::get('wallet');
        }
    }
}

namespace BCC\Trust\Disputes\Repositories {
    final class DisputeRepository
    {
        /**
         * @param  list<int> $pageIds
         * @return array<int, list<object>>
         */
        public static function listResolvedForPages(array $pageIds): array
        {
            return \BCC\Trust\ScoringCompare\Answers::get('disputes', []);
        }

        public static function countUpheldSince(int $pageId, string $since): int
        {
            $upheld = \BCC\Trust\ScoringCompare\Answers::get('upheld');

            return $upheld !== null && $upheld >= $since ? 1 : 0;
        }
    }
}

namespace BCC\Trust\Core\Repositories {
    use BCC\Trust\ScoringCompare\Answers;

    class AttestationRepository
    {
        public const TARGET_KINDS      = ['user_profile', 'validator_card', 'project_card', 'creator_card'];
        public const PAGE_TARGET_KINDS = ['validator_card', 'project_card', 'creator_card'];

        /** @return array{vouch: ?object, stand_behind: ?object} */
        public function findActiveByAttestorAndTarget(int $from, string $kind, int $to): array
        {
            return ['vouch' => Answers::get('mutual') ? (object) [] : null, 'stand_behind' => null];
        }

        public function countDistinctTargetsByAttestor(int $userId, string $kind): int
        {
            return Answers::get('cohort', 0);
        }

        public function countOverlapBetweenAttestorAndTarget(int $attestor, int $target): int
        {
            return Answers::get('overlap', 0);
        }

        public function countByActorSince(int $userId, string $since): int
        {
            return Answers::get('last_act', '') >= $since ? 1 : 0;
        }

        public function countAllByAttestor(int $userId): int
        {
            return Answers::get('casts', 0);
        }

        public function countActiveStandBehindByAttestor(int $userId): int
        {
            return 2;
        }

        /** @return list<object> */
        public function listActiveForSynthesis(string $kind, int $id): array
        {
            return Answers::get('vouches', []);
        }

        /** @return list<object> */
        public function listActiveByAttestor(int $userId): array
        {
            return Answers::get('vouches', []);
        }

        public function countDistinctAttestorsOnTargetSince(string $kind, int $id, int $except, string $since): int
        {
            return Answers::get('others', 0);
        }

        /** @param list<string> $kinds */
        public function countDistinctActiveAttestorsForTarget(array $kinds, int $id): int
        {
            return Answers::get('supporters', 0);
        }
    }

    class AttestorReliabilityCacheRepository
    {
        public function getByUserId(int $userId): ?object
        {
            return Answers::get('judged');
        }
    }

    class ReputationRepository
    {
        /**
         * @param  list<int> $userIds
         * @return array<int, string>
         */
        public function getTiersForUsersOrUnknown(array $userIds): array
        {
            return array_intersect_key(Answers::get('tiers', []), array_flip($userIds));
        }

        public function getTier(int $userId): string
        {
            return Answers::get('tier', 'neutral');
        }
    }

    class UserInfoRepository
    {
        public function getByUserId(int $userId): object
        {
            return Answers::get('member', (object) ['fraud_score' => 0]);
        }

        public function getByUserIdOrThrow(int $userId): object
        {
            return $this->getByUserId($userId);
        }
    }

    class ScoreRepository
    {
        public static function eliteGateAvailable(): bool
        {
            return true;
        }

        public function getRawRow(int $pageId): ?object
        {
            return null;
        }

        public function setEliteEligibility(int $pageId, bool $eligible, string $at): bool
        {
            Answers::$values['elite'] = $eligible;

            return true;
        }

        public function refreshTier(int $pageId): void
        {
        }
    }

    class PageReadModelRepository
    {
        public static function enqueueDirty(int $pageId): void
        {
        }
    }

    class CommentRepository
    {
        public function countByAuthorSince(int $userId, string $since): int
        {
            return Answers::get('only_post') !== null ? 0 : 7;
        }
    }

    class ContentReportRepository
    {
        public function countUpheldByReporterSince(int $userId, string $since): int
        {
            return Answers::get('only_post') !== null ? 0 : 1;
        }
    }

    class PeepSoReactionRepository
    {
        /** @return array<int, int> */
        public function getReactorCountsForOwnerSince(int $userId, string $since, int $limit): array
        {
            $days = (int) round((\BCC\Trust\ScoringCompare\NOW - (int) strtotime($since . ' UTC')) / 86400);

            return Answers::get('reactors', false) ? [1 => 2, 2 => 1, 3 => intdiv($days, 90), 4 => min(3, $limit)] : [];
        }
    }

    class RateLimitRepository
    {
        /** The counts a test queued, in the order the limiter asks. */
        public static function incrementBucket(string $key, string $fresh): int
        {
            return array_shift(Answers::$values['counts']);
        }

        public static function getBucketCount(string $key): int
        {
            return Answers::get('flags', 0);
        }
    }

    class PageFlagRepository
    {
        public function create(int $pageId, int $userId, ?string $reason): bool
        {
            return false;
        }

        public function hasUserFlagged(int $pageId, int $userId): bool
        {
            return false;
        }

        public function countForPage(int $pageId): int
        {
            return 0;
        }
    }
}

namespace BCC\Trust\Rank\Repositories {
    class LoginDaysRepository
    {
        public function lastLoginDay(int $userId): ?string
        {
            return \BCC\Trust\ScoringCompare\Answers::get('last_login');
        }
    }
}

namespace {
    use BCC\Trust\ScoringCompare\Answers;

    class WP_Post
    {
        public string $post_date_gmt = '';
        public string $post_date     = '';
    }

    class WP_REST_Server
    {
    }

    class WP_REST_Request
    {
    }

    class WP_REST_Response
    {
    }

    class WP_Error
    {
        public function __construct(mixed ...$args)
        {
        }
    }

    /** The shipped numbers are compared, so no filter may change one. */
    function apply_filters(string $hook, mixed $value, mixed ...$args): mixed
    {
        return $value;
    }

    function do_action(string $hook, mixed ...$args): void
    {
    }

    function get_option(string $name, mixed $default = false): mixed
    {
        return $default;
    }

    function get_current_user_id(): int
    {
        return Answers::get('signed out') ? 0 : 5;
    }

    function get_post(int $id): WP_Post
    {
        $post                = new WP_Post();
        $post->post_date_gmt = Answers::get('created', '');

        return $post;
    }

    function get_post_field(string $field, int $id): string
    {
        return Answers::get('created', '');
    }

    function get_userdata(int $id): object
    {
        return (object) ['user_registered' => Answers::get('joined', '')];
    }

    function get_post_meta(int $id, string $key, bool $single = false): mixed
    {
        return Answers::get('meta', '');
    }

    function get_user_meta(int $id, string $key, bool $single = false): mixed
    {
        return '';
    }

    function update_post_meta(int $id, string $key, mixed $value): bool
    {
        Answers::$values['meta'] = $value;

        return true;
    }

    function wp_cache_get(string $key, string $group = ''): mixed
    {
        return false;
    }

    function wp_cache_set(string $key, mixed $value, string $group = '', int $ttl = 0): bool
    {
        return true;
    }
}
