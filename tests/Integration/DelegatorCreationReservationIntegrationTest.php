<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorGroupRepository as Repository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Exact reservation SQL on disposable CI databases; service races are separate. */
#[Group('integration')]
#[Group('mariadb')]
final class DelegatorCreationReservationIntegrationTest extends TestCase
{
    private const PAGE = 1306101;
    private const RESERVED = '{"v":1,"nonce":"0123456789abcdef0123456789abcdef","state":"reserved","validator_id":1306201,"owner_user_id":1306301,"actor_user_id":1306302,"group_id":null}';
    private const DRAFT = '{"v":1,"nonce":"0123456789abcdef0123456789abcdef","state":"draft","validator_id":1306201,"owner_user_id":1306301,"actor_user_id":1306302,"group_id":1306401}';

    protected function setUp(): void { $this->purge(); }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $this->purge();
    }

    public function testActualAbsentOnlyInsertAndByteExactCasPreserveOneMetaId(): void
    {
        self::assertNull(Repository::readCreationReservation(self::PAGE));
        self::assertTrue(Repository::reserveCreationIfAbsent(self::PAGE, self::RESERVED));
        $row = Repository::readCreationReservation(self::PAGE);
        self::assertSame(self::PAGE, $row['post_id']);
        self::assertSame(Repository::META_CREATION_RESERVATION, $row['meta_key']);
        self::assertFalse(Repository::reserveCreationIfAbsent(self::PAGE, self::DRAFT));
        self::assertFalse(Repository::advanceCreationReservation(self::PAGE, $row['meta_id'], strtoupper(self::RESERVED), self::DRAFT), 'A case-insensitive collation must not match different serialized bytes.');
        self::assertTrue(Repository::advanceCreationReservation(self::PAGE, $row['meta_id'], self::RESERVED, self::DRAFT));
        self::assertSame($row['meta_id'], Repository::readCreationReservation(self::PAGE)['meta_id']);
        self::assertSame(self::DRAFT, Repository::readCreationReservation(self::PAGE)['meta_value']);
    }

    public function testAStaleSnapshotCannotAdvanceOrClearTheLaterConfirmedState(): void
    {
        self::assertTrue(Repository::reserveCreationIfAbsent(self::PAGE, self::RESERVED));
        $old = Repository::readCreationReservation(self::PAGE);
        self::assertTrue(Repository::advanceCreationReservation(self::PAGE, $old['meta_id'], self::RESERVED, self::DRAFT));
        self::assertFalse(Repository::advanceCreationReservation(self::PAGE, $old['meta_id'], self::RESERVED, self::DRAFT));
        self::assertFalse(Repository::clearCompensatedCreationReservation(self::PAGE, $old['meta_id'], self::RESERVED));
        self::assertSame(self::DRAFT, Repository::readCreationReservation(self::PAGE)['meta_value']);
    }

    public function testDuplicateStoredRowsAreNotCollapsedIntoAnAvailableReservation(): void
    {
        global $wpdb;
        foreach ([self::RESERVED, self::DRAFT] as $raw) {
            self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => self::PAGE, 'meta_key' => Repository::META_CREATION_RESERVATION, 'meta_value' => $raw]));
        }
        $this->expectException(RepositoryReadFailure::class);
        Repository::readCreationReservation(self::PAGE);
    }

    public function testFailedCasCannotEraseTheEarlierReservation(): void
    {
        global $wpdb;
        self::assertTrue(Repository::reserveCreationIfAbsent(self::PAGE, self::RESERVED));
        $row = Repository::readCreationReservation(self::PAGE);
        $wpdb->failSilentlyMatching = '/^UPDATE .*postmeta SET meta_value/';
        self::assertFalse(Repository::advanceCreationReservation(self::PAGE, $row['meta_id'], self::RESERVED, self::DRAFT));
        self::assertSame(1, $wpdb->silentFailures);
        $wpdb->clearFaultInjection();
        self::assertSame(self::RESERVED, Repository::readCreationReservation(self::PAGE)['meta_value']);
    }

    public function testUnknownReadbackAfterCasOrDeleteIsTruthfulAboutTheMutation(): void
    {
        global $wpdb;
        self::assertTrue(Repository::reserveCreationIfAbsent(self::PAGE, self::RESERVED));
        $row = Repository::readCreationReservation(self::PAGE);
        $wpdb->failSilentlyMatching = '/SELECT meta_id, post_id, meta_key, meta_value/';
        self::assertFalse(Repository::advanceCreationReservation(self::PAGE, $row['meta_id'], self::RESERVED, self::DRAFT));
        $wpdb->clearFaultInjection();
        self::assertSame(self::DRAFT, Repository::readCreationReservation(self::PAGE)['meta_value']);
        $wpdb->failSilentlyMatching = '/SELECT meta_id, post_id, meta_key, meta_value/';
        self::assertFalse(Repository::clearCompensatedCreationReservation(self::PAGE, $row['meta_id'], self::DRAFT));
        $wpdb->clearFaultInjection();
        self::assertNull(Repository::readCreationReservation(self::PAGE), 'An unavailable delete readback must not be described as physical row retention.');
    }

    private function purge(): void
    {
        global $wpdb;
        $wpdb->delete($wpdb->postmeta, ['post_id' => self::PAGE]);
    }
}
