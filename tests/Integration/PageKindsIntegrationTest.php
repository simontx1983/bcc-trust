<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Repositories\AdminDashboardRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Moderation › Pages on real rows: a number, and the list behind it. */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(AdminDashboardRepository::class)]
final class PageKindsIntegrationTest extends TestCase
{
    private const RANGE = 'BETWEEN 939001 AND 939099';

    /** @var array<string, int> how many of each kind other tests left behind */
    private array $before = [];

    /** The suite's posts table has only some of WordPress's columns. */
    private bool $columnAdded = false;

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $this->purge();
        $readModel = TableRegistry::pageReadModel();
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $readModel)) !== $readModel) {
            require_once dirname(__DIR__, 2) . '/includes/database/schema-project.php';
            \bcc_trust_create_page_tables();
        }
        if ($wpdb->get_var("SHOW COLUMNS FROM {$wpdb->posts} LIKE 'post_modified'") === null) {
            self::assertNotFalse($wpdb->query("ALTER TABLE {$wpdb->posts} ADD COLUMN post_modified DATETIME NOT NULL DEFAULT '2026-01-01 00:00:00'"));
            $this->columnAdded = true;
        }
        $this->before = (new AdminDashboardRepository())->getPageKindCounts() ?? [];

        foreach ([
            939001 => ['peepso-page', 'publish', ['validator']],
            939002 => ['peepso-page', 'draft', ['validator']],
            939003 => ['peepso-page', 'publish', ['builder', 'nft']], // the site reads the first
            939004 => ['peepso-page', 'publish', []],
            939005 => ['peepso-page', 'publish', ['']],
            939006 => ['peepso-page', 'publish', ['dao-x']],
            939007 => ['post', 'publish', ['nft']],
            939008 => ['peepso-page', 'publish', ['Validator']], // not the word the site knows
        ] as $id => [$type, $status, $kinds]) {
            self::assertNotFalse($wpdb->query($wpdb->prepare(
                "INSERT INTO {$wpdb->posts} (ID, post_title, post_type, post_status, post_author) VALUES (%d, %s, %s, %s, 0)",
                $id,
                'Kinds ' . $id,
                $type,
                $status
            )), $wpdb->last_error);
            foreach ($kinds as $kind) {
                self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $id, 'meta_key' => '_bcc_page_type', 'meta_value' => $kind]));
            }
            $wpdb->insert($wpdb->postmeta, ['post_id' => $id, 'meta_key' => '_another_word', 'meta_value' => 'nft']);
        }
        Logger::$lines = [];
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $this->purge();
        if ($this->columnAdded) {
            $wpdb->query("ALTER TABLE {$wpdb->posts} DROP COLUMN post_modified");
        }
    }

    private function purge(): void
    {
        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->posts} WHERE ID " . self::RANGE);
        $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE post_id " . self::RANGE);
    }

    public function testTheNumbers(): void
    {
        $counts = (new AdminDashboardRepository())->getPageKindCounts();
        self::assertNotNull($counts);

        $added = [];
        foreach ($counts as $kind => $n) {
            $more = $n - ($this->before[$kind] ?? 0);
            if ($more !== 0) {
                $added[$kind] = $more;
            }
        }
        ksort($added);
        self::assertSame(['' => 2, 'Validator' => 1, 'builder' => 1, 'dao-x' => 1, 'validator' => 2], $added);
    }

    /** @return array<string, array{string, list<string>, array<int, string>}> condition, values, the kind on each row */
    public static function lists(): array
    {
        return [
            'every page'          => ['1=1', [], [939001 => 'validator', 939002 => 'validator', 939003 => 'builder', 939004 => '', 939005 => '', 939006 => 'dao-x', 939008 => 'Validator']],
            'validators'          => ['page_kind = %s', ['validator'], [939001 => 'validator', 939002 => 'validator']],
            'the second word'     => ['page_kind = %s', ['nft'], []],
            'no kind stored'      => ['page_kind = %s', [''], [939004 => '', 939005 => '']],
            'a word nobody knows' => ['page_kind NOT IN (%s,%s,%s,%s)', ['validator', 'builder', 'nft', ''], [939006 => 'dao-x', 939008 => 'Validator']],
        ];
    }

    /**
     * @param list<string>       $params
     * @param array<int, string> $expected
     */
    #[DataProvider('lists')]
    public function testTheListBehindANumber(string $where, array $params, array $expected): void
    {
        $repo  = new AdminDashboardRepository();
        $flags = $repo->pageFlagsTableExists() ?? self::fail('could not be read');
        $where .= ' AND page_id ' . self::RANGE;

        $kinds = [];
        foreach ($repo->getPageListData($where, $params, 'page_id', 'ASC', 50, 0, $flags) ?? [] as $page) {
            $kinds[(int) $page->page_id] = (string) $page->page_kind;
        }

        self::assertSame('', $GLOBALS['wpdb']->last_error);
        self::assertSame($expected, $kinds);
        self::assertSame(count($expected), $repo->getPageListCount($where, $params, $flags));
    }

    /** @return array<string, array{string}> how a read fails: with an error, or without a word and with the last query's rows still there */
    public static function failures(): array
    {
        return ['with an error' => ['failQueriesMatching'], 'silently' => ['failSilentlyMatching']];
    }

    #[DataProvider('failures')]
    public function testNumbersThatCouldNotBeRead(string $how): void
    {
        global $wpdb;
        $repo = new AdminDashboardRepository();
        self::assertNotEmpty($repo->getPageListData('1=1', [], 'page_id', 'ASC', 5, 0, false), 'control: rows from another query');
        $wpdb->$how = '/AS page_kind/';

        self::assertNull($repo->getPageKindCounts());
        self::assertNull($repo->getPageListData('1=1', [], 'page_id', 'ASC', 5, 0, false));
        self::assertNull($repo->getPageListCount('1=1', [], false));
        self::assertCount(3, Logger::$lines);

        $wpdb->$how = '/SHOW TABLES/';
        self::assertNull($repo->pageFlagsTableExists());
        $wpdb->clearFaultInjection();
        self::assertIsBool($repo->pageFlagsTableExists());
    }

    /** Turning the pages of a list in which many are equal shows each page once, whatever way it is sorted. */
    public function testEqualPagesKeepOneOrder(): void
    {
        $repo = new AdminDashboardRepository();
        foreach (['ASC', 'DESC'] as $order) {
            $seen = [];
            for ($offset = 0; $offset < 6; $offset += 2) {
                foreach ($repo->getPageListData('page_id ' . self::RANGE, [], 'trust_score', $order, 2, $offset, false) ?? [] as $page) {
                    $seen[] = (int) $page->page_id;
                }
            }
            self::assertSame(range(939001, 939006), $seen, $order);
        }

        // Equal rows can come out right by chance, so the query itself is asked too.
        $GLOBALS['wpdb']->failQueriesMatching = '/ORDER BY trust_score DESC, page_id ASC/';
        self::assertNull($repo->getPageListData('1=1', [], 'trust_score', 'DESC', 2, 0, false));
    }
}
