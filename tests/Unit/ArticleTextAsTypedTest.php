<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\BlogChainTagRepository;
use BCC\Trust\Core\Repositories\HiddenActivityRepository;
use BCC\Trust\Core\Services\BlogService;
use BCC\Trust\Core\Services\ModerationQueueService;
use BCC\Trust\Core\Services\PostsService;
use BCC\Trust\Tests\Support\CoreSibling;
use BCC\Trust\Tests\Support\PostGroupFactsWpdb;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * An article comes back exactly as its author typed it, and what is stored
 * holds no HTML. Written and read through the real services, with bcc-core's
 * real writer; the world is article-text-as-typed-stubs.php.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ArticleTextAsTypedTest extends TestCase
{
    private const AUTHOR = 7;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/article-text-as-typed-stubs.php';
        require_once __DIR__ . '/../Support/PostGroupFactsWpdb.php';
        foreach (['PeepSo/PeepSoAddPostGuard', 'PeepSo/PeepSoStatusWriter', 'Feed/FeedItemNormalizer'] as $file) {
            require_once CoreSibling::require("src/{$file}.php");
        }
        $GLOBALS['__bcc_rows'] = [];
        $GLOBALS['__bcc_meta'] = [];
        $GLOBALS['wpdb']       = new PostGroupFactsWpdb(static fn (int $postId, string $key): string => '');
    }

    /** @return iterable<string, array{string}> */
    public static function texts(): iterable
    {
        yield 'less and more' => ['5 < 6 and 7 > 3'];
        yield 'a lone less' => ['fees are < 5% today'];
        yield 'a heart' => ["I <3 this chain.\n\n> a quote\n\nEnd"];
        yield 'less before a letter' => ['if a<b then stop. More text here'];
        yield 'an address' => ['Mail <me@example.com> now'];
        yield 'a link' => ['See <https://example.com/a?b=1&c=2> now'];
        yield 'code in a line' => ['Use `a < b && c > d` and the `<div>` and `<script>` tags'];
        yield 'a loop' => ["```js\nfor (let i = 0; i < n; i++) { if (x > 1) y(\"\\n\"); }\n```"];
        yield 'an HTML sample' => ["```html\n<div class=\"a\" onclick=\"x()\"><script>alert(1)</script></div>\n```"];
        yield 'a PHP sample' => ["```php\n<?php echo 1; ?>\n```"];
        yield 'a generic type' => ['A Map<string, int> value'];
        yield 'a placeholder' => ['`cli --key <your-key> < in.txt > out.txt`'];
        yield 'arrows' => ['a -> b, a => b, <- c'];
        yield 'an ampersand' => ['AT&T'];
        yield 'entities typed as text' => ['write &lt;b&gt;, &amp;lt; or &#60; for a bracket'];
        yield 'allowed HTML' => ['<b>bold</b> <a href="https://example.com">x</a> <!-- note -->'];
        yield 'a mention' => ['Thanks @peepso_user_42(R&D Jane) for this'];
    }

    #[DataProvider('texts')]
    public function testItComesBackAsTypedAndASecondSaveChangesNothing(string $typed): void
    {
        $id = $this->create($typed);
        self::assertSame($this->asTyped($typed), $this->opened($id), 'after creating');
        $first = $this->stored($id);

        $this->saveAsOpened($id);
        self::assertSame($first, $this->stored($id), 'opened and saved again');

        $this->saveAsOpened($id, ' More.');
        $opened = $this->opened($id);
        self::assertSame($this->excerpt($typed) . ' More.', $opened['excerpt'], 'after an edit');
        self::assertSame($typed . ' More.', $opened['full_text']);
        self::assertSame(self::title($typed) . ' More.', $opened['title']);
    }

    /** The guard that lets the API answer with plain text: nothing in the database can be read as a tag. */
    #[DataProvider('texts')]
    public function testWhatIsStoredHoldsNoTagAlsoAfterOneDecode(string $typed): void
    {
        $id = $this->create($typed);
        $this->saveAsOpened($id, ' More.');

        foreach ($this->stored($id) as $field => $stored) {
            self::assertDoesNotMatchRegularExpression('/[<>]/', $stored, $field);
            self::assertDoesNotMatchRegularExpression('/[<>]/', html_entity_decode($stored, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $field);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function titlesWithAPercentSign(): iterable
    {
        yield 'before letters' => ['a 5%fee'];
        yield 'before digits' => ['Up 20%20 today'];
        yield 'capitals' => ['100%FAir'];
        yield 'one inside another' => ['50%2%200 off'];
        yield 'two in a row' => ['5%%ab'];
        yield 'an address' => ['read example.com/a%2Fb'];
        yield 'with a bracket and an ampersand' => ['5%ab < 6%cd & 7%'];
        yield 'an entity typed as text' => ['write &#37;ab or &amp;#37;ab'];
        yield 'an ordinary percentage' => ['100% sure, 5 % and 7%'];
    }

    /** WordPress's one-line cleaning takes out "%" with two characters of 0-9 and a-f behind it. */
    #[DataProvider('titlesWithAPercentSign')]
    public function testATitleKeepsItsPercentSigns(string $title): void
    {
        $made = $this->posts()->createBlog(self::AUTHOR, $this->excerpt('x'), 'text', $title, status: 'draft');
        self::assertTrue($made['ok'] ?? false);
        $id = (int) $made['post_id'];
        self::assertSame($title, $this->opened($id)['title'], 'after creating');
        $first = $this->stored($id);

        $this->saveAsOpened($id);
        self::assertSame($first, $this->stored($id), 'opened and saved again');

        self::assertTrue($this->edit($id, $title . '!', null, null)['ok'] ?? false);
        self::assertSame($title . '!', $this->opened($id)['title'], 'after an edit');
    }

    /** The common case stays readable in the database. */
    public function testAnOrdinaryPercentageInATitleIsStoredAsItIs(): void
    {
        $made = $this->posts()->createBlog(self::AUTHOR, $this->excerpt('x'), 'text', '100% sure, 5 % and 7%', status: 'draft');

        self::assertSame('100% sure, 5 % and 7%', $this->stored((int) $made['post_id'])['title']);
    }

    /** Control: the cleaning alone changes these texts, so the tests above can fail. */
    public function testTheCleaningAloneChangesThem(): void
    {
        foreach (self::texts() as $name => [$typed]) {
            if ($name !== 'entities typed as text' && $name !== 'allowed HTML') {
                self::assertNotSame($typed, wp_kses_post($typed), $name);
            }
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function savedBefore(): iterable
    {
        yield 'a quote' => ["&gt; quoted\n\nEnd", "> quoted\n\nEnd"];
        yield 'an ampersand' => ['AT&amp;T and `a &amp;&amp; b`', 'AT&T and `a && b`'];
        yield 'a less' => ['5 &lt; 6', '5 < 6'];
        yield 'allowed HTML' => ['<b>bold</b>', '<b>bold</b>'];
        yield 'a quote sign typed as an entity' => ['say &quot;hi&quot; &#039;x&#039;', 'say &quot;hi&quot; &#039;x&#039;'];
        yield 'nothing special' => ['Plain words.', 'Plain words.'];
    }

    #[DataProvider('savedBefore')]
    public function testAnArticleSavedBeforeReadsRight(string $stored, string $shown): void
    {
        $id = $this->create('x');
        $GLOBALS['__bcc_rows'][$id]->post_content = $stored;
        $GLOBALS['__bcc_rows'][$id]->post_excerpt = $stored;
        $GLOBALS['__bcc_rows'][$id]->post_title   = $stored;

        self::assertSame(['title' => $shown, 'excerpt' => $shown, 'full_text' => $shown], $this->opened($id));
    }

    public function testEveryOtherReaderGetsTheTextAsTyped(): void
    {
        $typed = 'if a<b && b>c then stop';
        $id    = $this->create($typed);

        $page = $this->blogs()->articlePageText($id, 9, '2026-12-22T08:00:00Z');
        self::assertSame($typed, $page['full_text'] ?? null, 'its own page');

        $card = $this->blogs()->hydrateForPostId($id, false);
        self::assertSame(
            [self::title($typed), $this->excerpt($typed), ''],
            [$card['title'], $card['excerpt'], $card['full_text']],
            'a feed card'
        );

        self::assertSame($this->excerpt($typed), $this->reported('blog', $id), 'the moderation queue');
        $GLOBALS['__bcc_rows'][$id]->post_excerpt = '';
        self::assertSame($typed, $this->reported('blog', $id), 'the moderation queue without a summary');
    }

    /** Only an article is stored this way. */
    public function testAStatusPostInTheModerationQueueIsLeftAlone(): void
    {
        $id = $this->create('x');
        $GLOBALS['__bcc_rows'][$id]->post_excerpt = 'a &amp;lt; b';

        self::assertSame('a &amp;lt; b', $this->reported('1', $id));
    }

    /** 200 words are one minute; counted on the coded text, each "<" would be a word too. */
    public function testReadingTimeCountsWhatWasTyped(): void
    {
        $id = $this->create('x');
        $this->edit($id, null, null, str_repeat('a < ', 200));

        self::assertSame(1, $this->blogs()->hydrateForPostId($id, false)['reading_minutes']);
    }

    /** The limits count what the author typed, not the longer stored form. */
    public function testTheLimitsCountWhatWasTyped(): void
    {
        $title   = str_repeat('<', PostsService::BLOG_TITLE_MAX_LENGTH);
        $excerpt = str_repeat('&', PostsService::BLOG_EXCERPT_MAX_LENGTH);
        $body    = str_repeat('>', PostsService::BLOG_FULL_TEXT_MAX_LENGTH);

        $made = $this->posts()->createBlog(self::AUTHOR, $excerpt, $body, $title, status: 'draft');
        self::assertTrue($made['ok'] ?? false);
        $id = (int) $made['post_id'];
        self::assertSame(['title' => $title, 'excerpt' => $excerpt, 'full_text' => $body], $this->opened($id));
        self::assertTrue($this->edit($id, $title, $excerpt, $body)['ok'] ?? false);

        self::assertSame('bcc_invalid_request', $this->posts()->createBlog(self::AUTHOR, $excerpt, $body, $title . '<', status: 'draft')['error'] ?? null);
        self::assertSame('bcc_invalid_request', $this->edit($id, $title . '<', null, null)['error'] ?? null);
    }

    // ── Fixtures ─────────────────────────────────────────────────────────

    private function posts(): PostsService
    {
        $service = (new \ReflectionClass(PostsService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(PostsService::class, 'blogChainTagRepository'))->setValue($service, new BlogChainTagRepository());

        return $service;
    }

    private function blogs(): BlogService
    {
        return new BlogService(
            (new \ReflectionClass(HiddenActivityRepository::class))->newInstanceWithoutConstructor(),
            new BlogChainTagRepository()
        );
    }

    /** A title is one line. */
    private static function title(string $typed): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $typed));
    }

    /** Long enough to be one. */
    private function excerpt(string $typed): string
    {
        return $typed . str_repeat(' and so on', 8);
    }

    /** @return array{title: string, excerpt: string, full_text: string} */
    private function asTyped(string $typed): array
    {
        return ['title' => self::title($typed), 'excerpt' => $this->excerpt($typed), 'full_text' => trim($typed)];
    }

    private function create(string $typed): int
    {
        $made = $this->posts()->createBlog(self::AUTHOR, $this->excerpt($typed), $typed, substr($typed, 0, 120), status: 'draft');
        self::assertTrue($made['ok'] ?? false, (string) ($made['message'] ?? ''));

        return (int) $made['post_id'];
    }

    /** @return array{title: string, excerpt: string, full_text: string} what the editor shows */
    private function opened(int $id): array
    {
        $blog = $this->blogs()->getBlogForEdit($id, self::AUTHOR);
        self::assertArrayNotHasKey('error', $blog);

        return ['title' => $blog['title'], 'excerpt' => $blog['excerpt'], 'full_text' => $blog['full_text']];
    }

    private function saveAsOpened(int $id, string $added = ''): void
    {
        $blog = $this->opened($id);
        self::assertTrue($this->edit($id, $blog['title'] . $added, $blog['excerpt'] . $added, $blog['full_text'] . $added)['ok'] ?? false);
    }

    /** @return array<string, mixed> */
    private function edit(int $id, ?string $title, ?string $excerpt, ?string $content): array
    {
        return $this->posts()->updateBlog($id, self::AUTHOR, $title, $excerpt, $content, null, null, null, ['__noop__' => true], null, null);
    }

    /** @return array{title: string, excerpt: string, full_text: string} */
    private function stored(int $id): array
    {
        $row = $GLOBALS['__bcc_rows'][$id];

        return ['title' => $row->post_title, 'excerpt' => $row->post_excerpt, 'full_text' => $row->post_content];
    }

    private function reported(string $module, int $id): string
    {
        $target = (new \ReflectionMethod(ModerationQueueService::class, 'shapeTarget'))->invoke(
            null,
            (object) ['target_kind' => 'feed_item', 'target_id' => 9],
            (object) ['act_module_id' => $module, 'act_external_id' => $id, 'act_user_id' => self::AUTHOR]
        );

        return (string) $target['preview'];
    }
}
