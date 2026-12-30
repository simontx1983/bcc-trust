<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\Services\CardWatchersService;
use BCC\Trust\Core\Services\UserFollowsService;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * An owner can hide how many people watch them. The number then stays hidden
 * in the list of a page's watchers too, by the one rule the member's own
 * followers list has. The names stay: they are a different setting.
 *
 * The two lists hold different people (`bcc_page_follows` and PeepSo's
 * followers of the owner); `$wpdb` answers each from its own table.
 */
#[CoversClass(CardWatchersService::class)]
#[CoversClass(UserFollowsService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class HiddenWatcherNumberTest extends TestCase
{
    private const OWNER    = 70;
    private const PAGE     = 3101;
    private const MEMBER   = 5;
    /** Who watches the page, and who follows its owner. */
    private const WATCHERS  = [11, 12, 13, 14, 15];
    private const FOLLOWERS = [15, 21, 22];
    private const SETTING  = 'bcc_privacy_follower_count_hidden';

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/card-watchers-gate-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/secret-page-list-stubs.php';
        // The cards: just the member's id.
        require_once dirname(__DIR__) . '/Stubs/closed-profile-lists-stubs.php';
        \bcc_spl_load_core();
        $GLOBALS['__bcc_spl'] = [];
        require_once CoreSibling::require('src/Feed/PostVisibilityLevel.php');
        require_once CoreSibling::require('src/Repositories/PeepSoFollowerRepository.php');
        $db              = new \BccSecretPageListWpdb();
        $db->other       = self::answer(...);
        $GLOBALS['wpdb'] = $db;

        $GLOBALS['__bcc_profile_access'] = ['levels' => [self::OWNER => 10], 'verdicts' => [10 => true], 'calls' => []];
        $GLOBALS['__bcc_cw'] = [
            'posts' => [self::PAGE => \bcc_spl_post(self::PAGE, self::OWNER)],
            'meta'  => [self::PAGE => 'validator'],
        ];
    }

    /** @return list<object> the watchers of the page, or the followers of its owner */
    private static function answer(string $sql): array
    {
        [$people, $column] = match (true) {
            preg_match('/bcc_page_follows .*page_id = ' . self::PAGE . '\b/s', $sql) === 1          => [self::WATCHERS, 'user_id'],
            preg_match('/peepso_user_followers.*uf_passive_user_id = ' . self::OWNER . '\b/s', $sql) === 1 => [self::FOLLOWERS, 'uf_active_user_id'],
            default => [[], 'none'],
        };
        if (str_contains($sql, 'COUNT(*)')) {
            return [(object) ['n' => (string) count($people)]];
        }
        if (preg_match('/LIMIT (\d+) OFFSET (\d+)/', $sql, $m) === 1) {
            $people = array_slice($people, (int) $m[2], (int) $m[1]);
        }

        return array_map(static fn (int $id): object => (object) [$column => (string) $id], $people);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb'], $GLOBALS['__bcc_spl'], $GLOBALS['__bcc_cw'], $GLOBALS['__bcc_profile_access']);
    }

    /** @return iterable<string, array{0: int, 1: bool, 2: bool, 3: int}> viewer, administrator, hidden, the number shown */
    public static function viewers(): iterable
    {
        yield 'signed out, hidden'       => [0, false, true, 0];
        yield 'a member, hidden'         => [self::MEMBER, false, true, 0];
        yield 'an administrator, hidden' => [self::MEMBER, true, true, 0];
        yield 'the owner, hidden'        => [self::OWNER, false, true, 5];
        yield 'signed out, shown'        => [0, false, false, 5];
        yield 'a member, shown'          => [self::MEMBER, false, false, 5];
    }

    #[DataProvider('viewers')]
    public function testAHiddenNumberStaysHiddenInBothLists(int $viewer, bool $admin, bool $hidden, int $shown): void
    {
        $GLOBALS['__bcc_profile_access']['is_admin'] = $admin;
        $this->ownerHidesTheNumber($hidden);

        $page   = $this->watchers($viewer, 0, 24);
        $member = (new UserFollowsService())->listFollowers(self::OWNER, $viewer, 0, 24);

        self::assertSame($shown, $page['pagination']['total']);
        self::assertSame(self::WATCHERS, array_column($page['items'], 'id'), 'the names are not what this setting hides');
        self::assertSame(self::FOLLOWERS, array_column($member['items'], 'id'), 'the owner\'s own list is about other people');
        self::assertSame($shown === 0 ? 0 : count(self::FOLLOWERS), $member['pagination']['total'], 'and one rule hides both numbers');
    }

    /** `has_more` alone has to lead through the list, and to its end. */
    public function testTheListCanBeReadToItsEndWithoutTheNumber(): void
    {
        $this->ownerHidesTheNumber(true);

        $seen  = [];
        $pages = 0;
        do {
            $page  = $this->watchers(0, count($seen), 2);
            $seen  = [...$seen, ...array_column($page['items'], 'id')];
            self::assertSame(0, $page['pagination']['total']);
        } while ($page['pagination']['has_more'] && ++$pages < 10);

        self::assertSame(self::WATCHERS, $seen);
    }

    public function testAPagePastTheEndDoesNotNameTheNumber(): void
    {
        $this->ownerHidesTheNumber(true);

        self::assertSame(
            ['items' => [], 'pagination' => ['offset' => 50, 'limit' => 24, 'total' => 0, 'has_more' => false]],
            $this->watchers(0, 50, 24)
        );
    }

    public function testASettingThatCannotBeReadHidesTheNumber(): void
    {
        UserMetaRepository::$unreadable[self::OWNER] = true;

        self::assertSame(0, $this->watchers(0, 0, 24)['pagination']['total']);
        self::assertSame(5, $this->watchers(self::OWNER, 0, 24)['pagination']['total'], 'the owner needs no setting');
    }

    private function ownerHidesTheNumber(bool $hidden): void
    {
        UserMetaRepository::$rows[self::OWNER][self::SETTING] = [$hidden ? '1' : '0'];
    }

    /** @return array{items: list<array<string, mixed>>, pagination: array{offset: int, limit: int, total: int, has_more: bool}} */
    private function watchers(int $viewer, int $offset, int $limit): array
    {
        $list = (new CardWatchersService())->listWatchers(self::PAGE, $viewer, $offset, $limit, 'validator');
        self::assertNotNull($list);

        return $list;
    }
}
