<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorGroupRepository as Groups;
use BCC\Trust\Onchain\Repositories\ValidatorRepository as Validators;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class DelegatorGroupCardFactsProducerTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/strict-branding-read-stubs.php';
        $GLOBALS['wpdb'] = new \StrictBrandingWpdb();
    }

    public function testReservationAbsenceIsACompleteBoundedBinaryKeyFact(): void
    {
        global $wpdb;
        $wpdb->answers = [[(object) ['page_id' => '701', 'reservation_absent' => '1'],
            (object) ['page_id' => '702', 'reservation_absent' => '0']]];
        self::assertSame([701 => true, 702 => false], Groups::creationAbsenceForPagesStrict([701, 702]));
        self::assertCount(1, $wpdb->queries);
        self::assertStringContainsString('BINARY meta_key = BINARY', $wpdb->queries[0]);
        self::assertStringContainsString(Groups::META_CREATION_RESERVATION, $wpdb->queries[0]);
        self::assertStringContainsString('LIMIT 3', $wpdb->queries[0]);
        self::assertStringNotContainsString('meta_value', $wpdb->queries[0]);
    }

    public function testReservationMissingForeignMalformedDuplicateAndUnknownNeverGrantAbsence(): void
    {
        global $wpdb;
        foreach ([false, null, [], [false], [(object) ['page_id' => '703', 'reservation_absent' => '1']],
            [(object) ['page_id' => '701', 'reservation_absent' => true]],
            [(object) ['page_id' => '7.01e2', 'reservation_absent' => '1']],
            [(object) ['page_id' => '701', 'reservation_absent' => '1'], (object) ['page_id' => '701', 'reservation_absent' => '1']],
        ] as $bad) {
            $wpdb->answers = [$bad];
            try { Groups::creationAbsenceForPagesStrict([701]); self::fail('Unknown is not confirmed absence.'); }
            catch (RepositoryReadFailure) { self::assertTrue(true); }
        }
    }

    public function testBindingsKeepWalletFirstScopeAndOnlyFallbackForConfirmedEmptyPages(): void
    {
        global $wpdb;
        $wpdb->answers = [[self::binding(701, 71)], [self::binding(702, 72)]];
        $rows = Validators::findCommunityRowsByPageIdsStrict([701, 702]);
        self::assertSame([701, 702], array_keys($rows));
        self::assertSame(71, $rows[701][0]->validator_id);
        self::assertSame(72, $rows[702][0]->validator_id);
        self::assertCount(2, $wpdb->queries);
        self::assertStringContainsString('WHERE w.post_id = 701 ORDER BY c.name ASC LIMIT 33', $wpdb->queries[0]);
        self::assertStringNotContainsString('wallet_type', $wpdb->queries[0]);
        self::assertStringNotContainsString('expires_at', $wpdb->queries[0]);
        self::assertStringContainsString('pm.post_id = 702 LIMIT 2', $wpdb->queries[1]);
        self::assertStringNotContainsString('pm.post_id = 701', $wpdb->queries[1]);
    }

    public function testPerPageBindingOverflowAmbiguousFallbackAndFaultDiscardTheWholeBatch(): void
    {
        global $wpdb;
        foreach ([[false], [[self::binding(999, 71)]],
            [array_map(static fn(int $id): object => self::binding(701, $id), range(1, 33))],
            [[], [self::binding(701, 71), self::binding(701, 72)]],
        ] as $answers) {
            $wpdb->answers = $answers;
            try { Validators::findCommunityRowsByPageIdsStrict([701]); self::fail('Incomplete scope cannot choose a community.'); }
            catch (RepositoryReadFailure) { self::assertTrue(true); }
        }
    }

    public function testBatchGroupSelectionUsesTheSameMinAndPublishedSqlWithoutTruncation(): void
    {
        global $wpdb;
        $wpdb->answers = [[(object) ['validator_id' => '71', 'group_id' => '801']],
            [(object) ['validator_id' => '71', 'group_id' => '801']]];
        self::assertSame(Groups::findGroupIdsForValidatorsStrict([71]), Groups::findGroupIdsForValidatorsBatchStrict([71]));
        self::assertSame($wpdb->queries[0], $wpdb->queries[1]);
        $wpdb->answers = [[]];
        self::assertSame([], Groups::findGroupIdsForValidatorsBatchStrict(range(1, 1600)));
        self::assertStringContainsString('LIMIT 1601', $wpdb->queries[2]);
        self::assertStringContainsString("p.post_status = 'publish'", $wpdb->queries[2]);
    }

    public function testRawBoundsRejectBeforeReads(): void
    {
        global $wpdb;
        foreach ([array_fill(0, 51, 701), ['701'], [true], [0]] as $bad) {
            foreach ([Groups::creationAbsenceForPagesStrict(...), Validators::findCommunityRowsByPageIdsStrict(...)] as $read) {
                try { $read($bad); self::fail('Raw page scope must be bounded.'); }
                catch (RepositoryReadFailure) { self::assertSame([], $wpdb->queries); }
            }
        }
        try { Groups::findGroupIdsForValidatorsBatchStrict(range(1, 1601)); self::fail('No silent truncation.'); }
        catch (RepositoryReadFailure) { self::assertSame([], $wpdb->queries); }
    }

    private static function binding(int $page, int $validator): object
    {
        return (object) ['page_id' => (string) $page, 'validator_id' => (string) $validator,
            'chain_id' => '31', 'chain_slug' => 'example', 'chain_name' => 'Example', 'chain_type' => 'cosmos',
            'operator_address' => 'example-validator', 'moniker' => 'Example validator', 'native_token' => 'unit'];
    }
}
