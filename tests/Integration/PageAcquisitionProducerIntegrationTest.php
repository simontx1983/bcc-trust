<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ClaimRepository as Claims;
use BCC\Trust\Onchain\Repositories\PageAcquisitionRepository as Acquisitions;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorRepository as Validators;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use BCC\Trust\Onchain\Services\PageAcquisitionService as Scopes;
use BCC\Trust\Onchain\ValueObjects\PageAcquisitionState;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Generated SQL and actual connection transactions on both disposable CI engines. */
#[Group('integration')]
#[Group('mariadb')]
final class PageAcquisitionProducerIntegrationTest extends TestCase
{
    private const PAGE = 1323101;
    private const OWNER = 1323201;
    private const NEXT_OWNER = 1323202;
    private int $chain = 0;
    private int $wallet = 0;
    private int $validator = 0;
    private int $metadataValidator = 0;

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        self::assertNotFalse($wpdb->query('ROLLBACK'));
        foreach ([self::OWNER, self::NEXT_OWNER] as $id) {
            self::assertNotFalse($wpdb->insert($wpdb->users, ['ID' => $id, 'user_login' => 'acquisition-fixture-' . $id]));
        }
        self::assertNotFalse($wpdb->insert(ChainRepository::table(), ['slug' => 'acquisition-producer-fixture',
            'name' => 'Acquisition producer fixture', 'chain_type' => 'cosmos']));
        $this->chain = (int) $wpdb->insert_id;
        self::assertNotFalse($wpdb->insert(WalletRepository::table(), ['user_id' => self::OWNER,
            'post_id' => self::PAGE, 'wallet_address' => 'acquisition-fixture-wallet', 'chain_id' => $this->chain]));
        $this->wallet = (int) $wpdb->insert_id;
        foreach (['wallet', 'metadata'] as $kind) {
            self::assertNotFalse($wpdb->insert(Validators::table(), ['wallet_link_id' => $kind === 'wallet' ? $this->wallet : null,
                'chain_id' => $this->chain, 'operator_address' => 'acquisition-fixture-' . $kind,
                'expires_at' => '2000-01-01 00:00:00']));
            if ($kind === 'wallet') { $this->validator = (int) $wpdb->insert_id; }
            else { $this->metadataValidator = (int) $wpdb->insert_id; }
        }
        $this->bind(self::PAGE, $this->metadataValidator);
        $this->claim(self::OWNER, $this->validator);
        $this->claim(self::NEXT_OWNER, $this->metadataValidator);
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $wpdb->query('ROLLBACK');
        foreach (range(self::PAGE, self::PAGE + 32) as $page) { $wpdb->delete($wpdb->postmeta, ['post_id' => $page]); }
        foreach ([$this->validator, $this->metadataValidator] as $id) {
            $wpdb->delete(Claims::table(), ['entity_type' => 'validator', 'entity_id' => $id]);
            $wpdb->delete(Validators::table(), ['id' => $id]);
        }
        $wpdb->delete(WalletRepository::table(), ['id' => $this->wallet]);
        $wpdb->delete(ChainRepository::table(), ['id' => $this->chain]);
        foreach ([self::OWNER, self::NEXT_OWNER] as $id) { $wpdb->delete($wpdb->users, ['ID' => $id]); }
    }

    public function testCanonicalWalletClaimPrecedenceAndDifferentResourceRelationUseActualBindings(): void
    {
        $facts = Scopes::captureCurrent([self::PAGE])[self::PAGE];
        self::assertSame(['state' => 'resolved', 'user_id' => self::OWNER], $facts['owner']);
        self::assertSame(['source' => 'wallet', 'rows' => [['validator_id' => $this->validator,
            'wallet_link_id' => $this->wallet]]], $facts['owner_bindings']);
        self::assertSame($this->validator, $facts['resource_bindings'][0]['validator_id']);
        self::assertNull(Acquisitions::readMany([self::PAGE])[self::PAGE], 'Fact reads must never initialize continuity.');

        global $wpdb;
        self::assertNotFalse($wpdb->delete(Claims::table(), ['entity_type' => 'validator', 'entity_id' => $this->validator]));
        $fallback = Scopes::captureCurrent([self::PAGE])[self::PAGE];
        self::assertSame(['state' => 'resolved', 'user_id' => self::NEXT_OWNER], $fallback['owner']);
        self::assertSame('meta', $fallback['owner_bindings']['source']);
        self::assertSame($this->metadataValidator, $fallback['owner_bindings']['rows'][0]['validator_id']);
        self::assertSame($this->validator, $fallback['resource_bindings'][0]['validator_id'], 'Resource wallet selection does not invent a wallet claimant.');
    }

    public function testCompleteAffectedPagesDeduplicateUnionLegsAndRefuseTheThirtyThird(): void
    {
        $this->bind(self::PAGE, $this->validator);
        foreach (range(1, 31) as $offset) { $this->bind(self::PAGE + $offset, $this->validator); }
        $pages = Claims::boundPagesForAcquisitionStrict('validator', $this->validator);
        sort($pages);
        self::assertSame(range(self::PAGE, self::PAGE + 31), $pages);
        $this->bind(self::PAGE + 32, $this->validator);
        $this->expectException(RepositoryReadFailure::class);
        Claims::boundPagesForAcquisitionStrict('validator', $this->validator);
    }

    public function testStorageUsesBinaryKeyAndOriginalRowsRatherThanEquivalentBytes(): void
    {
        global $wpdb;
        $state = $this->state();
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => self::PAGE,
            'meta_key' => strtoupper(Acquisitions::META_KEY), 'meta_value' => PageAcquisitionState::encode($state)]));
        self::assertNull(Acquisitions::readMany([self::PAGE])[self::PAGE]);
        self::assertNotFalse($wpdb->query('START TRANSACTION'));
        $held = Acquisitions::insertIfAbsentInTransaction(self::PAGE, $state);
        self::assertNotFalse($wpdb->query('COMMIT'));
        self::assertNotFalse($wpdb->delete($wpdb->postmeta, ['meta_id' => $held['meta_id']]));
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => self::PAGE,
            'meta_key' => Acquisitions::META_KEY, 'meta_value' => $held['raw']]));
        $replacementId = (int) $wpdb->insert_id;
        self::assertNotSame($held['meta_id'], $replacementId);
        self::assertNotFalse($wpdb->query('START TRANSACTION'));
        try {
            Acquisitions::replaceHeldInTransaction(self::PAGE, $held, array_replace($state, ['token' => str_repeat('b', 32)]));
            self::fail('A replacement row with identical bytes must not inherit a held identity.');
        } catch (RepositoryReadFailure) {
            self::assertSame($held['raw'], Acquisitions::readMany([self::PAGE])[self::PAGE]['raw']);
        }
    }

    public function testByteExactCasRejectsCaseChangedExpectedValueAndConfirmedDuplicates(): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->query('START TRANSACTION'));
        $held = Acquisitions::insertIfAbsentInTransaction(self::PAGE, $this->state());
        self::assertNotFalse($wpdb->update($wpdb->postmeta, ['meta_value' => str_replace('aaaa', 'AAAA', $held['raw'])], ['meta_id' => $held['meta_id']]));
        try {
            Acquisitions::replaceHeldInTransaction(self::PAGE, $held, array_replace($this->state(), ['token' => str_repeat('b', 32)]));
            self::fail('Case-insensitive column collation must not admit different expected bytes.');
        } catch (RepositoryReadFailure) { self::assertTrue(true); }
        self::assertNotFalse($wpdb->update($wpdb->postmeta, ['meta_value' => $held['raw']], ['meta_id' => $held['meta_id']]));
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => self::PAGE,
            'meta_key' => Acquisitions::META_KEY, 'meta_value' => $held['raw']]));
        $this->expectException(RepositoryReadFailure::class);
        Acquisitions::readMany([self::PAGE]);
    }

    public function testActualTransactionRollbackAndOutsideRefusalLeaveNoStorage(): void
    {
        try { Acquisitions::insertIfAbsentInTransaction(self::PAGE, $this->state()); self::fail('Outside storage write accepted.'); }
        catch (\LogicException) { self::assertNull(Acquisitions::readMany([self::PAGE])[self::PAGE]); }
        global $wpdb;
        self::assertNotFalse($wpdb->query('START TRANSACTION'));
        Acquisitions::insertIfAbsentInTransaction(self::PAGE, $this->state());
        self::assertNotFalse($wpdb->query('ROLLBACK'));
        self::assertNull(Acquisitions::readMany([self::PAGE])[self::PAGE]);
    }

    public function testOwnerABAAndSameOwnerProofUpgradeUseOneTransactionScopedProducer(): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->query('START TRANSACTION'));
        $before = Scopes::captureCurrent([self::PAGE]);
        $held = Scopes::synchronizeLocked($before, $before, [self::PAGE => null]);
        $first = $held[self::PAGE]['state']['token'];
        self::assertSame(1, $wpdb->update(Claims::table(), ['verification_method' => 'wallet'], ['entity_type' => 'validator', 'entity_id' => $this->validator]));
        $after = Scopes::captureCurrent([self::PAGE]);
        $held = Scopes::synchronizeLocked($before, $after, $held);
        self::assertSame($first, $held[self::PAGE]['state']['token']);
        foreach ([self::NEXT_OWNER, self::OWNER] as $owner) {
            $before = $after;
            self::assertNotFalse($wpdb->update(Claims::table(), ['user_id' => $owner], ['entity_type' => 'validator', 'entity_id' => $this->validator]));
            $after = Scopes::captureCurrent([self::PAGE]);
            $held = Scopes::synchronizeLocked($before, $after, $held);
            self::assertNotSame($first, $held[self::PAGE]['state']['token']);
        }
        self::assertNotFalse($wpdb->query('COMMIT'));
        self::assertSame($held[self::PAGE], Scopes::requireCurrent(self::PAGE, $after[self::PAGE]));
    }

    public function testActualOwnerAccountAbsenceAndReadFailureNeverHealTheScope(): void
    {
        global $wpdb;
        self::assertTrue(Claims::accountExistsStrict(self::OWNER));
        self::assertFalse(Claims::accountExistsStrict(self::NEXT_OWNER + 1));
        self::assertNotFalse($wpdb->query('START TRANSACTION'));
        $facts = Scopes::captureCurrent([self::PAGE]);
        $held = Scopes::synchronizeLocked($facts, $facts, [self::PAGE => null]);
        self::assertNotFalse($wpdb->query('COMMIT'));
        self::assertNotFalse($wpdb->delete($wpdb->users, ['ID' => self::OWNER]));
        try { Scopes::requireCurrent(self::PAGE, $facts[self::PAGE]); self::fail('Missing account accepted.'); }
        catch (RepositoryReadFailure) { self::assertSame($held[self::PAGE], Acquisitions::readMany([self::PAGE])[self::PAGE]); }
        $wpdb->last_result = [(object) ['ID' => (string) self::OWNER]];
        $wpdb->failSilentlyMatching = '/SELECT ID FROM .*users/';
        $this->expectException(RepositoryReadFailure::class);
        try { Claims::accountExistsStrict(self::OWNER); }
        finally { self::assertGreaterThan(0, $wpdb->silentFailures); }
    }

    public function testReadFailureAfterARealWriteRemainsUnknownAndRollsBack(): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->query('START TRANSACTION'));
        $wpdb->failSilentlyMatching = '/SELECT meta_id, post_id, meta_key, meta_value/';
        try { Acquisitions::insertIfAbsentInTransaction(self::PAGE, $this->state()); self::fail('Unknown write readback accepted.'); }
        catch (RepositoryReadFailure) { self::assertGreaterThan(0, $wpdb->silentFailures); }
        $wpdb->clearFaultInjection();
        self::assertNotNull(Acquisitions::readMany([self::PAGE])[self::PAGE], 'The refused write may have physically applied in the open transaction.');
        self::assertNotFalse($wpdb->query('ROLLBACK'));
        self::assertNull(Acquisitions::readMany([self::PAGE])[self::PAGE]);
    }

    private function state(): array
    {
        return ['version' => 1, 'state' => 'current', 'owner_user_id' => self::OWNER,
            'binding_hash' => str_repeat('a', 64), 'token' => str_repeat('a', 32)];
    }

    private function bind(int $page, int $validator): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $page,
            'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $validator]));
    }

    private function claim(int $owner, int $validator): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert(Claims::table(), ['user_id' => $owner, 'entity_type' => 'validator',
            'entity_id' => $validator, 'claim_role' => 'operator', 'status' => 'verified',
            'wallet_address' => '', 'chain_id' => 0, 'verification_method' => 'staff']));
    }
}
