<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Announcements\AnnouncementVisibility;
use BCC\Trust\Onchain\Services\PagePowerContext;
use BCC\Trust\Onchain\Services\PageClaimRolePolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Immutable scope consistency only; callers still require current power. */
final class AnnouncementAuthorScopeTest extends TestCase
{
    #[DataProvider('scopeCases')]
    public function testStoredScopeOnlyNarrowsCurrentAuthority(
        int $actorId,
        int $pageId,
        ?array $snapshot,
        PagePowerContext $context,
        bool $expected
    ): void {
        self::assertSame($expected, AnnouncementVisibility::authorScopeMatches($actorId, $pageId, $snapshot, $context));
    }

    public static function scopeCases(): iterable
    {
        $team = new PagePowerContext(22, 10, 7, 'representative', true, []);
        $snapshot = ['actor_user_id' => 22, 'page_id' => 10, 'owner_user_id' => 7,
            'role' => 'representative', 'links_unrestricted' => false, 'body_hash' => null];

        yield 'matching team item' => [22, 10, $snapshot, $team, true];
        yield 'recorded role stays original after a role change' => [22, 10, $snapshot,
            new PagePowerContext(22, 10, 7, 'administrator', true, []), true];
        yield 'matching confirmed owner absence' => [22, 10, ['owner_user_id' => null] + $snapshot,
            new PagePowerContext(22, 10, null, 'representative', true, []), true];
        yield 'legacy owner author' => [7, 10, null,
            new PagePowerContext(7, 10, 7, 'operator', true, []), true];
        yield 'legacy creator author' => [7, 10, null,
            new PagePowerContext(7, 10, 7, 'creator', true, []), true];
        yield 'legacy absence is not a team fallback' => [22, 10, null, $team, false];
        yield 'legacy absence is not an ownerless team fallback' => [22, 10, null,
            new PagePowerContext(22, 10, null, 'representative', true, []), false];
        yield 'legacy owner requires actual owner identity' => [22, 10, null,
            new PagePowerContext(22, 10, 7, 'operator', true, []), false];
        yield 'actor context mismatch' => [23, 10, $snapshot, $team, false];
        yield 'page context mismatch' => [22, 11, $snapshot, $team, false];
        yield 'recorded actor mismatch' => [22, 10, ['actor_user_id' => 23] + $snapshot, $team, false];
        yield 'recorded page mismatch' => [22, 10, ['page_id' => 11] + $snapshot, $team, false];
        yield 'recorded owner mismatch' => [22, 10, ['owner_user_id' => 8] + $snapshot, $team, false];
        yield 'absent owner does not match a current owner' => [22, 10, ['owner_user_id' => null] + $snapshot, $team, false];
        yield 'current owner absence does not match a recorded owner' => [22, 10, $snapshot,
            new PagePowerContext(22, 10, null, 'representative', true, []), false];
        yield 'zero actor cannot match' => [0, 10, $snapshot,
            new PagePowerContext(0, 10, 7, 'representative', true, []), false];
        yield 'zero page cannot match' => [22, 0, $snapshot,
            new PagePowerContext(22, 0, 7, 'representative', true, []), false];
    }

    public function testMatchingScopeDoesNotGrantARevokedPower(): void
    {
        $context = new PagePowerContext(22, 10, 7, 'representative', false, []);
        $snapshot = ['actor_user_id' => 22, 'page_id' => 10, 'owner_user_id' => 7,
            'role' => 'representative', 'links_unrestricted' => false, 'body_hash' => null];
        self::assertTrue(AnnouncementVisibility::authorScopeMatches(22, 10, $snapshot, $context));
        self::assertFalse($context->may(PageClaimRolePolicy::POWER_PUBLISH_ANNOUNCEMENTS));
    }
}
