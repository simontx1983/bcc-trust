<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Repositories\PeepSoGroupRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Core212 raw-facts SQL on disposable MySQL/MariaDB CI only. */
#[Group('integration')]
#[Group('mariadb')]
final class ExplicitOwnerGroupStateIntegrationTest extends TestCase
{
    private const GROUP_ID = 1305101;
    private const OWNER = 1305201;
    private const ACTOR = 1305202;

    protected function setUp(): void
    {
        self::assertTrue(method_exists(PeepSoGroupRepository::class, 'getNewGroupState'), 'The reviewed Core212 helper dependency must be installed.');
        global $wpdb;
        self::assertNotFalse($wpdb->query("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}peepso_group_members (
            gm_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            gm_user_id BIGINT UNSIGNED NOT NULL,
            gm_group_id BIGINT UNSIGNED NOT NULL,
            gm_user_status VARCHAR(32) NOT NULL DEFAULT 'member',
            gm_joined DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (gm_id)
        )"));
        $this->purge();
        self::assertNotFalse($wpdb->insert($wpdb->posts, ['ID' => self::GROUP_ID, 'post_author' => self::OWNER, 'post_type' => 'peepso-group', 'post_status' => 'draft']));
        $this->member(self::OWNER, 'member_owner');
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $this->purge();
    }

    public function testActualDraftAndPublishedFactsUseExactlyTwoBoundedQueries(): void
    {
        global $wpdb;
        $wpdb->resetQueryCount();
        self::assertSame(['post' => ['owner_id' => self::OWNER, 'status' => 'draft', 'type' => 'peepso-group'], 'members' => [self::OWNER => 'member_owner']], PeepSoGroupRepository::getNewGroupState(self::GROUP_ID));
        self::assertSame(2, $wpdb->queryCount);
        self::assertNotFalse($wpdb->update($wpdb->posts, ['post_status' => 'publish'], ['ID' => self::GROUP_ID]));
        self::assertSame('publish', PeepSoGroupRepository::getNewGroupState(self::GROUP_ID)['post']['status']);
    }

    public function testDuplicateAndOverflowingMembershipCannotProveTheNewGroupState(): void
    {
        $this->member(self::OWNER, 'member_owner');
        self::assertNull(PeepSoGroupRepository::getNewGroupState(self::GROUP_ID));
        $this->purgeMembers();
        foreach ([self::OWNER, self::ACTOR, self::ACTOR + 1] as $id) { $this->member($id, 'member'); }
        self::assertNull(PeepSoGroupRepository::getNewGroupState(self::GROUP_ID));
    }

    public function testUnexpectedActorAndMissingPostStayExplicitRatherThanDisappearing(): void
    {
        global $wpdb;
        $this->member(self::ACTOR, 'member_owner');
        $state = PeepSoGroupRepository::getNewGroupState(self::GROUP_ID);
        self::assertSame([self::OWNER => 'member_owner', self::ACTOR => 'member_owner'], $state['members']);
        self::assertNotFalse($wpdb->delete($wpdb->posts, ['ID' => self::GROUP_ID]));
        $state = PeepSoGroupRepository::getNewGroupState(self::GROUP_ID);
        self::assertNull($state['post']);
        self::assertCount(2, $state['members'], 'Dangling membership is never a compensated empty resource.');
    }

    public function testAnUnreadableSecondLegNeverReturnsAPartialOwnerProof(): void
    {
        global $wpdb;
        $wpdb->failSilentlyMatching = '/SELECT gm_group_id, gm_user_id, gm_user_status/';
        self::assertNull(PeepSoGroupRepository::getNewGroupState(self::GROUP_ID));
        self::assertSame(1, $wpdb->silentFailures);
        $wpdb->clearFaultInjection();
        $wpdb->failQueriesMatching = '/SELECT ID, post_author, post_status, post_type/';
        self::assertNull(PeepSoGroupRepository::getNewGroupState(self::GROUP_ID));
        self::assertSame(1, $wpdb->injectedFailures);
    }

    public function testMalformedOwnerAndInvalidInputNeverBecomeSafeAbsence(): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->update($wpdb->posts, ['post_author' => 0], ['ID' => self::GROUP_ID]));
        self::assertNull(PeepSoGroupRepository::getNewGroupState(self::GROUP_ID));
        $wpdb->resetQueryCount();
        self::assertNull(PeepSoGroupRepository::getNewGroupState(0));
        self::assertSame(0, $wpdb->queryCount);
    }

    private function member(int $userId, string $status): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_group_members', ['gm_user_id' => $userId, 'gm_group_id' => self::GROUP_ID, 'gm_user_status' => $status]));
    }

    private function purgeMembers(): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->delete($wpdb->prefix . 'peepso_group_members', ['gm_group_id' => self::GROUP_ID]));
    }

    private function purge(): void
    {
        global $wpdb;
        $this->purgeMembers();
        $wpdb->delete($wpdb->postmeta, ['post_id' => self::GROUP_ID]);
        $wpdb->delete($wpdb->posts, ['ID' => self::GROUP_ID]);
    }
}
