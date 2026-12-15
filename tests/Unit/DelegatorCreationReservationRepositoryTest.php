<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorGroupRepository;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Real repository execution against recording DB doubles, never a local DB. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class DelegatorCreationReservationRepositoryTest extends TestCase
{
    private const PAGE = 701;
    private const RESERVED = '{"v":1,"nonce":"ABC","state":"reserved"}';
    private const DRAFT = '{"v":1,"nonce":"ABC","state":"draft","group_id":801}';
    private object $db;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/delegator-reservation-repository-stubs.php';
        $GLOBALS['reservation_cache_deletes'] = [];
        $this->db = new class {
            public string $postmeta = 'wp_postmeta';
            public string $last_error = '';
            public mixed $last_result = [];
            public int $insert_id = 0;
            public array $rows = [];
            public array $sql = [];
            public array $prepared = [];
            public int $calls = 0;
            public int $failAt = 0;
            public int $malformedReadAt = 0;
            public ?array $readOverride = null;
            public bool $reportFailedWriteAfterApplying = false;
            public bool $failWriteBeforeApplying = false;
            public function prepare(string $sql, mixed ...$args): string
            {
                $token = 'query_' . count($this->prepared);
                $this->prepared[$token] = [$sql, $args];
                return $token;
            }
            public function query(string $token): int|false
            {
                ++$this->calls;
                [$sql, $args] = $this->prepared[$token];
                $this->sql[] = $sql;
                if ($this->calls === $this->failAt) { return false; }
                if (str_starts_with($sql, 'SELECT')) {
                    if ($this->calls === $this->malformedReadAt) { $this->last_result = null; return 0; }
                    if ($this->readOverride !== null) { $this->last_result = $this->readOverride; return count($this->last_result); }
                    $this->last_result = array_values(array_map(static fn(array $r): object => (object) $r, array_filter($this->rows, static fn(array $r): bool => $r['post_id'] === $args[0])));
                    return count($this->last_result);
                }
                if ($this->failWriteBeforeApplying) { return false; }
                $changed = 0;
                if (str_starts_with($sql, 'INSERT')) {
                    foreach ($this->rows as $row) { if ($row['post_id'] === $args[0] && $row['meta_key'] === $args[1]) { return 0; } }
                    $this->insert_id = 91;
                    $this->rows[91] = ['meta_id' => 91, 'post_id' => $args[0], 'meta_key' => $args[1], 'meta_value' => $args[2]];
                    $changed = 1;
                } elseif (str_starts_with($sql, 'UPDATE')) {
                    [$next, $id, $page, $key, $expected] = $args;
                    $row = $this->rows[$id] ?? null;
                    if ($row !== null && $row['post_id'] === $page && $row['meta_key'] === $key && $row['meta_value'] === $expected) { $this->rows[$id]['meta_value'] = $next; $changed = 1; }
                } elseif (str_starts_with($sql, 'DELETE')) {
                    [$id, $page, $key, $expected] = $args;
                    $row = $this->rows[$id] ?? null;
                    if ($row !== null && $row['post_id'] === $page && $row['meta_key'] === $key && $row['meta_value'] === $expected) { unset($this->rows[$id]); $changed = 1; }
                } else { throw new \LogicException('Unexpected reservation query.'); }
                return $this->reportFailedWriteAfterApplying ? false : $changed;
            }
        };
        $GLOBALS['wpdb'] = $this->db;
    }

    private function seed(string $raw = self::RESERVED): void
    {
        $this->db->rows[91] = ['meta_id' => 91, 'post_id' => self::PAGE, 'meta_key' => ValidatorGroupRepository::META_CREATION_RESERVATION, 'meta_value' => $raw];
    }

    public function testConfirmedAbsenceRequiresOneBoundedRead(): void
    {
        self::assertNull(ValidatorGroupRepository::readCreationReservation(self::PAGE));
        self::assertSame(1, $this->db->calls);
        self::assertStringContainsString('SELECT meta_id, post_id, meta_key, meta_value', $this->db->sql[0]);
        self::assertStringContainsString('LIMIT 2', $this->db->sql[0]);
    }

    public function testProjectionKeepsExactBytesAndOnlyNamedFields(): void
    {
        $this->seed();
        self::assertSame($this->db->rows[91], ValidatorGroupRepository::readCreationReservation(self::PAGE));
    }

    public function testDuplicateRowsAreUnknown(): void
    {
        $this->seed();
        $this->db->rows[92] = ['meta_id' => 92] + $this->db->rows[91];
        $this->expectException(RepositoryReadFailure::class);
        ValidatorGroupRepository::readCreationReservation(self::PAGE);
    }

    public function testMalformedOrForeignNamedFieldsAreUnknown(): void
    {
        foreach ([['meta_id' => '91junk'], ['meta_key' => 'another_key'], ['meta_value' => null], ['meta_value' => str_repeat('x', 2049)]] as $changes) {
            $this->seed();
            $this->db->rows[91] = $changes + $this->db->rows[91];
            try { ValidatorGroupRepository::readCreationReservation(self::PAGE); self::fail('Malformed reservation was admitted.'); }
            catch (RepositoryReadFailure) { self::assertTrue(true); }
        }
    }

    public function testPreFlushFailureCannotReadAStaleRowAsAbsentOrCurrent(): void
    {
        $this->seed();
        $this->db->last_result = [(object) $this->db->rows[91]];
        $this->db->failAt = 1;
        $this->expectException(RepositoryReadFailure::class);
        ValidatorGroupRepository::readCreationReservation(self::PAGE);
    }

    public function testAProducerReturningAnotherPagesRowIsUnknown(): void
    {
        $this->seed();
        $this->db->readOverride = [(object) (['post_id' => self::PAGE + 1] + $this->db->rows[91])];
        $this->expectException(RepositoryReadFailure::class);
        ValidatorGroupRepository::readCreationReservation(self::PAGE);
    }

    public function testMalformedSuccessIsNotConfirmedAbsence(): void
    {
        $this->db->malformedReadAt = 1;
        $this->expectException(RepositoryReadFailure::class);
        ValidatorGroupRepository::readCreationReservation(self::PAGE);
    }

    public function testConditionalInsertIsConfirmedByItsActualRowAndRawReadback(): void
    {
        self::assertTrue(ValidatorGroupRepository::reserveCreationIfAbsent(self::PAGE, self::RESERVED));
        self::assertStringContainsString('WHERE NOT EXISTS', $this->db->sql[0]);
        self::assertSame(self::RESERVED, $this->db->rows[91]['meta_value']);
        self::assertSame([[self::PAGE, 'post_meta']], $GLOBALS['reservation_cache_deletes']);
    }

    public function testAnExistingReservationIsNeverReplacedByAnotherInsert(): void
    {
        $this->seed();
        self::assertFalse(ValidatorGroupRepository::reserveCreationIfAbsent(self::PAGE, self::DRAFT));
        self::assertSame(self::RESERVED, $this->db->rows[91]['meta_value']);
    }

    public function testUnknownInsertResultCannotAuthorizeCreationEvenWhenTheRowLanded(): void
    {
        $this->db->reportFailedWriteAfterApplying = true;
        self::assertFalse(ValidatorGroupRepository::reserveCreationIfAbsent(self::PAGE, self::RESERVED));
        self::assertSame(self::RESERVED, $this->db->rows[91]['meta_value']);
    }

    public function testCasPreservesMetaIdAndRequiresByteExactExpectedState(): void
    {
        $this->seed();
        self::assertFalse(ValidatorGroupRepository::advanceCreationReservation(self::PAGE, 91, strtolower(self::RESERVED), self::DRAFT));
        self::assertSame(self::RESERVED, $this->db->rows[91]['meta_value']);
        self::assertTrue(ValidatorGroupRepository::advanceCreationReservation(self::PAGE, 91, self::RESERVED, self::DRAFT));
        self::assertSame(91, $this->db->rows[91]['meta_id']);
        self::assertStringContainsString('BINARY meta_value = BINARY %s LIMIT 1', $this->db->sql[1]);
    }

    public function testFailedCasPreservesEarlierStateAndNeverConfirmsAdvance(): void
    {
        $this->seed();
        $this->db->failWriteBeforeApplying = true;
        self::assertFalse(ValidatorGroupRepository::advanceCreationReservation(self::PAGE, 91, self::RESERVED, self::DRAFT));
        self::assertSame(self::RESERVED, $this->db->rows[91]['meta_value']);
    }

    public function testSuccessfulCasWithUnknownReadbackStillRefusesThisRequest(): void
    {
        $this->seed();
        $this->db->failAt = 2;
        self::assertFalse(ValidatorGroupRepository::advanceCreationReservation(self::PAGE, 91, self::RESERVED, self::DRAFT));
        self::assertSame(self::DRAFT, $this->db->rows[91]['meta_value']);
    }

    public function testCompareDeleteCannotClearDifferentNonceBytes(): void
    {
        $this->seed();
        self::assertFalse(ValidatorGroupRepository::clearCompensatedCreationReservation(self::PAGE, 91, strtolower(self::RESERVED)));
        self::assertArrayHasKey(91, $this->db->rows);
    }

    public function testCompensationClearRequiresConfirmedAbsentReadback(): void
    {
        $this->seed();
        self::assertTrue(ValidatorGroupRepository::clearCompensatedCreationReservation(self::PAGE, 91, self::RESERVED));
        self::assertSame([], $this->db->rows);
    }

    public function testUnknownDeleteResultDoesNotClaimTheRowWasRetainedOrPermitRetry(): void
    {
        $this->seed();
        $this->db->reportFailedWriteAfterApplying = true;
        self::assertFalse(ValidatorGroupRepository::clearCompensatedCreationReservation(self::PAGE, 91, self::RESERVED));
        self::assertSame([], $this->db->rows, 'The failed response does not mean the delete did not happen.');
    }

    public function testOutOfBoundInputsNeverWrite(): void
    {
        self::assertFalse(ValidatorGroupRepository::reserveCreationIfAbsent(self::PAGE, str_repeat('x', 2049)));
        self::assertFalse(ValidatorGroupRepository::advanceCreationReservation(self::PAGE, 0, self::RESERVED, self::DRAFT));
        self::assertFalse(ValidatorGroupRepository::clearCompensatedCreationReservation(0, 91, self::RESERVED));
        self::assertSame(0, $this->db->calls);
    }
}
