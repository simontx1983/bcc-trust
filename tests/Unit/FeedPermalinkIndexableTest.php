<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Contracts\ActivityReadFailedException;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\REST\FeedEndpoint;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * `GET /feed/{id}` says whether a search engine may index the post's page
 * (F-518): a member's post follows its author by the profile's own rule, a
 * page post names no member, and anything untrustworthy is "no".
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FeedPermalinkIndexableTest extends TestCase
{
    private const AUTHOR = 42;
    private const QUOTED = 77;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/feed-permalink-indexable-stubs.php';
        require_once CoreSibling::require('src/Contracts/ActivityReadFailedException.php');
    }

    public function testAMembersPostFollowsItsAuthor(): void
    {
        foreach ([true, false] as $answer) {
            Plugin::$item   = self::memberPost();
            Plugin::$answer = $answer;
            Plugin::$asked  = [];

            $data = self::read()->get_data()['data'];

            self::assertSame($answer, $data['indexable']);
            self::assertSame([self::AUTHOR], Plugin::$asked, 'asked once, about the author');
        }
    }

    public function testTheAnswerDoesNotDependOnWhoAsks(): void
    {
        Plugin::$item   = self::memberPost();
        Plugin::$answer = false;

        foreach ([0, self::AUTHOR, 7] as $viewerId) {
            $GLOBALS['__bcc_current_user'] = $viewerId;

            self::assertFalse(self::read()->get_data()['data']['indexable'], "viewer {$viewerId}");
        }
    }

    /** @return iterable<string, array{list<int>, bool}> */
    public static function quoteOptOuts(): iterable
    {
        yield 'neither opted out' => [[], true];
        yield 'the quoter opted out' => [[self::AUTHOR], false];
        yield 'the quoted author opted out' => [[self::QUOTED], false];
        yield 'both opted out' => [[self::AUTHOR, self::QUOTED], false];
    }

    /** @param list<int> $optedOut */
    #[DataProvider('quoteOptOuts')]
    public function testAQuoteNeedsBothItsAuthorAndTheOriginalsAuthor(array $optedOut, bool $expected): void
    {
        Plugin::$item     = self::memberPost() + ['repost_of' => ['id' => 'feed_3', 'author' => ['id' => self::QUOTED]]];
        Plugin::$optedOut = $optedOut;

        self::assertSame($expected, self::read()->get_data()['data']['indexable']);
    }

    public function testAQuoteOfAPagePostFollowsTheQuoterAlone(): void
    {
        Plugin::$item = self::memberPost() + ['repost_of' => ['id' => 'feed_3', 'author_kind' => 'page']];

        self::assertTrue(self::read()->get_data()['data']['indexable']);
        self::assertSame([self::AUTHOR], Plugin::$asked);
    }

    public function testAnEmbeddedPostWithNoUsableAuthorIsNotIndexable(): void
    {
        Plugin::$item = self::memberPost() + ['repost_of' => ['id' => 'feed_3']];

        self::assertFalse(self::read()->get_data()['data']['indexable']);
    }

    public function testAPostShowingNoOriginalFollowsItsAuthor(): void
    {
        Plugin::$item = self::memberPost() + ['repost_of' => null, 'repost_of_unavailable' => true];

        self::assertTrue(self::read()->get_data()['data']['indexable']);
        self::assertSame([self::AUTHOR], Plugin::$asked);
    }

    public function testAPagePostAsksAboutNoMember(): void
    {
        Plugin::$item   = ['id' => 'feed_9', 'author_kind' => 'page', 'page' => ['id' => 3101]];
        Plugin::$answer = false;

        self::assertTrue(self::read()->get_data()['data']['indexable']);
        self::assertSame([], Plugin::$asked, 'a page id is never treated as a member id');
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function itemsWithNoUsableAuthor(): iterable
    {
        yield 'no author block' => [['id' => 'feed_9']];
        yield 'an author that is not a block' => [['id' => 'feed_9', 'author' => 'someone']];
        yield 'no id' => [['id' => 'feed_9', 'author' => ['handle' => 'x']]];
        yield 'a non-integer id' => [['id' => 'feed_9', 'author' => ['id' => '42']]];
    }

    /** @param array<string, mixed> $item */
    #[DataProvider('itemsWithNoUsableAuthor')]
    public function testAnItemWithNoUsableAuthorIsNotIndexable(array $item): void
    {
        Plugin::$item   = $item;
        Plugin::$answer = true;

        self::assertFalse(self::read()->get_data()['data']['indexable']);
        self::assertSame([], Plugin::$asked);
    }

    public function testTheShortcodeAndIdRoutesShareOneAnswer(): void
    {
        // The shortcode route resolves a code, then answers through the same
        // private method; its own resolving is covered elsewhere.
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Domain/Core/REST/FeedEndpoint.php');

        self::assertSame(1, substr_count($source, "\$item['indexable'] ="), 'set in one place');
        self::assertSame(2, substr_count($source, '$this->respondWithFeedItem('), 'both permalink routes go through it');
    }

    public function testAMissingOrUnreadablePostCarriesNoAnswer(): void
    {
        Plugin::$item = null;
        $missing      = self::read();

        Plugin::$readFailure = new ActivityReadFailedException('read did not run');
        $unreadable          = self::read();

        self::assertSame(404, $missing->get_status());
        self::assertSame(503, $unreadable->get_status());
        foreach ([$missing, $unreadable] as $response) {
            self::assertArrayNotHasKey('data', $response->get_data());
        }
        self::assertSame([], Plugin::$asked);
    }

    /** @return array<string, mixed> */
    private static function memberPost(): array
    {
        return ['id' => 'feed_9', 'author' => ['kind' => 'user', 'id' => self::AUTHOR]];
    }

    private static function read(): \WP_REST_Response
    {
        return (new FeedEndpoint())->feedItem(new \WP_REST_Request(['id' => 9]));
    }
}
