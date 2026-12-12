<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Repositories\PeepSoBlockRepository;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Repositories\UserInfoRepository;
use BCC\Trust\Core\Services\MemberSelfPageService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Required actor facts through actual SQL; disposable CI databases only. */
#[Group('integration')]
#[Group('mariadb')]
final class ValidatorContentSafetyProducerIntegrationTest extends TestCase
{
    private const VIEWER = 1310101;
    private const FIRST = 1310201;
    private const SECOND = 1310202;
    private const BLOCK_FIRST = 1310300;

    protected function setUp(): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->query("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}peepso_blocks (
            blk_user_id BIGINT UNSIGNED NOT NULL, blk_blocked_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY(blk_user_id,blk_blocked_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"));
        $this->purge();
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $this->purge();
    }

    public function testStrictSuspensionQueryPreservesTheKnownSuspendedPredicateAndAbsence(): void
    {
        global $wpdb;
        $repo = new UserInfoRepository();
        self::assertSame([], $repo->suspendedAmongStrictOrUnknown([self::FIRST, self::SECOND]));
        foreach ([self::FIRST => 1, self::SECOND => 0] as $id => $flag) {
            self::assertNotFalse($wpdb->insert(TableRegistry::userInfo(), [
                'user_id' => $id, 'user_login' => 'content-safety-fixture', 'user_email' => '',
                'display_name' => 'Content safety fixture', 'is_suspended' => $flag,
            ]));
        }
        $wpdb->resetQueryCount();
        self::assertSame([self::FIRST], $repo->suspendedAmongStrictOrUnknown([self::FIRST, self::SECOND]));
        self::assertSame(1, $wpdb->queryCount);
        self::assertSame($repo->getSuspendedUserIds([self::FIRST, self::SECOND]),
            $repo->suspendedAmongStrictOrUnknown([self::FIRST, self::SECOND]));
    }

    public function testSuspensionReadFailureCannotBecomeNoSuspensions(): void
    {
        global $wpdb;
        $wpdb->failSilentlyMatching = '/SELECT user_id, is_suspended/';
        self::assertNull((new UserInfoRepository())->suspendedAmongStrictOrUnknown([self::FIRST]));
        self::assertSame(1, $wpdb->silentFailures);
    }

    public function testStrictTierSqlMatchesLegacyAndValidatesSelfPageOwnerBinding(): void
    {
        global $wpdb;
        $repo = new ReputationRepository();
        self::assertSame([], $repo->getTiersForUsersStrictOrUnknown([self::FIRST]));
        self::assertNotFalse($wpdb->insert(TableRegistry::scores(), [
            'page_id' => MemberSelfPageService::selfPageId(self::FIRST), 'page_owner_id' => self::FIRST,
            'category_id' => 0, 'reputation_tier' => 'caution',
        ]));
        $wpdb->resetQueryCount();
        self::assertSame([self::FIRST => 'caution'], $repo->getTiersForUsersStrictOrUnknown([self::FIRST, self::SECOND]));
        self::assertSame(1, $wpdb->queryCount);
        self::assertSame($repo->getTiersForUsersOrUnknown([self::FIRST]), $repo->getTiersForUsersStrictOrUnknown([self::FIRST]));
        self::assertNotFalse($wpdb->update(TableRegistry::scores(), ['page_owner_id' => self::SECOND],
            ['page_id' => MemberSelfPageService::selfPageId(self::FIRST), 'category_id' => 0]));
        self::assertNull($repo->getTiersForUsersStrictOrUnknown([self::FIRST, self::SECOND]));
    }

    public function testUnknownTierAndReadFailureNeverSelectTheNeutralBaseline(): void
    {
        global $wpdb;
        $repo = new ReputationRepository();
        self::assertNotFalse($wpdb->insert(TableRegistry::scores(), [
            'page_id' => MemberSelfPageService::selfPageId(self::FIRST), 'page_owner_id' => self::FIRST,
            'category_id' => 0, 'reputation_tier' => 'unexpected',
        ]));
        self::assertNull($repo->getTiersForUsersStrictOrUnknown([self::FIRST]));
        $wpdb->failSilentlyMatching = '/SELECT page_id, page_owner_id, category_id, reputation_tier/';
        self::assertNull($repo->getTiersForUsersStrictOrUnknown([self::FIRST]));
        self::assertSame(1, $wpdb->silentFailures);
    }

    public function testStrictBlockSqlHandlesAll100CandidatesAndBoth200DirectedPairs(): void
    {
        global $wpdb;
        $ids = range(self::BLOCK_FIRST, self::BLOCK_FIRST + 99);
        foreach ($ids as $id) {
            foreach ([[self::VIEWER, $id], [$id, self::VIEWER]] as [$from, $to]) {
                self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_blocks', ['blk_user_id' => $from, 'blk_blocked_id' => $to]));
            }
        }
        $wpdb->resetQueryCount();
        $strict = PeepSoBlockRepository::getMutuallyBlockedSetStrictOrUnknown(self::VIEWER, $ids);
        self::assertSame(1, $wpdb->queryCount);
        self::assertCount(100, $strict);
        $legacy = PeepSoBlockRepository::getMutuallyBlockedSetOrUnknown(self::VIEWER, $ids);
        ksort($strict);
        ksort($legacy);
        self::assertSame($legacy, $strict);
        $wpdb->resetQueryCount();
        self::assertNull(PeepSoBlockRepository::getMutuallyBlockedSetStrictOrUnknown(self::VIEWER, [...$ids, self::SECOND]));
        self::assertSame(0, $wpdb->queryCount);
    }

    public function testStrictBlockReadFaultDiffersFromConfirmedEmptyPairs(): void
    {
        global $wpdb;
        self::assertSame([], PeepSoBlockRepository::getMutuallyBlockedSetStrictOrUnknown(self::VIEWER, [self::FIRST]));
        $wpdb->failSilentlyMatching = '/SELECT blk_user_id, blk_blocked_id/';
        self::assertNull(PeepSoBlockRepository::getMutuallyBlockedSetStrictOrUnknown(self::VIEWER, [self::FIRST]));
        self::assertSame(1, $wpdb->silentFailures);
    }

    private function purge(): void
    {
        global $wpdb;
        foreach ([self::FIRST, self::SECOND] as $id) {
            $wpdb->delete(TableRegistry::userInfo(), ['user_id' => $id]);
            $wpdb->delete(TableRegistry::scores(), ['page_id' => MemberSelfPageService::selfPageId($id)]);
        }
        $wpdb->delete($wpdb->prefix . 'peepso_blocks', ['blk_user_id' => self::VIEWER]);
        $wpdb->delete($wpdb->prefix . 'peepso_blocks', ['blk_blocked_id' => self::VIEWER]);
    }
}
