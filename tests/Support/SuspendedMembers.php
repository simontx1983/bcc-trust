<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Support;

/**
 * Who is suspended, for the tests of what hangs off a post: stands in for
 * `Plugin::userInfoRepository()` and answers its one method,
 * suspendedAmongOrUnknown(). The real statement and its failed read are
 * UserInfoReadFailureTest's. $admins feeds the `user_can()` doubles.
 */
final class SuspendedMembers
{
    /** @var list<int> */
    public static array $suspended = [];

    /** The suspension cannot be read. */
    public static bool $unreadable = false;

    /** @var list<int> */
    public static array $admins = [];

    /** @var list<list<int>> the ids of every read, in order */
    public static array $reads = [];

    public static function reset(): void
    {
        self::$suspended  = [];
        self::$unreadable = false;
        self::$admins     = [];
        self::$reads      = [];
    }

    /**
     * @param list<int> $userIds
     * @return list<int>|null
     */
    public function suspendedAmongOrUnknown(array $userIds): ?array
    {
        self::$reads[] = $userIds;

        return self::$unreadable ? null : array_values(array_intersect($userIds, self::$suspended));
    }
}
