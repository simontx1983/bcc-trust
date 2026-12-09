<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\REST\GroupsDiscoveryEndpoint;
use BCC\Trust\Tests\Support\GateOrder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Communities "All" ranks by activity (the project owner's decision,
 * 2026-12-08): the most
 * posts in the last 7 days first, then the most members, then the newest
 * group. Being on-chain verified no longer puts a group first, so an
 * auto-managed holder or delegator group with one member and no posts
 * stops leading the list. Nothing is hidden.
 *
 * The order is GroupsDiscoveryEndpoint::activityOrder(); the last test
 * pins that getList() sorts through it and nothing else.
 */
#[Group('unit')]
#[CoversClass(GroupsDiscoveryEndpoint::class)]
final class GroupsDiscoveryActivityOrderTest extends TestCase
{
    /**
     * @param list<array{posts: int, members: int, id: int}> $keys
     * @return list<int> the ids, in the order the list shows them
     */
    private static function order(array $keys): array
    {
        usort($keys, [GroupsDiscoveryEndpoint::class, 'activityOrder']);
        return array_column($keys, 'id');
    }

    public function testTheMostPostsComeFirst(): void
    {
        self::assertSame([3, 1, 2], self::order([
            ['posts' => 4, 'members' => 90, 'id' => 1],
            ['posts' => 0, 'members' => 500, 'id' => 2],
            ['posts' => 9, 'members' => 2, 'id' => 3],
        ]), 'posts outrank members: a busy small room beats a big quiet one');
    }

    public function testMembersBreakATieOnPosts(): void
    {
        self::assertSame([4, 7], self::order([
            ['posts' => 5, 'members' => 3, 'id' => 7],
            ['posts' => 5, 'members' => 40, 'id' => 4],
        ]));
    }

    public function testTheNewestGroupBreaksAFullTie(): void
    {
        // Given out of id order on purpose: a stable sort alone would keep
        // [10, 30, 20], so only the id key can produce this.
        self::assertSame([30, 20, 10], self::order([
            ['posts' => 0, 'members' => 1, 'id' => 10],
            ['posts' => 0, 'members' => 1, 'id' => 30],
            ['posts' => 0, 'members' => 1, 'id' => 20],
        ]));
    }

    public function testAnEmptyAutoGroupSinksBelowLivedInRoomsAndIsStillListed(): void
    {
        // The case behind the decision. Before, the two auto groups led
        // the list because they are verified.
        $order = self::order([
            ['posts' => 0, 'members' => 1, 'id' => 900],   // auto-managed holder group
            ['posts' => 12, 'members' => 40, 'id' => 100], // a chain Hall
            ['posts' => 2, 'members' => 3, 'id' => 500],   // a member-made room
            ['posts' => 0, 'members' => 1, 'id' => 901],   // another auto group
        ]);

        self::assertSame([100, 500, 901, 900], $order);
        self::assertCount(4, $order, 'nothing is hidden');
    }

    public function testAFailedPostCountFallsBackToSizeThenAge(): void
    {
        // GroupActivityHeatService answers null for every group when its
        // read fails; getList() sorts that as 0, so size then age decide.
        self::assertSame([9, 8, 6], self::order([
            ['posts' => 0, 'members' => 3, 'id' => 6],
            ['posts' => 0, 'members' => 7, 'id' => 8],
            ['posts' => 0, 'members' => 7, 'id' => 9],
        ]));
    }

    public function testGetListSortsOnlyThroughActivityOrderAndVerificationIsNotAKey(): void
    {
        $body = GateOrder::body(GateOrder::code('app/Domain/Core/REST/GroupsDiscoveryEndpoint.php'), 'getList');

        self::assertSame(1, substr_count($body, 'usort('), 'getList() sorts its rows once');
        self::assertStringContainsString(
            "usort(\$rows, static fn(array \$a, array \$b): int => self::activityOrder(\$a['sort'], \$b['sort']));",
            $body,
            'the one sort goes through activityOrder(), with nothing compared before it'
        );

        // The sort key a row carries is exactly posts, members and id.
        self::assertSame(1, preg_match("/'sort'\\s*=>\\s*\\[(.*?)\\]\\s*,/s", $body, $m), 'each row carries one sort key');
        self::assertArrayHasKey(1, $m);
        preg_match_all("/'(\\w+)'\\s*=>/", $m[1], $keys);
        self::assertSame(['posts', 'members', 'id'], $keys[1], 'verification is not part of the sort key');
    }
}
