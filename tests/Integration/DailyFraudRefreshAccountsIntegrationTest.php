<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Security {
    // The account-age step reads WordPress users; an old account keeps that signal quiet.
    if (!function_exists(__NAMESPACE__ . '\\get_userdata')) {
        function get_userdata(int $id): object|false
        {
            return (object) ['ID' => $id, 'user_registered' => '2020-01-01 00:00:00'];
        }
    }
}

namespace BCC\Trust\Tests\Integration {

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\UserInfoRepository;
use BCC\Trust\Core\Services\CronService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The daily fraud refresh analyses accounts that exist. The activity log keeps
 * the record of a closed account, so an id in it is not yet an account.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(CronService::class)]
#[CoversClass(UserInfoRepository::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class DailyFraudRefreshAccountsIntegrationTest extends TestCase
{
    private const FIRST  = 970601;
    private const CLOSED = 970602;
    private const SECOND = 970603;
    private const IDLE   = 970604; // an account without activity in the window
    private const RANGE  = 'BETWEEN 970600 AND 970699';
    private const CURSOR = 'bcc_trust_fraud_refresh_cursor';

    protected function setUp(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $GLOBALS['__bcc_test_object_cache'] = [];
        $this->purge();
        foreach ([self::FIRST, self::SECOND, self::IDLE] as $id) {
            self::assertNotFalse($GLOBALS['wpdb']->query(
                "INSERT INTO {$GLOBALS['wpdb']->users} (ID, user_login, user_email) VALUES ({$id}, 'fixture{$id}', 'fixture{$id}@example.test')"
            ), $GLOBALS['wpdb']->last_error);
        }
        foreach ([self::FIRST, self::FIRST, self::CLOSED, self::CLOSED, self::SECOND] as $id) {
            $this->activity($id, 1);
        }
        $this->activity(self::IDLE, 40);
    }

    protected function tearDown(): void
    {
        $this->purge();
        delete_option(self::CURSOR);
    }

    private function purge(): void
    {
        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->users} WHERE ID " . self::RANGE);
        foreach ([TableRegistry::activity(), TableRegistry::fraudAnalysis(), TableRegistry::userInfo(), TableRegistry::patterns()] as $table) {
            $wpdb->query("DELETE FROM `{$table}` WHERE user_id " . self::RANGE);
        }
    }

    private function activity(int $userId, int $daysAgo): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert(TableRegistry::activity(), [
            'user_id' => $userId, 'action' => 'fixture', 'target_type' => 'user', 'target_id' => $userId,
            'created_at' => gmdate('Y-m-d H:i:s', time() - $daysAgo * 86400),
        ]), $wpdb->last_error);
    }

    /** @return list<int> */
    private function analysed(): array
    {
        global $wpdb;
        return array_map('intval', $wpdb->get_col('SELECT user_id FROM `' . TableRegistry::fraudAnalysis() . '` WHERE user_id ' . self::RANGE . ' ORDER BY user_id'));
    }

    public function testTheRefreshAnalysesOnlyAccountsThatExist(): void
    {
        update_option(self::CURSOR, 970600, false);

        Plugin::instance()->cronService()->dailyFraudRefresh();

        self::assertSame([self::FIRST, self::SECOND], $this->analysed());
    }

    /** A batch is filled with accounts, and the next one goes on after its last id. */
    public function testABatchCountsAccountsOnly(): void
    {
        $repo = new UserInfoRepository();

        self::assertSame([self::FIRST, self::SECOND], $repo->getActiveUserIds(30, 2, 970600));
        self::assertSame([self::SECOND], $repo->getActiveUserIds(30, 2, self::FIRST));
        self::assertSame([], $repo->getActiveUserIds(30, 2, self::SECOND));
    }
}

}
