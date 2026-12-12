<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Repositories\UserInfoRepository;
use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Core\Support\ValidatorContentSafety;
use BCC\Trust\Onchain\Services\ValidatorLinkTargetCheck;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Real bounded producers/helper; no database or persistent authority cache. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorContentSafetyProducerTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/validator-content-safety-stubs.php';
        require_once CoreSibling::require('src/Repositories/ProbesReads.php');
        require_once CoreSibling::require('src/Repositories/PeepSoBlockRepository.php');
        $GLOBALS['wpdb'] = new \StrictBrandingWpdb();
    }

    public function testSuspensionStrictProducerDistinguishesAbsentFromMalformedAndUnknown(): void
    {
        global $wpdb;
        $repo = new UserInfoRepository();
        $wpdb->answers = [[]];
        self::assertSame([], $repo->suspendedAmongStrictOrUnknown([11]));
        self::assertStringContainsString('is_suspended = 1', $wpdb->queries[0]);
        self::assertStringContainsString('LIMIT 2', $wpdb->queries[0]);
        foreach ([false, null, [(object) ['user_id' => '11e0', 'is_suspended' => '1']],
            [(object) ['user_id' => '11', 'is_suspended' => true]], [(object) ['user_id' => '99', 'is_suspended' => '1']],
            [self::suspended(11), self::suspended(11)],
        ] as $bad) {
            $wpdb->answers = [$bad];
            self::assertNull($repo->suspendedAmongStrictOrUnknown([11]));
        }
        $wpdb->answers = [[self::suspended(11)]];
        self::assertSame([11], $repo->suspendedAmongStrictOrUnknown([11]));
    }

    public function testStrictSuspensionRawBoundIsAppliedBeforeDeduplication(): void
    {
        global $wpdb;
        $repo = new UserInfoRepository();
        self::assertNull($repo->suspendedAmongStrictOrUnknown(array_fill(0, 101, 11)));
        self::assertNull($repo->suspendedAmongStrictOrUnknown(['11']));
        self::assertSame([], $repo->suspendedAmongStrictOrUnknown([]));
        self::assertSame([], $wpdb->queries);
    }

    public function testStrictTiersValidateTheActualSelfPageOwnerCategoryAndInventory(): void
    {
        global $wpdb;
        $repo = new ReputationRepository();
        $wpdb->answers = [[self::tier(11, 'trusted')]];
        self::assertSame([11 => 'trusted'], $repo->getTiersForUsersStrictOrUnknown([11]));
        self::assertStringContainsString('SELECT page_id, page_owner_id, category_id, reputation_tier', $wpdb->queries[0]);
        self::assertStringContainsString('category_id = 0 LIMIT 2', $wpdb->queries[0]);
        foreach ([false, null, [(object) ['page_id' => '1000000012', 'page_owner_id' => '11', 'category_id' => '0', 'reputation_tier' => 'trusted']],
            [(object) ['page_id' => '1000000011', 'page_owner_id' => '11', 'category_id' => 0.0, 'reputation_tier' => 'trusted']],
            [(object) ['page_id' => '1000000011', 'page_owner_id' => '11e0', 'category_id' => '0', 'reputation_tier' => 'trusted']],
            [self::tier(11, 'unexpected')], [self::tier(99, 'neutral')], [self::tier(11, 'neutral'), self::tier(11, 'neutral')],
        ] as $bad) {
            $wpdb->answers = [$bad];
            self::assertNull($repo->getTiersForUsersStrictOrUnknown([11]));
        }
    }

    public function testOnlyConfirmedMissingScoreRowKeepsTheNonCautionBaseline(): void
    {
        global $wpdb;
        $repo = new ReputationRepository();
        $wpdb->answers = [[]];
        self::assertSame([], $repo->getTiersForUsersStrictOrUnknown([11]));
        self::assertNull($repo->getTiersForUsersStrictOrUnknown([PHP_INT_MAX]));
        self::assertNull($repo->getTiersForUsersStrictOrUnknown(array_fill(0, 101, 11)));
        self::assertCount(1, $wpdb->queries);
    }

    public function testTheTierQueryRetainsLegacyPredicatesAndDefaultProjection(): void
    {
        global $wpdb;
        $repo = new ReputationRepository();
        $wpdb->answers = [[]];
        self::assertSame([], $repo->getTiersForUsersOrUnknown([11]));
        self::assertStringContainsString('SELECT page_owner_id, reputation_tier', $wpdb->queries[0]);
        self::assertStringNotContainsString('LIMIT', $wpdb->queries[0]);
        $wpdb->answers = [[]];
        $repo->getTiersForUsersStrictOrUnknown([11]);
        self::assertSame(preg_replace('/\s+/', ' ', trim($wpdb->queries[0])),
            preg_replace('/\s+/', ' ', trim(str_replace(['page_id, page_owner_id, category_id, reputation_tier', ' LIMIT 2'], ['page_owner_id, reputation_tier', ''], $wpdb->queries[1]))));
    }

    public function testStrictEligibilityUsesTheExistingRoleReducerAndSuspensionSource(): void
    {
        global $wpdb;
        $wpdb->answers = [[self::role(11, 'member'), self::role(12, 'ban'), self::role(13, 'member')], [self::suspended(13)]];
        self::assertSame([11 => true, 12 => false, 13 => false, 14 => false], ValidatorLinkTargetCheck::eligibleManyStrict([11, 12, 13, 14]));
        self::assertCount(2, $wpdb->queries);
        $wpdb->answers = [false];
        self::assertNull(ValidatorLinkTargetCheck::eligibleManyStrict([11]));
    }

    public function testRequiredSafetyNeverUsesProfileLevelsOrOptionalReferences(): void
    {
        global $wpdb;
        $this->requireStrictCore();
        $wpdb->answers = [[self::role(11, 'member')], [], [], []];
        self::assertSame([11 => true], ValidatorContentSafety::admittedActors([11], 7));
        self::assertCount(4, $wpdb->queries);
        self::assertStringNotContainsString('usr_profile_acc', implode(' ', $wpdb->queries));
        self::assertStringNotContainsString('bcc_handle', implode(' ', $wpdb->queries));
    }

    public function testBlocksAndCautionExcludeContentButSelfCautionRetainsExistingRule(): void
    {
        global $wpdb;
        $this->requireStrictCore();
        $wpdb->answers = [[self::role(11, 'member'), self::role(12, 'member'), self::role(7, 'member')], [],
            [self::tier(12, 'risky'), self::tier(7, 'caution')], [(object) ['blk_user_id' => '11', 'blk_blocked_id' => '7']]];
        self::assertSame([7 => true], ValidatorContentSafety::admittedActors([11, 12, 7], 7));
    }

    public function testUnknownRequiredFactsNeverProducePartialAdmission(): void
    {
        global $wpdb;
        $this->requireStrictCore();
        foreach ([0, 1, 2, 3] as $fault) {
            $answers = [[self::role(11, 'member')], [], [], []];
            $answers[$fault] = false;
            $wpdb->answers = $answers;
            self::assertNull(ValidatorContentSafety::admittedActors([11], 7));
        }
    }

    public function testAnonymousSafetyReadsNoPersonalReferencesOrBlockPairs(): void
    {
        global $wpdb;
        $this->requireStrictCore();
        $wpdb->answers = [[self::role(11, 'member')], [], []];
        self::assertSame([11 => true], ValidatorContentSafety::admittedActors([11], 0));
        self::assertCount(3, $wpdb->queries);
        self::assertSame([], $wpdb->answers);
    }

    public function testMaximumActorBatchHasConstantQueriesAndRefusesAnExtraRawId(): void
    {
        global $wpdb;
        $this->requireStrictCore();
        $ids = range(1000, 1099);
        $wpdb->answers = [array_map(static fn(int $id): object => self::role($id, 'member'), $ids), [], [], []];
        self::assertCount(100, ValidatorContentSafety::admittedActors($ids, 7));
        self::assertCount(4, $wpdb->queries);
        self::assertNull(ValidatorContentSafety::admittedActors(array_fill(0, 101, 11), 7));
        self::assertNull(ValidatorContentSafety::admittedActors(['11'], 7));
        self::assertSame([], ValidatorContentSafety::admittedActors([], 7));
        self::assertCount(4, $wpdb->queries);
    }

    private function requireStrictCore(): void
    {
        self::assertTrue(method_exists(\BCC\Core\Repositories\PeepSoBlockRepository::class, 'getMutuallyBlockedSetStrictOrUnknown'),
            'Core strict-block prerequisite must be merged before these consumer checks.');
    }
    private static function suspended(int $id): object { return (object) ['user_id' => (string) $id, 'is_suspended' => '1']; }
    private static function role(int $id, string $role): object { return (object) ['ID' => (string) $id, 'usr_role' => $role]; }
    private static function tier(int $id, string $tier): object
    {
        return (object) ['page_id' => (string) MemberSelfPageService::selfPageId($id), 'page_owner_id' => (string) $id,
            'category_id' => '0', 'reputation_tier' => $tier];
    }
}
