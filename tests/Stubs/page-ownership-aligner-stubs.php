<?php

declare(strict_types=1);

/**
 * PageOwnershipAlignerTest: recording fakes for the aligner's collaborators.
 * Load only in a separate process, from setUp(), BEFORE the aligner is
 * autoloaded. State lives in AlignWorld.
 */

namespace {
    if (!defined('ABSPATH')) {
        define('ABSPATH', sys_get_temp_dir() . '/');
    }

    final class AlignWorld
    {
        public static bool $lockFree = true;
        /** false = the page's team could not be ended now */
        public static bool $teamEnded = true;
        /** @var list<int> pages whose team was asked to end */
        public static array $teamEnds = [];
        /** @var array{state: string, user_id: int|null}|null null = the read fails */
        public static ?array $desired = ['state' => 'UNCLAIMED', 'user_id' => null];
        /** @var bool|null null = the read fails */
        public static ?bool $holds = false;
        public static bool $releaseSkips = false;
        /** false = the page's owner row could not be written now */
        public static bool $ownerRowWritten = true;
        /** @var bool|null did the author own the page through a now-revoked claim; null = the read fails */
        public static ?bool $hadRevoked = false;
        /** @var list<int> user ids whose account is gone */
        public static array $deletedUsers = [];
        public static bool $existenceReadFails = false;
        /** @var list<string> advisory lock names held by someone else */
        public static array $busyLocks = [];
        /** @var array<string, mixed> the request's option cache (get_option answers from it first) */
        public static array $optionCache = [];
        /** @var list<int> what the discovery read answers (all pages, ascending) */
        public static array $departedPages = [];
        /** @var list<array{int, int}> discovery reads made: [after, limit] */
        public static array $discoveryReads = [];
        public static bool $swapSkips = false;
        /** What the delegator group's own aligner answers. */
        public static string $group = 'noop';
        /** @var list<array{int, list<string>}> page asked about, and the locks held at that moment */
        public static array $groupCalls = [];
        /** @var list<int> pages whose group has the wrong owner */
        public static array $groupPages = [];
        /** @var list<string> */
        public static array $held = [];
        /** @var array<int, int> page => post_author */
        public static array $author = [];
        /** @var array<int, int> page => the owner its score rows name; a page without rows is absent */
        public static array $scoreOwner = [];
        /** 'read' or 'move' = that statement on the score rows fails, this many times */
        public static string $scoreFails = '';
        public static int $scoreFailures = 0;
        /** @var int|null a different person who is the page's PeepSo owner; 0 = nobody, null = the read fails */
        public static ?int $otherOwner = 0;
        /** @var list<string> */
        public static array $errors = [];

        public static function scoreStatement(string $which): void
        {
            if (self::$scoreFails === $which && self::$scoreFailures > 0) {
                --self::$scoreFailures;
                throw new \RuntimeException($which . ' did not run');
            }
        }
        /** @var array<string, mixed> */
        public static array $options = [];
        /** @var list<string> */
        public static array $calls = [];
        /** @var list<int> pages whose former authors' kept rows were deleted */
        public static array $rowsSettled = [];
        /** @var list<string> "page:author" at the moment the page was marked for a refresh */
        public static array $refreshed = [];
        /** @var list<int> the owner in the score rows at each refresh */
        public static array $scoreAtRefresh = [];
        /** @var list<array<string, mixed>> */
        public static array $logRows = [];
        /** @var list<int> pages whose owner row was asked for */
        public static array $ownerRows = [];
        /** @var list<string> */
        public static array $metrics = [];
        /** @var list<array{string, array<int, mixed>}> */
        public static array $scheduled = [];

        public static function reset(): void
        {
            self::$lockFree     = true;
            self::$teamEnded    = true;
            self::$teamEnds     = [];
            self::$desired      = ['state' => 'UNCLAIMED', 'user_id' => null];
            self::$holds        = false;
            self::$releaseSkips = false;
            self::$ownerRowWritten = true;
            self::$hadRevoked   = false;
            self::$deletedUsers = [];
            self::$existenceReadFails = false;
            self::$busyLocks    = [];
            self::$optionCache  = [];
            self::$departedPages  = [];
            self::$discoveryReads = [];
            self::$swapSkips    = false;
            self::$group        = 'noop';
            self::$groupCalls   = [];
            self::$groupPages   = [];
            self::$held         = [];
            self::$author       = [];
            self::$scoreOwner   = [];
            self::$scoreFails   = '';
            self::$scoreFailures = 0;
            self::$otherOwner   = 0;
            self::$errors       = [];
            self::$options      = [];
            self::$calls        = [];
            self::$rowsSettled  = [];
            self::$refreshed    = [];
            self::$logRows      = [];
            self::$ownerRows    = [];
            self::$metrics      = [];
            self::$scheduled    = [];
        }
    }

    function clean_post_cache(int $postId): void
    {
    }

    function get_userdata(int $userId): object|false
    {
        return in_array($userId, \AlignWorld::$deletedUsers, true) ? false : (object) ['ID' => $userId];
    }

    function get_post_field(string $field, int $postId): int
    {
        return \AlignWorld::$author[$postId] ?? 0;
    }

    function wp_next_scheduled(string $hook, array $args = []): int|false
    {
        foreach (\AlignWorld::$scheduled as [$h, $a]) {
            if ($h === $hook && $a === $args) {
                return time() + 60;
            }
        }
        return false;
    }

    function wp_schedule_single_event(int $ts, string $hook, array $args = []): bool
    {
        \AlignWorld::$scheduled[] = [$hook, $args];
        return true;
    }

    function get_option(string $key, mixed $default = false): mixed
    {
        if (array_key_exists($key, \AlignWorld::$optionCache)) {
            return \AlignWorld::$optionCache[$key]; // the request-cached copy
        }
        return \AlignWorld::$options[$key] ?? $default;
    }

    function update_option(string $key, mixed $value, mixed $autoload = null): bool
    {
        \AlignWorld::$options[$key]     = $value;
        \AlignWorld::$optionCache[$key] = $value;
        return true;
    }

    function wp_cache_delete(string $key, string $group = ''): bool
    {
        if ($group === 'options') {
            unset(\AlignWorld::$optionCache[$key]);
        }
        return true;
    }

    function wp_cache_get(string $key, string $group = ''): mixed
    {
        return false;
    }

    function wp_cache_set(string $key, mixed $value, string $group = ''): bool
    {
        return true;
    }
}

namespace BCC\Core\DB {
    final class AdvisoryLock
    {
        public static function acquire(string $key, int $timeout = 0): bool
        {
            if (!\AlignWorld::$lockFree || in_array($key, \AlignWorld::$busyLocks, true)) {
                return false;
            }
            \AlignWorld::$held[] = $key;

            return true;
        }

        public static function release(string $key): void
        {
            \AlignWorld::$held = array_values(array_diff(\AlignWorld::$held, [$key]));
        }
    }
}

namespace BCC\Core\Observability {
    final class DegradationMetrics
    {
        public static function record(string $subsystem, string $event = 'activation'): void
        {
            \AlignWorld::$metrics[] = $subsystem . '/' . $event;
        }
    }
}

namespace BCC\Core\Log {
    final class Logger
    {
        /** @param array<string, mixed> $c */
        public static function warning(string $m, array $c = []): void {}
        /** @param array<string, mixed> $c */
        public static function error(string $m, array $c = []): void
        {
            \AlignWorld::$errors[] = $m;
        }
        /** @param array<string, mixed> $c */
        public static function info(string $m, array $c = []): void {}
    }
}

namespace BCC\Trust\Onchain\Repositories {
    final class ClaimRepository
    {
        public const OPERATOR_UNCLAIMED = 'UNCLAIMED';
        public const OPERATOR_RESOLVED  = 'RESOLVED';
        public const OPERATOR_AMBIGUOUS = 'AMBIGUOUS';

        /** @return array{state: string, user_id: int|null} */
        public static function resolveVerifiedOperatorForPageStrict(int $pageId): array
        {
            if (\AlignWorld::$desired === null) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'read failed');
            }
            return \AlignWorld::$desired;
        }

        /** @return list<int> */
        public static function pagesOwnedByDepartedAuthors(int $afterPageId, int $limit): array
        {
            \AlignWorld::$discoveryReads[] = [$afterPageId, $limit];
            $after = array_values(array_filter(\AlignWorld::$departedPages, static fn (int $p): bool => $p > $afterPageId));
            return array_slice($after, 0, $limit);
        }

        public static function deleteRowsOfFormerAuthors(?int $pageId = null): void
        {
            \AlignWorld::$rowsSettled[] = $pageId ?? 0;
        }

        public static function accountExistsStrict(int $userId): bool
        {
            if (\AlignWorld::$existenceReadFails) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'read failed');
            }
            return !in_array($userId, \AlignWorld::$deletedUsers, true);
        }

        public static function userHadRevokedOwnerRowOnPage(int $userId, int $pageId): bool
        {
            if (\AlignWorld::$hadRevoked === null) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'read failed');
            }
            return \AlignWorld::$hadRevoked;
        }

        public static function userHoldsPageThroughAnyClaim(int $userId, int $pageId): bool
        {
            if (\AlignWorld::$holds === null) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'read failed');
            }
            return \AlignWorld::$holds;
        }
    }
}

namespace BCC\Trust\Core\Repositories {
    final class PeepSoQueryRepository
    {
        public static function otherPageOwnerId(int $pageId, int $userId): ?int
        {
            return \AlignWorld::$otherOwner;
        }
    }
}

namespace BCC\Trust\Onchain\Services {
    final class BonusService
    {
        public static function clearForUnownedPage(int $pageId): void
        {
            \AlignWorld::$calls[] = 'bonus_clear:' . $pageId;
        }

        public static function recomputeAndApply(int $pageId, int $userId): string
        {
            \AlignWorld::$calls[] = 'bonus:' . $pageId . ':' . $userId;

            return 'written';
        }
    }

    final class DelegatorGroupOwnerAligner
    {
        public const OUTCOME_NOOP    = 'noop';
        public const OUTCOME_ALIGNED = 'aligned';

        public static function align(int $pageId): string
        {
            \AlignWorld::$groupCalls[] = [$pageId, \AlignWorld::$held];

            return \AlignWorld::$group;
        }

        /** @return list<int> */
        public static function discover(): array
        {
            return \AlignWorld::$groupPages;
        }
    }

    final class ValidatorRelationshipService
    {
        public static function giveNewPageItsOwner(int $pageId): bool
        {
            \AlignWorld::$ownerRows[] = $pageId;
            return \AlignWorld::$ownerRowWritten;
        }

        public static function endTeamOfUnownedPage(int $pageId): bool
        {
            \AlignWorld::$teamEnds[] = $pageId;

            return \AlignWorld::$teamEnded;
        }
    }

    final class RelationshipLogWriter
    {
        /** @param array<string, mixed> $event */
        public static function appendStandalone(array $event): bool
        {
            \AlignWorld::$logRows[] = $event;
            return true;
        }
    }
}

namespace BCC\Trust\Core {
    final class Plugin
    {
        public static function instance(): self
        {
            return new self();
        }

        public function scoreRepository(): object
        {
            return new class {
                public function namesAnotherThanTheAuthor(int $pageId): bool
                {
                    \AlignWorld::scoreStatement('read');

                    return isset(\AlignWorld::$scoreOwner[$pageId])
                        && \AlignWorld::$scoreOwner[$pageId] !== (\AlignWorld::$author[$pageId] ?? 0);
                }

                public function followTheAuthor(int $pageId): void
                {
                    \AlignWorld::scoreStatement('move');
                    \AlignWorld::$scoreOwner[$pageId] = \AlignWorld::$author[$pageId] ?? 0;
                    \AlignWorld::$calls[]             = "score:{$pageId}:" . \AlignWorld::$scoreOwner[$pageId];
                }
            };
        }

        public function peepSoIntegration(): object
        {
            return new class {
                public function onPageClaimed(int $userId, int $pageId): void
                {
                    \AlignWorld::$calls[] = "claimed:{$pageId}:{$userId}";
                    if ((\AlignWorld::$author[$pageId] ?? 0) === 0) {
                        \AlignWorld::$author[$pageId] = $userId; // only ever from 0
                    }
                }

                public function swapClaimedPageOwner(int $pageId, int $fromUserId, int $toUserId): bool
                {
                    \AlignWorld::$calls[] = "swap:{$pageId}:{$fromUserId}:{$toUserId}";
                    if (\AlignWorld::$swapSkips || (\AlignWorld::$author[$pageId] ?? 0) !== $fromUserId) {
                        return false; // a ban, or the author changed: left in place
                    }
                    \AlignWorld::$author[$pageId] = $toUserId;
                    return true;
                }

                public function releaseClaimedPage(int $pageId, int $userId): bool
                {
                    \AlignWorld::$calls[] = "release:{$pageId}:{$userId}";
                    if (\AlignWorld::$releaseSkips) {
                        return false; // e.g. a banned owner: left in place
                    }
                    \AlignWorld::$author[$pageId] = 0;
                    return true;
                }
            };
        }
    }
}

namespace BCC\Trust\Core\Services {
    final class PageReadModelSync
    {
        public static function markDirty(int $pageId): void
        {
            \AlignWorld::$refreshed[]      = $pageId . ':' . (\AlignWorld::$author[$pageId] ?? 0);
            \AlignWorld::$scoreAtRefresh[] = \AlignWorld::$scoreOwner[$pageId] ?? 0;
        }
    }
}
