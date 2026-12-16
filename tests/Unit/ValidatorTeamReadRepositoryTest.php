<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorTeamReadRepository;
use BCC\Trust\Tests\Stubs\ValidatorTeamReadWpdb;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Real SQL producer and read guard; no site database is opened. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorTeamReadRepositoryTest extends TestCase
{
    private ValidatorTeamReadWpdb $db;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/validator-team-read-repository-stubs.php';
        require_once CoreSibling::require('src/DB/DB.php');
        $this->db = new ValidatorTeamReadWpdb();
        $GLOBALS['wpdb'] = $this->db;
    }

    public function testPendingInvitesAreOwnLiveTeamRowsWithRawCursorLookahead(): void
    {
        $this->db->rows = [[
            'id' => '40', 'entity_id' => '900', 'claim_role' => 'representative',
            'invited_by' => '8', 'added_by_staff' => '0',
            'created_at' => '2026-01-01 00:00:00', 'invite_expires_at' => '2026-01-08 00:00:00',
        ]];

        self::assertSame([[
            'membership_id' => 40, 'page_id' => 900, 'role' => 'representative',
            'invited_by' => 8, 'added_by_staff' => false,
            'invited_at' => '2026-01-01 00:00:00', 'expires_at' => '2026-01-08 00:00:00',
        ]], ValidatorTeamReadRepository::pendingInvites(7, 41, 2, 1767225600));

        $sql = $this->db->queries[0];
        self::assertStringContainsString('user_id = 7', $sql);
        self::assertStringContainsString("entity_type = 'page'", $sql);
        self::assertStringContainsString("claim_role IN ('administrator', 'representative')", $sql);
        self::assertStringContainsString("status = 'invited'", $sql);
        self::assertStringContainsString("invite_expires_at > '2026-01-01 00:00:00'", $sql);
        self::assertStringContainsString('id < 41', $sql);
        self::assertStringContainsString('ORDER BY id DESC LIMIT 3', $sql);
        self::assertStringNotContainsString('SELECT *', $sql);
    }

    public function testActiveTeamPageResourceDoesNotProjectOwnerOrWalletFields(): void
    {
        $this->db->rows = [['id' => '12', 'entity_id' => '900', 'claim_role' => 'administrator']];
        self::assertSame([['membership_id' => 12, 'page_id' => 900, 'role' => 'administrator']],
            ValidatorTeamReadRepository::activeTeams(7, 0, 25));
        $sql = $this->db->queries[0];
        self::assertStringContainsString("status = 'active'", $sql);
        self::assertStringContainsString("claim_role IN ('administrator', 'representative')", $sql);
        self::assertStringContainsString('user_id = 7', $sql);
        self::assertStringContainsString('ORDER BY id DESC LIMIT 26', $sql);
        self::assertStringNotContainsString('id <', $sql);
        self::assertStringNotContainsString('wallet_address', $sql);
        self::assertStringNotContainsString('verification_method', $sql);
    }

    public function testSuccessfulEmptyReadIsAnEmptyPage(): void
    {
        self::assertSame([], ValidatorTeamReadRepository::activeTeams(7, 0, 25));
    }

    public function testSilentQueryFailureCannotReturnPreviousRows(): void
    {
        $this->db->last_result = [(object) ['id' => '12', 'entity_id' => '900', 'claim_role' => 'administrator']];
        $this->db->fail = true;
        $this->expectException(RepositoryReadFailure::class);
        ValidatorTeamReadRepository::activeTeams(7, 0, 25);
    }

    public function testSqlErrorDoesNotReturnPlausibleRows(): void
    {
        $this->db->rows = [['id' => '12', 'entity_id' => '900', 'claim_role' => 'administrator']];
        $this->db->error = 'Synthetic read unavailable';
        $this->expectException(RepositoryReadFailure::class);
        ValidatorTeamReadRepository::activeTeams(7, 0, 25);
    }

    public function testUnexpectedOwnerRoleFailsClosedInsteadOfMasqueradingAsATeam(): void
    {
        $this->db->rows = [['id' => '12', 'entity_id' => '900', 'claim_role' => 'operator']];
        $this->expectException(RepositoryReadFailure::class);
        ValidatorTeamReadRepository::activeTeams(7, 0, 25);
    }

    public function testMalformedStaffFlagDoesNotBecomeTruthy(): void
    {
        $this->db->rows = [[
            'id' => '40', 'entity_id' => '900', 'claim_role' => 'representative',
            'invited_by' => null, 'added_by_staff' => 'false',
            'created_at' => '2026-01-01 00:00:00', 'invite_expires_at' => '2026-01-08 00:00:00',
        ]];
        $this->expectException(RepositoryReadFailure::class);
        ValidatorTeamReadRepository::pendingInvites(7, 0, 25, 1767225600);
    }

    public function testPageLabelsAreBatchedAndContainOnlyTheNamedFields(): void
    {
        $this->db->rows = [['ID' => '900', 'post_title' => 'Example validator', 'post_name' => 'example-validator']];
        self::assertSame([900 => ['page_id' => 900, 'title' => 'Example validator', 'slug' => 'example-validator']],
            ValidatorTeamReadRepository::pages([900, 900, 0]));
        self::assertCount(1, $this->db->queries);
        self::assertStringContainsString('ID IN (900)', $this->db->queries[0]);
        self::assertStringContainsString("post_type = 'peepso-page'", $this->db->queries[0]);
        self::assertStringContainsString("post_status <> 'trash'", $this->db->queries[0]);
        self::assertStringContainsString('LIMIT 1', $this->db->queries[0]);
        self::assertStringContainsString('w.post_id = p.ID', $this->db->queries[0]);
        self::assertStringContainsString("pm.meta_key = '_bcc_onchain_validator_id'", $this->db->queries[0]);
    }

    public function testLargePageLabelInputUsesBoundedChunks(): void
    {
        self::assertSame([], ValidatorTeamReadRepository::pages(range(1, 201)));
        self::assertCount(3, $this->db->queries);
        self::assertStringContainsString('LIMIT 100', $this->db->queries[0]);
        self::assertStringContainsString('LIMIT 100', $this->db->queries[1]);
        self::assertStringContainsString('LIMIT 1', $this->db->queries[2]);
    }

    // ── countsByPage: team sizes as counts only ─────────────────────────

    public function testCountsByPageGroupsActiveAndUnexpiredPendingPerPage(): void
    {
        $this->db->rows = [
            ['entity_id' => '900', 'status' => 'active', 'member_count' => '3'],
            ['entity_id' => '900', 'status' => 'invited', 'member_count' => '2'],
            ['entity_id' => '901', 'status' => 'active', 'member_count' => '1'],
        ];

        self::assertSame(
            [900 => ['active' => 3, 'pending' => 2], 901 => ['active' => 1, 'pending' => 0]],
            ValidatorTeamReadRepository::countsByPage([900, 901, 900, 0], 1767225600)
        );

        self::assertCount(1, $this->db->queries);
        $sql = $this->db->queries[0];
        self::assertStringContainsString("entity_type = 'page'", $sql);
        self::assertStringContainsString("claim_role IN ('administrator', 'representative')", $sql);
        self::assertStringContainsString('entity_id IN (900,901)', $sql);
        self::assertStringContainsString("status = 'active' OR (status = 'invited' AND invite_expires_at > '2026-01-01 00:00:00')", $sql);
        self::assertStringContainsString('GROUP BY entity_id, status', $sql);
        self::assertStringContainsString('LIMIT 4', $sql);
        self::assertStringNotContainsString('SELECT *', $sql);
        self::assertStringNotContainsString('user_id', $sql, 'counts only: no member is selected');
        self::assertStringNotContainsString('invited_by', $sql);
    }

    public function testCountsByPageWithNothingToAskRunsNoQuery(): void
    {
        self::assertSame([], ValidatorTeamReadRepository::countsByPage([], 1767225600));
        self::assertSame([], ValidatorTeamReadRepository::countsByPage([0, -3], 1767225600));
        self::assertSame([], $this->db->queries);
    }

    public function testCountsByPageUsesBoundedChunks(): void
    {
        self::assertSame([], ValidatorTeamReadRepository::countsByPage(range(1, 201), 1767225600));

        self::assertCount(3, $this->db->queries);
        self::assertStringContainsString('LIMIT 200', $this->db->queries[0]);
        self::assertStringContainsString('LIMIT 200', $this->db->queries[1]);
        self::assertStringContainsString('LIMIT 2', $this->db->queries[2]);
    }

    public function testCountsByPageFailsClosedOnAFailedRead(): void
    {
        $this->db->fail = true;
        $this->expectException(RepositoryReadFailure::class);
        ValidatorTeamReadRepository::countsByPage([900], 1767225600);
    }

    #[DataProvider('invalidCountRows')]
    public function testCountsByPageRefusesAMalformedProjection(array $row): void
    {
        $this->db->rows = [$row];
        $this->expectException(RepositoryReadFailure::class);
        ValidatorTeamReadRepository::countsByPage([900], 1767225600);
    }

    public static function invalidCountRows(): array
    {
        return [
            'unknown status' => [['entity_id' => '900', 'status' => 'revoked', 'member_count' => '1']],
            'negative count' => [['entity_id' => '900', 'status' => 'active', 'member_count' => '-1']],
            'non-numeric count' => [['entity_id' => '900', 'status' => 'active', 'member_count' => 'many']],
            'bad page id' => [['entity_id' => '0', 'status' => 'active', 'member_count' => '1']],
        ];
    }

    #[DataProvider('invalidPages')]
    public function testInvalidPaginationIsRejectedBeforeSql(int $user, int $before, int $limit): void
    {
        $this->expectException(\InvalidArgumentException::class);
        try {
            ValidatorTeamReadRepository::activeTeams($user, $before, $limit);
        } finally {
            self::assertSame([], $this->db->queries);
        }
    }

    public static function invalidPages(): array
    {
        return [[0, 0, 25], [7, -1, 25], [7, 0, 0], [7, 0, 101]];
    }
}
