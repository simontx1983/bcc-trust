<?php

declare(strict_types=1);

/** Upstream doubles only: MemberSummaryPrefetcher, ProfileAccess and the named mapper stay real. */
namespace {
    if (!defined('ABSPATH')) { define('ABSPATH', sys_get_temp_dir() . '/'); }
    final class VisibleRefsWorld
    {
        public static array $calls = [];
        public static array $users = [];
        public static array $summaries = [];
        public static array $missingUsers = [];
        public static array $missingStates = [];
        public static array $failedSummaries = [];
        public static bool $primeFails = false;
        public static array $basicUsers = [];
        public static array $hiddenNames = [];
        public static array $avatars = [];
        public static bool $basicUnavailable = false;
        public static bool $avatarFails = false;
        public static bool $forbidFullSummary = true;
    }
    trait VisibleRefsStatDouble
    {
        public static function __callStatic(string $name, array $args): array
        {
            $ids = [];
            foreach ($args as $arg) { if (is_array($arg)) { $ids = $arg; break; } }
            VisibleRefsWorld::$calls[] = [static::class . '::' . $name, $ids];
            return [];
        }
        public function __call(string $name, array $args): array { return static::__callStatic($name, $args); }
    }
    function cache_users(array $ids): void
    {
        if (VisibleRefsWorld::$forbidFullSummary) { throw new \LogicException('Optional references must not prime full summaries.'); }
        VisibleRefsWorld::$calls[] = ['cache_users', $ids];
        if (VisibleRefsWorld::$primeFails) { throw new \BCC\Trust\Onchain\Repositories\RepositoryReadFailure('Stub', 'prime', 'injected'); }
        foreach ($ids as $id) { if (!isset(VisibleRefsWorld::$missingUsers[$id])) { VisibleRefsWorld::$users[$id] = (object) ['ID' => $id]; } }
    }
    function update_meta_cache(string $kind, array $ids): void { VisibleRefsWorld::$calls[] = ['update_meta_cache', $ids]; }
    function wp_cache_get(int $id, string $group): mixed { return $group === 'users' ? (VisibleRefsWorld::$users[$id] ?? false) : false; }
}
namespace BCC\Core\Permissions { final class Permissions { public static function is_admin(): bool { return false; } } }
namespace BCC\Core\PeepSo {
    final class PeepSoMediaCache
    {
        public static function cachedAvatarUrls(array $ids): array
        {
            \VisibleRefsWorld::$calls[] = ['cached_avatars', $ids];
            if (\VisibleRefsWorld::$avatarFails) { throw new \RuntimeException('Optional cache unavailable.'); }
            return array_intersect_key(\VisibleRefsWorld::$avatars, array_fill_keys($ids, true));
        }
    }
}
namespace BCC\Core\Repositories {
    final class PeepSoFollowerRepository { use \VisibleRefsStatDouble; }
    final class PeepSoPageRepository { use \VisibleRefsStatDouble; }
    final class UserMetaRepository
    {
        public const BATCH_MAX = 100;
        public static function valuesOrUnknown(array $ids, array $keys): array { \VisibleRefsWorld::$calls[] = ['hidden_halls', $ids]; return []; }
    }
}
namespace BCC\Trust\Core\Support {
    final class PrivacySettings
    {
        public const ARG_IGNORE_SEARCH_OPTOUT = 'bcc_ignore_search_optout';
        public static function prime(array $ids): void
        {
            \VisibleRefsWorld::$calls[] = ['privacy_prime', $ids];
            if (\VisibleRefsWorld::$primeFails) { throw new \BCC\Trust\Onchain\Repositories\RepositoryReadFailure('Stub', 'privacy', 'injected'); }
        }
        public static function flag(int $id, string $key): bool { return isset(\VisibleRefsWorld::$hiddenNames[$id]); }
    }
    final class ReactionTypeRegistry { public static function solidId(): ?int { return null; } }
    final class PageAccess { public static function hiddenAmong(array $ids, int $viewer, bool $fail = false): array { return []; } }
}
namespace BCC\Trust\Core\Repositories {
    final class AttestationRepository { use \VisibleRefsStatDouble; }
    final class GitHubRepository { use \VisibleRefsStatDouble; }
    final class UserSyncRepository { use \VisibleRefsStatDouble; }
    final class VoteRepository { use \VisibleRefsStatDouble; }
    final class XRepository { use \VisibleRefsStatDouble; }
}
namespace BCC\Trust\Disputes\Repositories { final class DisputeRepository { use \VisibleRefsStatDouble; } }
namespace BCC\Trust\Onchain\Repositories {
    final class AdminValidatorRepository
    {
        public static function usersStrictOrUnknown(array $ids): ?array
        {
            \VisibleRefsWorld::$calls[] = ['basic_rows', $ids];
            return \VisibleRefsWorld::$basicUnavailable ? null : array_intersect_key(\VisibleRefsWorld::$basicUsers, array_fill_keys($ids, true));
        }
    }
    final class HallRepository { use \VisibleRefsStatDouble; }
    final class WalletRepository { use \VisibleRefsStatDouble; }
}
namespace BCC\Trust\Core {
    final class Plugin
    {
        public static function instance(): self { return new self(); }
        public function userInfoRepository(): object
        {
            return new class { public function primeByUserIds(array $ids): void { \VisibleRefsWorld::$calls[] = ['user_info_prime', $ids]; } };
        }
        public function rankStateService(): object
        {
            return new class {
                public function memberStatesFor(array $ids): array
                {
                    \VisibleRefsWorld::$calls[] = ['member_states', $ids];
                    return array_diff_key(array_fill_keys($ids, ['member_state' => 'new_member']), \VisibleRefsWorld::$missingStates);
                }
            };
        }
        public function userViewService(): object
        {
            return new class {
                public function getSummary(int $id, int $viewer, ?array $prefetched): ?array
                {
                    \VisibleRefsWorld::$calls[] = ['summary', [$id]];
                    if (!isset($prefetched['member_states'][$id])) { throw new \LogicException('Summary would use its per-user fallback.'); }
                    if (isset(\VisibleRefsWorld::$failedSummaries[$id])) { throw new \BCC\Trust\Onchain\Repositories\RepositoryReadFailure('Stub', 'summary', 'injected'); }
                    return \VisibleRefsWorld::$summaries[$id] ?? null;
                }
            };
        }
    }
}
