<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Repositories\PageFollowRepository;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Repositories\WatchingRepository;
use BCC\Trust\Core\Repositories\WatchMetaRepository;
use BCC\Trust\Core\Services\ViewerWatchResolver;
use BCC\Trust\Core\Services\WatchingService;
use BCC\Trust\Tests\Support\WatcherTables;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoBlocksTableFixture.php';
require_once __DIR__ . '/PeepSoUsersTableFixture.php';

/**
 * Watching a page is only the page, on real tables:
 *   - it writes one row for the page and follows nobody, and following the
 *     person who runs a page is not watching it;
 *   - the watchlist names a page only while its viewer may open it, and never
 *     who runs it;
 *   - the list of watchers and its total leave out the same members;
 *   - a claim, a block and a deletion end exactly the rows they should.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(PageFollowRepository::class)]
#[CoversClass(WatchingService::class)]
#[CoversClass(ViewerWatchResolver::class)]
final class PageWatchIntegrationTest extends TestCase
{
    use PeepSoBlocksTableFixture;
    use PeepSoUsersTableFixture;

    private const VIEWER   = 9463000;
    private const OWNER    = 9463001;
    private const PUBLIC   = 9463002; // anybody may open this profile
    private const MEMBERS  = 9463003; // members only
    private const FRIENDS  = 9463004; // friends only
    private const PRIVATE  = 9463005; // only themselves
    private const LAST     = 9463005;

    private const OWNED     = 846300101; // run by OWNER
    private const OWNED_TWO = 846300102; // run by OWNER too
    private const UNOWNED   = 846300103;
    private const SECRET    = 846300104; // run by OWNER, secret
    private const DRAFT     = 846300105; // run by OWNER, not published

    protected function setUp(): void
    {
        global $wpdb;
        require_once dirname(__DIR__) . '/Stubs/watch-scale-stubs.php';
        require_once dirname(__DIR__) . '/Support/WatcherTables.php';
        $wpdb->clearFaultInjection();
        WatcherTables::ensure();
        $this->ensurePeepSoBlocksTable();
        $this->ensurePeepSoUsersTable();
        $this->ensureColumn($wpdb->prefix . 'peepso_users', 'usr_profile_acc', 'INT NULL');
        $this->ensureColumn($wpdb->posts, 'post_author', 'BIGINT UNSIGNED NOT NULL DEFAULT 0');
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->prefix . 'bcc_watch_meta')) !== $wpdb->prefix . 'bcc_watch_meta') {
            require_once dirname(__DIR__, 2) . '/includes/database/schema-watch-meta.php';
            \bcc_trust_create_watch_meta_table();
        }
        $wpdb->query("CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}peepso_page_members` (
            pm_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            pm_user_id BIGINT UNSIGNED NOT NULL,
            pm_page_id BIGINT UNSIGNED NOT NULL,
            pm_user_status VARCHAR(32) NOT NULL DEFAULT 'member'
        )");
        $this->purge();

        foreach ([self::OWNER => 10, self::PUBLIC => 10, self::MEMBERS => 20, self::FRIENDS => 30, self::PRIVATE => 40] as $uid => $level) {
            $this->insert('users', ['ID' => $uid, 'user_login' => 'e463_' . $uid, 'display_name' => 'Person ' . $uid]);
            $this->insert('peepso_users', ['usr_id' => $uid, 'usr_role' => 'member', 'usr_profile_acc' => $level]);
        }
        foreach ([self::OWNED => 'publish', self::OWNED_TWO => 'publish', self::UNOWNED => 'publish', self::SECRET => 'publish', self::DRAFT => 'draft'] as $pid => $status) {
            $this->insert('posts', [
                'ID' => $pid, 'post_type' => 'peepso-page', 'post_status' => $status, 'post_title' => 'Page ' . $pid,
                'post_name' => 'page-' . $pid, 'post_author' => $pid === self::UNOWNED ? 0 : self::OWNER,
            ]);
        }
        $this->insert('postmeta', ['post_id' => self::SECRET, 'meta_key' => 'peepso_page_privacy', 'meta_value' => '2']);
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
        $this->dropPeepSoUsersTable();
        $this->removePeepSoBlocksTable();
    }

    // ── watching ────────────────────────────────────────────────────────

    /** @return iterable<string, array{int}> */
    public static function pages(): iterable
    {
        yield 'a page somebody runs' => [self::OWNED];
        yield 'a page nobody runs'   => [self::UNOWNED];
    }

    #[DataProvider('pages')]
    public function testWatchingAPageIsOneRowForThatPageAndFollowsNobody(int $page): void
    {
        $first  = $this->service()->watch(self::VIEWER, 'validator', $page);
        $second = $this->service()->watch(self::VIEWER, 'validator', $page);

        self::assertSame(['watched', 'already_watching'], [$first['status'] ?? null, $second['status'] ?? null]);
        self::assertSame('page', $first['item']['follow_source']);
        self::assertSame($page, $first['item']['page_id']);
        self::assertStringNotContainsString((string) self::OWNER, (string) json_encode($first), 'the answer does not say who runs it');
        self::assertSame([$page], $this->watchedBy(self::VIEWER));
        self::assertSame(0, $this->follows(self::VIEWER, self::OWNER));

        $states = $this->resolver()->forPages(self::VIEWER, [self::OWNED, self::OWNED_TWO, self::UNOWNED]);
        self::assertSame([$page => ['follow_id' => $first['item']['follow_id'], 'source' => 'page']], $states);
    }

    public function testFollowingTheOwnerIsNotWatchingAnyPageOfTheirs(): void
    {
        $this->follow(self::VIEWER, self::OWNER);

        self::assertSame([], $this->resolver()->forPages(self::VIEWER, [self::OWNED, self::OWNED_TWO]));
        self::assertSame(0, (int) PageFollowRepository::watcherCountOrUnknown(self::OWNED));

        $items = $this->service()->getWatching(self::VIEWER, 1, 50)['items'] ?? [];
        self::assertCount(1, $items);
        self::assertSame(['member', false, null, null], [$items[0]['card_kind'], $items[0]['is_resolved'], $items[0]['page_id'], $items[0]['card_slug']]);
        self::assertStringNotContainsString('page-', (string) json_encode($items), 'a followed member does not say which page they run');
    }

    public function testNobodyWatchesTheirOwnPageOrThePageOfSomebodyInABlockWithThem(): void
    {
        self::assertSame('bcc_invalid_request', $this->service()->watch(self::OWNER, 'validator', self::OWNED)['error'] ?? null);

        $this->seedBlock(self::OWNER, self::VIEWER);
        $refused = $this->service()->watch(self::VIEWER, 'validator', self::OWNED);

        self::assertSame(['bcc_forbidden', "You can't watch this account."], [$refused['error'] ?? null, $refused['message'] ?? null]);
        self::assertSame([], $this->watchers(self::OWNED));
        self::assertSame('watched', $this->service()->watch(self::VIEWER, 'validator', self::UNOWNED)['status'] ?? null);
    }

    public function testTheWatchlistNamesAPageOnlyWhileItsViewerMayOpenIt(): void
    {
        foreach ([self::OWNED, self::UNOWNED, self::SECRET, self::DRAFT] as $page) {
            $this->watch(self::VIEWER, $page);
        }

        self::assertSame([self::UNOWNED, self::OWNED], $this->listedPages(), 'newest first, not the secret one and not the draft');

        $this->insert('peepso_page_members', ['pm_user_id' => self::VIEWER, 'pm_page_id' => self::SECRET, 'pm_user_status' => 'member']);
        self::assertSame([self::SECRET, self::UNOWNED, self::OWNED], $this->listedPages(), 'a member of the secret page keeps it');
    }

    // ── the list of watchers ────────────────────────────────────────────

    /** @return iterable<string, array{int, ?list<int>, bool, list<int>}> viewer, their friends, enforced, who is listed */
    public static function readers(): iterable
    {
        yield 'signed out'   => [0, null, true, [self::PUBLIC]];
        yield 'a member'     => [self::VIEWER, null, true, [self::MEMBERS, self::PUBLIC]];
        yield 'a friend'     => [self::VIEWER, [self::FRIENDS], true, [self::FRIENDS, self::MEMBERS, self::PUBLIC]];
        yield 'themselves'   => [self::PRIVATE, null, true, [self::PRIVATE, self::MEMBERS, self::PUBLIC]];
        yield 'a moderator'  => [self::VIEWER, null, false, [self::PRIVATE, self::FRIENDS, self::MEMBERS, self::PUBLIC]];
    }

    /**
     * @param list<int>|null $friends
     * @param list<int>      $expected
     */
    #[DataProvider('readers')]
    public function testAWatcherIsNamedOnlyToThoseWhoMayOpenTheirProfile(int $viewer, ?array $friends, bool $enforce, array $expected): void
    {
        foreach ([self::PUBLIC, self::MEMBERS, self::FRIENDS, self::PRIVATE] as $uid) {
            $this->watch($uid, self::OWNED);
        }
        $this->watch(self::PUBLIC, self::OWNED_TWO);
        $this->follow(self::VIEWER, self::OWNER);
        $repo = new PageFollowRepository();

        self::assertSame($expected, $repo->findWatcherIds(self::OWNED, 50, 0, $viewer, $friends, $enforce));
        self::assertSame(count($expected), $repo->countWatchers(self::OWNED, $viewer, $friends, $enforce), 'the total and the list agree');
        self::assertSame(array_slice($expected, 1, 1), $repo->findWatcherIds(self::OWNED, 1, 1, $viewer, $friends, $enforce), 'and so does the next page');
        self::assertSame(4, PageFollowRepository::watcherCountOrUnknown(self::OWNED), 'the page\'s number counts every watcher');
    }

    // ── what ends a watch ───────────────────────────────────────────────

    public function testAClaimKeepsTheWatchersAndEndsTheOwnersAndTheBlockedOnes(): void
    {
        foreach ([self::OWNER, self::PUBLIC, self::MEMBERS, self::FRIENDS] as $uid) {
            $this->watch($uid, self::UNOWNED);
            $this->watch($uid, self::OWNED_TWO);
        }
        $this->seedBlock(self::OWNER, self::MEMBERS);
        $this->seedBlock(self::FRIENDS, self::OWNER);
        $this->seedBlock(self::PUBLIC, self::PRIVATE);
        $repo = new PageFollowRepository();

        self::assertSame(3, $repo->deleteForNewOwner(self::UNOWNED, self::OWNER));

        self::assertSame([self::PUBLIC], $this->watchers(self::UNOWNED));
        self::assertCount(4, $this->watchers(self::OWNED_TWO), 'another page is not touched');
        self::assertSame(0, $this->follows(self::PUBLIC, self::OWNER), 'and nobody follows the new owner by it');
        self::assertSame(0, $repo->deleteForNewOwner(self::UNOWNED, self::OWNER), 'a second run changes nothing');
    }

    public function testABlockEndsTheWatchesOfEachOthersPagesOnly(): void
    {
        $this->watch(self::VIEWER, self::OWNED);
        $this->watch(self::VIEWER, self::OWNED_TWO);
        $this->watch(self::VIEWER, self::UNOWNED);
        $this->watch(self::PUBLIC, self::OWNED);

        self::assertSame(2, $this->service()->severFollowsBetween(self::OWNER, self::VIEWER));

        self::assertSame([self::UNOWNED], $this->watchedBy(self::VIEWER));
        self::assertSame([self::PUBLIC], $this->watchers(self::OWNED));
    }

    public function testTheRowsOfAMemberAreFoundForTheirDeletionAndNobodyElses(): void
    {
        $this->watch(self::VIEWER, self::OWNED);
        $this->watch(self::VIEWER, self::DRAFT);
        $this->watch(self::PUBLIC, self::OWNED);
        $repo = new PageFollowRepository();

        $rows = $repo->findRowsOfMember(self::VIEWER);
        self::assertEqualsCanonicalizing([self::OWNED, self::DRAFT], array_values($rows));
        self::assertSame(2, $repo->deleteByIds(array_keys($rows)));

        self::assertSame([], $this->watchedBy(self::VIEWER));
        self::assertSame([self::PUBLIC], $this->watchers(self::OWNED));
    }

    /** @return iterable<string, array{string}> */
    public static function guardedReads(): iterable
    {
        foreach (['findPageIdsForUser', 'countWatchers', 'findWatcherIds', 'findRowsOnPagesOf', 'findRowsOfMember'] as $method) {
            yield $method => [$method];
        }
    }

    #[DataProvider('guardedReads')]
    public function testAReadThatDidNotRunIsNeverAnEmptyAnswer(string $method): void
    {
        $repo = new PageFollowRepository();
        $GLOBALS['wpdb']->failQueriesMatching = '/bcc_page_follows/';

        $this->expectException(\BCC\Trust\Onchain\Repositories\RepositoryReadFailure::class);
        match ($method) {
            'findPageIdsForUser' => $repo->findPageIdsForUser(self::VIEWER, 10),
            'countWatchers'      => $repo->countWatchers(self::OWNED, self::VIEWER, null, true),
            'findWatcherIds'     => $repo->findWatcherIds(self::OWNED, 10, 0, self::VIEWER, null, true),
            'findRowsOnPagesOf'  => $repo->findRowsOnPagesOf(self::VIEWER, self::OWNER),
            'findRowsOfMember'   => $repo->findRowsOfMember(self::VIEWER),
        };
    }

    // ── fixture ─────────────────────────────────────────────────────────

    private function service(): WatchingService
    {
        return new WatchingService(new WatchingRepository(), new WatchMetaRepository(), new ReputationRepository(), new PageFollowRepository());
    }

    private function resolver(): ViewerWatchResolver
    {
        return new ViewerWatchResolver(new WatchingRepository(), new PageFollowRepository());
    }

    /** @return list<int> */
    private function listedPages(): array
    {
        return array_column($this->service()->getWatching(self::VIEWER, 1, 50)['items'] ?? [], 'page_id');
    }

    private function watch(int $user, int $page): void
    {
        // The same second for every row: the id decides which one is newer.
        $this->insert('bcc_page_follows', ['user_id' => $user, 'page_id' => $page, 'card_kind' => 'validator', 'created_at' => '2026-12-01 00:00:00']);
    }

    private function follow(int $by, int $whom): void
    {
        $this->insert('peepso_user_followers', ['uf_active_user_id' => $by, 'uf_passive_user_id' => $whom, 'uf_follow' => 1]);
    }

    private function follows(int $by, int $whom): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}peepso_user_followers WHERE uf_active_user_id = %d AND uf_passive_user_id = %d", $by, $whom));
    }

    /** @return list<int> */
    private function watchers(int $page): array
    {
        global $wpdb;

        return array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT user_id FROM {$wpdb->prefix}bcc_page_follows WHERE page_id = %d ORDER BY user_id", $page)));
    }

    /** @return list<int> */
    private function watchedBy(int $user): array
    {
        global $wpdb;

        return array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT page_id FROM {$wpdb->prefix}bcc_page_follows WHERE user_id = %d ORDER BY page_id", $user)));
    }

    /** @param array<string, mixed> $row */
    private function insert(string $suffix, array $row): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->prefix . $suffix, $row), $wpdb->last_error);
    }

    private function ensureColumn(string $table, string $column, string $definition): void
    {
        global $wpdb;
        $existing = (array) $wpdb->get_col($wpdb->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            $table
        ));
        if (!in_array($column, $existing, true)) {
            self::assertNotFalse($wpdb->query("ALTER TABLE `{$table}` ADD COLUMN {$column} {$definition}"), $wpdb->last_error);
        }
    }

    private function purge(): void
    {
        global $wpdb;
        $p       = $wpdb->prefix;
        $members = 'BETWEEN ' . self::VIEWER . ' AND ' . self::LAST;
        $pages   = 'BETWEEN ' . self::OWNED . ' AND ' . self::DRAFT;
        foreach ([
            "{$p}bcc_page_follows WHERE page_id {$pages}",
            "{$p}bcc_rm_dirty_queue WHERE page_id {$pages}",
            "{$p}peepso_user_followers WHERE uf_active_user_id {$members}",
            "{$p}peepso_page_members WHERE pm_page_id {$pages}",
            "{$p}peepso_users WHERE usr_id {$members}",
            "{$p}users WHERE ID {$members}",
            "{$p}postmeta WHERE post_id {$pages}",
            "{$p}posts WHERE ID {$pages}",
        ] as $rows) {
            self::assertNotFalse($wpdb->query("DELETE FROM {$rows}"), $wpdb->last_error);
        }
    }
}
