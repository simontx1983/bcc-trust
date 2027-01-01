<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Services\Admin {
    // RepairService's own namespace is asked first, so the button's route runs
    // without WordPress. The redirect at its end is where a request stops.
    function set_transient(string $key, mixed $value, int $ttl = 0): bool
    {
        $GLOBALS['__bcc_repair_results'] = $value;

        return true;
    }

    function wp_safe_redirect(string $url): never
    {
        throw new \BCC\Trust\Tests\Integration\RepairRedirected($url);
    }

    // Guarded: one process loads every test file before the first test, and
    // FraudScoreDecayIntegrationTest brings this one too. Each test runs in a
    // process of its own, with its own file's answer.
    if (!function_exists(__NAMESPACE__ . '\\get_current_user_id')) {
        function get_current_user_id(): int
        {
            return 1;
        }
    }

    function admin_url(string $path = ''): string
    {
        return $path;
    }
}

namespace BCC\Trust\Tests\Integration {

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Services\Admin\RepairRouteStubState;
use BCC\Trust\Core\Services\Admin\RepairService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

final class RepairRedirected extends \RuntimeException
{
}

/**
 * "Repair pages" gives every page somebody owns the score row it is missing,
 * however many unowned pages stand before it, and an unowned page none.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(RepairService::class)]
final class RepairMissingScoreRowsIntegrationTest extends TestCase
{
    private const OWNER = 986811;

    /** @var list<int> */
    private array $pages = [];

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/claim-bonus-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/repair-route-stubs.php';
        if (!function_exists('_prime_post_caches')) {
            eval('function _prime_post_caches(array $ids, bool $updateTermCache = true, bool $updateMetaCache = true): void {}');
        }
        // The audit line's own namespace, for a repair that also recalculates.
        if (!function_exists('BCC\\Trust\\Core\\Security\\get_current_user_id')) {
            eval('namespace BCC\\Trust\\Core\\Security; function get_current_user_id(): int { return 0; }');
        }
        defined('BCC_REPAIR_ENABLED') || define('BCC_REPAIR_ENABLED', true);
        $_POST                     = ['_wpnonce' => 'n'];
        $_SERVER['REQUEST_METHOD'] = 'POST';

        $wpdb = $GLOBALS['wpdb'];
        $wpdb->clearFaultInjection();
        self::assertNotFalse($wpdb->query(
            "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}peepso_page_members` (
                pm_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                pm_user_id BIGINT UNSIGNED NOT NULL,
                pm_page_id BIGINT UNSIGNED NOT NULL,
                pm_user_status VARCHAR(32) NOT NULL DEFAULT 'member',
                PRIMARY KEY (pm_id)
            )"
        ), $wpdb->last_error);
        if ($wpdb->get_var("SHOW COLUMNS FROM `{$wpdb->posts}` LIKE 'post_author'") === null) {
            self::assertNotFalse($wpdb->query("ALTER TABLE `{$wpdb->posts}` ADD COLUMN post_author BIGINT UNSIGNED NOT NULL DEFAULT 0"), $wpdb->last_error);
        }
    }

    protected function tearDown(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        foreach ($this->pages as $pageId) {
            $wpdb->delete($wpdb->posts, ['ID' => $pageId]);
            $wpdb->delete($wpdb->prefix . 'peepso_page_members', ['pm_page_id' => $pageId]);
            $wpdb->delete(TableRegistry::scores(), ['page_id' => $pageId]);
        }
        $GLOBALS['__bcc_posts'] = [];
    }

    private function page(int $author): int
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertNotFalse($wpdb->insert($wpdb->posts, [
            'post_title'  => 'A page',
            'post_name'   => 'repair-' . uniqid(),
            'post_type'   => 'peepso-page',
            'post_status' => 'publish',
            'post_author' => $author,
        ]), $wpdb->last_error);
        $id = (int) $wpdb->insert_id;
        // A draft to get_post(): the page list the repair refreshes at its end
        // then leaves these pages out.
        $GLOBALS['__bcc_posts'][$id] = (object) ['ID' => $id, 'post_author' => $author, 'post_type' => 'peepso-page', 'post_status' => 'draft'];

        return $this->pages[] = $id;
    }

    /** @return array<string, mixed> what the button reports */
    private function pressRepairPages(): array
    {
        RepairService::registerActions();
        try {
            (RepairRouteStubState::$actions['admin_post_bcc_trust_complete_page_repair'])();
        } catch (RepairRedirected) {
            return $GLOBALS['__bcc_repair_results'];
        }
        self::fail('the repair must end with its redirect');
    }

    /** @return array<int, int> page id => owner, only this test's pages */
    private function rows(): array
    {
        $wpdb = $GLOBALS['wpdb'];
        $rows = [];
        foreach ($wpdb->get_results('SELECT page_id, page_owner_id FROM `' . TableRegistry::scores() . '` WHERE page_id IN (' . implode(',', $this->pages) . ')') as $row) {
            $rows[(int) $row->page_id] = (int) $row->page_owner_id;
        }
        ksort($rows);

        return $rows;
    }

    public function testOwnedPagesBehindManyUnownedOnesGetTheirRow(): void
    {
        self::assertSame(1, \BCC\Trust\Core\Services\Admin\get_current_user_id(), "control: this file's own stand-in");
        for ($i = 0; $i < 401; $i++) {
            $this->page(0);
        }
        $authored = $this->page(self::OWNER);
        $claimed  = $this->page(0);
        $wpdb     = $GLOBALS['wpdb'];
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_page_members', [
            'pm_user_id' => self::OWNER + 1, 'pm_page_id' => $claimed, 'pm_user_status' => 'member_owner',
        ]), $wpdb->last_error);

        $results = $this->pressRepairPages();

        self::assertSame([$authored => self::OWNER, $claimed => self::OWNER + 1], $this->rows());
        self::assertSame(2, $results['score_rows_backfilled']);
    }

    public function testUnownedPagesAreNotLookedUpOneByOne(): void
    {
        for ($i = 0; $i < 401; $i++) {
            $this->page(0);
        }
        $GLOBALS['wpdb']->resetQueryCount();

        self::assertSame([], (new RepairService())->createMissingScoreRows());

        self::assertLessThan(20, $GLOBALS['wpdb']->queryCount, 'three steps, a few reads each');
    }

    public function testASecondRunCreatesNothing(): void
    {
        $this->page(0);
        $owned = $this->page(self::OWNER);

        self::assertSame(1, $this->pressRepairPages()['score_rows_backfilled']);
        self::assertSame(0, $this->pressRepairPages()['score_rows_backfilled']);
        self::assertSame([$owned => self::OWNER], $this->rows());
    }
}
}
