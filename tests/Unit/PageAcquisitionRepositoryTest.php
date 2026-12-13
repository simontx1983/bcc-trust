<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Repositories\PageAcquisitionRepository as Acquisitions;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PageAcquisitionRepositoryTest extends TestCase
{
    private \AcquisitionWpdb $db;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/page-acquisition-producer-stubs.php';
        $GLOBALS['wpdb'] = $this->db = new \AcquisitionWpdb();
        $GLOBALS['acquisition_cache_deletes'] = [];
    }

    private static function state(string $token = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'): array
    {
        return ['version' => 1, 'state' => 'current', 'owner_user_id' => 41, 'binding_hash' => str_repeat('b', 64), 'token' => $token];
    }

    private function seed(int $page = 701, int $meta = 91): void
    {
        $this->db->rows[$meta] = ['meta_id' => $meta, 'post_id' => $page,
            'meta_key' => '_bcc_validator_page_acquisition', 'meta_value' => json_encode(self::state(), JSON_THROW_ON_ERROR)];
    }

    public function testConfirmedAbsenceIsNamedPerRequestedPageAndBounded(): void
    {
        self::assertSame([701 => null, 702 => null], Acquisitions::readMany([701, 702]));
        self::assertStringContainsString('SELECT meta_id, post_id, meta_key, meta_value', $this->db->queries[0]['sql']);
        self::assertSame(5, end($this->db->queries[0]['args']));
    }

    public function testReadKeepsOriginalStorageIdentityAndExactBytes(): void
    {
        $this->seed();
        $held = Acquisitions::readMany([701])[701];
        self::assertSame(91, $held['meta_id']);
        self::assertSame($this->db->rows[91]['meta_value'], $held['raw']);
        self::assertSame(self::state(), $held['state']);
        self::assertSame(2, end($this->db->queries[0]['args']));
    }

    public function testMalformedForeignDuplicateAndNonlistRawReadsAreUnavailable(): void
    {
        $this->seed();
        $row = $this->db->rows[91];
        foreach ([null, ['foreign-key' => (object) $row], [(object) $row, (object) $row], [(object) (['post_id' => 702] + $row)],
            [(object) (['meta_id' => '9.1e1'] + $row)], [(object) (['meta_key' => 'foreign'] + $row)],
            [(object) (['meta_value' => null] + $row)], [(object) (['meta_value' => str_repeat('x', 513)] + $row)]] as $bad) {
            $this->db->nextRead = $bad;
            try { Acquisitions::readMany([701]); self::fail('Unknown raw scope was admitted.'); }
            catch (RepositoryReadFailure) { self::assertTrue(true); }
        }
    }

    public function testPreflushFailureCannotReuseAStaleCurrentRecord(): void
    {
        $this->seed();
        $this->db->last_result = [(object) $this->db->rows[91]];
        $this->db->failReadBeforeFlush = true;
        $this->expectException(RepositoryReadFailure::class);
        Acquisitions::readMany([701]);
    }

    public function testRawInputBoundIsCheckedBeforeDeduplicationOrRead(): void
    {
        foreach ([array_fill(0, 101, 701), [701, '702'], [0]] as $bad) {
            try { Acquisitions::readMany($bad); self::fail('Invalid input was admitted.'); }
            catch (RepositoryReadFailure) { self::assertSame([], $this->db->queries); }
        }
        self::assertSame([], Acquisitions::readMany([]));
    }

    public function testOutsideAndUnknownTransactionsCannotAttemptScopeWrites(): void
    {
        foreach ([false, true] as $unknown) {
            $this->db->txProbeFails = $unknown;
            try { Acquisitions::insertIfAbsentInTransaction(701, self::state()); self::fail('Write ran outside a confirmed transaction.'); }
            catch (\LogicException) { self::assertSame([], $this->db->queries); }
        }
    }

    public function testAbsentInsertAndExactReadbackUseActualNewRow(): void
    {
        $this->db->txOpen = true;
        $held = Acquisitions::insertIfAbsentInTransaction(701, self::state());
        self::assertSame(91, $held['meta_id']);
        self::assertSame(self::state(), $held['state']);
        self::assertStringContainsString('WHERE NOT EXISTS', $this->db->queries[0]['sql']);
        self::assertSame([[701, 'post_meta']], $GLOBALS['acquisition_cache_deletes']);
    }

    public function testExistingRecordCannotBeOverwrittenByAbsentInsert(): void
    {
        $this->seed();
        $this->db->txOpen = true;
        $this->expectException(RepositoryReadFailure::class);
        Acquisitions::insertIfAbsentInTransaction(701, self::state(str_repeat('c', 32)));
    }

    public function testCasIsBoundToOriginalMetaIdPageAndBinaryBytes(): void
    {
        $this->seed();
        $this->db->txOpen = true;
        $held = Acquisitions::readMany([701])[701];
        $next = self::state(str_repeat('c', 32));
        $saved = Acquisitions::replaceHeldInTransaction(701, $held, $next);
        self::assertSame(91, $saved['meta_id']);
        self::assertSame($next, $saved['state']);
        self::assertStringContainsString('BINARY meta_value = BINARY %s', $this->db->queries[1]['sql']);
        self::assertSame(91, $this->db->queries[1]['args'][1]);
    }

    public function testReplacedStorageRowCannotBeAdoptedByAnOldHeldProof(): void
    {
        $this->seed();
        $held = Acquisitions::readMany([701])[701];
        unset($this->db->rows[91]);
        $this->seed(701, 92);
        $this->db->txOpen = true;
        $this->expectException(RepositoryReadFailure::class);
        Acquisitions::replaceHeldInTransaction(701, $held, self::state(str_repeat('c', 32)));
    }

    public function testPossibleWriteWithoutConfirmedResultNeverReportsSavedState(): void
    {
        $this->db->txOpen = true;
        $this->db->failWriteAfterApply = true;
        try { Acquisitions::insertIfAbsentInTransaction(701, self::state()); self::fail('An unknown write was reported saved.'); }
        catch (RepositoryReadFailure) { self::assertCount(1, $this->db->rows); }
    }

    public function testOneHundredRequestedPagesRemainOneBoundedRead(): void
    {
        $ids = range(1, 100);
        self::assertSame(array_fill_keys($ids, null), Acquisitions::readMany($ids));
        self::assertCount(1, $this->db->queries);
        self::assertSame(201, end($this->db->queries[0]['args']));
    }

    public function testUnknownReadbackDoesNotHideThePossiblySavedCas(): void
    {
        $this->seed();
        $held = Acquisitions::readMany([701])[701];
        $this->db->txOpen = true;
        $this->db->nextRead = null;
        $next = self::state(str_repeat('c', 32));
        try { Acquisitions::replaceHeldInTransaction(701, $held, $next); self::fail('Unknown readback was reported saved.'); }
        catch (RepositoryReadFailure) { self::assertSame(json_encode($next, JSON_THROW_ON_ERROR), $this->db->rows[91]['meta_value']); }
    }
}
