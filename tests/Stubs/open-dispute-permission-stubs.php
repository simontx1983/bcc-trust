<?php
/**
 * MemberOpenDisputePermissionTest ONLY: a dispute repository that answers what
 * the test says. Load only in a separate process.
 */

declare(strict_types=1);

namespace BCC\Trust\Disputes\Repositories;

final class DisputeRepository
{
    public const LIMIT_DAYS = 30;

    /** @var array{reason_code: string, next_action_at: string|null}|null */
    public static ?array $refusal = null;
    public static bool $fails = false;
    /** @var list<array{int, int}> */
    public static array $asked = [];

    /** @return array{reason_code: string, next_action_at: string|null}|null */
    public static function openingRefusal(int $pageId, int $ownerId): ?array
    {
        self::$asked[] = [$pageId, $ownerId];

        return self::$fails
            ? throw new \BCC\Trust\Onchain\Repositories\RepositoryReadFailure(self::class, __FUNCTION__, 'test')
            : self::$refusal;
    }
}
