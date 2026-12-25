<?php

declare(strict_types=1);

/**
 * The world of MemberErasureTest: WordPress's deletion with its two events,
 * the to-do table in memory, a clock, and every place a step empties. Real
 * code: MemberErasure, MemberErasureSteps, MemberErasureJob, and the hooks
 * of UserLifecycleService. Load only in a separate process.
 */

namespace {
    final class ErasureWorld
    {
        public static int $now = 1_800_000_000;
        /** Seconds that pass with each batch or step that reads the clock. */
        public static float $tick = 0.0;
        public static float $clock = 0.0;

        /** @var array<int, true> accounts that exist */
        public static array $users = [];
        /** @var array<int, true> */
        public static array $admins = [];
        public static int $currentUser = 0;
        /** WordPress says "deleted", and the account is still there. */
        public static bool $accountStays = false;
        public static bool $lookupFails = false;
        /** @var array<int, true> accounts without their handle or role */
        public static array $incomplete = [];
        /** The request ends after WordPress has deleted the details, before the account. */
        public static bool $diesHalfway = false;
        public static bool $detailsFail = false;

        /** @var array<int, array<string, mixed>> the to-do table */
        public static array $rows = [];
        public static bool $rowFails = false;
        public static bool $listFails = false;
        /** @var list<string> what the to-do table was asked */
        public static array $queries = [];

        /** @var array<int, true> members whose handles are on the list */
        public static array $handles = [];
        public static bool $handlesFail = false;
        public static bool $forgetFails = false;

        /** @var array<string, int> "table.column.user" => rows */
        public static array $held = [];
        /** @var array<string, string> what fails: a step's own name => 'false' or 'throw' */
        public static array $fails = [];
        /** @var array<string, \Closure> what somebody else does right after a place answered */
        public static array $meanwhile = [];
        /** @var list<string> everything that happened, in order */
        public static array $events = [];

        /** @var array<string, true> locks held by this request */
        public static array $locks = [];
        /** @var array<string, true> locks somebody else holds */
        public static array $foreign = [];

        /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> */
        public static array $log = [];
        /** @var list<string> */
        public static array $metrics = [];
        /** @var array<string, array<int, list<callable>>> */
        public static array $hooks = [];
        /** @var list<string> */
        public static array $died = [];

        /** A place answers: true, or the failure asked for. */
        public static function touch(string $name, int $userId): bool
        {
            self::$events[] = $name . ':' . $userId;
            if ((self::$fails[$name] ?? '') === 'throw') {
                throw new \RuntimeException('Deadlock found when trying to get lock');
            }

            return ($userId > 0) && !isset(self::$fails[$name]);
        }

        public static function reset(): void
        {
            foreach ((new \ReflectionClass(self::class))->getDefaultProperties() as $name => $value) {
                self::$$name = $value;
            }
        }
    }

    final class ErasureDied extends \RuntimeException
    {
    }

    final class WP_User
    {
        public string $user_nicename = 'x';

        public function __construct(public int $ID)
        {
        }
    }

    function add_action(string $hook, callable $callback, int $priority = 10, int $args = 1): bool
    {
        ErasureWorld::$hooks[$hook][$priority][] = $callback;

        return true;
    }

    function do_action(string $hook, mixed ...$args): void
    {
        $byPriority = ErasureWorld::$hooks[$hook] ?? [];
        ksort($byPriority);
        foreach (array_merge([], ...$byPriority) as $callback) {
            $callback(...$args);
        }
    }

    /** As WordPress: events around the removal, and "true" without looking. */
    function wp_delete_user(int $id): bool
    {
        if (!isset(ErasureWorld::$users[$id])) {
            return false;
        }
        do_action('delete_user', $id);
        ErasureWorld::$events[]        = 'wordpress:' . $id;
        ErasureWorld::$incomplete[$id] = true; // the details go first
        if (ErasureWorld::$diesHalfway) {
            throw new ErasureDied('the time limit');
        }
        if (!ErasureWorld::$accountStays) {
            unset(ErasureWorld::$users[$id]);
        }
        do_action('deleted_user', $id);

        return true;
    }

    function get_userdata(int $id): \WP_User|false
    {
        return isset(ErasureWorld::$users[$id]) ? new \WP_User($id) : false;
    }

    function get_user_meta(int $id, string $key, bool $single = false): string
    {
        return '';
    }

    function get_current_user_id(): int
    {
        return ErasureWorld::$currentUser;
    }

    function rest_url(string $path): string
    {
        return $path;
    }

    function esc_html(string $text): string
    {
        return $text;
    }

    function wp_cache_delete(string $key, string $group = ''): bool
    {
        return true;
    }

    /** @param array<string, mixed> $args */
    function wp_die(string $message, string $title = '', array $args = []): never
    {
        ErasureWorld::$died[] = $message;
        throw new ErasureDied($message);
    }
}

namespace BCC\Core\DB {
    final class AdvisoryLock
    {
        public static function acquire(string $key, int $timeout = 0): bool
        {
            if (isset(\ErasureWorld::$foreign[$key])) {
                return false;
            }
            \ErasureWorld::$locks[$key] = true;

            return true;
        }

        public static function release(string $key): void
        {
            unset(\ErasureWorld::$locks[$key]);
        }
    }
}

namespace BCC\Core\Log {
    final class Logger
    {
        /** @param array<string, mixed> $context */
        public static function info(string $message, array $context = []): void
        {
            \ErasureWorld::$log[] = ['info', $message, $context];
        }

        /** @param array<string, mixed> $context */
        public static function warning(string $message, array $context = []): void
        {
            \ErasureWorld::$log[] = ['warning', $message, $context];
        }

        /** @param array<string, mixed> $context */
        public static function error(string $message, array $context = []): void
        {
            \ErasureWorld::$log[] = ['error', $message, $context];
        }
    }
}

namespace BCC\Core\Media {
    /** Not proven gone: the clean-up of watches leaves at once. Their own tests run it. */
    final class MemberFolders
    {
        public static function isGone(int $userId): bool
        {
            return false;
        }
    }
}

namespace BCC\Core\Observability {
    final class DegradationMetrics
    {
        public static function record(string $subsystem, string $event = 'activation'): void
        {
            \ErasureWorld::$metrics[] = $subsystem . '.' . $event;
        }
    }
}

namespace BCC\Trust\Infrastructure {
    final class EdgeCache
    {
        public const TAG_MEMBERS = 'members';

        public static function purge(string $tag): void
        {
        }

        public static function purgeUrl(string $url): void
        {
        }
    }
}

namespace BCC\Trust\Core\Support {
    final class BearerAuth
    {
        public static function userIsAdmin(int $userId): bool
        {
            return isset(\ErasureWorld::$admins[$userId]);
        }
    }
}

namespace BCC\Trust\Core\Database {
    /** Every table is its method's name. */
    final class TableRegistry
    {
        /** @var list<string> */
        public static array $missing = [];

        /** @var list<string> tables whose existence can't be read */
        public static array $unreadable = [];

        /** @param array<int, mixed> $args */
        public static function __callStatic(string $name, array $args): string
        {
            return $name;
        }

        public static function existsOrUnknown(string $table): ?bool
        {
            return in_array($table, self::$unreadable, true) ? null : !in_array($table, self::$missing, true);
        }
    }
}

namespace BCC\Core\PeepSo {
    /** bcc-core's own answers; which rows go is its own test's. */
    final class PeepSoMemberEraser
    {
        public const DONE            = 'done';
        public const MORE            = 'more';
        public const FAILED          = 'failed';
        public const REFUSED         = 'refused';
        public const STEP_ON_PROFILE = 'on_profile';

        public static function run(string $step, int $userId): string
        {
            \ErasureWorld::$events[] = "{$step}:{$userId}";
            if (isset(\ErasureWorld::$users[$userId])) {
                return self::REFUSED;
            }
            if (isset(\ErasureWorld::$fails[$step])) {
                return \ErasureWorld::$fails[$step];
            }
            $left = max(0, (\ErasureWorld::$held["{$step}.{$userId}"] ?? 0) - 50);
            \ErasureWorld::$held["{$step}.{$userId}"] = $left;

            return $left > 0 ? self::MORE : self::DONE;
        }
    }
}

namespace BCC\Trust\Core\Services {
    // time() is cron-schedule-stubs.php's; the test points it at $now.

    function microtime(bool $asFloat = false): float
    {
        \ErasureWorld::$clock += \ErasureWorld::$tick;

        return \ErasureWorld::$clock;
    }

    final class GoneHandles
    {
        public static function remember(int $userId): bool
        {
            \ErasureWorld::$events[]          = 'handles:' . $userId;
            \ErasureWorld::$handles[$userId] = true;

            return !\ErasureWorld::$handlesFail;
        }

        public static function forget(int $userId): bool
        {
            if (\ErasureWorld::$forgetFails) {
                return false;
            }
            unset(\ErasureWorld::$handles[$userId]);

            return true;
        }
    }

    final class MemberSelfPageService
    {
        public static function selfPageId(int $userId): int
        {
            return $userId;
        }
    }
}

namespace BCC\Trust\Core\Repositories {
    class MemberErasureRepository
    {
        /** @param array<string, string> $openSteps */
        public function open(int $userId, string $requestedAt, string $startedBy, bool $wasStaff, array $openSteps, string $nextRunAt): bool
        {
            \ErasureWorld::$events[] = 'row:' . $userId;
            if (\ErasureWorld::$rowFails) {
                return false;
            }
            \ErasureWorld::$rows[$userId] = [
                'user_id'      => $userId,
                'requested_at' => $requestedAt,
                'started_by'   => $startedBy,
                'was_staff'    => $wasStaff,
                'open_steps'   => $openSteps,
                'tries'        => 0,
                'next_run_at'  => $nextRunAt,
            ];

            return true;
        }

        /** @return list<array<string, mixed>> */
        public function soonest(int $limit): array
        {
            \ErasureWorld::$queries[] = 'soonest';
            if (\ErasureWorld::$listFails) {
                throw new \RuntimeException('Lost connection to MySQL server during query');
            }
            $rows = array_filter(\ErasureWorld::$rows, static fn (array $row): bool => $row['next_run_at'] !== null);
            usort($rows, static fn (array $a, array $b): int => $a['next_run_at'] <=> $b['next_run_at']);

            return array_slice($rows, 0, $limit);
        }

        /** @return array<string, mixed>|null */
        public function find(int $userId): ?array
        {
            \ErasureWorld::$queries[] = 'find';

            return \ErasureWorld::$rows[$userId] ?? null;
        }

        /** @param array<string, string> $openSteps */
        public function save(int $userId, array $openSteps, int $tries, ?string $nextRunAt): bool
        {
            \ErasureWorld::$queries[] = 'save';
            if (\ErasureWorld::$rowFails) {
                return false;
            }
            if (isset(\ErasureWorld::$rows[$userId])) {
                \ErasureWorld::$rows[$userId] = ['open_steps' => $openSteps, 'tries' => $tries, 'next_run_at' => $nextRunAt] + \ErasureWorld::$rows[$userId];
            }

            return true;
        }

        public function remove(int $userId): bool
        {
            unset(\ErasureWorld::$rows[$userId]);

            return true;
        }

        /** @return array{open: int, failing: int, overdue: int} */
        public function counters(int $failingFrom, string $overdueBefore): array
        {
            $rows = $this->soonest(1000);

            return [
                'open'    => count($rows),
                'failing' => count(array_filter($rows, static fn (array $r): bool => $r['tries'] >= $failingFrom)),
                'overdue' => count(array_filter($rows, static fn (array $r): bool => $r['requested_at'] < $overdueBefore)),
            ];
        }

        public function accountExists(int $userId): bool
        {
            if (\ErasureWorld::$lookupFails) {
                throw new \RuntimeException('Lost connection to MySQL server during query');
            }

            return isset(\ErasureWorld::$users[$userId]);
        }

        public function isComplete(int $userId, string $handleKey): bool
        {
            if (\ErasureWorld::$detailsFail) {
                throw new \RuntimeException('Lost connection to MySQL server during query');
            }

            return !isset(\ErasureWorld::$incomplete[$userId]);
        }

        public function deleteBatch(string $table, string $column, int $userId, int $limit): ?int
        {
            $key = "{$table}.{$column}";
            \ErasureWorld::$events[] = "{$key}:{$userId}";
            if (isset(\ErasureWorld::$fails[$key])) {
                return null;
            }
            $held    = \ErasureWorld::$held["{$key}.{$userId}"] ?? 0;
            $deleted = min($held, $limit);
            \ErasureWorld::$held["{$key}.{$userId}"] = $held - $deleted;

            return $deleted;
        }

        public function deleteDivergenceRow(int $userId): bool
        {
            return \ErasureWorld::touch('divergence', $userId);
        }

        public function countRows(string $table, string $column, int $userId): int
        {
            return \ErasureWorld::$held["{$table}.{$column}.{$userId}"] ?? 0;
        }
    }

    final class WatchMetaRepository
    {
        public function deleteByBatchPrefix(string $prefix, int $limit): ?int
        {
            $key = 'watchMeta.' . $prefix;
            if (!\ErasureWorld::touch('watchMeta', (int) explode('-', $prefix)[1])) {
                return null;
            }
            $held = \ErasureWorld::$held[$key] ?? 0;
            \ErasureWorld::$held[$key] = max(0, $held - $limit);

            return min($held, $limit);
        }
    }

    final class PostReachRepository
    {
        public static function deleteForAuthor(int $userId, int $limit = 200): ?int
        {
            return \ErasureWorld::touch('postViews', $userId) ? 0 : null;
        }
    }

    final class PushSubscriptionRepository
    {
        public function deleteAllForUser(int $userId): ?int
        {
            return \ErasureWorld::touch('push', $userId) ? 1 : null;
        }
    }

    final class FeedbackRepository
    {
        public function deleteForMember(int $userId): bool
        {
            return true;
        }
    }

    final class PageReadModelRepository
    {
        public static function softDeleteVotesForPage(int $pageId, bool $alsoByDispute = false): bool
        {
            return \ErasureWorld::touch($alsoByDispute ? 'reviewsAbout' : 'reviewsAboutButNotAll', $pageId);
        }
    }

    class ScoreRepository
    {
        public function deleteSelfPage(int $pageId): void
        {
            \ErasureWorld::touch('selfPage', $pageId);
        }
    }
}

namespace BCC\Trust\Core {
    /** Hands out one object that answers for all services a step asks. */
    final class Plugin
    {
        public static function instance(): self
        {
            return new self();
        }

        public function voteRemovalService(): self
        {
            return $this;
        }

        public function userInfoRepository(): self
        {
            return $this;
        }

        public function userLifecycleService(): self
        {
            return $this;
        }

        public function scoreRepository(): Repositories\ScoreRepository
        {
            return new Repositories\ScoreRepository();
        }

        /** @param list<int> $voters */
        public function removeVotesCastBy(array $voters, string $action, int $actor): void
        {
            \ErasureWorld::touch('votes', $voters[0]);
        }

        public function deleteByUserId(int $userId): int|false
        {
            return \ErasureWorld::touch('memberInfo', $userId) ? 1 : false;
        }

        public function purgeAttestationsFor(int $userId): bool
        {
            return \ErasureWorld::touch('attestations', $userId);
        }

        public function removePageWatchesOf(int $userId, float $deadline): string
        {
            return \ErasureWorld::touch('pageWatches', $userId) ? 'done' : 'failed';
        }

        public function deleteOperatorProfileOf(int $userId): bool
        {
            return \ErasureWorld::touch('operator', $userId);
        }
    }
}

namespace BCC\Trust\Disputes\Repositories {
    final class DisputeRepository
    {
        /** @return array{affected_dispute_ids: list<int>, committed: bool} */
        public static function cleanupForDeletedUser(int $userId): array
        {
            return ['affected_dispute_ids' => [5], 'committed' => \ErasureWorld::touch('disputes', $userId)];
        }

        public static function disputes_table(): string
        {
            return 'disputes';
        }

        public static function deleteForPage(int $pageId): bool
        {
            return \ErasureWorld::touch('disputesOnReviews', $pageId);
        }

        public static function invalidateDispute(int $disputeId): void
        {
            \ErasureWorld::$events[] = 'disputeCache:' . $disputeId;
        }

        public static function deleteForUser(int $userId): bool
        {
            return \ErasureWorld::touch('reports', $userId);
        }
    }

    final class UserReportRepository
    {
        public static function user_reports_table(): string
        {
            return 'userReports';
        }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    /** One wallet table: its delete empties it, unless it is told to fail in silence, as the real one. */
    abstract class ErasureWalletTable
    {
        public static function table(): string
        {
            return lcfirst(str_replace('Repository', '', substr((string) strrchr(static::class, '\\'), 1)));
        }

        public static function deleteForUser(int $userId): bool
        {
            $ran = \ErasureWorld::touch(static::table(), $userId);
            if ($ran) {
                unset(\ErasureWorld::$held[static::table() . '.user_id.' . $userId]);
            }
            (\ErasureWorld::$meanwhile[static::table()] ?? static fn () => null)();

            return $ran;
        }
    }

    final class ClaimRepository extends ErasureWalletTable
    {
    }

    final class CollectionSignalRepository extends ErasureWalletTable
    {
    }

    final class NftHoldingsRepository extends ErasureWalletTable
    {
    }

    final class NftSelectionRepository extends ErasureWalletTable
    {
    }

    final class SignalRepository extends ErasureWalletTable
    {
    }

    final class WalletRepository extends ErasureWalletTable
    {
    }
}

namespace BCC\Trust\Onchain\Services {
    final class ClaimService
    {
        /** @var list<array{0: int, 1: string, 2: int|null}> */
        public static array $purges = [];

        /** @var list<bool> did the account exist, call by call */
        public static array $accountExists = [];

        /** @return array{0: 'member'|'staff'|'system', 1: int|null} */
        public static function initiatorFor(int $subject, int $current): array
        {
            return $current <= 0 ? ['system', null] : ($current === $subject ? ['member', $subject] : ['staff', $current]);
        }

        public static function purgeForDeletedUser(int $userId, string $kind = 'system', ?int $actorId = null, bool $accountExists = false): bool
        {
            self::$purges[]        = [$userId, $kind, $actorId];
            self::$accountExists[] = $accountExists;

            return \BCC\Trust\Onchain\Repositories\ClaimRepository::deleteForUser($userId);
        }
    }
}
