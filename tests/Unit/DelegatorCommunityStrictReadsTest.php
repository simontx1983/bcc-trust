<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorGroupRepository as Groups;
use BCC\Trust\Onchain\Repositories\ValidatorRepository as Validators;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Strict mutation reads alongside unchanged legacy readers, no database. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class DelegatorCommunityStrictReadsTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/strict-branding-read-stubs.php';
        require_once CoreSibling::require('src/Repositories/ReadsMetaRows.php');
        require_once CoreSibling::require('src/Repositories/PostMetaRepository.php');
        $GLOBALS['wpdb'] = new \StrictBrandingWpdb();
    }

    private static function binding(int $id): object
    {
        return (object) ['validator_id' => (string) $id, 'chain_slug' => 'example', 'chain_name' => 'Example', 'operator_address' => 'example-validator'];
    }

    public function testWalletFirstStrictProjectionMatchesLegacyWithOnlyOverflowSentinelDifference(): void
    {
        global $wpdb;
        $wpdb->answers = [[self::binding(71)]];
        $legacy = Validators::findAllByPageId(101);
        $legacySql = $wpdb->queries;
        $wpdb->queries = [];
        $wpdb->answers = [[self::binding(71)]];
        self::assertEquals($legacy, Validators::findAllByPageIdStrict(101));
        self::assertCount(1, $wpdb->queries);
        self::assertSame($legacySql, array_map(static fn(string $sql): string => str_replace('LIMIT 33', 'LIMIT 32', $sql), $wpdb->queries));
        self::assertStringContainsString('WHERE w.post_id = 101 ORDER BY c.name ASC', $wpdb->queries[0]);
        self::assertStringNotContainsString('wallet_type', $wpdb->queries[0]);
        self::assertStringNotContainsString('expires_at', $wpdb->queries[0]);
    }

    public function testFallbackRunsOnlyAfterConfirmedEmptyWalletAndKeepsItsPredicates(): void
    {
        global $wpdb;
        $wpdb->answers = [[], [self::binding(72)]];
        self::assertSame(72, Validators::findAllByPageIdStrict(101)[0]->validator_id);
        self::assertCount(2, $wpdb->queries);
        self::assertStringContainsString('CAST(pm.meta_value AS UNSIGNED)', $wpdb->queries[1]);
        self::assertStringContainsString("pm.meta_key = '_bcc_onchain_validator_id' AND pm.post_id = 101 LIMIT 2", $wpdb->queries[1]);
    }

    public function testUnknownOrMalformedWalletRowsNeverTryTheFallback(): void
    {
        global $wpdb;
        foreach ([false, null, [(object) ['validator_id' => '71junk']], [(object) ['validator_id' => '71', 'chain_slug' => []]]] as $bad) {
            $wpdb->answers = [$bad, [self::binding(72)]];
            $wpdb->queries = [];
            try { Validators::findAllByPageIdStrict(101); self::fail('Unknown bindings must be refused.'); }
            catch (RepositoryReadFailure) { self::assertCount(1, $wpdb->queries); }
        }
    }

    public function testExactly32WalletRowsAreAcceptedButTheExtraSentinelIsNot(): void
    {
        global $wpdb;
        $wpdb->answers = [array_map(self::binding(...), range(1, 32))];
        self::assertCount(32, Validators::findAllByPageIdStrict(101));
        $wpdb->answers = [array_map(self::binding(...), range(1, 33))];
        $this->expectException(RepositoryReadFailure::class);
        Validators::findAllByPageIdStrict(101);
    }

    public function testMultipleRawFallbackRowsAreUnavailableRatherThanAnArbitraryWinner(): void
    {
        global $wpdb;
        $wpdb->answers = [[], [self::binding(71), self::binding(72)]];
        $this->expectException(RepositoryReadFailure::class);
        Validators::findAllByPageIdStrict(101);
    }

    public function testPublishedMinGroupSelectionMatchesLegacyAndRefusesForeignRows(): void
    {
        global $wpdb;
        $rows = [(object) ['validator_id' => '71', 'group_id' => '801']];
        $wpdb->answers = [$rows];
        self::assertSame([71 => 801], Groups::findGroupIdsForValidators([71]));
        $wpdb->answers = [$rows];
        self::assertSame([71 => 801], Groups::findGroupIdsForValidatorsStrict([71]));
        self::assertStringContainsString('MIN(pm_validator.post_id)', $wpdb->queries[1]);
        self::assertStringContainsString("p.post_status = 'publish'", $wpdb->queries[1]);
        $wpdb->answers = [[(object) ['validator_id' => '999', 'group_id' => '801']]];
        $this->expectException(RepositoryReadFailure::class);
        Groups::findGroupIdsForValidatorsStrict([71]);
    }

    public function testGroupLookupFaultsCannotBecomeConfirmedAbsence(): void
    {
        global $wpdb;
        foreach ([false, null, [(object) ['validator_id' => '71', 'group_id' => '0']]] as $bad) {
            $wpdb->answers = [$bad];
            try { Groups::findGroupIdsForValidatorsStrict([71]); self::fail('Unknown group lookup must be refused.'); }
            catch (RepositoryReadFailure) { self::assertTrue(true); }
        }
        $wpdb->answers = [[]];
        self::assertSame([], Groups::findGroupIdsForValidatorsStrict([71]));
    }

    public function testGroupInputBoundsNeverSilentlyTruncate(): void
    {
        global $wpdb;
        try { Groups::findGroupIdsForValidatorsStrict(range(1, 33)); self::fail('Oversized binding scope must be refused.'); }
        catch (RepositoryReadFailure) { self::assertSame([], $wpdb->queries); }
    }

    public function testStoredMinimumRecognitionPreservesLegacyFormsAndTrimmedBytes(): void
    {
        global $wpdb;
        foreach ([[' 1.50 ', '1.50'], ['1e2', '1e2'], ['1e309', '1e309'], ['10000000000', '10000000000'], ['0.000001', '0.000001']] as [$raw, $expected]) {
            self::assertSame($expected, Groups::normalizeStoredMinStake($raw));
            $wpdb->answers = [[(object) ['post_id' => '101', 'meta_key' => Groups::META_MIN_STAKE, 'meta_value' => $raw]]];
            self::assertSame($expected, Groups::readMinStake(101));
            $wpdb->answers = [[(object) ['post_id' => '101', 'meta_key' => Groups::META_MIN_STAKE, 'meta_value' => $raw]]];
            self::assertSame([$raw], Groups::readMinStakeValuesStrict(101));
        }
    }

    public function testOnlyConfirmedAbsenceCanSelectTheExistingDisplayDefault(): void
    {
        global $wpdb;
        $wpdb->answers = [[]];
        self::assertSame([], Groups::readMinStakeValuesStrict(101));
        $wpdb->answers = [[]];
        self::assertSame('1', Groups::readMinStake(101));
        $wpdb->answers = [false];
        self::assertSame('1', Groups::readMinStake(101), 'Legacy display fallback remains unchanged.');
        $wpdb->answers = [false];
        $this->expectException(RepositoryReadFailure::class);
        Groups::readMinStakeValuesStrict(101);
    }

    public function testMalformedUnknownAndForeignMinimumRowsNeverDefaultToOne(): void
    {
        global $wpdb;
        foreach ([null,
            [(object) ['post_id' => '101', 'meta_key' => Groups::META_MIN_STAKE, 'meta_value' => 'bad']],
            [(object) ['post_id' => '999', 'meta_key' => Groups::META_MIN_STAKE, 'meta_value' => '1']],
            [(object) ['post_id' => '1.01e2', 'meta_key' => Groups::META_MIN_STAKE, 'meta_value' => '1']],
            [(object) ['post_id' => '101', 'meta_key' => Groups::META_MIN_STAKE, 'meta_value' => 1]],
            [(object) ['post_id' => '101', 'meta_key' => Groups::META_MIN_STAKE, 'meta_value' => null]],
            [(object) ['post_id' => '101', 'meta_key' => Groups::META_MIN_STAKE, 'meta_value' => false]],
        ] as $bad) {
            $wpdb->answers = [$bad];
            try { Groups::readMinStakeValuesStrict(101); self::fail('Unknown minimum must not use a default.'); }
            catch (RepositoryReadFailure) { self::assertTrue(true); }
        }
    }
}
