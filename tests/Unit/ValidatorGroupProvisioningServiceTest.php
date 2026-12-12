<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Services\PagePowerContext;
use BCC\Trust\Onchain\Services\RelationshipRefusal;
use BCC\Trust\Onchain\Services\ValidatorGroupProvisioningService as Service;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Real consumer orchestration; native lifecycle and SQL producers are separate controls. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorGroupProvisioningServiceTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/validator-group-consumer-stubs.php';
        $GLOBALS['consumer_actor'] = 902;
        $GLOBALS['consumer_context'] = new PagePowerContext(902, 101, 901, 'administrator', true, []);
        $GLOBALS['consumer_account'] = true;
        $GLOBALS['consumer_locks'] = $GLOBALS['consumer_audits'] = $GLOBALS['consumer_power_writes'] = $GLOBALS['consumer_owner_checks'] = $GLOBALS['consumer_writes'] = $GLOBALS['consumer_core_calls'] = [];
        $GLOBALS['consumer_legacy_creates'] = $GLOBALS['consumer_power_reads'] = $GLOBALS['consumer_advance_calls'] = $GLOBALS['consumer_advance_fail_on'] = 0;
        $GLOBALS['consumer_busy'] = '';
        $GLOBALS['consumer_bindings'] = [(object) ['validator_id' => 71, 'chain_slug' => 'example', 'chain_name' => 'Example', 'operator_address' => 'example-validator']];
        $GLOBALS['consumer_validator'] = ['id' => 71, 'chain_id' => 5, 'chain_type' => 'cosmos', 'operator_address' => 'example-validator', 'moniker' => 'Example'];
        $GLOBALS['consumer_groups'] = $GLOBALS['consumer_gate'] = [];
        $GLOBALS['consumer_reservation'] = null;
        $GLOBALS['consumer_minimum'] = ['1'];
        $GLOBALS['consumer_group_state'] = ['post' => null, 'members' => []];
        foreach (['bindings_fault', 'groups_fault', 'reservation_fault', 'reserve_fail', 'advance_fail', 'clear_fail', 'minimum_fault', 'state_fault', 'advance_unknown_after_write', 'clear_unknown_after_delete'] as $name) { $GLOBALS['consumer_' . $name] = false; }
        $GLOBALS['consumer_core_mode'] = 'success';
        $GLOBALS['consumer_compensate'] = true;
        $GLOBALS['consumer_page_title'] = 'Example page';
        foreach (['on_snapshot', 'on_power_read', 'on_gate', 'on_minimum'] as $name) { $GLOBALS['consumer_' . $name] = null; }
    }

    public function testUnownedStaffScopeCannotCreateACommunity(): void
    {
        $GLOBALS['consumer_context'] = new PagePowerContext(902, 101, null, 'administrator', true, []);
        try { $result = (new Service())->createForPage(902, 101, 71, '1'); self::assertSame(Service::STATUS_ERROR, $result['status']); }
        catch (RelationshipRefusal $refusal) { self::assertSame(403, $refusal->status); }
        self::assertSame(0, $GLOBALS['consumer_legacy_creates'], 'No native group write may precede the positive verified-owner proof.');
        self::assertSame([], $GLOBALS['consumer_core_calls']);
        self::assertSame([], $GLOBALS['consumer_writes']);
    }

    public function testTeamCreateKeepsActualActorAndResolvedNativeOwnerSeparate(): void
    {
        $result = (new Service())->createForPage(902, 101, 71, '1.5');
        self::assertSame(Service::STATUS_CREATED, $result['status']);
        self::assertTrue($result['committed']);
        self::assertSame([[902, 901, 'Delegators: Example', 'Delegation-verified community for Example delegators.']], $GLOBALS['consumer_core_calls']);
        self::assertSame(0, $GLOBALS['consumer_legacy_creates']);
        self::assertSame(902, $GLOBALS['consumer_audits'][0]['userId']);
        self::assertSame([[101, 902, 'edit_community']], $GLOBALS['consumer_power_writes']);
        self::assertSame('complete', json_decode($GLOBALS['consumer_reservation']['meta_value'], true, 16, JSON_THROW_ON_ERROR)['state']);
    }

    public function testUncertainReservationNeverBecomesAnExistingGroupResponse(): void
    {
        $GLOBALS['consumer_groups'] = [71 => 801];
        $GLOBALS['consumer_reservation'] = ['meta_id' => 91, 'post_id' => 101, 'meta_key' => '_bcc_delegator_creation', 'meta_value' => self::reservation('draft', 801)];
        $result = (new Service())->createForPage(902, 101, 71, '1');
        self::assertSame(Service::STATUS_ERROR, $result['status']);
        self::assertTrue($result['committed']);
        self::assertSame([], $GLOBALS['consumer_core_calls']);
        self::assertSame([], $GLOBALS['consumer_writes']);
    }

    public function testSuccessfulCreateTakesPageThenGroupAndReleasesInReverse(): void
    {
        self::assertSame(Service::STATUS_CREATED, (new Service())->createForPage(902, 101, 71, '1')['status']);
        self::assertSame([
            ['acquire', 'bcc_claim:page:101:operator'], ['acquire', 'bcc_delegator_group:101'],
            ['release', 'bcc_delegator_group:101'], ['release', 'bcc_claim:page:101:operator'],
        ], $GLOBALS['consumer_locks']);
        self::assertSame([901, 901, 901, 901], $GLOBALS['consumer_owner_checks']);
    }

    public function testBusyInnerLockNeverRunsTheConsumerAndStillReleasesPage(): void
    {
        $GLOBALS['consumer_busy'] = 'bcc_delegator_group:101';
        self::assertSame(['status' => Service::STATUS_BUSY, 'group_id' => 0], (new Service())->createForPage(902, 101, 71, '1'));
        self::assertSame([['acquire', 'bcc_claim:page:101:operator'], ['acquire', 'bcc_delegator_group:101'], ['release', 'bcc_claim:page:101:operator']], $GLOBALS['consumer_locks']);
        self::assertSame([], $GLOBALS['consumer_writes']);
    }

    public function testMissingOrUnreadableOwnerAccountWritesNothing(): void
    {
        foreach ([false, null] as $account) {
            $GLOBALS['consumer_account'] = $account;
            try { (new Service())->createForPage(902, 101, 71, '1'); self::fail('An owner account proof is required.'); }
            catch (RelationshipRefusal|RepositoryReadFailure) { self::assertSame([], $GLOBALS['consumer_writes']); }
        }
        self::assertSame([], $GLOBALS['consumer_core_calls']);
    }

    public function testStrictGroupAndReservationFaultsCannotDispatchExists(): void
    {
        $GLOBALS['consumer_groups'] = [71 => 801];
        foreach (['bindings_fault', 'groups_fault', 'reservation_fault'] as $fault) {
            $GLOBALS['consumer_' . $fault] = true;
            try { (new Service())->createForPage(902, 101, 71, '1'); self::fail('Unreadable prerequisite facts must refuse.'); }
            catch (RepositoryReadFailure) { self::assertSame([], $GLOBALS['consumer_writes']); }
            $GLOBALS['consumer_' . $fault] = false;
        }
    }

    public function testLegacyExistingAndExactCompleteAreTheOnlyConflictStates(): void
    {
        $GLOBALS['consumer_groups'] = [71 => 801];
        self::assertSame(['status' => Service::STATUS_EXISTS, 'group_id' => 801], (new Service())->createForPage(902, 101, 71, '1'));
        $this->hold(self::reservation('complete', 801));
        self::assertSame(['status' => Service::STATUS_EXISTS, 'group_id' => 801], (new Service())->createForPage(902, 101, 71, '1'));
        $GLOBALS['consumer_groups'] = [];
        self::assertSame(['status' => Service::STATUS_ERROR, 'group_id' => 801, 'committed' => true], (new Service())->createForPage(902, 101, 71, '1'));
        self::assertSame([], $GLOBALS['consumer_core_calls']);
    }

    public function testCanonicalReservationParserRefusesUnknownShapesWithoutWriting(): void
    {
        $valid = self::reservation('reserved', null);
        $bad = ['{}', 'null', '[]', $valid . ' ', str_replace('"version":1', '"version":2', $valid),
            str_replace('"page_id":101', '"page_id":"101"', $valid),
            str_replace('"validator_id":71', '"validator_id":7.1e1', $valid),
            str_replace('"state":"reserved"', '"state":"complete"', $valid),
            str_replace('"group_id":null', '"group_id":801', $valid),
            str_replace('"version":1', '"version":1,"version":1', $valid),
            str_replace(str_repeat('a', 32), str_repeat('A', 32), $valid),
            substr($valid, 0, -1) . ',"extra":true}', str_repeat('x', 2049), "\xff",
        ];
        foreach ($bad as $raw) {
            $this->hold($raw);
            try { (new Service())->createForPage(902, 101, 71, '1'); self::fail('Creation state must be canonical.'); }
            catch (RepositoryReadFailure) { self::assertSame([], $GLOBALS['consumer_writes']); }
        }
        self::assertSame([], $GLOBALS['consumer_core_calls']);
    }

    public function testUnknownInsertOutcomeKeepsReservedAndNeverReplays(): void
    {
        $GLOBALS['consumer_core_mode'] = 'unknown_before_id';
        self::assertSame(['status' => Service::STATUS_ERROR, 'group_id' => 0, 'committed' => true], (new Service())->createForPage(902, 101, 71, '1'));
        self::assertSame('reserved', json_decode($GLOBALS['consumer_reservation']['meta_value'], true)['state']);
        $GLOBALS['consumer_groups'] = [71 => 801];
        self::assertSame(Service::STATUS_ERROR, (new Service())->createForPage(902, 101, 71, '1')['status']);
        self::assertCount(1, $GLOBALS['consumer_core_calls']);
    }

    public function testFailedReservationNeverInvokesCore(): void
    {
        $GLOBALS['consumer_reserve_fail'] = true;
        self::assertSame(['status' => Service::STATUS_ERROR, 'group_id' => 0, 'committed' => true], (new Service())->createForPage(902, 101, 71, '1'));
        self::assertSame([], $GLOBALS['consumer_core_calls']);
    }

    public function testCreateMinimumOneRequiresAnActualStoredRowAndExactCompensationProof(): void
    {
        $GLOBALS['consumer_on_gate'] = static function (): void { unset($GLOBALS['consumer_gate']['_bcc_gate_min_stake']); };
        self::assertSame(['status' => Service::STATUS_ERROR, 'group_id' => 0], (new Service())->createForPage(902, 101, 71, '1'));
        self::assertNull($GLOBALS['consumer_reservation']);
        self::assertSame(['post' => null, 'members' => []], $GLOBALS['consumer_group_state']);
        self::assertSame(['reserve', 'advance', 'gate', 'clear'], $GLOBALS['consumer_writes']);
        self::assertCount(1, $GLOBALS['consumer_core_calls']);
        self::assertSame([], $GLOBALS['consumer_audits']);
    }

    public function testIdenticalGateDuplicatesAreAdmittedButAConflictIsNot(): void
    {
        $GLOBALS['consumer_on_gate'] = static function (): void { $GLOBALS['consumer_gate']['_bcc_gate_min_stake'][] = '1'; };
        self::assertSame(Service::STATUS_CREATED, (new Service())->createForPage(902, 101, 71, '1')['status']);
        $this->setUp();
        $GLOBALS['consumer_on_gate'] = static function (): void { $GLOBALS['consumer_gate']['_bcc_gate_min_stake'][] = '2'; };
        self::assertSame(Service::STATUS_ERROR, (new Service())->createForPage(902, 101, 71, '1')['status']);
        self::assertNull($GLOBALS['consumer_reservation']);
    }

    public function testOwnerOrBindingMovementDuringConfigurationCannotPublish(): void
    {
        $GLOBALS['consumer_on_gate'] = static function (): void { $GLOBALS['consumer_context'] = new PagePowerContext(902, 101, 903, 'administrator', true, []); };
        self::assertSame(['status' => Service::STATUS_ERROR, 'group_id' => 0], (new Service())->createForPage(902, 101, 71, '1'));
        self::assertNull($GLOBALS['consumer_group_state']['post']);
        $this->setUp();
        $GLOBALS['consumer_on_gate'] = static function (): void { $GLOBALS['consumer_bindings'] = []; };
        self::assertSame(['status' => Service::STATUS_ERROR, 'group_id' => 0], (new Service())->createForPage(902, 101, 71, '1'));
        self::assertNull($GLOBALS['consumer_group_state']['post']);
    }

    public function testUnknownDraftCasMayOnlyClearAfterTheExactCompensationProof(): void
    {
        $GLOBALS['consumer_advance_unknown_after_write'] = true;
        self::assertSame(['status' => Service::STATUS_ERROR, 'group_id' => 0], (new Service())->createForPage(902, 101, 71, '1'));
        self::assertNull($GLOBALS['consumer_reservation']);
        self::assertCount(1, $GLOBALS['consumer_core_calls']);
        $this->setUp();
        $GLOBALS['consumer_advance_fail'] = true;
        $GLOBALS['consumer_state_fault'] = true;
        self::assertSame(['status' => Service::STATUS_ERROR, 'group_id' => 801, 'committed' => true], (new Service())->createForPage(902, 101, 71, '1'));
        self::assertNotNull($GLOBALS['consumer_reservation']);
        self::assertNotContains('clear', $GLOBALS['consumer_writes']);
    }

    public function testUncertainCompareDeleteReportsUnavailableWithoutClaimingRetention(): void
    {
        $GLOBALS['consumer_on_gate'] = static function (): void { $GLOBALS['consumer_gate'] = []; };
        $GLOBALS['consumer_clear_unknown_after_delete'] = true;
        self::assertSame(['status' => Service::STATUS_ERROR, 'group_id' => 801, 'committed' => true], (new Service())->createForPage(902, 101, 71, '1'));
        self::assertNull($GLOBALS['consumer_reservation'], 'A delete may have physically happened although confirmation failed.');
        self::assertCount(1, $GLOBALS['consumer_core_calls']);
    }

    public function testCompensationRequiresTheOriginallyConfirmedReservationIdentity(): void
    {
        $GLOBALS['consumer_on_gate'] = static function (): void {
            $GLOBALS['consumer_reservation']['meta_id']++;
            unset($GLOBALS['consumer_gate']['_bcc_gate_min_stake']);
        };
        self::assertSame(['status' => Service::STATUS_ERROR, 'group_id' => 801, 'committed' => true],
            (new Service())->createForPage(902, 101, 71, '1'));
        self::assertSame(['post' => null, 'members' => []], $GLOBALS['consumer_group_state']);
        self::assertNotNull($GLOBALS['consumer_reservation'], 'Cleanup must remain bound to the confirmed storage identity.');
        self::assertNotContains('clear', $GLOBALS['consumer_writes']);
        self::assertCount(1, $GLOBALS['consumer_core_calls']);
    }

    public function testPublicationOrCompleteCasUncertaintyKeepsDraftReservation(): void
    {
        foreach (['publication', 'complete'] as $boundary) {
            $this->setUp();
            if ($boundary === 'publication') { $GLOBALS['consumer_core_mode'] = 'unknown_after_publish'; }
            else { $GLOBALS['consumer_advance_fail_on'] = 2; }
            self::assertSame(['status' => Service::STATUS_ERROR, 'group_id' => 801, 'committed' => true], (new Service())->createForPage(902, 101, 71, '1'));
            self::assertSame('draft', json_decode($GLOBALS['consumer_reservation']['meta_value'], true)['state']);
            self::assertSame(Service::STATUS_ERROR, (new Service())->createForPage(902, 101, 71, '1')['status']);
            self::assertCount(1, $GLOBALS['consumer_core_calls']);
        }
    }

    public function testCalculatedTextsAreBoundedBeforeReservationWithoutTruncation(): void
    {
        foreach ([str_repeat('x', 4096), "\xff"] as $name) {
            $GLOBALS['consumer_validator']['moniker'] = $name;
            self::assertSame(['status' => Service::STATUS_ERROR, 'group_id' => 0], (new Service())->createForPage(902, 101, 71, '1'));
            self::assertSame([], $GLOBALS['consumer_writes']);
        }
        $GLOBALS['consumer_validator']['moniker'] = null;
        $GLOBALS['consumer_page_title'] = 'Title fallback';
        self::assertSame(Service::STATUS_CREATED, (new Service())->createForPage(902, 101, 71, '1')['status']);
        self::assertSame('Delegators: Title fallback', $GLOBALS['consumer_core_calls'][0][2]);
    }

    public function testStoredMinimumFormsUseExistingComparisonAndUnknownNeverDefaults(): void
    {
        $GLOBALS['consumer_groups'] = [71 => 801];
        foreach ([[], ['1.0', '1.00'], ['1e309'], [' 1.50 ']] as $values) {
            $GLOBALS['consumer_minimum'] = $values;
            $minimum = $values === [] || $values === ['1.0', '1.00'] ? '1' : '1.5';
            $result = (new Service())->updateMinStake(902, 101, $minimum);
            self::assertSame($values === ['1e309'] ? Service::STATUS_UPDATED : Service::STATUS_UNCHANGED, $result['status']);
        }
        foreach ([['1', '2'], ['bad']] as $values) {
            $GLOBALS['consumer_minimum'] = $values;
            $before = $GLOBALS['consumer_writes'];
            try { (new Service())->updateMinStake(902, 101, '2'); self::fail('A minimum read must agree.'); }
            catch (RepositoryReadFailure) { self::assertSame($before, $GLOBALS['consumer_writes']); }
        }
        $GLOBALS['consumer_minimum_fault'] = true;
        $this->expectException(RepositoryReadFailure::class);
        (new Service())->updateMinStake(902, 101, '2');
    }

    public function testMinimumSavedReadbackFailureIsCommittedAndDoesNotChangeNativeOwnership(): void
    {
        $GLOBALS['consumer_groups'] = [71 => 801];
        $prior = ['post' => ['owner_id' => 899, 'status' => 'publish', 'type' => 'peepso-group'], 'members' => [899 => 'member_owner', 903 => 'member']];
        $GLOBALS['consumer_group_state'] = $prior;
        $GLOBALS['consumer_on_minimum'] = static function (): void { $GLOBALS['consumer_minimum_fault'] = true; };
        self::assertSame(['status' => Service::STATUS_ERROR, 'group_id' => 801, 'committed' => true], (new Service())->updateMinStake(902, 101, '2'));
        self::assertSame(['2'], $GLOBALS['consumer_minimum']);
        self::assertSame($prior, $GLOBALS['consumer_group_state']);
        self::assertSame([], $GLOBALS['consumer_core_calls']);
        self::assertSame([], $GLOBALS['consumer_audits']);
    }

    private function hold(string $raw): void
    {
        $GLOBALS['consumer_reservation'] = ['meta_id' => 91, 'post_id' => 101, 'meta_key' => '_bcc_delegator_creation', 'meta_value' => $raw];
    }

    private static function reservation(string $state, ?int $group): string
    {
        return json_encode(['version' => 1, 'page_id' => 101, 'validator_id' => 71, 'owner_user_id' => 901, 'actor_user_id' => 902, 'nonce' => str_repeat('a', 32), 'state' => $state, 'group_id' => $group], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
