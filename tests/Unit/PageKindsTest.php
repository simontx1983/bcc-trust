<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Support\PageTypeMap;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Moderation › Pages: the kind of each page, and the links that narrow the list to one. */
#[CoversNothing]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PageKindsTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/communities-tab-stubs.php';
        require_once dirname(__DIR__, 2) . '/includes/admin/moderation-pages.php';
        $GLOBALS['wpdb'] = new \CommunitiesWpdb(); // for esc_like()
        Plugin::$pages = new class {
            /** @var array<string, int>|null */
            public ?array $counts = ['validator' => 1200, '' => 3, 'nft' => 2];
            public ?bool $flags = true;
            public ?int $total = 0;
            /** @var list<object>|null */
            public ?array $rows = [];
            public string $where = '';
            /** @var list<mixed> */
            public array $params = [];

            public function pageFlagsTableExists(): ?bool
            {
                return $this->flags;
            }

            /** @return array<string, int>|null */
            public function getPageKindCounts(): ?array
            {
                return $this->counts;
            }

            /** @param list<mixed> $params */
            public function getPageListCount(string $where, array $params, bool $flags): ?int
            {
                [$this->where, $this->params] = [$where, $params];
                return $this->total;
            }

            /** @return list<object>|null */
            public function getPageListData(string $where, mixed ...$rest): ?array
            {
                TestCase::assertSame([$this->where, $this->params], [$where, $rest[0]], 'the list and its number ask the same');
                return $this->rows;
            }
        };
    }

    /** @param array<string, mixed> $get */
    private static function html(array $get = []): string
    {
        $_GET = $get;
        ob_start();
        try {
            bcc_trust_render_page_list();
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    private static function links(string $html): string
    {
        return trim((string) preg_replace('~\s+~', ' ', strip_tags((string) strstr($html, '</ul>', true))));
    }

    public function testTheLinks(): void
    {
        self::assertSame('All (1,205) | Validators (1,200) | Projects (0) | NFT collections (2) | No kind stored (3)', self::links(self::html()));

        Plugin::$pages->counts['dao'] = 4;
        self::assertStringEndsWith('| Kind unclear (4)', self::links(self::html()));

        Plugin::$pages->counts = null;
        self::assertStringStartsWith('All | Validators | Projects', self::links(self::html()), 'no number for a count that could not be read');
    }

    public function testTheWordForEachKind(): void
    {
        self::assertSame(
            ['[Validator]', '[Project]', '[NFT collection]', '[No kind stored]', '[Kind unclear]'],
            array_map('bcc_trust_page_kind_badge', ['validator', 'builder', 'nft', '', 'dao'])
        );
        self::assertEqualsCanonicalizing([...array_keys(PageTypeMap::PAGE_TYPE_TO_KIND), ''], array_keys(BCC_TRUST_PAGE_KINDS), 'every kind the site knows');
    }

    public function testSortingAndClearKeepTheKind(): void
    {
        $html = self::html(['kind' => 'nft', 'filter' => 'no_votes']);
        preg_match_all('~<a href="([^"]*)"[^>]*>(Score|Votes|Endorse|Flags|Updated|Clear)~', $html, $links, PREG_SET_ORDER);

        self::assertCount(6, $links);
        foreach ($links as [, $url, $label]) {
            self::assertMatchesRegularExpression('~&(amp;|#038;)?kind=nft\b~', $url, $label);
        }
    }

    /** @return array<string, array{array<string, mixed>, string, list<mixed>, string}> address, condition, values, kind that stays in the form */
    public static function lists(): array
    {
        return [
            'everything'          => [[], '1=1', [], ''],
            'validators'          => [['kind' => 'validator'], '1=1 AND page_kind = %s', ['validator'], 'validator'],
            'without a kind'      => [['kind' => 'none'], '1=1 AND page_kind = %s', [''], 'none'],
            'a word nobody knows' => [['kind' => 'unclear'], '1=1 AND page_kind NOT IN (%s,%s,%s,%s)', ['validator', 'builder', 'nft', ''], 'unclear'],
            'with a filter'       => [['kind' => 'nft', 'filter' => 'no_votes'], '1=1 AND vote_count = 0 AND page_kind = %s', ['nft'], 'nft'],
            'not a kind'          => [['kind' => 'dao'], '1=1', [], ''],
            'an empty kind'       => [['kind' => ''], '1=1', [], ''],
            "an apostrophe"       => [['s' => "O\\'Neil"], '1=1 AND post_title LIKE %s', ["%O'Neil%"], ''],
            'a number'            => [['s' => '51'], '1=1 AND (post_title LIKE %s OR owner_id = %d)', ['%51%', 51], ''],
            'a word with a number' => [['s' => '51st', 'kind' => 'nft'], '1=1 AND post_title LIKE %s AND page_kind = %s', ['%51st%', 'nft'], 'nft'],
        ];
    }

    public function testNoPagesIsSaidOnlyWhenThereAreNone(): void
    {
        $html = self::html();
        self::assertStringContainsString('No pages found.', $html);
        self::assertStringNotContainsString('could not be read', $html);
    }

    /** @return array<string, array{string}> */
    public static function unread(): array
    {
        return ['the list' => ['rows'], 'its number' => ['total'], 'whether there are flags' => ['flags']];
    }

    #[DataProvider('unread')]
    public function testAListThatCouldNotBeReadSaysSo(string $what): void
    {
        Plugin::$pages->$what = null;
        $html = self::html(['kind' => 'nft']);

        self::assertStringContainsString('The page list could not be read.', $html);
        self::assertStringNotContainsString('No pages found.', $html);
        self::assertStringContainsString('name="kind" value="nft"', $html, 'links, filter and search stay');
    }

    /**
     * @param array<string, mixed> $get
     * @param list<mixed>          $params
     */
    #[DataProvider('lists')]
    public function testTheListIsNarrowed(array $get, string $where, array $params, string $kept): void
    {
        $html = self::html($get);

        self::assertSame([$where, $params], [Plugin::$pages->where, Plugin::$pages->params]);
        self::assertSame($kept !== '' ? 1 : 0, substr_count($html, 'type="hidden" name="kind" value="' . $kept . '"'));
        self::assertSame(1, substr_count($html, 'aria-current="page"'));
    }
}
