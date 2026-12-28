<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\ScoreEventRepository;
use BCC\Trust\Core\Services\HighlightsService;
use BCC\Trust\Core\Support\PageAccess;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A highlight names only a page its viewer can open: published, and visible
 * to them. It links to that page, never to its owner.
 *
 * Runs the real service, PageAccess, PageDiscoveryRepository,
 * PageFollowRepository, ScoreEventRepository and bcc-core's page-owner and
 * page-privacy reads, over a `$wpdb` that answers their statements from the fixture
 * (tests/Stubs/secret-page-list-stubs.php).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class HighlightsPageVisibilityTest extends TestCase
{
    private const VIEWER = 5;
    private const OWNER  = 70;
    private const OPEN   = 10;
    private const SECRET = 20;
    private const OTHER  = 30;
    private const OWN    = 40;

    private \BccSecretPageListWpdb $db;

    /** @var array<int, list<int>> user id => the pages they own */
    private array $owned = [];

    /** @var list<int> the pages the viewer watches */
    private array $watched = [];

    /** @var list<int> page ids with a recent event, newest first */
    private array $events = [];

    private bool $failPublishedRead = false;

    private bool $failWatchRead = false;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/profile-access-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/secret-page-list-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/highlights-visibility-stubs.php';
        \bcc_spl_load_core();
        require_once CoreSibling::require('src/Repositories/PeepSoPageRepository.php');

        $GLOBALS['__bcc_profile_access'] = ['viewer_id' => self::VIEWER, 'is_admin' => false];

        $this->db        = new \BccSecretPageListWpdb();
        $this->db->other = fn (string $sql): array => $this->answer($sql);
        $GLOBALS['wpdb'] = $this->db;

        // The secret page has the newest event, so it would be named first.
        $this->world([self::SECRET, self::OPEN], [self::SECRET => true]);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb'], $GLOBALS['__bcc_spl'], $GLOBALS['__bcc_profile_access'], $GLOBALS['__bcc_highlights']);
    }

    public function testAPageTheViewerMayNotSeeIsNotNamedAndAVisibleOneStillIs(): void
    {
        self::assertSame(['Page 10 received a vouch.'], $this->titles());
        self::assertStringNotContainsString((string) self::SECRET, (string) json_encode($this->highlights()));
    }

    public function testWithOnlyAPageTheViewerMayNotSeeTheSlotIsEmptyAndNoEventIsRead(): void
    {
        $this->world([self::SECRET], [self::SECRET => true]);

        self::assertSame([], $this->highlights());
        self::assertSame([], $this->eventReads());
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function links(): iterable
    {
        yield 'validator'             => ['validator', '/v/page-10'];
        yield 'project'               => ['builder', '/p/page-10'];
        yield 'NFT collection'        => ['nft', '/c/page-10'];
        yield 'no stored kind'        => ['', '/p/page-10'];
        yield 'a kind without a card' => ['dao', '/'];
    }

    #[DataProvider('links')]
    public function testAHighlightLinksToThePageItIsAbout(string $kind, string $href): void
    {
        $this->world([self::OPEN], []);
        $GLOBALS['__bcc_highlights']['kinds'][self::OPEN] = $kind;

        $items = $this->highlights();

        self::assertSame([['label' => 'See', 'href' => $href]], array_column($items, 'cta'));
        self::assertStringNotContainsString('member-' . self::OWNER, (string) json_encode($items, JSON_UNESCAPED_SLASHES));
    }

    public function testAPageWithoutASlugHasNoLinkOfItsOwn(): void
    {
        $this->world([self::OPEN], []);
        $GLOBALS['__bcc_spl']['posts'][self::OPEN]->post_name = '';

        self::assertSame([['label' => 'See', 'href' => '/']], array_column($this->highlights(), 'cta'));
    }

    /** @return iterable<string, array{0: list<string>, 1: string}> */
    public static function standings(): iterable
    {
        yield 'member'         => [['member'], 'Page 20 received a vouch.'];
        yield 'invited'        => [['pending_user'], 'Page 20 received a vouch.'];
        yield 'asked to join'  => [['pending_admin'], 'Page 10 received a vouch.'];
        yield 'banned member'  => [['member', 'banned'], 'Page 10 received a vouch.'];
    }

    /** @param list<string> $statuses */
    #[DataProvider('standings')]
    public function testARestrictedPageIsNamedOnlyToThoseItAdmits(array $statuses, string $title): void
    {
        $GLOBALS['__bcc_spl']['statuses'][self::SECRET][self::VIEWER] = $statuses;

        self::assertSame([$title], $this->titles());
    }

    public function testASiteAdminIsStillToldAboutARestrictedPage(): void
    {
        $GLOBALS['__bcc_profile_access']['is_admin'] = true;

        self::assertSame(['Page 20 received a vouch.'], $this->titles());
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function statuses(): iterable
    {
        yield 'draft'     => ['draft', 'Page 10 received a vouch.'];
        yield 'trashed'   => ['trash', 'Page 10 received a vouch.'];
        yield 'published' => ['publish', 'Page 30 received a vouch.'];
    }

    #[DataProvider('statuses')]
    public function testOnlyAPublishedPageIsNamed(string $status, string $title): void
    {
        $this->world([self::OTHER, self::OPEN], []);
        $GLOBALS['__bcc_spl']['posts'][self::OTHER]->post_status = $status;

        self::assertSame([$title], $this->titles());
    }

    public function testASiteAdminIsNotToldAboutAnUnpublishedPageEither(): void
    {
        $GLOBALS['__bcc_profile_access']['is_admin'] = true;
        $GLOBALS['__bcc_spl']['posts'][self::SECRET]->post_status = 'draft';

        self::assertSame(['Page 10 received a vouch.'], $this->titles());
    }

    public function testWhenPublicationCannotBeReadThereIsNoHighlight(): void
    {
        $this->failPublishedRead = true;

        self::assertSame([], $this->highlights());
        self::assertSame([], $this->db->ofKind('batch'));
        self::assertSame([], $this->eventReads());
    }

    public function testAnotherPageOfTheSameOwnerIsNotNamed(): void
    {
        $this->world([self::OTHER, self::OPEN], []);
        $this->watched = [self::OPEN];

        self::assertSame(['Page 10 received a vouch.'], $this->titles());
    }

    public function testWhenTheWatchedPagesCannotBeReadThereIsNoHighlight(): void
    {
        $this->failWatchRead = true;

        self::assertSame([], $this->highlights());
        self::assertSame([], $this->eventReads());
    }

    public function testTheViewersOwnPageIsStillLeftOut(): void
    {
        $this->world([self::OWN, self::OPEN], []);
        $this->owned[self::VIEWER] = [self::OWN];

        self::assertSame(['Page 10 received a vouch.'], $this->titles());
    }

    public function testWhenVisibilityCannotBeReadThereIsNoHighlight(): void
    {
        $GLOBALS['__bcc_spl']['fail_batch']  = true;
        $GLOBALS['__bcc_spl']['fail_single'] = true;

        self::assertSame([], $this->highlights());
        self::assertSame([], $this->eventReads());
    }

    public function testAFailedReadOverALongListIsNotRetriedPageByPage(): void
    {
        // The single-page reads would succeed: the answer must not cost one each.
        $this->world(range(1001, 1001 + PageAccess::HIDDEN_LIST_CAP), []);
        $GLOBALS['__bcc_spl']['fail_batch'] = true;

        self::assertSame([], $this->highlights());
        self::assertSame([], $this->db->ofKind('single'));
        self::assertSame([], $this->eventReads());
    }

    public function testMoreRestrictedPagesThanTheCapAreLeftOutUncheckedAndTheOthersStay(): void
    {
        $restricted = range(1001, 1001 + PageAccess::HIDDEN_LIST_CAP);
        $this->world([...$restricted, self::OPEN], array_fill_keys($restricted, true));

        self::assertSame(['Page 10 received a vouch.'], $this->titles());
        self::assertSame([], $this->db->ofKind('single'));
        self::assertSame([], $this->memberChecks());
    }

    public function testAsManyRestrictedPagesAsTheCapAreStillChecked(): void
    {
        $restricted = range(1001, 1000 + PageAccess::HIDDEN_LIST_CAP);
        $this->world($restricted, array_fill_keys($restricted, true));
        $GLOBALS['__bcc_spl']['statuses'][1050][self::VIEWER] = ['member'];

        self::assertSame(['Page 1050 received a vouch.'], $this->titles());
    }

    public function testVisiblePagesCostOneReadPerCheckHoweverManyThereAre(): void
    {
        $this->world(range(1001, 1300), []);

        self::assertSame(['Page 1001 received a vouch.'], $this->titles());
        self::assertCount(1, $this->publishedReads());
        self::assertCount(1, $this->db->ofKind('batch'));
        self::assertSame([], $this->db->ofKind('single'));
        self::assertSame([], $this->memberChecks());
    }

    /**
     * The viewer watches $pages, all run by one member, each with one recent event.
     *
     * @param list<int>        $pages  newest event first
     * @param array<int, true> $secret
     */
    private function world(array $pages, array $secret): void
    {
        $this->owned   = [self::OWNER => $pages];
        $this->watched = $pages;
        $this->events = $pages;

        $posts = [];
        foreach ($pages as $id) {
            $posts[$id] = \bcc_spl_post($id, self::OWNER);
        }
        $GLOBALS['__bcc_spl']        = ['secret' => $secret, 'posts' => $posts];
        $GLOBALS['__bcc_highlights'] = ['kinds' => []];
    }

    /** @return list<array<string, mixed>> */
    private function highlights(): array
    {
        return (new HighlightsService(null, new ScoreEventRepository()))->getHighlights(self::VIEWER)['items'];
    }

    /** @return list<mixed> */
    private function titles(): array
    {
        return array_column($this->highlights(), 'title');
    }

    /** @return list<string> */
    private function eventReads(): array
    {
        return array_values(array_filter($this->db->queries, static fn (string $sql): bool => str_contains($sql, 'se.page_id IN (')));
    }

    /** @return list<string> */
    private function publishedReads(): array
    {
        return array_values(array_filter($this->db->queries, static fn (string $sql): bool => str_contains($sql, "post_status = 'publish'")));
    }

    /** @return list<string> the per-page member checks, not the page-owner reads */
    private function memberChecks(): array
    {
        return array_values(array_filter($this->db->queries, static fn (string $sql): bool => str_contains($sql, 'pm_page_id = ')));
    }

    /** @return list<mixed> */
    private function answer(string $sql): array
    {
        if (str_contains($sql, 'wp_bcc_page_follows')) {
            if ($this->failWatchRead) {
                $this->db->last_error = 'MySQL server has gone away';
            }

            return array_map(static fn (int $id): object => (object) ['page_id' => (string) $id], $this->watched);
        }
        if (preg_match('/pm_user_id IN \(([\d,]+)\)/', $sql, $m) === 1) {
            $rows = [];
            foreach (explode(',', $m[1]) as $userId) {
                foreach ($this->owned[(int) $userId] ?? [] as $pageId) {
                    $rows[] = ['page_id' => (string) $pageId]; // read as ARRAY_A
                }
            }

            return $rows;
        }
        if (preg_match("/WHERE ID IN \(([\d,]+)\)\s+AND post_type = 'peepso-page'\s+AND post_status = 'publish'/", $sql, $m) === 1) {
            if ($this->failPublishedRead) {
                $this->db->last_error = 'MySQL server has gone away';

                return [];
            }
            $rows = [];
            foreach (array_map('intval', explode(',', $m[1])) as $pageId) {
                $post = $GLOBALS['__bcc_spl']['posts'][$pageId] ?? null;
                if ($post?->post_status === 'publish') {
                    $rows[] = (object) ['ID' => (string) $pageId, 'post_title' => $post->post_title, 'post_name' => $post->post_name];
                }
            }

            return $rows;
        }
        if (preg_match('/se\.page_id IN \(([\d,]+)\)/', $sql, $m) === 1) {
            $asked = array_map('intval', explode(',', $m[1]));
            $rows  = [];
            foreach (array_values(array_intersect($this->events, $asked)) as $pageId) {
                $rows[] = (object) [
                    'page_id'     => (string) $pageId,
                    'page_title'  => 'Page ' . $pageId,
                    'event_type'  => 'endorsement_added',
                    'delta'       => '0.10',
                    'tier_before' => null,
                    'tier_after'  => null,
                ];
            }

            return array_slice($rows, 0, 24);
        }

        self::fail('Unexpected statement: ' . $sql);
    }
}
