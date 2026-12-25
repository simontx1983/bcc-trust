<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Repositories\PeepSoGroupPrivacy;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Core\Repositories\PostMetaRepository;
use BCC\Trust\Core\Admin\CommunitiesTab;
use BCC\Trust\Core\Admin\KindLinks;
use BCC\Trust\Core\Services\GroupContextResolver;
use BCC\Trust\Core\Support\FrontendOrigin;
use BCC\Trust\Core\ValueObjects\GroupType;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Moderation › Communities: what staff see for each kind, and when a read failed. */
#[CoversClass(CommunitiesTab::class)]
#[CoversClass(KindLinks::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CommunitiesTabTest extends TestCase
{
    private \CommunitiesWpdb $wpdb;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/communities-tab-stubs.php';
        require_once CoreSibling::require('src/DB/DB.php');
        require_once CoreSibling::require('src/Repositories/PeepSoGroupRepository.php');
        $GLOBALS['wpdb'] = $this->wpdb = new \CommunitiesWpdb();
        $_GET            = [];

        \CommunitiesWorld::$counts = ['hall' => 14, 'holders' => 1061, 'member' => 25, 'two_kinds' => 2, 'unknown_kind' => 1];
        \CommunitiesWorld::$rows   = [
            self::row(1, 'Cosmos Hall', 'hall'),
            self::row(2, "<b>O'Neil</b> & Co", 'member'),
        ];
        \CommunitiesWorld::$owners         = [1 => 51, 2 => 52];
        \CommunitiesWorld::$handles        = [51 => 'boss', 52 => 'sam-rivets'];
        \CommunitiesWorld::$administrators = [51];
        PostMetaRepository::$answers       = [1 => ['_bcc_chain_tag' => ['7']], 2 => []];
        PeepSoGroupPrivacy::$answers       = [1 => 0, 2 => 0];
    }

    /** @return array<string, string> */
    private static function row(int $id, string $title, string $kind, string $status = 'publish', int $members = 0): array
    {
        return ['id' => (string) $id, 'post_name' => 'c-' . $id, 'post_title' => $title, 'post_status' => $status, 'kind' => $kind, 'member_count' => (string) $members];
    }

    /** @param array<string, mixed> $get */
    private static function html(array $get = []): string
    {
        $_GET = $get;
        ob_start();
        try {
            CommunitiesTab::render();
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    /** @return list<list<string>> the cells of every row, as staff read them */
    private static function cells(string $html): array
    {
        preg_match_all('~<tr>(.*?)</tr>~s', (string) strstr($html, '<tbody>'), $rows);

        return array_map(static function (string $row): array {
            preg_match_all('~<td[^>]*>(.*?)</td>~s', $row, $cells);
            return array_map(static fn (string $cell): string => self::text($cell), $cells[1]);
        }, $rows[1]);
    }

    private static function text(string $html): string
    {
        return trim((string) preg_replace('~\s+~', ' ', html_entity_decode(strip_tags(str_replace('<br>', ' ', $html)), ENT_QUOTES)));
    }

    // ── The rows ────────────────────────────────────────────────────────

    public function testARowPerCommunity(): void
    {
        \CommunitiesWorld::$rows[0]['member_count'] = '1412';
        $html = self::html();

        self::assertSame([
            ['Cosmos Hall /c-1 View on the site | Edit Hall', '[Hall]', 'Cosmos <Hub>', 'BCC', '1,412', '[Published]'],
            ["<b>O'Neil</b> & Co /c-2 View on the site", '[Member community]', '—', '@sam-rivets', '0', '[Published]'],
        ], self::cells($html));
        self::assertStringNotContainsString('<b>O', $html);
        self::assertStringNotContainsString('<Hub>', $html);
        self::assertStringContainsString('href="https://site.test/communities/c-1"', $html);
        self::assertStringContainsString('href="https://site.test/admin/halls?q=Cosmos%20Hall"', $html);
        self::assertStringContainsString('page=bcc-trust-moderation&amp;user_id=52"', $html);
    }

    /** @return array<string, array{array<string, string>, string, string, string}> row, name cell, kind, status */
    public static function rows(): array
    {
        return [
            'NFT holders'              => [self::row(1, 'N', 'holders'), 'N /c-1 View on the site', '[NFT holders]', '[Published]'],
            'validator stakers'        => [self::row(1, 'N', 'delegators'), 'N /c-1 View on the site', '[Validator stakers]', '[Published]'],
            'system'                   => [self::row(1, 'N', 'system'), 'N /c-1 View on the site', '[System]', '[Published]'],
            'two kinds, no page on it' => [self::row(1, 'N', 'two_kinds'), 'N /c-1 Two different kinds are stored.', '[Kind unclear]', '[Published]'],
            'a word nobody knows'      => [self::row(1, 'N', 'unknown_kind'), 'N /c-1 View on the site The stored kind is not known.', '[Kind unclear]', '[Published]'],
            'an archived Hall'         => [self::row(1, 'N', 'hall', 'private'), 'N /c-1', '[Hall]', '[Archived]'],
            'private, but no Hall'     => [self::row(1, 'N', 'member', 'private'), 'N /c-1', '[Member community]', '[Unpublished]'],
            'taken down in PeepSo'     => [self::row(1, 'N', 'member', 'unpublish'), 'N /c-1', '[Member community]', '[Unpublished]'],
            'without a name'           => [self::row(1, '', 'member'), '(No title) /c-1 View on the site', '[Member community]', '[Published]'],
        ];
    }

    /** @param array<string, string> $row */
    #[DataProvider('rows')]
    public function testEachKindAndStatus(array $row, string $name, string $kind, string $status): void
    {
        \CommunitiesWorld::$rows = [$row];
        $cells = self::cells(self::html())[0];

        self::assertSame([$name, $kind, $status], [$cells[0], $cells[1], $cells[5]]);
    }

    public function testASecretCommunityHasNoLinkToTheSite(): void
    {
        PeepSoGroupPrivacy::$answers = [1 => 2, 2 => 0];
        self::assertStringNotContainsString('View', self::cells(self::html())[0][0]);

        PeepSoGroupPrivacy::$failAll = true;
        self::assertStringNotContainsString('View on the site', self::html(), 'unknown counts as secret');
    }

    public function testWithoutAnAddressForTheSiteThereAreNoLinksToIt(): void
    {
        FrontendOrigin::$origin = null;
        self::assertSame('Cosmos Hall /c-1', self::cells(self::html())[0][0]);
    }

    public function testOwners(): void
    {
        \CommunitiesWorld::$rows   = [self::row(1, 'A', 'member'), self::row(2, 'B', 'member'), self::row(3, 'C', 'holders'), self::row(4, 'D', 'hall')];
        \CommunitiesWorld::$owners = [1 => null, 2 => 51, 3 => 51, 4 => 60];

        self::assertSame(['[No owner]', '@boss', 'BCC', 'No handle'], array_column(self::cells(self::html()), 3), "an administrator's own community is theirs");
        self::assertSame([[51, 51, 60]], \CommunitiesWorld::$cached, 'all accounts in one go');
    }

    public function testChains(): void
    {
        PostMetaRepository::$answers = [1 => ['_bcc_chain_tag' => ['0']], 2 => ['_bcc_gate_chain_id' => ['9', '9']]];
        self::assertSame(['—', 'Solana'], array_column(self::cells(self::html()), 2));

        PostMetaRepository::$answers = [1 => ['_bcc_chain_tag' => ['7'], '_bcc_gate_chain_id' => ['9']], 2 => ['_bcc_gate_chain_id' => ['12']]];
        self::assertSame(['Cosmos <Hub>, Solana', '#12'], array_column(self::cells(self::html()), 2), 'two chains, and one that is gone');
    }

    // ── When a read failed ──────────────────────────────────────────────

    /** @return array<string, array{string}> */
    public static function mainReads(): array
    {
        return ['the list' => ['AS member_count'], 'the counts' => ['COUNT(*) AS n']];
    }

    #[DataProvider('mainReads')]
    public function testAListThatCouldNotBeReadIsNotEmpty(string $query): void
    {
        $this->wpdb->failOn = $query;
        $html = self::html();

        self::assertStringContainsString('This list could not be read. Please try again.', $html);
        self::assertStringNotContainsString('No communities found.', $html);
        self::assertStringNotContainsString('<table', $html);
    }

    public function testACellThatCouldNotBeReadSaysSo(): void
    {
        $this->wpdb->failOn = 'AS owner_id';
        PostMetaRepository::$failAll = true;

        foreach (self::cells(self::html()) as $cells) {
            self::assertSame(['[Could not be read]', '[Could not be read]'], [$cells[2], $cells[3]]);
        }
    }

    public function testNothingFound(): void
    {
        \CommunitiesWorld::$rows = \CommunitiesWorld::$counts = \CommunitiesWorld::$owners = [];
        self::assertSame([['No communities found.']], self::cells(self::html(['s' => 'nobody'])));
    }

    // ── Links, search and pages ─────────────────────────────────────────

    public function testTheLinksAndTheirNumbers(): void
    {
        $html = self::html();
        self::assertStringContainsString(
            'All (1,103) | Halls (14) | NFT holders (1,061) | Validator stakers (0) | Member communities (25) | Kind unclear (3)',
            self::text((string) strstr($html, '</ul>', true))
        );
        self::assertStringContainsString('class="current" aria-current="page">All', $html);

        \CommunitiesWorld::$counts['system'] = 1;
        self::assertStringContainsString('System (1) |', self::text(self::html()));
        \CommunitiesWorld::$counts['system'] = 0;
        self::assertStringContainsString('System (0) |', self::text(self::html(['kind' => 'system'])), 'the one being looked at stays');

        $this->wpdb->failOn = 'COUNT(*) AS n';
        self::assertStringContainsString('All | Halls | NFT holders | Validator stakers | Member communities | System | Kind unclear', self::text(self::html()), 'no number for a count that could not be read');
    }

    /** @return array<string, array{array<string, mixed>, string, string, string}> address, in the list's query, not in it, the pages */
    public static function lists(): array
    {
        return [
            'everything'     => [[], 'LIMIT 30 OFFSET 0', 'END IN (', '[page 1 of 37 at https://bcc.test/wp-admin/admin.php?page=bcc-trust-moderation&tab=communities&paged=%#%]'],
            'one kind'       => [['kind' => 'holders', 'paged' => '3'], "IN ('holders')", 'post_title LIKE', '[page 3 of 36 at https://bcc.test/wp-admin/admin.php?page=bcc-trust-moderation&tab=communities&kind=holders&paged=%#%]'],
            'both unclear'   => [['kind' => 'unclear'], "IN ('two_kinds','unknown_kind')", 'post_title LIKE', ''],
            'a search'       => [['s' => "O\\'Neil"], "post_title LIKE '%O\\'Neil%'", 'END IN (', '&s=O%27Neil&paged=%#%]'],
            'a kind nobody knows' => [['kind' => "x' OR 1"], 'LIMIT 30 OFFSET 0', 'END IN (', '[page 1 of 37 at https://bcc.test/wp-admin/admin.php?page=bcc-trust-moderation&tab=communities&paged=%#%]'],
            'a page below one' => [['paged' => '-4'], 'LIMIT 30 OFFSET 0', 'END IN (', '[page 1 of 37'],
            'lists instead of words' => [['kind' => ['hall'], 's' => ['x'], 'paged' => ['2']], 'LIMIT 30 OFFSET 0', 'post_title LIKE', '[page 1 of 37'],
        ];
    }

    /** @param array<string, mixed> $get */
    #[DataProvider('lists')]
    public function testTheListThatIsAsked(array $get, string $has, string $hasNot, string $pages): void
    {
        $html = self::html($get);
        $list = array_values(array_filter($this->wpdb->log, static fn (string $sql): bool => str_contains($sql, 'AS member_count')));

        self::assertCount(1, $list);
        $counts = array_filter($this->wpdb->log, static fn (string $sql): bool => str_contains($sql, 'COUNT(*) AS n') && str_contains($sql, 'post_title LIKE'));
        self::assertCount(is_string($get['s'] ?? null) ? 1 : 0, $counts, 'the numbers are those of the search');
        self::assertStringContainsString($has, $list[0]);
        self::assertStringNotContainsString($hasNot, $list[0]);
        $pages === '' ? self::assertStringNotContainsString('[page', $html) : self::assertStringContainsString($pages, $html);
    }

    public function testTheSearchBoxKeepsTheKind(): void
    {
        $html = self::html(['kind' => 'member', 's' => '"x']);
        self::assertStringContainsString('name="kind" value="member"', $html);
        self::assertStringContainsString('name="s" value="&quot;x"', $html);
        self::assertStringNotContainsString('name="kind"', self::html());
    }

    /** Whatever the number of rows, the reads stay the same. */
    public function testTheNumberOfReadsDoesNotGrow(): void
    {
        $reads = [];
        foreach ([2, 30] as $n) {
            \CommunitiesWorld::$rows   = array_map(static fn (int $id): array => self::row($id, 'C ' . $id, 'member'), range(1, $n));
            \CommunitiesWorld::$owners = array_fill_keys(range(1, $n), 52);
            $this->wpdb->log = PostMetaRepository::$calls = PeepSoGroupPrivacy::$batchCalls = [];
            self::html();
            $reads[] = [count($this->wpdb->log), count(PostMetaRepository::$calls), count(PeepSoGroupPrivacy::$batchCalls)];
        }

        self::assertSame($reads[0], $reads[1]);
        self::assertSame([5, 1, 1], $reads[1]);

        PostMetaRepository::$answers = [];
        $this->wpdb->log             = [];
        self::html();
        self::assertCount(4, $this->wpdb->log, 'without a chain on any row, the chains are not read');
    }

    // ── Who may see it ──────────────────────────────────────────────────

    /** Through the screen's own door, as WordPress opens it. */
    private static function screen(): string
    {
        require_once dirname(__DIR__, 2) . '/includes/admin/moderation.php';
        $_GET = ['page' => 'bcc-trust-moderation', 'tab' => 'communities'];
        ob_start();
        try {
            bcc_trust_render_moderation();
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    public function testAnAdministratorOpensTheTab(): void
    {
        \CommunitiesWorld::$rights = ['manage_options'];
        $html = self::screen();

        self::assertStringContainsString('Cosmos Hall', $html);
        self::assertMatchesRegularExpression('~nav-tab-active">Communities</a>~', $html);
        self::assertSame(1, substr_count($html, 'nav-tab-active'));
    }

    /** Secret and unpublished communities are in the list. */
    public function testNobodyElseSeesOrReadsAnything(): void
    {
        \CommunitiesWorld::$rights = ['read', 'edit_users', 'edit_posts', 'list_users'];
        try {
            self::screen();
            self::fail('the screen opened');
        } catch (\CommunitiesStop) {
            self::assertSame([], $this->wpdb->log, 'nothing was read');
        }
    }

    /** bcc-core lists the words, the resolver gives them their meaning. */
    public function testBothPluginsKnowTheSameKinds(): void
    {
        $resolve = (new \ReflectionMethod(GroupContextResolver::class, 'resolveType'));
        $types   = array_map(
            static fn (string $word): GroupType => $resolve->invoke(new GroupContextResolver(), $word),
            PeepSoGroupRepository::COMMUNITY_STORED_KINDS
        );
        $names = array_column($types, 'value');
        sort($names);
        $all = array_values(array_diff(array_column(GroupType::cases(), 'value'), [GroupType::User->value]));
        sort($all);

        self::assertSame($all, $names, 'each kind but the member community has its word');
    }
}
