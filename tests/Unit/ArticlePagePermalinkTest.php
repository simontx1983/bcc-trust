<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Contracts\ActivityReadFailedException;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\REST\FeedEndpoint;
use BCC\Trust\Core\Services\BlogService;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * An article's own page (`GET /feed/{id}` and its short address) carries the
 * full text; nothing else that shows articles does. WHO gets the text is
 * decided in BlogService::articlePageText(), proved on real rows in
 * BlogTabGroupVisibilityIntegrationTest. Here: what the route does with it.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ArticlePagePermalinkTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/feed-permalink-indexable-stubs.php';
        require_once CoreSibling::require('src/Contracts/ActivityReadFailedException.php');

        Plugin::$item        = self::article();
        Plugin::$articleText = self::text('The whole article.', true);
    }

    public function testTheTextJoinsTheSummaryAndReplacesNothingElse(): void
    {
        $data = self::read()->get_data()['data'];

        self::assertSame([
            'title'      => 'How slashing works',
            'excerpt'    => 'Two lines.',
            'full_text'  => 'The whole article.',
            'updated_at' => '2026-12-24T08:00:00Z',
        ], $data['body']);
        self::assertSame('feed_9', $data['id']);
        self::assertSame([[31, 9, '2026-12-22T08:00:00Z']], Plugin::$articleAsked, 'asked once');
    }

    public function testAReaderWhoGetsTheSummaryStillGetsThePage(): void
    {
        Plugin::$articleText = self::text('', false);

        $response = self::read();

        self::assertSame(200, $response->get_status());
        $body = $response->get_data()['data']['body'];
        self::assertSame(['', null, 'Two lines.'], [$body['full_text'], $body['updated_at'], $body['excerpt']]);
    }

    /** @return iterable<string, array{bool, bool, bool}> */
    public static function indexing(): iterable
    {
        yield 'open to everyone, author allows it' => [true, true, true];
        yield 'open to everyone, author opted out' => [true, false, false];
        yield 'not open to everyone' => [false, true, false];
    }

    #[DataProvider('indexing')]
    public function testSearchEnginesNeedAnArticleEveryoneMayRead(bool $open, bool $authorAllows, bool $expected): void
    {
        // The reader has the full text in every case: theirs is not the answer.
        Plugin::$articleText = self::text('The whole article.', $open);
        Plugin::$answer      = $authorAllows;

        self::assertSame($expected, self::read()->get_data()['data']['indexable']);
    }

    /** Refused as a missing post is, so the answer tells nobody it exists. */
    public function testAnArticleNobodyCanPlaceIsAnsweredLikeAMissingPost(): void
    {
        Plugin::$articleText = null;
        $refused             = self::read();

        Plugin::$item = null;
        $missing      = self::read();

        self::assertSame(404, $refused->get_status());
        self::assertEquals($missing->get_data(), $refused->get_data());
    }

    public function testATabReadThatDidNotRunIsTryAgain(): void
    {
        Plugin::$articleFailure = new ActivityReadFailedException('read did not run');

        self::assertSame(503, self::read()->get_status());
    }

    public function testOtherPostsNeverAskAndCarryNoText(): void
    {
        Plugin::$item        = ['post_kind' => 'status', 'body' => ['text' => 'hi']] + self::article();
        Plugin::$articleText = self::text('The whole article.', false);

        $data = self::read()->get_data()['data'];

        self::assertSame(['text' => 'hi'], $data['body']);
        self::assertTrue($data['indexable']);
        self::assertSame([], Plugin::$articleAsked);
    }

    /** A quote shows the article inside it as the feed does: summary only. */
    public function testAQuotedArticleStaysASummary(): void
    {
        Plugin::$item = ['post_kind' => 'status', 'body' => ['text' => 'read this'], 'repost_of' => self::article()] + self::article();

        $data = self::read()->get_data()['data'];

        self::assertArrayNotHasKey('full_text', $data['repost_of']['body']);
        self::assertSame([], Plugin::$articleAsked);
    }

    /**
     * Feeds, group feeds, quotes and notifications build an article through
     * the pipeline, which asks for no text. Only the blog tab, the owner's
     * edit read and this page may.
     */
    public function testOnlyTheBlogServiceAndThisPageHandleFullText(): void
    {
        $callers = [];
        $files   = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
            dirname(__DIR__, 2) . '/app',
            \FilesystemIterator::SKIP_DOTS
        ));
        foreach ($files as $file) {
            $source = $file->getExtension() === 'php' ? (string) file_get_contents($file->getPathname()) : '';
            if (preg_match_all('/->(?:hydrateForPostId\([^)]*\)|articlePageText\()/', $source, $found) > 0) {
                $callers[$file->getFilename()] = $found[0];
            }
        }
        ksort($callers);

        self::assertSame([
            'BlogService.php'           => ['->hydrateForPostId($postId, true)', '->hydrateForPostId($postId, true)'],
            'FeedEndpoint.php'          => ['->articlePageText('],
            'FeedHydrationPipeline.php' => ['->hydrateForPostId($postId, false)'],
        ], $callers);
    }

    /** @return iterable<string, array{string, int}> */
    public static function lengths(): iterable
    {
        yield 'nothing to read' => ['', 0];
        yield 'a picture is not reading' => ['![a rack of servers](https://example.com/x.png)', 0];
        yield 'one word' => ['Hello', 1];
        yield '200 words' => [str_repeat('word ', 200), 1];
        yield '201 words' => [str_repeat('word ', 201), 2];
        yield 'marks are not words' => [str_repeat("- **word** \u{2014} ## \n", 200), 1];
        yield 'a link counts its text, not its address' => [str_repeat('[one two](https://example.com/a) ', 100), 1];
        yield 'letters of any script' => [str_repeat('слово ', 201), 2];
    }

    #[DataProvider('lengths')]
    public function testReadingTimeCountsWords(string $markdown, int $minutes): void
    {
        $method = new \ReflectionMethod(BlogService::class, 'readingMinutes');

        self::assertSame($minutes, $method->invoke(null, $markdown));
    }

    /** It runs for every article in a feed page, so odd text must stay cheap. */
    public function testReadingTimeStaysCheapOnOddText(): void
    {
        $method = new \ReflectionMethod(BlogService::class, 'readingMinutes');
        $start  = hrtime(true);
        foreach (['![', '](', '[', '*', '![a](', '((('] as $piece) {
            $method->invoke(null, str_repeat($piece, 50_000));
        }

        self::assertLessThan(1.0, (hrtime(true) - $start) / 1e9);
    }

    /** @return array{full_text: string, updated_at: ?string, open_to_everyone: bool} */
    private static function text(string $fullText, bool $open): array
    {
        return [
            'full_text'        => $fullText,
            'updated_at'       => $fullText === '' ? null : '2026-12-24T08:00:00Z',
            'open_to_everyone' => $open,
        ];
    }

    /** @return array<string, mixed> */
    private static function article(): array
    {
        return [
            'id'          => 'feed_9',
            'post_kind'   => 'blog_excerpt',
            'external_id' => 31,
            'posted_at'   => '2026-12-22T08:00:00Z',
            'author'      => ['kind' => 'user', 'id' => 42],
            'body'        => ['title' => 'How slashing works', 'excerpt' => 'Two lines.'],
        ];
    }

    private static function read(): \WP_REST_Response
    {
        return (new FeedEndpoint())->feedItem(new \WP_REST_Request(['id' => 9]));
    }
}
