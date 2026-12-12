<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorRelationshipLogRepository as Log;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Real repository query/DTO producers over an isolated wpdb double; engines run in integration CI. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorTeamRecoveryRepositoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        eval('namespace BCC\Core\DB; final class DB { public static function table(string $name): string { return "wp_bcc_" . $name; } }');
        eval('namespace BCC\Trust\Core\Database; final class TableRegistry { public static function validatorRelationshipLog(): string { return "wp_bcc_validator_relationship_log"; } }');
        eval('namespace BCC\Core\Log; final class Logger { public static function error(string $message, array $context = []): void {} }');
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public string $last_error = '';
            public array $last_result = [];
            public array $queries = [];
            public array $rows = [];
            public bool $fail = false;
            public function prepare(string $sql, ...$args): string
            {
                $at = 0;
                return preg_replace_callback('/%[ds]/', static function (array $m) use ($args, &$at): string {
                    $value = $args[$at++];
                    return $m[0] === '%d' ? (string) (int) $value : "'" . str_replace("'", "''", (string) $value) . "'";
                }, $sql);
            }
            public function query(string $sql): int|false
            {
                $this->queries[] = (string) preg_replace('/\s+/', ' ', $sql);
                $this->last_result = $this->rows;
                return $this->fail ? false : count($this->rows);
            }
        };
    }

    public function testRecoveryReadsTheWholePageSuffixAndDetectsOverflow(): void
    {
        Log::recoveryWindow(10, 1700000000);
        $sql = $GLOBALS['wpdb']->queries[0];
        self::assertStringContainsString('WHERE page_id = 10 AND seq >= ( SELECT MIN(seq)', $sql);
        self::assertStringContainsString("WHERE page_id = 10 AND created_at >= '2023-11-14 22:13:20'", $sql);
        self::assertStringContainsString('ORDER BY seq ASC LIMIT 501', $sql);
        self::assertStringNotContainsString('SELECT *', $sql);
        $GLOBALS['wpdb']->rows = array_map(static fn (int $id): object => (object) [
            'id' => (string) $id, 'seq' => (string) $id, 'page_id' => '10', 'subject_user_id' => '4', 'actor_user_id' => '2',
            'created_at' => '2026-01-01 00:00:00', 'action' => 'team_member_invited', 'actor_kind' => 'member', 'payload' => '{}',
        ], range(1, 501));
        $this->expectException(RepositoryReadFailure::class);
        $this->expectExceptionMessage('Owner recovery window exceeds its bound.');
        Log::recoveryWindow(10, 1700000000);
    }

    public function testTheBulkMembershipProducerKeepsEndedRowsAndScopesPageIdsAndRoles(): void
    {
        $GLOBALS['wpdb']->rows = [(object) [
            'id' => '40', 'user_id' => '4', 'entity_id' => '10', 'claim_role' => 'representative', 'status' => 'revoked',
            'invited_by' => '2', 'invite_expires_at' => null, 'accepted_at' => null, 'added_by_staff' => '0',
            'reconfirmed' => '0', 'show_publicly' => '0', 'created_at' => '2026-01-01 00:00:00',
        ]];
        $rows = ClaimRepository::teamMembershipsByIdsStrict(10, [40, 40]);
        self::assertCount(1, $rows);
        self::assertSame([40, 4, 10, 'revoked', false], [$rows[0]['membership_id'], $rows[0]['user_id'], $rows[0]['page_id'], $rows[0]['status'], $rows[0]['reconfirmed']]);
        $sql = $GLOBALS['wpdb']->queries[0];
        self::assertStringContainsString("entity_type = 'page' AND entity_id = 10 AND id IN (40)", $sql);
        self::assertStringContainsString("claim_role IN ('administrator','representative')", $sql);
        self::assertStringNotContainsString("status IN ('invited', 'active')", $sql);
        self::assertStringContainsString('LIMIT 1', $sql);
        self::assertStringNotContainsString('SELECT *', $sql);
    }

    public function testTheRecoveryProducerReturnsOnlyValidatedInternalProofFields(): void
    {
        $GLOBALS['wpdb']->rows = [(object) [
            'id' => '100', 'seq' => '100', 'page_id' => '10', 'subject_user_id' => '4', 'actor_user_id' => '2',
            'created_at' => '2026-01-01 00:00:00', 'action' => 'team_member_invited', 'actor_kind' => 'member', 'payload' => '{}',
            'evidence_note' => 'STAFF-ONLY-SENTINEL',
        ]];
        $rows = Log::recoveryWindow(10, 1700000000);
        self::assertSame(100, $rows[0]->id);
        self::assertSame(2, $rows[0]->actor_user_id);
        self::assertFalse(property_exists($rows[0], 'evidence_note'));
        $GLOBALS['wpdb']->rows[0]->id = true;
        $this->expectException(RepositoryReadFailure::class);
        Log::recoveryWindow(10, 1700000000);
    }

    public function testARealQueryFailureWithoutAnErrorStringNeverBecomesAnEmptyProof(): void
    {
        $GLOBALS['wpdb']->fail = true;
        $this->expectException(RepositoryReadFailure::class);
        Log::recoveryWindow(10, 1700000000);
    }

    public function testARealBulkReadFailureWithoutAnErrorStringNeverBecomesMissingMemberships(): void
    {
        $GLOBALS['wpdb']->fail = true;
        $this->expectException(RepositoryReadFailure::class);
        ClaimRepository::teamMembershipsByIdsStrict(10, [40]);
    }
}
