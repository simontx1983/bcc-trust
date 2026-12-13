<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Repositories\PeepSoPagePrivacy;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Executes the real Core batch SQL on Trust CI's MySQL and MariaDB jobs.
 * No WordPress boot and no shared-site data: these are synthetic rows in
 * the integration harness's disposable database, cleaned by fixture ids.
 */
#[Group('integration')]
#[Group('mariadb')]
final class PeepSoPagePrivacyBatchIntegrationTest extends TestCase
{
    private const OPEN = 1301101;
    private const CLOSED = 1301102;
    private const SECRET = 1301103;
    private const MIXED = 1301104;
    private const CAPPED = 1301105;
    private const BANNED = 1301106;
    private const USER = 1301201;

    protected function setUp(): void
    {
        global $wpdb;
        self::assertTrue(method_exists(PeepSoPagePrivacy::class, 'visiblePairs'), 'The paired Core privacy batch change must be installed.');
        self::assertNotFalse($wpdb->query("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}peepso_page_members (
            pm_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            pm_page_id BIGINT UNSIGNED NOT NULL,
            pm_user_id BIGINT UNSIGNED NOT NULL,
            pm_user_status VARCHAR(32) NOT NULL DEFAULT 'member',
            PRIMARY KEY (pm_id)
        )"));
        $this->purge();
        foreach ([self::OPEN => ['0'], self::CLOSED => ['1'], self::SECRET => ['2'], self::MIXED => ['0', '2'], self::CAPPED => ['2'], self::BANNED => ['2']] as $page => $values) {
            foreach ($values as $value) {
                self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $page, 'meta_key' => PeepSoPagePrivacy::META_KEY, 'meta_value' => $value]));
            }
        }
        foreach ([self::SECRET, self::MIXED] as $page) {
            $this->member($page, self::USER, 'member');
            $this->member($page, self::USER + 1, 'pending_user');
            $this->member($page, self::USER + 2, 'pending_admin');
            $this->member($page, self::USER + 3, 'member_manager');
            $this->member($page, self::USER + 3, 'banned');
        }
        // The exact single-pair cap matters: a later member row is outside
        // it, while a later banned row sorts into it and denies the pair.
        for ($i = 0; $i < 10; ++$i) {
            $this->member(self::CAPPED, self::USER, 'pending_admin');
            $this->member(self::BANNED, self::USER, 'member');
        }
        $this->member(self::CAPPED, self::USER, 'member');
        $this->member(self::BANNED, self::USER, 'banned');
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $this->purge();
    }

    public function testTheActualBatchMatchesEverySinglePairAndUsesTwoQueries(): void
    {
        global $wpdb;
        $pairs = [];
        $expected = [];
        foreach ([self::OPEN, self::CLOSED, self::SECRET, self::MIXED, self::CAPPED, self::BANNED] as $page) {
            foreach ([0, self::USER, self::USER + 1, self::USER + 2, self::USER + 3, self::USER + 4] as $user) {
                $pairs[] = ['page_id' => $page, 'user_id' => $user];
                $expected[$page . ':' . $user] = PeepSoPagePrivacy::isVisibleTo($page, $user);
            }
        }
        self::assertTrue($expected[self::OPEN . ':0']);
        self::assertTrue($expected[self::SECRET . ':' . (self::USER + 1)]);
        self::assertFalse($expected[self::SECRET . ':' . (self::USER + 2)]);
        self::assertFalse($expected[self::CAPPED . ':' . self::USER]);
        self::assertFalse($expected[self::BANNED . ':' . self::USER]);
        $wpdb->resetQueryCount();
        self::assertSame($expected, PeepSoPagePrivacy::visiblePairs($pairs), (string) $wpdb->last_error);
        self::assertSame(2, $wpdb->queryCount);
    }

    public function testTheMaximumPairBatchExecutesWithoutAPerPairRead(): void
    {
        global $wpdb;
        $pairs = [];
        for ($i = 0; $i < 500; ++$i) {
            $pairs[] = ['page_id' => self::SECRET, 'user_id' => self::USER + $i];
        }
        $wpdb->resetQueryCount();
        $result = PeepSoPagePrivacy::visiblePairs($pairs);
        self::assertNotNull($result, (string) $wpdb->last_error);
        self::assertCount(500, $result);
        self::assertTrue($result[self::SECRET . ':' . self::USER]);
        self::assertFalse($result[self::SECRET . ':' . (self::USER + 499)]);
        self::assertSame(2, $wpdb->queryCount);
    }

    public function testARealReadFailureNeverReturnsTheOpenPagesPartialGrant(): void
    {
        global $wpdb;
        $pairs = [['page_id' => self::OPEN, 'user_id' => self::USER], ['page_id' => self::SECRET, 'user_id' => self::USER]];
        $wpdb->failSilentlyMatching = '/bcc_priv_pair/';
        self::assertNull(PeepSoPagePrivacy::visiblePairs($pairs));
        self::assertSame(1, $wpdb->silentFailures);
        $wpdb->clearFaultInjection();
        $wpdb->failQueriesMatching = '/bcc_priv_input/';
        self::assertNull(PeepSoPagePrivacy::visiblePairs($pairs));
        self::assertSame(1, $wpdb->injectedFailures);
    }

    private function member(int $page, int $user, string $status): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_page_members', ['pm_page_id' => $page, 'pm_user_id' => $user, 'pm_user_status' => $status]));
    }

    private function purge(): void
    {
        global $wpdb;
        $pages = [self::OPEN, self::CLOSED, self::SECRET, self::MIXED, self::CAPPED, self::BANNED];
        $where = implode(',', array_fill(0, count($pages), '%d'));
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$where}) AND meta_key = %s", ...[...$pages, PeepSoPagePrivacy::META_KEY]));
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}peepso_page_members WHERE pm_page_id IN ({$where})", ...$pages));
    }
}
