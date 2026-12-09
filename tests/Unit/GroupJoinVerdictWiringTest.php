<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * F-244 wiring: every surface that offers Join takes the verdict from
 * GroupsService (GroupJoinVerdictTest pins the logic itself).
 *
 *   - discovery and the profile Groups tab read the viewer's raw statuses
 *     in ONE batched call and pass them to GroupsService::listJoinFields();
 *   - the tab keeps no local copy of the join/leave logic;
 *   - the community card only passes the verdict through — it never
 *     recomputes it.
 */
final class GroupJoinVerdictWiringTest extends TestCase
{
    private static function source(string $rel): string
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $rel);
        return (string) preg_replace('/\s+/', ' ', $src);
    }

    /** @return array<string, array{string}> */
    public static function listSurfaces(): array
    {
        return [
            'discovery'   => ['app/Domain/Core/REST/GroupsDiscoveryEndpoint.php'],
            'profile tab' => ['app/Domain/Core/REST/UserGroupsEndpoint.php'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('listSurfaces')]
    public function testListSurfacesUseTheBatchedReadAndTheSharedVerdict(string $file): void
    {
        $src = self::source($file);

        self::assertSame(1, substr_count($src, 'PeepSoGroupRepository::findUserMembershipStatuses('), 'one batched status read');
        self::assertStringContainsString('->listJoinFields(', $src);
        self::assertStringContainsString('=== null ? false :', $src, 'a failed read reaches the verdict as FALSE (unavailable)');
    }

    /**
     * F-477: every surface reads the trust minimum through the ONE guarded
     * reader (TrustGateMinRepository over bcc-core's PostMetaRepository),
     * never get_post_meta(), and the list surfaces pass the tri-state to the
     * verdict (null = `unavailable`), not a cast-to-zero.
     *
     * @return array<string, array{string, string}>
     */
    public static function trustMinSurfaces(): array
    {
        return [
            'discovery'   => ['app/Domain/Core/REST/GroupsDiscoveryEndpoint.php', 'TrustGateMinRepository::forGroups('],
            'profile tab' => ['app/Domain/Core/REST/UserGroupsEndpoint.php', 'TrustGateMinRepository::forGroups('],
            'group page'  => ['app/Domain/Core/Services/GroupsService.php', 'TrustGateMinRepository::forGroup('],
            'join door'   => ['app/Domain/Core/REST/MyGroupsEndpoint.php', 'TrustGateMinRepository::forGroup('],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('trustMinSurfaces')]
    public function testEverySurfaceReadsTheTrustMinimumThroughTheOneGuardedReader(string $file, string $call): void
    {
        $src = self::source($file);

        self::assertStringContainsString($call, $src);
        self::assertStringNotContainsString("'_bcc_trust_gate_min'", $src, 'the key lives in TrustGateMinRepository only');
        self::assertStringNotContainsString('update_meta_cache(', $src, 'no WP meta-cache warm-up for a gate read');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('listSurfaces')]
    public function testListSurfacesPassTheTriStateMinimumToTheVerdict(string $file): void
    {
        $src = self::source($file);

        self::assertStringContainsString('$trustMinByGroup === null ? null : ($trustMinByGroup[$groupId] ?? 0)', $src);
        self::assertStringNotContainsString("(int) (\$row['trust_min'] ?? 0)", $src);
        self::assertStringNotContainsString('$trustMin ?? 0', $src);
    }

    public function testTheProfileTabKeepsNoLocalJoinOrLeaveLogic(): void
    {
        $src = self::source('app/Domain/Core/REST/UserGroupsEndpoint.php');

        self::assertStringNotContainsString('function canJoin(', $src);
        self::assertStringNotContainsString('function canLeave(', $src);
        self::assertStringContainsString('->leavePermission(', $src);
    }

    public function testTheCommunityCardPassesTheVerdictThrough(): void
    {
        $src = self::source('app/Domain/Core/Services/CardViewService.php');

        foreach (['can_join', 'can_request_join', 'viewer_membership_status'] as $key) {
            self::assertStringContainsString("'{$key}' => \$groupData['{$key}'] ?? null,", $src);
        }
    }

    public function testTheGroupPageGivesItsHeroCardItsOwnVerdict(): void
    {
        $src = self::source('app/Domain/Core/Services/GroupsService.php');

        self::assertStringContainsString("'can_join' => \$permissions['can_join'],", $src);
        self::assertStringContainsString("'can_request_join' => \$permissions['can_request_join'],", $src);
    }
}
