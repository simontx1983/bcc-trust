<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\REST\GroupsDiscoveryEndpoint;
use BCC\Trust\Core\Repositories\HiddenActivityRepository;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\CollectionRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * GET /groups with many NFT communities: every listed one carries its own
 * collection's picture and figures, whatever its place or age.
 *
 * Process-isolated, with the shims of CommunityCoverProducersIntegrationTest,
 * for the reason given there.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(GroupsDiscoveryEndpoint::class)]
#[CoversClass(CollectionRepository::class)]
final class LongCommunityListIntegrationTest extends TestCase
{
    private const FIRST_GROUP      = 995001;
    private const FIRST_COLLECTION = 5001;

    protected function setUp(): void
    {
        require_once __DIR__ . '/community-cover-integration-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/moderation-integration-stubs.php';
        $GLOBALS['__bcc_test_object_cache'] = [];
        unset($GLOBALS['__bcc_test_options'][HiddenActivityRepository::LAST_GOOD_OPTION]);

        global $wpdb;
        $wpdb->query(
            "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}peepso_group_members` (
                gm_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                gm_user_id BIGINT UNSIGNED NOT NULL,
                gm_group_id BIGINT UNSIGNED NOT NULL,
                gm_user_status VARCHAR(32) NOT NULL DEFAULT 'member',
                gm_joined DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (gm_id)
            )"
        );
        $GLOBALS['__bcc_current_user'] = 0;
        $this->purge();
    }

    protected function tearDown(): void
    {
        $this->purge();
    }

    /** @return array<string, array{int, int}> communities made, communities the list reaches */
    public static function lengths(): array
    {
        return [
            'today'                    => [37, 37],
            'more than one portion'    => [201, 201],
            'a long list'              => [250, 250],
            // The list holds the newest 500: the oldest is not on it.
            'more than the list holds' => [501, 500],
        ];
    }

    #[DataProvider('lengths')]
    public function testEveryListedCommunityHasItsOwnPictureAndFigures(int $made, int $listed): void
    {
        $this->communities($made);

        $items = [];
        for ($page = 1; $page <= 10; $page++) {
            $answer = $this->page($page);
            self::assertSame($listed, $answer['pagination']['total']);
            foreach ($answer['items'] as $item) {
                $items[(int) $item['group_id']] = $item;
            }
        }

        self::assertCount($listed, $items);
        $wrong = [];
        for ($i = $made - $listed; $i < $made; $i++) {
            $item = $items[self::FIRST_GROUP + $i] ?? null;
            if (($item['image_url'] ?? null) !== "https://img.example.test/{$i}.png"
                || ($item['collection_stats']['total_supply'] ?? null) !== 1000 + $i) {
                $wrong[] = $i;
            }
        }
        self::assertSame([], $wrong, 'communities without their own picture and figures, by age');
    }

    /** One more query for each further portion, never one for each community. */
    public function testTheNumberOfQueriesDoesNotFollowTheNumberOfCommunities(): void
    {
        global $wpdb;
        $queries = [];
        foreach ([37, 250] as $count) {
            $this->purge();
            $this->communities($count);
            $this->page(1);
            $wpdb->resetQueryCount();
            $this->page(1);
            $queries[$count] = $wpdb->queryCount;
        }

        self::assertGreaterThan(0, $queries[37]);
        self::assertLessThanOrEqual($queries[37] + 10, $queries[250], '213 more communities');
    }

    /** @return array{items: list<array<string, mixed>>, pagination: array<string, int>} */
    private function page(int $page): array
    {
        $response = (new GroupsDiscoveryEndpoint())->getList(new \WP_REST_Request(['kind' => 'nft', 'page' => $page, 'page_size' => 50]));
        self::assertSame(200, $response->get_status());

        return $response->get_data()['data'];
    }

    private function communities(int $count): void
    {
        global $wpdb;
        $chain = (int) $wpdb->get_var('SELECT id FROM `' . ChainRepository::table() . '` ORDER BY id ASC LIMIT 1');
        self::assertGreaterThan(0, $chain);

        $posts = $meta = $collections = [];
        for ($i = 0; $i < $count; $i++) {
            $group         = self::FIRST_GROUP + $i;
            $collection    = self::FIRST_COLLECTION + $i;
            $posts[]       = "({$group}, 'Community {$i}', 'community-{$i}', '', 'peepso-group', 'publish')";
            $collections[] = "({$collection}, 'contract{$i}', {$chain}, 'Collection {$i}', 'https://img.example.test/{$i}.png', " . (1000 + $i) . ", '2099-01-01 00:00:00')";
            foreach ([
                'peepso_group_privacy'       => '1',
                '_bcc_group_kind'            => 'holders',
                '_bcc_gate_chain_id'         => (string) $chain,
                '_bcc_gate_contract_address' => "contract{$i}",
                '_bcc_gate_min_balance'      => '1',
                '_bcc_gate_collection_id'    => (string) $collection,
            ] as $key => $value) {
                $meta[] = "({$group}, '{$key}', '{$value}')";
            }
        }
        foreach ([
            "INSERT INTO {$wpdb->posts} (ID, post_title, post_name, post_content, post_type, post_status) VALUES " . implode(',', $posts),
            "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES " . implode(',', $meta),
            'INSERT INTO `' . CollectionRepository::table() . '` (id, contract_address, chain_id, collection_name, image_url, total_supply, expires_at) VALUES ' . implode(',', $collections),
        ] as $sql) {
            self::assertNotFalse($wpdb->query($sql), $wpdb->last_error);
        }
    }

    /** Emptied wholesale, as the other discovery suites do: a stray group would be on the list. */
    private function purge(): void
    {
        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->postmeta}");
        $wpdb->query("DELETE FROM {$wpdb->posts}");
        $wpdb->query('DELETE FROM `' . CollectionRepository::table() . '`');
    }
}
