<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Repositories {
    final class ClaimRepository
    {
        /** @var list<array<string,mixed>> */
        public static array $members = [];
        public static bool $unavailable = false;
        public static int $calls = 0;

        /** @return list<array<string,mixed>> */
        public static function liveTeamMembershipsForPageStrict(int $pageId, int $now): array
        {
            ++self::$calls;
            if (self::$unavailable) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Injected roster read failure.');
            }
            return self::$members;
        }
    }
}

namespace BCC\Trust\Core\Support {
    final class MemberSummaryPrefetcher
    {
        /** @var list<list<int>> */
        public static array $calls = [];

        /** @param list<int> $ids @return array<string,mixed> */
        public static function primeFor(array $ids, int $viewerId): array
        {
            self::$calls[] = $ids;
            return ['prefetch-marker' => $ids];
        }
    }
}

namespace BCC\Trust\Core {
    final class Plugin
    {
        /** @var array<int,array<string,mixed>> */
        public static array $summaries = [];
        /** @var list<array{int,int,array<string,mixed>|null}> */
        public static array $calls = [];

        public static function instance(): self
        {
            return new self();
        }

        public function userViewService(): object
        {
            return new class {
                /** @param array<string,mixed>|null $prefetched @return array<string,mixed>|null */
                public function getSummary(int $id, int $viewerId, ?array $prefetched): ?array
                {
                    Plugin::$calls[] = [$id, $viewerId, $prefetched];
                    return Plugin::$summaries[$id] ?? null;
                }
            };
        }
    }
}
