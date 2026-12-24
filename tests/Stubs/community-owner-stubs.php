<?php
/**
 * CommunityOwnerAppointmentServiceTest and AdminHallOwnerTest: bcc-core's group reads and owner
 * writer, the lock, the password check's collaborators, the ownership log, the audit log and the
 * bell, all on one in-memory world. The services and PublicIdentity are real. Load only in a separate process.
 */

declare(strict_types=1);

namespace {
    final class OwnerWorld
    {
        /** @var array<int, array{name: string, status: string, owner_id: int|null}> the owner pointer's living account */
        public static array $groups = [];
        /** @var array<int, \BCC\Trust\Core\ValueObjects\GroupContext> */
        public static array $contexts = [];
        /** @var array<int, array<int, string>> group => account => role */
        public static array $members = [];
        /** @var list<int> accounts that exist */
        public static array $accounts = [];
        /** @var list<int> */
        public static array $admins = [];
        /** @var array<int, string> account => why receive_community says no */
        public static array $denied = [];
        /** @var list<string> reads and writes that fail: a method name, or "name#2" for the second call only */
        public static array $fails = [];
        /** @var array<string, int> */
        public static array $calls = [];
        /** @var list<string> lock keys somebody else holds */
        public static array $busy = [];
        /** @var list<string> everything that happened, in order */
        public static array $log = [];
        public static bool $passwordRight = true;
        public static bool $attemptsLeft = true;
        /** @var list<string> */
        public static array $limitKeys = [];
        /** Runs right after the list of communities without an owner is read: what another request did meanwhile. */
        public static ?\Closure $onListed = null;
        /** Runs when the last lock is taken: what another request did meanwhile. */
        public static ?\Closure $onLocked = null;
        /** The writer's answer; null = it writes, as bcc-core's does. */
        public static ?string $outcome = null;
        /** The writer writes, but answers "unavailable". */
        public static bool $outcomeLost = false;
        /** Runs right after the write: what PeepSo's own screens did meanwhile. */
        public static ?\Closure $onWritten = null;
        /** @var list<array{string, array<string, mixed>}> */
        public static array $lines = [];
        /** @var list<array{string, int|null, array<string, mixed>, string|null, int|null}> */
        public static array $audits = [];

        public static function fails(string $read): bool
        {
            $n = self::$calls[$read] = (self::$calls[$read] ?? 0) + 1;
            return in_array($read, self::$fails, true) || in_array($read . '#' . $n, self::$fails, true);
        }

        /** @return array{owner_id: int|null, living_rows: list<int>, gone_rows: list<int>} */
        public static function owners(int $groupId): array
        {
            $rows = array_keys(self::$members[$groupId] ?? [], 'member_owner', true);
            return [
                'owner_id'    => self::$groups[$groupId]['owner_id'],
                'living_rows' => array_values(array_intersect($rows, self::$accounts)),
                'gone_rows'   => array_values(array_diff($rows, self::$accounts)),
            ];
        }
    }

    function get_userdata(int $userId): object|false
    {
        return in_array($userId, OwnerWorld::$accounts, true) ? (object) ['ID' => $userId] : false;
    }

    function user_can(int $userId, string $capability): bool
    {
        return $capability === 'manage_options' && in_array($userId, OwnerWorld::$admins, true);
    }

    function get_avatar_url(int $userId): string
    {
        return 'https://example.test/' . $userId . '.png';
    }

    if (!class_exists('WP_REST_Request', false)) {
        class WP_REST_Request
        {
            /** @param array<string, mixed> $params */
            public function __construct(private array $params = [])
            {
            }

            public function get_param(string $key): mixed
            {
                return $this->params[$key] ?? null;
            }
        }
    }
}

namespace BCC\Core\Repositories {
    final class PeepSoGroupRepository
    {
        public const OWNERS_BATCH_MAX = 100;

        /** @return list<int>|null */
        public static function ownerlessGroupIds(int $afterId, int $limit): ?array
        {
            if (\OwnerWorld::fails('ownerlessGroupIds') || $afterId < 0 || $limit < 1 || $limit > self::OWNERS_BATCH_MAX) {
                return null;
            }
            $ids = array_keys(array_filter(\OwnerWorld::$groups, static fn (array $g, int $id): bool => $id > $afterId && $g['owner_id'] === null && $g['status'] === 'publish', ARRAY_FILTER_USE_BOTH));
            sort($ids);
            if (\OwnerWorld::$onListed !== null) {
                (\OwnerWorld::$onListed)();
            }
            return array_slice($ids, 0, $limit);
        }

        /**
         * @param list<int> $groupIds
         * @return array<int, array{owner_id: int|null, living_rows: list<int>, gone_rows: list<int>}>|null
         */
        public static function ownersOrUnknown(array $groupIds): ?array
        {
            if (\OwnerWorld::fails('ownersOrUnknown')) {
                return null;
            }
            $out = [];
            foreach ($groupIds as $id) {
                if (isset(\OwnerWorld::$groups[$id])) {
                    $out[$id] = \OwnerWorld::owners($id);
                }
            }
            return $out;
        }

        /**
         * @param list<int> $groupIds
         * @return array<int, array{id: int, slug: string, title: string}>|null
         */
        public static function findPublishedIdentitiesOrUnknown(array $groupIds): ?array
        {
            if (\OwnerWorld::fails('findPublishedIdentitiesOrUnknown')) {
                return null;
            }
            $out = [];
            foreach ($groupIds as $id) {
                if ((\OwnerWorld::$groups[$id]['status'] ?? '') === 'publish') {
                    $out[$id] = ['id' => $id, 'slug' => 'g-' . $id, 'title' => \OwnerWorld::$groups[$id]['name']];
                }
            }
            return $out;
        }

        /**
         * @param list<int> $groupIds
         * @return array<int, object>
         */
        public static function findManyByIds(array $groupIds): array
        {
            if (\OwnerWorld::fails('findManyByIds')) {
                return [];
            }
            $out = [];
            foreach ($groupIds as $id) {
                if (isset(\OwnerWorld::$groups[$id])) {
                    $out[$id] = (object) ['id' => (string) $id, 'post_name' => 'g-' . $id, 'post_title' => \OwnerWorld::$groups[$id]['name'], 'post_content' => '', 'member_count' => (string) count(\OwnerWorld::$members[$id] ?? [])];
                }
            }
            return $out;
        }

        public static function getMembershipStatusOrFail(int $userId, int $groupId): string|false|null
        {
            return \OwnerWorld::fails('getMembershipStatusOrFail') ? false : (\OwnerWorld::$members[$groupId][$userId] ?? null);
        }
    }
}

namespace BCC\Core\PeepSo {
    final class PeepSoGroupWriter
    {
        public const OUTCOME_DONE        = 'done';
        public const OUTCOME_CONFLICT    = 'conflict';
        public const OUTCOME_REFUSED     = 'refused';
        public const OUTCOME_UNAVAILABLE = 'unavailable';

        /** @return array{outcome: string, removed: list<int>} */
        public static function appointOwner(int $groupId, int $userId): array
        {
            \OwnerWorld::$log[] = "appoint:{$groupId}:{$userId}";
            $gone = \OwnerWorld::owners($groupId)['gone_rows'];
            if (\OwnerWorld::$outcome !== null) {
                return ['outcome' => \OwnerWorld::$outcome, 'removed' => \OwnerWorld::$outcome === self::OUTCOME_UNAVAILABLE ? $gone : []];
            }
            foreach ($gone as $id) {
                unset(\OwnerWorld::$members[$groupId][$id]);
            }
            \OwnerWorld::$members[$groupId][$userId]     = 'member_owner';
            \OwnerWorld::$groups[$groupId]['owner_id'] = $userId;
            if (\OwnerWorld::$onWritten !== null) {
                (\OwnerWorld::$onWritten)();
            }

            return ['outcome' => \OwnerWorld::$outcomeLost ? self::OUTCOME_UNAVAILABLE : self::OUTCOME_DONE, 'removed' => $gone];
        }
    }
}

namespace BCC\Core\Contracts {
    // PageOwnerResolver implements it; Plugin builds one for the bells.
    interface PageOwnerResolverInterface
    {
    }
}

namespace BCC\Core\DB {
    final class AdvisoryLock
    {
        public static function acquire(string $key, int $wait = 0): bool
        {
            if ($wait !== 0 || in_array($key, \OwnerWorld::$busy, true)) {
                return false;
            }
            \OwnerWorld::$log[] = '+' . $key;
            if (\OwnerWorld::$onLocked !== null && !str_contains($key, '_group_')) {
                (\OwnerWorld::$onLocked)();
            }
            return true;
        }

        public static function release(string $key): void
        {
            \OwnerWorld::$log[] = '-' . $key;
        }
    }
}

namespace BCC\Core\Log {
    if (!class_exists(Logger::class, false)) {
        final class Logger
        {
            /** @param array<string, mixed> $context */
            public static function info(string $message, array $context = []): void
            {
                \OwnerWorld::$lines[] = ['info', $context];
            }

            /** @param array<string, mixed> $context */
            public static function warning(string $message, array $context = []): void
            {
                \OwnerWorld::$lines[] = ['warning', $context];
            }

            /** @param array<string, mixed> $context */
            public static function error(string $message, array $context = []): void
            {
                \OwnerWorld::$lines[] = ['error', $context];
            }
        }
    }
}

namespace BCC\Trust\Core\Services {
    final class GroupContextResolver
    {
        public function forGroup(int $groupId): ?\BCC\Trust\Core\ValueObjects\GroupContext
        {
            return \OwnerWorld::$contexts[$groupId] ?? null;
        }

        /**
         * @param list<int> $groupIds
         * @return array<int, \BCC\Trust\Core\ValueObjects\GroupContext>
         */
        public function forManyGroups(array $groupIds): array
        {
            return array_intersect_key(\OwnerWorld::$contexts, array_flip($groupIds));
        }
    }

    final class NotificationDispatcher
    {
        public function onCommunityOwnerAppointed(int $userId, int $groupId): void
        {
            \OwnerWorld::$log[] = "bell:{$userId}:{$groupId}";
        }
    }

    final class AccountRecoveryService
    {
        public static function hasPassword(int $userId): bool
        {
            return true;
        }
    }
}

namespace BCC\Trust\Core\Services\Capability {
    final class CapabilityResolver
    {
        public function can(int $userId, string $key): \BCC\Trust\Core\ValueObjects\CapabilityDecision
        {
            \OwnerWorld::$log[] = "can:{$userId}:{$key}";
            $reason = \OwnerWorld::$denied[$userId] ?? null;
            return $reason === null
                ? \BCC\Trust\Core\ValueObjects\CapabilityDecision::allowed('community_custody')
                : \BCC\Trust\Core\ValueObjects\CapabilityDecision::denied($reason, 'community_custody');
        }
    }
}

namespace BCC\Trust\Rank\Repositories {
    final class CommunityOwnershipLogRepository
    {
        public function record(int $userId, int $groupId, string $event, ?int $counterpartyUserId): bool
        {
            \OwnerWorld::$log[] = "ledger:{$userId}:{$groupId}:{$event}:" . ($counterpartyUserId ?? 'nobody');
            return !\OwnerWorld::fails('record');
        }
    }
}

namespace BCC\Trust\Core\REST {
    final class AccountCredentialCheck
    {
        /** @param \WP_REST_Request<array<string, mixed>> $request */
        public static function confirm(\WP_REST_Request $request, int $userId, string $purpose): string
        {
            \OwnerWorld::$log[] = 'password:' . $userId;
            return \OwnerWorld::$passwordRight ? 'password' : 'mismatch';
        }
    }
}

namespace BCC\Trust\Core\Security {
    final class RateLimiter
    {
        public static function allowByKey(string $key, int $limit, int $window): bool
        {
            \OwnerWorld::$limitKeys[] = "{$key}/{$limit}/{$window}";
            return \OwnerWorld::$attemptsLeft;
        }

        public static function retryAfterByKey(string $key, int $limit, int $window): int
        {
            return 120;
        }
    }

    if (!class_exists(AuditLogger::class, false)) {
        final class AuditLogger
        {
            /** @param array<string, mixed> $meta */
            public static function logChecked(string $action, ?int $targetId = null, array $meta = [], ?string $targetType = null, ?int $userId = null): ?int
            {
                if (\OwnerWorld::fails('logChecked')) {
                    return null;
                }
                \OwnerWorld::$audits[] = [$action, $targetId, $meta, $targetType, $userId];
                return count(\OwnerWorld::$audits);
            }
        }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    final class AdminValidatorRepository
    {
        /**
         * @param list<int> $ids
         * @return array<int, array<string, string>>
         */
        public static function users(array $ids): array
        {
            if (\OwnerWorld::fails('users')) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'test');
            }
            $out = [];
            foreach (array_intersect($ids, \OwnerWorld::$accounts) as $id) {
                $out[$id] = ['user_id' => (string) $id, 'user_login' => 'login' . $id, 'display_name' => 'Member ' . $id, 'handle' => 'm' . $id];
            }
            return $out;
        }
    }
}
