<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\OperatorProfileRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class StrictBrandingReadTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/strict-branding-read-stubs.php';
        $GLOBALS['wpdb'] = new \StrictBrandingWpdb();
    }

    private static function card(int $page, string $name): object
    {
        return (object) ['page_id' => (string) $page, 'validator_id' => '71', 'chain_id' => '81', 'chain_slug' => 'example', 'chain_name' => 'Example',
            'operator_address' => 'fixture', 'status' => 'active', 'fetched_at' => '2026-01-01 00:00:00', 'moniker' => $name, 'chain_type' => 'cosmos',
            'uptime_30d' => null, 'commission_rate' => null, 'voting_power_rank' => null, 'total_stake' => null, 'self_stake' => null,
            'delegator_count' => null, 'jailed_count' => null, 'logo_url' => null, 'native_token' => null, 'last_indexed_at' => null, 'vote_account' => null];
    }
    private static function profile(int $id): object
    {
        return (object) (['user_id' => (string) $id, 'logo_attachment_id' => '91', 'updated_at' => '2026-01-01 00:00:00']
            + array_fill_keys(OperatorProfileRepository::PROFILE_FIELDS, 'shared'));
    }
    private static function operators(array $ids): array { return array_fill_keys($ids, ['state' => ClaimRepository::OPERATOR_RESOLVED, 'user_id' => 51]); }

    public function testStrictRowsAndLogosMatchLegacySqlOrderingAndPrecedence(): void
    {
        global $wpdb;
        $answers = [[self::card(101, 'Wallet name')], [self::card(102, 'Meta name')]];
        $wpdb->answers = $answers;
        $legacy = ValidatorRepository::findCardRowsByPageIds([101, 102]);
        $legacySql = $wpdb->queries;
        $wpdb->answers = $answers;
        $wpdb->queries = [];
        self::assertSame($legacy, ValidatorRepository::findCardRowsByPageIdsStrict([101, 102]));
        self::assertCount(2, $wpdb->queries);
        self::assertSame($legacySql, array_map(static fn(string $sql): string => str_replace('LIMIT 1601', 'LIMIT 1600', $sql), $wpdb->queries));
        $answers = [[(object) ['post_id' => '101', 'logo_url' => 'meta'], (object) ['post_id' => '102', 'logo_url' => 'older'], (object) ['post_id' => '102', 'logo_url' => 'other']], [(object) ['post_id' => '101', 'logo_url' => 'wallet']]];
        $wpdb->answers = $answers;
        $legacy = ValidatorRepository::findLogosByPageIds([101, 102]);
        $wpdb->answers = $answers;
        $wpdb->queries = [];
        self::assertSame([101 => 'wallet', 102 => 'other'], $legacy);
        self::assertSame($legacy, ValidatorRepository::findLogosByPageIdsStrict([101, 102]));
        self::assertCount(2, $wpdb->queries);
    }

    public function testFaultMalformedForeignAndOverflowRowsAreUnknownWithoutASecondAttempt(): void
    {
        global $wpdb;
        $bad = self::card(101, 'bad');
        $bad->moniker = ['malformed'];
        foreach ([false, null, [$bad], [self::card(999, 'foreign')], array_fill(0, 1601, self::card(101, 'overflow'))] as $answer) {
            $wpdb->answers = [$answer]; $wpdb->queries = []; $wpdb->last_result = [self::card(101, 'stale')];
            self::assertNull(ValidatorRepository::findCardRowsByPageIdsStrict([101]));
            self::assertCount(1, $wpdb->queries);
        }
        $wpdb->answers = [[(object) ['post_id' => '101', 'logo_url' => ['malformed']]]];
        self::assertNull(ValidatorRepository::findLogosByPageIdsStrict([101]));
    }

    public function testEmptyResultsStayKnownAndInputBoundsNeverTruncate(): void
    {
        global $wpdb;
        $wpdb->answers = [[], []];
        self::assertSame([], ValidatorRepository::findCardRowsByPageIdsStrict([101]));
        $wpdb->answers = [[], []];
        self::assertSame([], ValidatorRepository::findLogosByPageIdsStrict([101]));
        $nullable = self::card(101, ''); $nullable->moniker = null;
        $wpdb->answers = [[$nullable]];
        self::assertSame([101 => [$nullable]], ValidatorRepository::findCardRowsByPageIdsStrict([101]), 'schema-valid absent moniker preserves the canonical page-title fallback');
        $wpdb->queries = [];
        self::assertNull(ValidatorRepository::findCardRowsByPageIdsStrict(range(1, 51)));
        self::assertNull(ValidatorRepository::findLogosByPageIdsStrict([0]));
        self::assertSame([], $wpdb->queries);
    }

    public function testStrictProfilesReuseCanonicalNullEmptyAndSharedPrecedence(): void
    {
        global $wpdb;
        $override = (object) (['page_id' => '101', 'user_id' => '51'] + array_fill_keys(OperatorProfileRepository::PROFILE_FIELDS, null));
        $override->brand_name = ''; $override->bio = 'page bio';
        $answers = [[self::profile(51)], [$override]];
        $repo = new OperatorProfileRepository();
        $wpdb->answers = $answers;
        $legacy = $repo->findPublicForResolvedPages(self::operators([101]));
        $wpdb->answers = $answers; $wpdb->queries = [];
        self::assertSame($legacy, $repo->findPublicForResolvedPagesStrict(self::operators([101])));
        self::assertSame('', $legacy[101]['brand_name']);
        self::assertSame('page bio', $legacy[101]['bio']);
        self::assertSame('shared', $legacy[101]['website_url']);
        self::assertCount(2, $wpdb->queries);
    }

    public function testProfileTableUnknownIsDistinctFromConfirmedAbsenceAndMalformedRows(): void
    {
        global $wpdb;
        $repo = new OperatorProfileRepository();
        TableRegistry::$exists = ['wp_bcc_operator_profiles' => null];
        self::assertNull($repo->findPublicForResolvedPagesStrict(self::operators([101])));
        self::assertSame([], $wpdb->queries);
        TableRegistry::$exists = ['wp_bcc_operator_profiles' => false, 'wp_bcc_operator_profile_overrides' => false];
        self::assertSame([], $repo->findPublicForResolvedPagesStrict(self::operators([101])));
        TableRegistry::$exists = ['wp_bcc_operator_profiles' => true, 'wp_bcc_operator_profile_overrides' => true];
        $bad = self::profile(51); unset($bad->logo_attachment_id);
        foreach ([false, null, [$bad], [self::profile(999)], [self::profile(51), self::profile(51)]] as $answer) {
            $wpdb->answers = [$answer]; $wpdb->queries = [];
            self::assertNull($repo->findPublicForResolvedPagesStrict(self::operators([101])));
            self::assertCount(1, $wpdb->queries);
        }
    }

    public function testMaximumProfileBatchHasTwoBoundedQueriesAndRejectsAnOversizedBatchBeforeSql(): void
    {
        global $wpdb;
        $repo = new OperatorProfileRepository();
        $wpdb->answers = [[], []];
        self::assertSame([], $repo->findPublicForResolvedPagesStrict(self::operators(range(101, 150))));
        self::assertCount(2, $wpdb->queries);
        foreach ($wpdb->queries as $sql) { self::assertLessThan(16384, strlen($sql)); }
        self::assertStringContainsString('LIMIT 51', $wpdb->queries[1]);
        $wpdb->queries = [];
        self::assertNull($repo->findPublicForResolvedPagesStrict(self::operators(range(101, 151))));
        self::assertSame([], $wpdb->queries);
    }
}
