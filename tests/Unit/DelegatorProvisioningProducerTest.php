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

/** Actual opt-in producers; no database or effective-display fallback. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class DelegatorProvisioningProducerTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/strict-branding-read-stubs.php';
        require_once CoreSibling::require('src/Repositories/ReadsMetaRows.php');
        require_once CoreSibling::require('src/Repositories/PostMetaRepository.php');
        $GLOBALS['wpdb'] = new \StrictBrandingWpdb();
    }

    private static function validator(): object
    {
        return (object) ['id' => '71', 'chain_id' => '5', 'chain_type' => 'cosmos', 'operator_address' => 'example-validator', 'moniker' => null];
    }

    public function testSelectedSnapshotKeepsNullableMonikerAndExactJoinScope(): void
    {
        global $wpdb;
        $wpdb->answers = [[self::validator()]];
        self::assertSame(['id' => 71, 'chain_id' => 5, 'chain_type' => 'cosmos', 'operator_address' => 'example-validator', 'moniker' => null], Validators::provisioningByIdStrict(71));
        self::assertCount(1, $wpdb->queries);
        self::assertStringContainsString('INNER JOIN wp_bcc_onchain_chains c ON c.id = v.chain_id', $wpdb->queries[0]);
        self::assertStringContainsString('WHERE v.id = 71', $wpdb->queries[0]);
        self::assertStringContainsString('LIMIT 2', $wpdb->queries[0]);
        self::assertStringNotContainsString('expires_at', $wpdb->queries[0]);
        self::assertStringNotContainsString('wallet_type', $wpdb->queries[0]);
    }

    public function testSelectedSnapshotAbsenceIsDistinctFromFault(): void
    {
        global $wpdb;
        $wpdb->answers = [[]];
        self::assertNull(Validators::provisioningByIdStrict(71));
        $wpdb->answers = [false];
        $this->expectException(RepositoryReadFailure::class);
        Validators::provisioningByIdStrict(71);
    }

    public function testSelectedSnapshotRejectsMalformedForeignDuplicateAndUnresolvedRows(): void
    {
        global $wpdb;
        $valid = self::validator();
        $badRows = [null, [$valid, $valid], [(object) array_replace(get_object_vars($valid), ['id' => '72'])],
            [(object) array_replace(get_object_vars($valid), ['id' => '7.1e1'])],
            [(object) array_replace(get_object_vars($valid), ['chain_id' => 0])],
            [(object) array_replace(get_object_vars($valid), ['operator_address' => 3])],
            [(object) array_replace(get_object_vars($valid), ['chain_type' => null])],
            [(object) array_replace(get_object_vars($valid), ['moniker' => false])],
        ];
        foreach ($badRows as $rows) {
            $wpdb->answers = [$rows];
            try { Validators::provisioningByIdStrict(71); self::fail('A selected snapshot must be known.'); }
            catch (RepositoryReadFailure) { self::assertTrue(true); }
        }
    }

    public function testPublishedPageTitleRequiresActualTypeStatusAndRawBinding(): void
    {
        global $wpdb;
        $row = (object) ['ID' => '101', 'post_type' => 'peepso-page', 'post_status' => 'publish', 'post_title' => 'Example page'];
        $wpdb->answers = [[$row]];
        self::assertSame('Example page', Validators::publishedPageTitleStrict(101));
        self::assertCount(1, $wpdb->queries);
        foreach ([[], [(object) array_replace(get_object_vars($row), ['post_status' => 'draft'])], [(object) array_replace(get_object_vars($row), ['post_type' => 'post'])]] as $absent) {
            $wpdb->answers = [$absent];
            self::assertNull(Validators::publishedPageTitleStrict(101));
        }
        foreach ([false, null, [$row, $row], [(object) array_replace(get_object_vars($row), ['ID' => '1.01e2'])], [(object) array_replace(get_object_vars($row), ['post_title' => null])]] as $bad) {
            $wpdb->answers = [$bad];
            try { Validators::publishedPageTitleStrict(101); self::fail('An unreadable title must not be substituted.'); }
            catch (RepositoryReadFailure) { self::assertTrue(true); }
        }
    }

    public function testStrictGateValuesPreserveAllActualRowsWithoutDefaults(): void
    {
        global $wpdb;
        $wpdb->answers = [[]];
        self::assertSame([], Groups::readGateValuesStrict(801));
        $rows = [];
        foreach ([Groups::META_KIND => 'delegators', Groups::META_CHAIN_ID => '5', Groups::META_VALIDATOR_ID => '71', Groups::META_OPERATOR => 'example-validator', Groups::META_MIN_STAKE => '1'] as $key => $value) {
            $rows[] = (object) ['post_id' => '801', 'meta_key' => $key, 'meta_value' => $value];
        }
        $rows[] = (object) ['post_id' => '801', 'meta_key' => Groups::META_MIN_STAKE, 'meta_value' => '1'];
        $wpdb->answers = [$rows];
        $actual = Groups::readGateValuesStrict(801);
        self::assertSame(['1', '1'], $actual[Groups::META_MIN_STAKE]);
        self::assertCount(5, $actual);
        self::assertCount(2, $wpdb->queries);
    }

    public function testStrictGateValuesRejectFaultsRawCoercionsAndForeignRows(): void
    {
        global $wpdb;
        foreach ([false, null,
            [(object) ['post_id' => '8.01e2', 'meta_key' => Groups::META_CHAIN_ID, 'meta_value' => '5']],
            [(object) ['post_id' => '802', 'meta_key' => Groups::META_CHAIN_ID, 'meta_value' => '5']],
            [(object) ['post_id' => '801', 'meta_key' => 'foreign-key', 'meta_value' => '5']],
            [(object) ['post_id' => '801', 'meta_key' => Groups::META_CHAIN_ID, 'meta_value' => 5]],
            [(object) ['post_id' => '801', 'meta_key' => Groups::META_CHAIN_ID, 'meta_value' => null]],
        ] as $bad) {
            $wpdb->answers = [$bad];
            try { Groups::readGateValuesStrict(801); self::fail('Saved gate facts must be known.'); }
            catch (RepositoryReadFailure) { self::assertTrue(true); }
        }
    }
}
