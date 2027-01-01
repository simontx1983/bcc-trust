<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Integration;

use BCC\Trust\Onchain\Repositories\CollectionRepository;
use BCC\Trust\Onchain\Repositories\GatedGroupRepository;
use BCC\Trust\Onchain\Repositories\NftCommunityNameRepository;
use BCC\Trust\Onchain\Services\NftCommunityRename;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/onchain-service-post-meta-stubs.php';

/**
 * The rename of NFT communities on real tables: which rows the list is built
 * from, that only the name of a community changes, and the way back.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(NftCommunityRename::class)]
#[CoversClass(NftCommunityNameRepository::class)]
final class NftCommunityRenameIntegrationTest extends TestCase
{
    // Its own: other suites change the shared wp_posts, which has no dates.
    private const POSTS = 'wp_bcc_nft_names_posts';
    private const META  = 'wp_bcc_nft_names_postmeta';

    private static int $seq = 0;

    private string $sharedPosts = '';
    private string $sharedMeta  = '';

    /** @var list<int> */
    private static array $collections = [];

    protected function setUp(): void
    {
        global $wpdb;
        $this->dropTables();
        self::assertNotFalse($wpdb->query('CREATE TABLE `' . self::POSTS . "` (
            ID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            post_title TEXT NOT NULL,
            post_name VARCHAR(200) NOT NULL DEFAULT '',
            post_content LONGTEXT NOT NULL,
            post_type VARCHAR(20) NOT NULL DEFAULT 'post',
            post_status VARCHAR(20) NOT NULL DEFAULT 'publish',
            post_modified_gmt DATETIME NOT NULL DEFAULT '2026-01-01 00:00:00',
            PRIMARY KEY (ID),
            KEY type_status (post_type, post_status)
        ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"), $wpdb->last_error);
        self::assertNotFalse($wpdb->query('CREATE TABLE `' . self::META . "` (
            meta_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            meta_key VARCHAR(255) DEFAULT NULL,
            meta_value LONGTEXT,
            PRIMARY KEY (meta_id),
            KEY post_id (post_id),
            KEY meta_key (meta_key(191))
        ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"), $wpdb->last_error);
        $this->sharedPosts = $wpdb->posts;
        $this->sharedMeta  = $wpdb->postmeta;
        $wpdb->posts       = self::POSTS;
        $wpdb->postmeta    = self::META;
        self::$collections = [];
        $GLOBALS['__onchain_posts_cleaned'] = [];
    }

    protected function tearDown(): void
    {
        global $wpdb;
        foreach (self::$collections as $id) {
            $wpdb->delete(CollectionRepository::table(), ['id' => $id]);
        }
        $wpdb->posts    = $this->sharedPosts;
        $wpdb->postmeta = $this->sharedMeta;
        $this->dropTables();
    }

    private function dropTables(): void
    {
        global $wpdb;
        $wpdb->query('DROP TABLE IF EXISTS `' . self::POSTS . '`');
        $wpdb->query('DROP TABLE IF EXISTS `' . self::META . '`');
    }

    private static function collection(string $name): int
    {
        global $wpdb;
        self::assertNotFalse($wpdb->query($wpdb->prepare(
            'INSERT INTO `' . CollectionRepository::table() . '` (contract_address, chain_id, collection_name, fetched_at, expires_at, is_verified)
             VALUES (%s, 1, %s, NOW(), NOW(), 1)',
            sprintf('0x%040x', 0xBCC000 + (++self::$seq)),
            $name
        )), $wpdb->last_error);

        return self::$collections[] = (int) $wpdb->insert_id;
    }

    /** @param array<string, string> $post */
    private static function community(string $name, ?string $kind = 'holders', ?string $collection = null, array $post = []): int
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->posts, $post + [
            'post_title'        => $name,
            'post_name'         => 'holders-address-' . (++self::$seq),
            'post_content'      => 'Some text.',
            'post_type'         => 'peepso-group',
            'post_status'       => 'publish',
            'post_modified_gmt' => '2026-11-01 10:00:00',
        ]), $wpdb->last_error);
        $id = (int) $wpdb->insert_id;
        if ($kind !== null) {
            self::meta($id, GatedGroupRepository::META_KIND, $kind);
        }
        if ($collection !== null) {
            self::meta($id, GatedGroupRepository::META_COLLECTION, (string) self::collection($collection));
        }

        return $id;
    }

    private static function meta(int $id, string $key, string $value): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $id, 'meta_key' => $key, 'meta_value' => $value]), $wpdb->last_error);
    }

    /** @return array<string, string> the whole row */
    private static function stored(int $id): array
    {
        global $wpdb;

        return (array) $wpdb->get_row("SELECT * FROM `{$wpdb->posts}` WHERE ID = {$id}");
    }

    private static function nameOf(int $id): string
    {
        return self::stored($id)['post_title'];
    }

    /** @return array{written: int, changed: int, failed: int, not_tried: int} */
    private static function applied(string $direction = NftCommunityRename::RENAME): array
    {
        $plan = $direction === NftCommunityRename::UNDO ? NftCommunityRename::planUndo() : NftCommunityRename::planRename();
        self::assertNotNull($plan);

        return NftCommunityRename::apply($direction, $plan['renames']);
    }

    public function testOnlyTheNameChangesAndTheWayBackGivesTheSameRowAgain(): void
    {
        $odd    = "O'Neil \\ \"Cats\" & 猫 🚀";
        $first  = self::community('Holders: ' . $odd, 'holders', $odd);
        $second = self::community('Holders: Sample Cats', 'holders', 'Sample Cats');
        $twin   = self::community('Holders: Sample Cats', 'holders', 'Sample Cats');
        $byHand = self::community('Holders: Our Club', 'holders', 'Sample Birds');
        $before = array_map(self::stored(...), [$first, $second, $twin, $byHand]);

        self::assertSame(['written' => 3, 'changed' => 0, 'failed' => 0, 'not_tried' => 0], self::applied());

        self::assertSame(['post_title' => $odd] + $before[0], self::byTitleFirst($first), 'address, text, status and modified date stay');
        self::assertSame(['Sample Cats', 'Sample Cats', 'Holders: Our Club'], array_map(self::nameOf(...), [$second, $twin, $byHand]));
        self::assertNotSame(self::stored($second)['post_name'], self::stored($twin)['post_name']);
        self::assertSame([$first, $second, $twin], $GLOBALS['__onchain_posts_cleaned']);
        self::assertSame(['written' => 0, 'changed' => 0, 'failed' => 0, 'not_tried' => 0], self::applied(), 'a second run has nothing to do');

        self::assertSame(['written' => 3, 'changed' => 0, 'failed' => 0, 'not_tried' => 0], self::applied(NftCommunityRename::UNDO));
        self::assertSame($before, array_map(self::stored(...), [$first, $second, $twin, $byHand]));
        self::assertSame([], NftCommunityNameRepository::savedAfter(0, 10), 'nothing saved is left over');
    }

    /** @return array<string, string> */
    private static function byTitleFirst(int $id): array
    {
        $row = self::stored($id);

        return ['post_title' => $row['post_title']] + $row;
    }

    public function testTheCollectionStillFindsItsCommunity(): void
    {
        $id           = self::community('Holders: Sample Cats', 'holders', 'Sample Cats');
        $collectionId = self::$collections[0];
        self::assertSame($id, GatedGroupRepository::findPublishedGroupIdForCollectionId($collectionId));

        self::applied();

        self::assertSame('Sample Cats', self::nameOf($id));
        self::assertSame($id, GatedGroupRepository::findPublishedGroupIdForCollectionId($collectionId));
    }

    public function testWhatTheListIsBuiltFrom(): void
    {
        $nft    = self::community('Holders: Sample Cats', 'holders', 'Sample Cats', ['post_content' => 'About cats.', 'post_status' => 'draft']);
        $member = self::community('Sample Cats', null);
        $gone   = self::community('Holders: Sample Dogs');
        self::meta($gone, GatedGroupRepository::META_COLLECTION, '999999999');
        self::community('Unfinished', null, null, ['post_status' => 'auto-draft']);
        self::community('Holders: A page', 'holders', null, ['post_type' => 'page']);
        // A second row of either key: the first one counts, as get_post_meta() reads it.
        self::meta($nft, GatedGroupRepository::META_KIND, 'hall');
        self::meta($nft, GatedGroupRepository::META_COLLECTION, (string) self::collection('Other'));

        $rows = NftCommunityNameRepository::communitiesAfter(0, 50);

        self::assertNotNull($rows);
        self::assertSame([$nft, $member, $gone], array_column($rows, 'id'));
        self::assertSame(
            ['id' => $nft, 'name' => 'Holders: Sample Cats', 'slug' => self::stored($nft)['post_name'], 'status' => 'draft', 'description' => 'About cats.', 'kind' => 'holders', 'collection_name' => 'Sample Cats'],
            $rows[0]
        );
        self::assertSame(['', null], [$rows[1]['kind'], $rows[1]['collection_name']]);
        self::assertSame(['holders', null], [$rows[2]['kind'], $rows[2]['collection_name']]);
        self::assertSame([$member], array_column(NftCommunityNameRepository::communitiesAfter($nft, 1) ?? [], 'id'));

        $plan = NftCommunityRename::planRename();
        self::assertNotNull($plan);
        self::assertSame([[$member, '']], array_map(static fn (array $o): array => [$o['id'], $o['kind']], $plan['renames'][0]['same_name']));
    }

    public function testASecondSavedRowOfOneCommunityIsNotASecondEntry(): void
    {
        $id = self::community('Holders: Sample Cats', 'holders', 'Sample Cats');
        self::applied();
        self::meta($id, NftCommunityNameRepository::SAVED_META, '{"first":"Other","last":"Sample Cats"}');

        $plan = NftCommunityRename::planUndo();
        self::assertNotNull($plan);
        self::assertSame([[$id, 'Holders: Sample Cats']], array_map(static fn (array $r): array => [$r['id'], $r['to']], $plan['renames']));
        self::assertSame([], $plan['left']);
    }

    public function testMoreCommunitiesThanOneBatch(): void
    {
        global $wpdb;
        $count  = NftCommunityNameRepository::PAGE_MAX + 5;
        $values = implode(',', array_map(
            static fn (int $i): string => "({$i}, 'Holders: Cats {$i}', 'a-{$i}', 'On-chain verified holders of Cats {$i}. Auto-managed.', 'peepso-group')",
            range(1, $count)
        ));
        self::assertNotFalse($wpdb->query("INSERT INTO `{$wpdb->posts}` (ID, post_title, post_name, post_content, post_type) VALUES {$values}"), $wpdb->last_error);
        self::assertNotFalse($wpdb->query("INSERT INTO `{$wpdb->postmeta}` (post_id, meta_key, meta_value) SELECT ID, '_bcc_group_kind', 'holders' FROM `{$wpdb->posts}`"), $wpdb->last_error);

        self::assertSame($count, self::applied()['written']);
        self::assertSame(['Cats 1', 'Cats ' . $count], [self::nameOf(1), self::nameOf($count)]);
        self::assertSame($count, count(NftCommunityRename::planUndo()['renames'] ?? []));
    }

    /** The write asks again: the name exactly as read, letter case and spaces too, and only a community. */
    public function testANameThatChangedMeanwhileIsNotOverwritten(): void
    {
        $id   = self::community('name');
        $page = self::community('name', null, null, ['post_type' => 'page']);

        self::assertFalse(NftCommunityNameRepository::compareAndSetName($id, 'Name', 'X'));
        self::assertFalse(NftCommunityNameRepository::compareAndSetName($id, 'name ', 'X'));
        self::assertFalse(NftCommunityNameRepository::compareAndSetName($page, 'name', 'X'));
        self::assertFalse(NftCommunityNameRepository::compareAndSetName($id, 'name', ''));
        self::assertFalse(NftCommunityNameRepository::compareAndSetName(0, 'name', 'X'));
        self::assertSame(['name', 'name'], [self::nameOf($id), self::nameOf($page)]);
        self::assertTrue(NftCommunityNameRepository::compareAndSetName($id, 'name', 'X'));
        self::assertSame('X', self::nameOf($id));
    }

    public function testAFailedReadIsNoListAndAFailedWriteIsNotAChange(): void
    {
        global $wpdb;
        $id          = self::community('Holders: Sample Cats', 'holders', 'Sample Cats');
        $wpdb->posts = 'wp_bcc_nft_names_missing';
        try {
            self::assertNull(NftCommunityRename::planRename());
            self::assertNull(NftCommunityRename::planUndo());
            self::assertNull(NftCommunityNameRepository::compareAndSetName($id, 'Holders: Sample Cats', 'Sample Cats'));
        } finally {
            $wpdb->posts = self::POSTS;
        }
        self::assertSame('Holders: Sample Cats', self::nameOf($id));
    }
}
