<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Support\MemberTargetAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoBlocksTableFixture.php';

/**
 * MemberTargetAccess::check(), the one rule a vouch for a member and a review
 * of a member follow, on real rows: a real `peepso_blocks` table read by the
 * real bcc-core repository, the real ProfileAccess, and the real
 * TrustReadService over `user_info` for the suspension half. PeepSo's profile
 * ladder is doubled per viewer (tests/Stubs/attestor-visibility-stubs.php).
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(MemberTargetAccess::class)]
final class MemberTargetAccessIntegrationTest extends TestCase
{
    use PeepSoBlocksTableFixture;

    private const WRITER    = 938020;
    private const OPEN      = 938011;
    private const ONLY_ME   = 938013;
    private const SUSPENDED = 938014;
    private const ALL       = [self::WRITER, self::OPEN, self::ONLY_ME, self::SUSPENDED];

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/attestor-visibility-stubs.php';

        $GLOBALS['__bcc_pg'] = ['viewer' => self::WRITER, 'users' => [], 'meta' => [], 'profile_acc' => [self::ONLY_ME => 40]];
        foreach (self::ALL as $id) {
            $GLOBALS['__bcc_pg']['users'][$id] = ['login' => 'mta_' . $id, 'handle' => 'mta' . $id, 'name' => 'MTA ' . $id];
            $GLOBALS['__bcc_pg']['meta'][$id]  = ['bcc_handle' => 'mta' . $id];
        }
        $GLOBALS['__bcc_test_caps']         = [];
        $GLOBALS['__bcc_test_object_cache'] = [];
        $GLOBALS['wpdb']->clearFaultInjection();

        $cache    = new \ReflectionProperty(\BCC\Core\ServiceLocator::class, 'cache');
        $resolved = (array) $cache->getValue();
        $resolved['bcc.resolve.trust_read_service'] = \BCC\Trust\Core\Plugin::instance()->trustReadService();
        $cache->setValue(null, $resolved);

        $this->ensurePeepSoBlocksTable();
        $this->purge();
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_trust_user_info', [
            'user_id' => self::SUSPENDED, 'user_login' => 'mta_s', 'user_email' => 'mta_s@example.test', 'display_name' => 'S', 'is_suspended' => 1,
        ]), $wpdb->last_error);
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
        $this->removePeepSoBlocksTable();
        unset($GLOBALS['__bcc_pg'], $GLOBALS['__bcc_test_caps']);
    }

    public function testOnlyAnOpenProfileWithoutABlockIsOpen(): void
    {
        self::assertSame(MemberTargetAccess::OPEN, self::verdict(self::OPEN));
        self::assertSame(MemberTargetAccess::NOT_FOUND, self::verdict(self::ONLY_ME));
        self::assertSame(MemberTargetAccess::NOT_FOUND, self::verdict(self::SUSPENDED));
        self::assertSame(MemberTargetAccess::NOT_FOUND, self::verdict(0));
    }

    public function testABlockClosesItInBothDirections(): void
    {
        $this->seedBlock(self::WRITER, self::OPEN);
        self::assertSame(MemberTargetAccess::NOT_FOUND, self::verdict(self::OPEN), 'the writer blocked them');

        $this->purge();
        $this->seedBlock(self::OPEN, self::WRITER);
        self::assertSame(MemberTargetAccess::NOT_FOUND, self::verdict(self::OPEN), 'they blocked the writer');

        $this->purge();
        $this->seedBlock(self::OPEN, self::ONLY_ME);
        self::assertSame(MemberTargetAccess::OPEN, self::verdict(self::OPEN), "somebody else's block says nothing");
    }

    /** An admin opens every profile; a block still counts for them. */
    public function testAnAdminIsStoppedOnlyByABlock(): void
    {
        $GLOBALS['__bcc_test_caps'] = ['manage_options'];
        self::assertSame(MemberTargetAccess::OPEN, self::verdict(self::ONLY_ME));
        self::assertSame(MemberTargetAccess::OPEN, self::verdict(self::SUSPENDED));

        $this->seedBlock(self::ONLY_ME, self::WRITER);
        self::assertSame(MemberTargetAccess::NOT_FOUND, self::verdict(self::ONLY_ME));
    }

    public function testAnUnreadableBlockTableIsUnavailableNeverOpen(): void
    {
        $GLOBALS['wpdb']->failQueriesMatching = '/peepso_blocks/';

        self::assertSame(MemberTargetAccess::UNAVAILABLE, self::verdict(self::OPEN));
        self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures, 'the fault must actually have fired');
    }

    private static function verdict(int $memberId): string
    {
        return MemberTargetAccess::check(self::WRITER, $memberId);
    }

    private function purge(): void
    {
        global $wpdb;
        $ids = implode(',', array_map('intval', self::ALL));
        $wpdb->query("DELETE FROM `{$wpdb->prefix}peepso_blocks` WHERE blk_user_id IN ({$ids})");
        $wpdb->query("DELETE FROM `{$wpdb->prefix}bcc_trust_user_info` WHERE user_id IN ({$ids})");
    }
}
