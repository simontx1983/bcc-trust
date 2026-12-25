<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Services\GroupContextResolver;
use BCC\Trust\Core\ValueObjects\GroupType;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\HallRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Topic Halls 3b (F-597), on a real server: the reads archive / unarchive and
 * the admin list decide from, and the resolver's "a group that is not
 * published has no context" on real rows.
 *
 * Separate processes: forGroup() needs the harness's real-row get_post
 * doubles (blog-tab-visibility-integration-stubs.php), which are global
 * functions and must not outlive this suite.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(HallRepository::class)]
#[CoversClass(ChainRepository::class)]
#[CoversClass(GroupContextResolver::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class HallArchiveRepositoryIntegrationTest extends TestCase
{
    private const RETIRED_CHAIN = 998201;
    private const ACTIVE_CHAIN  = 998202;

    private const PUBLISHED_TOPIC = 998301; // 'Alpha DeFi', publish
    private const ARCHIVED_TOPIC  = 998302; // 'Beta Art', private
    private const ARCHIVED_CHAIN  = 998303; // 'Gamma Chain', private, retired chain
    private const DRAFT_HALL      = 998304; // draft
    private const PRIVATE_GROUP   = 998305; // private, not a Hall
    private const HALL_KIND_POST  = 998306; // a post, not a group

    protected function setUp(): void
    {
        require_once __DIR__ . '/blog-tab-visibility-integration-stubs.php';
        self::ensurePostColumns();
        $this->purge();
        global $wpdb;

        foreach ([self::RETIRED_CHAIN => ['arch-retired', 0], self::ACTIVE_CHAIN => ['arch-active', 1]] as $id => [$slug, $active]) {
            self::assertNotFalse($wpdb->insert(ChainRepository::table(), [
                'id' => $id, 'slug' => $slug, 'name' => 'Archive ' . $slug, 'chain_type' => 'cosmos', 'is_active' => $active,
            ]), $wpdb->last_error);
        }

        $this->group(self::PUBLISHED_TOPIC, 'Alpha DeFi', 'publish', ['_bcc_group_kind' => 'hall', '_bcc_hall_topic' => 'defi']);
        $this->group(self::ARCHIVED_TOPIC, 'Beta Art', 'private', ['_bcc_group_kind' => 'hall', '_bcc_hall_topic' => 'art']);
        $this->group(self::ARCHIVED_CHAIN, 'Gamma Chain', 'private', ['_bcc_group_kind' => 'hall', '_bcc_chain_tag' => (string) self::RETIRED_CHAIN]);
        $this->group(self::DRAFT_HALL, 'Delta Draft', 'draft', ['_bcc_group_kind' => 'hall']);
        $this->group(self::PRIVATE_GROUP, 'Epsilon Holders', 'private', ['_bcc_group_kind' => 'holders']);
        $this->group(self::HALL_KIND_POST, 'Zeta Post', 'private', ['_bcc_group_kind' => 'hall'], 'post');
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
    }

    private const ALL = [self::PUBLISHED_TOPIC, self::ARCHIVED_TOPIC, self::ARCHIVED_CHAIN, self::DRAFT_HALL, self::PRIVATE_GROUP, self::HALL_KIND_POST];

    /** Each group's status, read back; a post that is not a group is left out. */
    public function testPostStatusesReadEachGroup(): void
    {
        $statuses = HallRepository::postStatuses(self::ALL);
        ksort($statuses);

        self::assertSame([
            self::PUBLISHED_TOPIC => 'publish',
            self::ARCHIVED_TOPIC  => 'private',
            self::ARCHIVED_CHAIN  => 'private',
            self::DRAFT_HALL      => 'draft',
            self::PRIVATE_GROUP   => 'private',
        ], $statuses);
    }

    public function testAChainHallsChainIdIsItsTag(): void
    {
        self::assertSame([self::ARCHIVED_CHAIN => self::RETIRED_CHAIN], HallRepository::chainIdsForHalls([self::PUBLISHED_TOPIC, self::ARCHIVED_CHAIN]));
    }

    /** ⭐ Only unpublished HALLS: not a published Hall, not another kind of group, not a post. */
    public function testUnpublishedHallsAmongTheGivenGroups(): void
    {
        $ids = HallRepository::unpublishedHallIdsAmong(self::ALL);
        sort($ids);

        self::assertSame([self::ARCHIVED_TOPIC, self::ARCHIVED_CHAIN, self::DRAFT_HALL], $ids);
    }

    /** ⭐ The archived list: `private` Halls only (not the draft), by name, narrowed by `q`, bounded. */
    public function testTheArchivedListIsPrivateHallsByName(): void
    {
        self::assertSame([self::ARCHIVED_TOPIC, self::ARCHIVED_CHAIN], HallRepository::archivedHallIds(''));
        self::assertSame([self::ARCHIVED_CHAIN], HallRepository::archivedHallIds('Gamma'));
        self::assertSame([], HallRepository::archivedHallIds('Alpha'), 'a published Hall is not archived');
        self::assertNull(HallRepository::archivedHallIds('', 1), 'more than the bound: refused, never a short list');
    }

    /** ⭐ The chain read archive asks: active or not, past every cache. */
    public function testTheStrictChainReadSeesEveryState(): void
    {
        self::assertSame('0', (string) ChainRepository::findByIdAnyStateStrict(self::RETIRED_CHAIN)?->is_active);
        self::assertSame('1', (string) ChainRepository::findByIdAnyStateStrict(self::ACTIVE_CHAIN)?->is_active);
        self::assertNull(ChainRepository::findByIdAnyStateStrict(998999), 'no such chain');
    }

    /** @return array<string, array{string, string}> */
    public static function faults(): array
    {
        return [
            'status read errors'         => ['failQueriesMatching', 'statuses'],
            'status read bails'          => ['failSilentlyMatching', 'statuses'],
            'unpublished read errors'    => ['failQueriesMatching', 'unpublished'],
            'unpublished read bails'     => ['failSilentlyMatching', 'unpublished'],
            'archived list errors'       => ['failQueriesMatching', 'archived'],
            'archived list bails'        => ['failSilentlyMatching', 'archived'],
            'strict chain read errors'   => ['failQueriesMatching', 'chain'],
            'strict chain read bails'    => ['failSilentlyMatching', 'chain'],
        ];
    }

    /** ⭐ Fail closed: a read that did not run throws, never answers "none" or "not archived". */
    #[DataProvider('faults')]
    public function testAFailedReadThrows(string $fault, string $read): void
    {
        global $wpdb;
        self::assertNotEmpty($wpdb->get_results('SELECT 1 AS left_behind'));

        [$pattern, $call] = match ($read) {
            'statuses'    => ['/SELECT p\.ID, p\.post_status/', static fn () => HallRepository::postStatuses(self::ALL)],
            'unpublished' => ['/p\.post_status <> /', static fn () => HallRepository::unpublishedHallIdsAmong(self::ALL)],
            'archived'    => ['/ORDER BY p\.post_title ASC, p\.ID ASC/', static fn () => HallRepository::archivedHallIds('')],
            'chain'       => ['/WHERE id = \d+ LIMIT 1/', static fn () => ChainRepository::findByIdAnyStateStrict(self::RETIRED_CHAIN)],
        };

        $wpdb->{$fault} = $pattern;
        $threw = false;
        try {
            $call();
        } catch (RepositoryReadFailure) {
            $threw = true;
        } finally {
            $fired = $wpdb->injectedFailures + $wpdb->silentFailures;
            $wpdb->clearFaultInjection();
        }

        self::assertGreaterThan(0, $fired, 'the fault must actually have fired');
        self::assertTrue($threw, 'a read that did not run throws');
    }

    /** ⭐ On real rows: a group that is not published resolves like a missing group, a Hall or not; a published one does not. */
    public function testAGroupThatIsNotPublishedHasNoContext(): void
    {
        self::assertNull((new GroupContextResolver())->forGroup(self::ARCHIVED_TOPIC));
        self::assertNull((new GroupContextResolver())->forGroup(self::DRAFT_HALL));
        self::assertSame(GroupType::Hall, (new GroupContextResolver())->forGroup(self::PUBLISHED_TOPIC)?->type);
        self::assertNull((new GroupContextResolver())->forGroup(self::PRIVATE_GROUP), 'not only Halls');
    }

    // ── fixture ─────────────────────────────────────────────────────────

    /** @param array<string, string> $meta */
    private function group(int $id, string $title, string $status, array $meta, string $type = 'peepso-group'): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->posts, [
            'ID' => $id, 'post_title' => $title, 'post_name' => 'archive-' . $id, 'post_type' => $type, 'post_status' => $status,
        ]), $wpdb->last_error);
        foreach ($meta as $key => $value) {
            self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $id, 'meta_key' => $key, 'meta_value' => $value]), $wpdb->last_error);
        }
    }

    /**
     * The harness's real-row get_post() reads the full post columns, which
     * the bootstrap's minimal `posts` table lacks. Added only when missing,
     * and never dropped: the next suite shares this database
     * (BlogTabGroupVisibilityIntegrationTest does the same).
     */
    private static function ensurePostColumns(): void
    {
        global $wpdb;
        $wanted = [
            'post_author'   => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
            'post_content'  => 'LONGTEXT NULL',
            'post_excerpt'  => 'TEXT NULL',
            'post_date_gmt' => "DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00'",
        ];
        $existing = $wpdb->get_col($wpdb->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            $wpdb->posts
        ));
        $adds = [];
        foreach ($wanted as $column => $definition) {
            if (!in_array($column, $existing, true)) {
                $adds[] = "ADD COLUMN {$column} {$definition}";
            }
        }
        if ($adds !== []) {
            self::assertNotFalse($wpdb->query("ALTER TABLE {$wpdb->posts} " . implode(', ', $adds)), $wpdb->last_error);
        }
    }

    /** Only this suite's own rows: the next suite shares the database. */
    private function purge(): void
    {
        global $wpdb;
        $ids = implode(',', self::ALL);
        $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$ids})");
        $wpdb->query("DELETE FROM {$wpdb->posts} WHERE ID IN ({$ids})");
        $wpdb->query($wpdb->prepare('DELETE FROM `' . ChainRepository::table() . '` WHERE id IN (%d, %d)', self::RETIRED_CHAIN, self::ACTIVE_CHAIN));
    }
}
