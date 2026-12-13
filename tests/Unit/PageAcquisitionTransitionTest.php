<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Repositories\PageAcquisitionRepository as Acquisitions;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Services\PageAcquisitionService as Scopes;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PageAcquisitionTransitionTest extends TestCase
{
    private \AcquisitionWpdb $db;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/page-acquisition-producer-stubs.php';
        $GLOBALS['wpdb'] = $this->db = new \AcquisitionWpdb();
        $this->db->txOpen = true;
        $GLOBALS['acquisition_cache_deletes'] = [];
    }

    private static function facts(?int $owner = 41, string $leg = 'wallet', int $wallet = 81): array
    {
        return ['page_id' => 701, 'owner' => ['state' => $owner === null ? 'unclaimed' : 'resolved', 'user_id' => $owner],
            'resource_bindings' => [['source' => $leg, 'validator_id' => 71, 'chain_id' => 5,
                'operator_address' => 'example-validator', 'wallet_link_id' => $leg === 'wallet' ? $wallet : null]],
            'owner_bindings' => ['source' => $owner === null ? 'none' : $leg,
                'rows' => $owner === null ? [] : [['validator_id' => 71, 'wallet_link_id' => $leg === 'wallet' ? $wallet : null]]]];
    }

    private function initialize(array $facts): array
    {
        return Scopes::synchronizeLocked([701 => $facts], [701 => $facts], [701 => null])[701];
    }

    public function testAProvedContinuousOwnerKeepsItsTokenAcrossProofTopologyChange(): void
    {
        $before = self::facts();
        $held = $this->initialize($before);
        $after = self::facts(41, 'meta');
        $saved = Scopes::synchronizeLocked([701 => $before], [701 => $after], [701 => $held])[701];
        self::assertSame($held['state']['token'], $saved['state']['token']);
        self::assertNotSame($held['state']['binding_hash'], $saved['state']['binding_hash']);
        self::assertSame(41, $saved['state']['owner_user_id']);
    }

    public function testOwnerABAAndUnclaimedRecurrenceNeverReviveTheEarlierToken(): void
    {
        foreach ([[41, 42, 41], [null, 41, null]] as $owners) {
            $this->db->rows = [];
            $before = self::facts($owners[0]);
            $held = $this->initialize($before);
            $first = $held['state']['token'];
            foreach (array_slice($owners, 1) as $owner) {
                $after = self::facts($owner);
                $held = Scopes::synchronizeLocked([701 => $before], [701 => $after], [701 => $held])[701];
                $before = $after;
            }
            self::assertNotSame($first, $held['state']['token']);
        }
    }

    public function testAMismatchedBeforeRecordCannotPreserveATokenForTheSameUser(): void
    {
        $before = self::facts();
        $held = $this->initialize($before);
        $strictBefore = self::facts(41, 'wallet', 82);
        $saved = Scopes::synchronizeLocked([701 => $strictBefore], [701 => $strictBefore], [701 => $held])[701];
        self::assertNotSame($held['state']['token'], $saved['state']['token']);
    }

    public function testAmbiguousTransitionInvalidatesAndLaterResolutionGetsFreshToken(): void
    {
        $before = self::facts();
        $held = $this->initialize($before);
        $ambiguous = array_replace($before, ['owner' => ['state' => 'ambiguous', 'user_id' => null]]);
        $invalid = Scopes::synchronizeLocked([701 => $before], [701 => $ambiguous], [701 => $held])[701];
        self::assertSame('invalidated', $invalid['state']['state']);
        $saved = Scopes::synchronizeLocked([701 => $ambiguous], [701 => $before], [701 => $invalid])[701];
        self::assertNotSame($held['state']['token'], $saved['state']['token']);
        self::assertNotSame($invalid['state']['token'], $saved['state']['token']);
    }

    public function testUnchangedCurrentScopeDoesNotNeedlesslyWrite(): void
    {
        $facts = self::facts();
        $held = $this->initialize($facts);
        $this->db->queries = [];
        $saved = Scopes::synchronizeLocked([701 => $facts], [701 => $facts], [701 => $held])[701];
        self::assertSame($held, $saved);
        self::assertCount(1, $this->db->queries, 'A fresh raw confirmation is still required.');
        self::assertStringStartsWith('SELECT', $this->db->queries[0]['sql']);
    }

    public function testCurrentScopeReadDoesNotHealOrCreateMissingState(): void
    {
        $this->expectException(RepositoryReadFailure::class);
        try { Scopes::requireCurrent(701, self::facts()); }
        finally { self::assertSame([], $this->db->rows); }
    }

    public function testCurrentScopeReadRejectsChangedOwnerWithoutWriting(): void
    {
        $facts = self::facts();
        $this->initialize($facts);
        $snapshot = $this->db->rows;
        $this->expectException(RepositoryReadFailure::class);
        try { Scopes::requireCurrent(701, self::facts(42)); }
        finally { self::assertSame($snapshot, $this->db->rows); }
    }

    public function testOriginalRowIdentityRemainsRequiredAfterAContinuityCalculation(): void
    {
        $facts = self::facts();
        $held = $this->initialize($facts);
        $row = $this->db->rows[91];
        unset($this->db->rows[91]);
        $this->db->rows[92] = ['meta_id' => 92] + $row;
        $this->expectException(RepositoryReadFailure::class);
        Scopes::synchronizeLocked([701 => $facts], [701 => self::facts(42)], [701 => $held]);
    }

    public function testEvenAnUnchangedTransitionConfirmsTheOriginalStorageRow(): void
    {
        $facts = self::facts();
        $held = $this->initialize($facts);
        $row = $this->db->rows[91];
        unset($this->db->rows[91]);
        $this->db->rows[92] = ['meta_id' => 92] + $row;
        $this->expectException(RepositoryReadFailure::class);
        Scopes::synchronizeLocked([701 => $facts], [701 => $facts], [701 => $held]);
    }

    public function testCurrentReadRequiresTheActualOwnerAccountAndNeverWrites(): void
    {
        $facts = self::facts();
        $this->initialize($facts);
        $this->db->queries = [];
        $this->db->answers = [[(object) $this->db->rows[91]], [(object) ['ID' => '42']]];
        $this->expectException(RepositoryReadFailure::class);
        try { Scopes::requireCurrent(701, $facts); }
        finally {
            foreach ($this->db->queries as $query) { self::assertStringStartsWith('SELECT', $query['sql']); }
        }
    }
}
