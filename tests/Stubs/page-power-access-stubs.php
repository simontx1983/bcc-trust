<?php

declare(strict_types=1);

namespace {
    final class PagePowerWorld
    {
        public static bool $validator = true;
        public static bool $published = true;
        public static bool $eligible = true;
        public static bool $pageVisible = true;
        public static ?string $role = 'representative';
        public static bool $reconfirmed = true;
        public static ?int $owner = 601;
        public static bool $ambiguous = false;
        public static bool $readFails = false;
        public static bool $lockBusy = false;
        /** @var array<mixed>|null */
        public static ?array $settings = [];
        /** @var list<string> */
        public static array $calls = [];
        public static ?\Closure $onLock = null;

        public static function reset(): void
        {
            self::$validator = true;
            self::$published = true;
            self::$eligible = true;
            self::$pageVisible = true;
            self::$role = 'representative';
            self::$reconfirmed = true;
            self::$owner = 601;
            self::$ambiguous = false;
            self::$readFails = false;
            self::$lockBusy = false;
            self::$settings = [];
            self::$calls = [];
            self::$onLock = null;
        }
    }
}

namespace BCC\Trust\Core\Support {
    final class PageAccess
    {
        public static function viewerMaySeeId(int $pageId, int $viewerId, ?bool $viewerIsExempt = null): bool
        {
            \PagePowerWorld::$calls[] = 'visible:' . $pageId . ':' . $viewerId . ':' . ($viewerIsExempt === false ? 'no-exemption' : 'request-exemption');
            return \PagePowerWorld::$pageVisible;
        }
    }
}

namespace BCC\Trust\Onchain\Services {
    final class ValidatorPageOperatorAuthority
    {
        public const DECISION_OPERATOR = 'operator';
        public const DECISION_DENIED = 'denied';
        public const PUBLIC_REASON = 'not_claimer';

        /** Legacy tuple compatibility for actual announcement adapters. */
        public static function decide(int $pageId, int $viewerId): array
        {
            \PagePowerWorld::$calls[] = 'legacy-authority:' . $pageId . ':' . $viewerId;
            if (\PagePowerWorld::$readFails) {
                throw new \BCC\Trust\Onchain\Repositories\RepositoryReadFailure(self::class, __FUNCTION__, 'unavailable');
            }
            $reason = $viewerId <= 0 ? 'auth_required'
                : (($pageId <= 0 || !\PagePowerWorld::$validator || !\PagePowerWorld::$published) ? 'not_a_validator_page'
                : (\PagePowerWorld::$ambiguous ? 'claim_ambiguous'
                : (\PagePowerWorld::$owner === null ? 'claim_absent'
                : (\PagePowerWorld::$owner !== $viewerId ? self::PUBLIC_REASON : null))));
            return ['decision' => $reason === null ? self::DECISION_OPERATOR : self::DECISION_DENIED,
                'reason' => $reason, 'operator_user_id' => $reason === null ? $viewerId : null];
        }

        public static function isValidatorPage(int $pageId): bool
        {
            \PagePowerWorld::$calls[] = 'validator:' . $pageId;
            return \PagePowerWorld::$validator;
        }
    }

    final class ValidatorLinkTargetCheck
    {
        public static function eligible(int $actorId): bool
        {
            \PagePowerWorld::$calls[] = 'eligible:' . $actorId;
            return \PagePowerWorld::$eligible;
        }
    }

    final class ValidatorTeamService
    {
        /** @return array{role: string|null, reconfirmed: bool} */
        public static function placeOnPage(int $actorId, int $pageId): array
        {
            \PagePowerWorld::$calls[] = 'place:' . $actorId . ':' . $pageId;
            if (\PagePowerWorld::$readFails) {
                throw new \BCC\Trust\Onchain\Repositories\RepositoryReadFailure('test', 'place', 'unavailable');
            }
            if (\PagePowerWorld::$ambiguous) {
                throw new RelationshipRefusal('ownership_unresolved', 409);
            }
            return ['role' => \PagePowerWorld::$role, 'reconfirmed' => \PagePowerWorld::$reconfirmed];
        }
    }

    final class PageTeamSettings
    {
        /** @return array<mixed>|null */
        public static function read(int $pageId): ?array
        {
            \PagePowerWorld::$calls[] = 'settings:' . $pageId;
            return \PagePowerWorld::$settings;
        }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    final class PagePowerReadRepository
    {
        public const MAX_PAGES = 100;
        public const MAX_PAIRS = 500;

        /** @param list<int> $ids @return array<int,int> */
        public static function validatorPageAuthors(array $ids): array
        {
            $out = [];
            foreach (self::validatorPageFacts($ids) as $id => $fact) { $out[$id] = $fact['author_id']; }
            return $out;
        }

        /** @param list<int> $ids @return array<int,array{author_id:int,published:bool}> */
        public static function validatorPageFacts(array $ids): array
        {
            $out = [];
            foreach ($ids as $id) {
                \PagePowerWorld::$calls[] = 'validator:' . $id;
                if (\PagePowerWorld::$validator) {
                    $out[$id] = ['author_id' => 601, 'published' => \PagePowerWorld::$published];
                }
            }
            return $out;
        }
    }

    final class ClaimRepository
    {
        public const OPERATOR_RESOLVED = 'resolved';
        public const OPERATOR_UNCLAIMED = 'unclaimed';
        public const OPERATOR_AMBIGUOUS = 'ambiguous';

        /** @return array{state: string, user_id: int|null} */
        public static function resolveVerifiedOperatorForPageStrict(int $pageId): array
        {
            \PagePowerWorld::$calls[] = 'owner:' . $pageId;
            return [
                'state' => \PagePowerWorld::$ambiguous ? self::OPERATOR_AMBIGUOUS : (\PagePowerWorld::$owner === null ? self::OPERATOR_UNCLAIMED : self::OPERATOR_RESOLVED),
                'user_id' => \PagePowerWorld::$owner,
            ];
        }
    }
}

namespace BCC\Core\DB {
    final class AdvisoryLock
    {
        public static function acquire(string $key, int $timeout = 0): bool
        {
            \PagePowerWorld::$calls[] = 'acquire:' . $key;
            if (\PagePowerWorld::$onLock !== null) {
                (\PagePowerWorld::$onLock)();
            }
            return !\PagePowerWorld::$lockBusy;
        }

        public static function release(string $key): bool
        {
            \PagePowerWorld::$calls[] = 'release:' . $key;
            return true;
        }
    }
}
