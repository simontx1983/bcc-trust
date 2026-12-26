<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\ValidatorFleetReadService as Fleet;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Support\ValidatorIndexCleanRuns;
use BCC\Trust\Onchain\Support\ValidatorStatusProjection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The operator dashboard's rows: owned pages first, then pages the member
 * helps manage. The collaborators (claim, team and validator reads, the page
 * privacy gate, the eligibility check) are stubs; the composer, the status
 * projection and the role policy are the real ones.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(Fleet::class)]
final class ValidatorFleetReadServiceTest extends TestCase
{
    private const VIEWER = 7;
    private const CHAIN  = 5;
    private const R0 = '2026-11-24 16:00:00';
    private const R1 = '2026-11-24 12:00:00';
    private const R2 = '2026-11-24 08:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/breaker-real-stubs.php';
        \BccBreakerStore::reset();
        ValidatorStatusProjection::reset();
        update_option('bcc_onchain_last_success_' . self::CHAIN, time() - 60, false);
        ValidatorIndexCleanRuns::record(self::CHAIN, self::R2);
        ValidatorIndexCleanRuns::record(self::CHAIN, self::R1);
        ValidatorIndexCleanRuns::record(self::CHAIN, self::R0);

        $GLOBALS['fleet'] = [
            'owned' => [], 'teams' => [], 'pages' => [], 'cards' => [], 'counts' => [], 'hidden' => [], 'eligible' => true,
            'teams_fail' => false, 'counts_fail' => false, 'calls' => [],
        ];
        eval('namespace BCC\Trust\Onchain\Repositories; final class ClaimRepository { public static function listVerifiedValidatorPagesForUser(int $u, int $l = 100): array { $GLOBALS["fleet"]["calls"][] = ["owned", $u, $l]; return $GLOBALS["fleet"]["owned"]; } }');
        eval('namespace BCC\Trust\Onchain\Repositories; final class ValidatorTeamReadRepository {
            public const MAX_LIMIT = 100;
            public static function activeTeams(int $u, int $b, int $l): array { $GLOBALS["fleet"]["calls"][] = ["teams", $u, $b, $l]; if ($GLOBALS["fleet"]["teams_fail"]) { throw new RepositoryReadFailure(self::class, "activeTeams", "x"); } return $GLOBALS["fleet"]["teams"]; }
            public static function pages(array $ids): array { return array_intersect_key($GLOBALS["fleet"]["pages"], array_flip($ids)); }
            public static function countsByPage(array $ids, int $now): array { $GLOBALS["fleet"]["calls"][] = ["counts", $ids]; if ($GLOBALS["fleet"]["counts_fail"]) { throw new RepositoryReadFailure(self::class, "countsByPage", "x"); } return array_intersect_key($GLOBALS["fleet"]["counts"], array_flip($ids)); }
        }');
        eval('namespace BCC\Trust\Onchain\Repositories; final class ValidatorRepository { public static function findCardRowsByPageIds(array $ids): array { return array_intersect_key($GLOBALS["fleet"]["cards"], array_flip($ids)); } }');
        eval('namespace BCC\Trust\Core\Support; final class PageAccess { public static function visibleAmong(array $ids, int $viewer): array { $GLOBALS["fleet"]["calls"][] = ["visible", $ids, $viewer]; return array_values(array_filter($ids, static fn (int $id): bool => !in_array($id, $GLOBALS["fleet"]["hidden"], true))); } }');
        eval('namespace BCC\Trust\Onchain\Services; final class ValidatorLinkTargetCheck { public static function eligible(int $u): bool { $GLOBALS["fleet"]["calls"][] = ["eligible", $u]; return $GLOBALS["fleet"]["eligible"]; } }');
    }

    /** @param array<string, mixed> $over */
    private static function ownedRow(int $validatorId, ?int $pageId, array $over = []): object
    {
        return (object) ($over + [
            'claim_id' => '1', 'claim_role' => 'operator', 'claim_status' => 'verified', 'validator_id' => (string) $validatorId,
            'chain_id' => (string) self::CHAIN, 'chain_slug' => 'cosmos', 'chain_name' => 'Cosmos Hub', 'chain_type' => 'cosmos',
            'moniker' => 'Owned Node', 'operator_address' => 'cosmosvaloper1owned', 'validator_status' => 'active', 'status' => 'active',
            'uptime_30d' => '99.50', 'commission_rate' => '5.00', 'voting_power_rank' => '3', 'total_stake' => '1000.00000000',
            'self_stake' => '10.00000000', 'delegator_count' => '12', 'jailed_count' => '0', 'fetched_at' => '2026-08-01 00:00:00',
            'last_indexed_at' => self::R0, 'page_id' => $pageId === null ? null : (string) $pageId, 'page_slug' => $pageId === null ? null : 'owned-node',
            'uptime_at' => gmdate('Y-m-d H:i:s', time() - 3600), 'uptime_window_blocks' => '10000', 'uptime_missed_blocks' => '50',
        ]);
    }

    /** @param array<string, mixed> $over */
    private static function cardRow(int $validatorId, array $over = []): object
    {
        return (object) ($over + [
            'validator_id' => (string) $validatorId, 'chain_slug' => 'osmosis', 'chain_name' => 'Osmosis', 'chain_type' => 'cosmos',
            'operator_address' => 'osmovaloper1team', 'status' => 'active', 'uptime_30d' => '98.00', 'commission_rate' => '10.00',
            'voting_power_rank' => '9', 'total_stake' => '500.00000000', 'self_stake' => '5.00000000', 'delegator_count' => '4',
            'jailed_count' => '0', 'fetched_at' => '2026-08-02 00:00:00', 'moniker' => 'Team Node', 'chain_id' => (string) self::CHAIN,
            'last_indexed_at' => self::R0, 'logo_url' => null, 'native_token' => 'osmo', 'vote_account' => null,
            'uptime_at' => gmdate('Y-m-d H:i:s', time() - 3600), 'uptime_window_blocks' => '10000', 'uptime_missed_blocks' => '200',
        ]);
    }

    /** One team page: membership, page label, validator card row. */
    private static function teamPage(int $pageId, string $role, string $slug = 'team-node', int $validatorId = 50): void
    {
        $GLOBALS['fleet']['teams'][] = ['membership_id' => 1000 + $pageId, 'page_id' => $pageId, 'role' => $role];
        $GLOBALS['fleet']['pages'][$pageId] = ['page_id' => $pageId, 'title' => 'Team Node', 'slug' => $slug];
        $GLOBALS['fleet']['cards'][$pageId] = [self::cardRow($validatorId)];
    }

    // ── Owned rows ─────────────────────────────────────────────────────

    public function testAnOwnedRowCarriesItsRelationshipSignalsAndCounts(): void
    {
        $GLOBALS['fleet']['owned'] = [self::ownedRow(21, 31)];
        $GLOBALS['fleet']['counts'][31] = ['active' => 2, 'pending' => 1];

        $items = Fleet::forViewer(self::VIEWER);

        self::assertCount(1, $items);
        $row = $items[0];
        self::assertSame('owner', $row['relationship']);
        self::assertNull($row['team_role']);
        self::assertSame('operator', $row['claim_role']);
        self::assertSame('verified', $row['claim_status']);
        self::assertSame(31, $row['page_id']);
        self::assertSame('owned-node', $row['page_slug']);
        self::assertSame(['slug' => 'cosmos', 'name' => 'Cosmos Hub', 'type' => 'cosmos'], $row['chain']);
        self::assertSame(['id' => 21, 'moniker' => 'Owned Node', 'operator_address' => 'cosmosvaloper1owned'], $row['validator']);
        self::assertSame('active', $row['chain_reported_status']);
        self::assertSame(['active' => 2, 'pending' => 1], $row['team']);
        self::assertSame([
            'status' => 'active', 'uptime_30d' => 0.995, 'commission_rate' => 0.05, 'voting_power_rank' => 3,
            'delegator_count' => 12, 'jailed_count' => 0,
        ], $row['signals']);
    }

    /** An operator's own list names a validator as its page does. */
    public function testAValidatorWithoutANameIsNamedByItsPageOrItsAddress(): void
    {
        $address = 'cosmosvaloper1owned';
        $GLOBALS['fleet']['owned'] = [
            self::ownedRow(21, 31, ['moniker' => null, 'page_title' => 'Owned Page']),
            self::ownedRow(22, 32, ['moniker' => '', 'page_title' => $address]),
            self::ownedRow(23, null, ['moniker' => null, 'page_title' => null]),
        ];
        self::teamPage(41, 'administrator');
        $GLOBALS['fleet']['pages'][41]['title'] = 'osmovaloper1team';
        $GLOBALS['fleet']['cards'][41]          = [self::cardRow(50, ['moniker' => ''])];
        self::teamPage(42, 'administrator');
        $GLOBALS['fleet']['pages'][42]['title'] = 'Team Page';
        $GLOBALS['fleet']['cards'][42]          = [self::cardRow(51, ['moniker' => ''])];

        $names = [];
        foreach (Fleet::forViewer(self::VIEWER) as $row) {
            $names[$row['validator']['id']] = $row['validator']['moniker'];
        }
        ksort($names);

        self::assertSame([
            21 => 'Owned Page',
            22 => 'Unnamed validator cosmos...wned',
            23 => 'Unnamed validator cosmos...wned',
            50 => 'Unnamed validator osmova...team',
            51 => 'Team Page',
        ], $names);
    }

    /** A Cosmos figure never measured over the chain's window is not shown here either. */
    public function testAnUnmeasuredCosmosFigureIsNotShown(): void
    {
        $GLOBALS['fleet']['owned'] = [self::ownedRow(21, 31, ['uptime_at' => null, 'uptime_window_blocks' => null, 'uptime_missed_blocks' => null])];

        self::assertNull(Fleet::forViewer(self::VIEWER)[0]['signals']['uptime_30d']);
    }

    /** ⭐ The closed signal key set: no stake, no fetched date, ever. */
    public function testTheSignalsCarryExactlyTheAllowlistedKeys(): void
    {
        $GLOBALS['fleet']['owned'] = [self::ownedRow(21, 31)];
        self::teamPage(32, 'administrator');

        foreach (Fleet::forViewer(self::VIEWER) as $row) {
            self::assertSame(Fleet::SIGNAL_KEYS, array_keys($row['signals']));
            foreach (['total_stake', 'self_stake', 'last_fetched_at', 'fetched_at'] as $banned) {
                self::assertArrayNotHasKey($banned, $row['signals']);
            }
        }
    }

    public function testAnOwnedClaimWithNoPageKeepsItsSignalsAndHasNoTeam(): void
    {
        $GLOBALS['fleet']['owned'] = [self::ownedRow(21, null)];

        $row = Fleet::forViewer(self::VIEWER)[0];

        self::assertNull($row['page_id']);
        self::assertNull($row['team']);
        self::assertSame('active', $row['signals']['status']);
        self::assertSame(3, $row['signals']['voting_power_rank']);
    }

    /** ⭐ A stale chain reads unknown on the dashboard too, through the shared composer. */
    public function testAHiddenStoredRowReadsUnknownWithoutFigures(): void
    {
        $GLOBALS['fleet']['owned'] = [self::ownedRow(21, 31, ['last_indexed_at' => self::R2])];

        $row = Fleet::forViewer(self::VIEWER)[0];

        self::assertSame('unknown', $row['signals']['status']);
        self::assertNull($row['signals']['voting_power_rank']);
        self::assertNull($row['signals']['delegator_count']);
        self::assertSame('active', $row['chain_reported_status'], 'the raw stored value is a different field, unchanged');
    }

    // ── Team-member rows ───────────────────────────────────────────────

    public function testAnAdministratorSeesActiveAndPendingCounts(): void
    {
        self::teamPage(41, 'administrator');
        $GLOBALS['fleet']['counts'][41] = ['active' => 3, 'pending' => 2];

        $row = Fleet::forViewer(self::VIEWER)[0];

        self::assertSame('team_member', $row['relationship']);
        self::assertSame('administrator', $row['team_role']);
        self::assertSame('administrator', $row['claim_role'], 'the member\'s own team claim, not an owner claim');
        self::assertSame('active', $row['claim_status']);
        self::assertSame(41, $row['page_id']);
        self::assertSame('team-node', $row['page_slug']);
        self::assertSame(['slug' => 'osmosis', 'name' => 'Osmosis', 'type' => 'cosmos'], $row['chain']);
        self::assertSame(['id' => 50, 'moniker' => 'Team Node', 'operator_address' => 'osmovaloper1team'], $row['validator']);
        self::assertSame(['active' => 3, 'pending' => 2], $row['team']);
        self::assertSame(0.98, $row['signals']['uptime_30d']);
    }

    /** ⭐ A representative cannot see pending invites on the team screen, so gets no pending count. */
    public function testARepresentativeGetsNoPendingCount(): void
    {
        self::teamPage(41, 'representative');
        $GLOBALS['fleet']['counts'][41] = ['active' => 3, 'pending' => 2];

        self::assertSame(['active' => 3, 'pending' => null], Fleet::forViewer(self::VIEWER)[0]['team']);
    }

    public function testATeamBlockIsNullWithoutAPageOrCounts(): void
    {
        self::assertNull(Fleet::teamBlock(null, 'administrator', ['active' => 1, 'pending' => 1]));
        self::assertNull(Fleet::teamBlock(5, 'administrator', null));
        self::assertSame(['active' => 0, 'pending' => 0], Fleet::teamBlock(5, null, ['active' => 0, 'pending' => 0]));
    }

    public function testAPageWithNoTeamYetHasZeroCountsNotNull(): void
    {
        $GLOBALS['fleet']['owned'] = [self::ownedRow(21, 31)];

        self::assertSame(['active' => 0, 'pending' => 0], Fleet::forViewer(self::VIEWER)[0]['team']);
    }

    /** ⭐ One row per page the viewer owns: an owner who is also on the team stays the owner. */
    public function testAPageTheViewerOwnsAndAlsoHelpsManageIsOneOwnerRow(): void
    {
        $GLOBALS['fleet']['owned'] = [self::ownedRow(21, 31)];
        self::teamPage(31, 'administrator');
        self::teamPage(32, 'representative');

        $items = Fleet::forViewer(self::VIEWER);

        self::assertSame([['owner', 31], ['team_member', 32]], array_map(static fn (array $r): array => [$r['relationship'], $r['page_id']], $items));
    }

    public function testTheWiderTeamRoleWinsWhenTheViewerHoldsBoth(): void
    {
        self::teamPage(41, 'representative');
        $GLOBALS['fleet']['teams'][] = ['membership_id' => 2041, 'page_id' => 41, 'role' => 'administrator'];

        $items = Fleet::forViewer(self::VIEWER);

        self::assertCount(1, $items);
        self::assertSame('administrator', $items[0]['team_role']);
    }

    /** ⭐ A page the privacy gate hides from this viewer has no row. */
    public function testAPageHiddenFromTheViewerHasNoRow(): void
    {
        self::teamPage(41, 'administrator');
        self::teamPage(42, 'administrator');
        $GLOBALS['fleet']['hidden'] = [41];

        $items = Fleet::forViewer(self::VIEWER);

        self::assertSame([42], array_column($items, 'page_id'));
        $visibleCalls = array_values(array_filter($GLOBALS['fleet']['calls'], static fn (array $c): bool => $c[0] === 'visible'));
        self::assertSame(self::VIEWER, $visibleCalls[0][2], 'the gate is asked about THIS viewer');
    }

    public function testAnIneligibleViewerGetsOwnedRowsOnly(): void
    {
        $GLOBALS['fleet']['owned'] = [self::ownedRow(21, 31)];
        self::teamPage(41, 'administrator');
        $GLOBALS['fleet']['eligible'] = false;

        self::assertSame([31], array_column(Fleet::forViewer(self::VIEWER), 'page_id'));
    }

    public function testATeamPageWithNoResolvableValidatorHasNoRow(): void
    {
        self::teamPage(41, 'administrator');
        $GLOBALS['fleet']['cards'] = [];
        self::teamPage(42, 'administrator');
        unset($GLOBALS['fleet']['pages'][42]);

        self::assertSame([], Fleet::forViewer(self::VIEWER));
    }

    public function testAMultiChainTeamPageGivesOneRowPerValidator(): void
    {
        self::teamPage(41, 'administrator');
        $GLOBALS['fleet']['cards'][41][] = self::cardRow(51, ['chain_slug' => 'juno', 'chain_name' => 'Juno', 'operator_address' => 'junovaloper1x']);

        $items = Fleet::forViewer(self::VIEWER);

        self::assertSame([50, 51], array_map(static fn (array $r): int => $r['validator']['id'], $items));
        self::assertSame([41, 41], array_column($items, 'page_id'));
    }

    // ── Bounds and failures ────────────────────────────────────────────

    /** ⭐ 100 total rows at most, owned first. */
    public function testTheListIsCappedWithOwnedRowsFirst(): void
    {
        $GLOBALS['fleet']['owned'] = [self::ownedRow(21, 31), self::ownedRow(22, 32)];
        foreach ([41, 42, 43] as $page) {
            self::teamPage($page, 'administrator', 'p' . $page, $page);
        }

        $items = Fleet::forViewer(self::VIEWER, 4);

        self::assertSame([['owner', 31], ['owner', 32], ['team_member', 41], ['team_member', 42]], array_map(static fn (array $r): array => [$r['relationship'], $r['page_id']], $items));
        self::assertSame(['owned', self::VIEWER, 4], $GLOBALS['fleet']['calls'][0]);
    }

    public function testNoTeamReadsAreMadeWhenTheOwnedRowsFillTheList(): void
    {
        $GLOBALS['fleet']['owned'] = [self::ownedRow(21, 31), self::ownedRow(22, 32)];

        Fleet::forViewer(self::VIEWER, 2);

        self::assertSame([], array_values(array_filter($GLOBALS['fleet']['calls'], static fn (array $c): bool => in_array($c[0], ['teams', 'eligible'], true))));
    }

    public function testAnUnreadableTeamListFailsTheWholeRead(): void
    {
        $GLOBALS['fleet']['owned'] = [self::ownedRow(21, 31)];
        $GLOBALS['fleet']['teams_fail'] = true;

        $this->expectException(RepositoryReadFailure::class);
        Fleet::forViewer(self::VIEWER);
    }

    /** ⭐ An unreadable count is "no figures", never a made-up zero. */
    public function testAnUnreadableCountLeavesTheTeamBlockNullAndKeepsTheRows(): void
    {
        $GLOBALS['fleet']['owned'] = [self::ownedRow(21, 31)];
        self::teamPage(41, 'administrator');
        $GLOBALS['fleet']['counts_fail'] = true;

        $items = Fleet::forViewer(self::VIEWER);

        self::assertCount(2, $items);
        self::assertNull($items[0]['team']);
        self::assertNull($items[1]['team']);
    }

    public function testCountsAreReadOnceForAllPages(): void
    {
        $GLOBALS['fleet']['owned'] = [self::ownedRow(21, 31)];
        self::teamPage(41, 'administrator');

        Fleet::forViewer(self::VIEWER);

        $countCalls = array_values(array_filter($GLOBALS['fleet']['calls'], static fn (array $c): bool => $c[0] === 'counts'));
        self::assertCount(1, $countCalls);
        self::assertSame([31, 41], $countCalls[0][1]);
    }
}
