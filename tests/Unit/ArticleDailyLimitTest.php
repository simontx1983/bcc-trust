<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\REST\Envelope;
use BCC\Trust\Core\REST\PostsEndpoint;
use BCC\Trust\Core\Security\RateLimiter;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * A member can publish 5 new articles a day. Only the FIRST publication of an
 * article counts: drafts, edits, unpublishing and publishing it again don't.
 *
 * Both routes, the services, the publish hook and the limiter are the real
 * ones; article-daily-limit-stubs.php is the world around them.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ArticleDailyLimitTest extends TestCase
{
    private const AUTHOR = 7;
    private const OTHER  = 8;
    private const DAY    = 86400;

    private int $now;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/article-daily-limit-stubs.php';
        foreach (['PeepSo/PeepSoAddPostGuard', 'PeepSo/PeepSoStatusWriter', 'Security/Throttle'] as $file) {
            require_once CoreSibling::require("src/{$file}.php");
        }
        $GLOBALS['wpdb']      = (object) ['prefix' => 'wp_', 'options' => 'wp_options'];
        $GLOBALS['__bcc_adl'] = [
            'rows' => [], 'meta' => [], 'counters' => [], 'viewer' => self::AUTHOR,
            'fail_update' => false, 'fail_insert' => false, 'unreadable' => false,
            'during_update' => null, 'answer' => null,
        ];
        // Midnight UTC, where the limiter's day starts.
        $this->now = 20000 * self::DAY;
        RateLimiter::setClockForTesting(fn (): int => $this->now);
    }

    protected function tearDown(): void
    {
        RateLimiter::setClockForTesting(null);
        parent::tearDown();
    }

    public function testTheSixthNewArticleIsRefusedAndNothingIsWritten(): void
    {
        $this->publishNew(5);
        $before = $GLOBALS['__bcc_adl']['rows'];

        $this->assertRefused($this->create());

        self::assertEquals($before, $GLOBALS['__bcc_adl']['rows']);
    }

    public function testARefusedDraftStaysADraftWithItsTextAndCanStillBeSaved(): void
    {
        $draft = $this->newDraft();
        $this->publishNew(5);

        $this->assertRefused($this->edit($draft, ['content' => 'New text', 'status' => 'publish']));
        self::assertSame(['draft', 'The body'], $this->article($draft));

        self::assertSame(200, $this->edit($draft, ['content' => 'New text', 'status' => 'draft'])->get_status());
        self::assertSame(['draft', 'New text'], $this->article($draft));
        self::assertSame(200, $this->create('draft')->get_status(), 'a new article can be kept as a draft');
    }

    public function testPublishingADraftCounts(): void
    {
        foreach (range(1, 5) as $ignored) {
            self::assertSame(200, $this->publish($this->newDraft())->get_status());
        }

        $this->assertRefused($this->publish($this->newDraft()));
        $this->assertRefused($this->create());
    }

    public function testDraftsEditsAndPublishingAgainDoNotCount(): void
    {
        $id = $this->publishNew(1);
        foreach (range(1, 6) as $n) {
            $this->newDraft();
            self::assertSame(200, $this->edit($id, ['content' => "Edit {$n}", 'status' => 'publish'])->get_status(), 'an edit');
            self::assertSame(200, $this->edit($id, ['status' => 'draft'])->get_status(), 'unpublished');
            self::assertSame(200, $this->publish($id)->get_status(), 'published again');
        }

        $this->publishNew(4);
        $this->assertRefused($this->create());

        $this->edit($id, ['status' => 'draft']);
        self::assertSame(200, $this->publish($id)->get_status(), 'an old article comes back when the day is full');
        self::assertSame(['publish', 'Edit 6'], $this->article($id));
    }

    public function testEachMemberHasTheirOwnFive(): void
    {
        $this->publishNew(5);
        $GLOBALS['__bcc_adl']['viewer'] = self::OTHER;

        $this->publishNew(5);
        $this->assertRefused($this->create());
    }

    /** @return iterable<string, array{string}> */
    public static function failures(): iterable
    {
        yield 'a new article with a missing teaser' => ['invalid'];
        yield 'a new article that could not be written' => ['fail_insert'];
        yield 'a draft that could not be written' => ['fail_update'];
        yield 'a new group article kept as a draft' => ['kept_as_draft'];
    }

    #[DataProvider('failures')]
    public function testAPublishThatFailsDoesNotCount(string $how): void
    {
        $draft = $this->newDraft();
        foreach (range(1, 6) as $ignored) {
            $this->now += 300;
            if ($how === 'invalid') {
                self::assertSame(400, $this->create('publish', ['excerpt' => ''])->get_status());
            } elseif ($how === 'kept_as_draft') {
                $GLOBALS['__bcc_adl']['answer'] = static fn (): array => ['ok' => true, 'post_id' => 1, 'status' => 'draft'];
                self::assertSame(200, $this->create()->get_status());
            } else {
                $GLOBALS['__bcc_adl'][$how] = true;
                self::assertSame(503, ($how === 'fail_insert' ? $this->create() : $this->publish($draft))->get_status());
            }
            $GLOBALS['__bcc_adl'] = ['fail_insert' => false, 'fail_update' => false, 'answer' => null] + $GLOBALS['__bcc_adl'];
        }

        $this->publishNew(5);
        $this->assertRefused($this->create());
    }

    /** The answer was an error, but readers have the article: it counts. */
    public function testAnArticleThatIsPublishedCountsEvenWhenTheAnswerIsAnError(): void
    {
        $draft = $this->newDraft();
        $GLOBALS['__bcc_adl']['answer'] = static function () use ($draft): array {
            $GLOBALS['__bcc_adl']['rows'][$draft]->post_status = 'publish';

            return ['error' => 'bcc_unavailable', 'message' => 'Could not publish to the group. Try again in a moment.'];
        };
        self::assertSame(503, $this->publish($draft)->get_status());
        $GLOBALS['__bcc_adl']['answer'] = null;

        $this->publishNew(4);
        $this->assertRefused($this->create());
    }

    /** The second request runs while the first is inside its write. */
    public function testTwoPublishesAtTheSameTimeShareTheLastPlace(): void
    {
        $this->publishNew(4);
        $first  = $this->newDraft();
        $second = $this->newDraft();
        $answer = null;
        $GLOBALS['__bcc_adl']['during_update'] = function () use ($second, &$answer): void {
            $answer = $this->publish($second);
        };

        self::assertSame(200, $this->publish($first)->get_status());
        self::assertNotNull($answer);
        $this->assertRefused($answer);
        self::assertSame(['draft', 'The body'], $this->article($second));
    }

    public function testTheWaitItNamesIsExactAndTryingAgainDoesNotMakeItLonger(): void
    {
        $this->publishNew(5);
        $wait = $this->assertRefused($this->create());
        foreach (range(1, 20) as $ignored) {
            self::assertSame($wait, $this->assertRefused($this->create()));
        }

        $this->now += $wait - 1;
        self::assertSame(1, $this->assertRefused($this->create()), 'one second early');
        $this->now += 1;
        self::assertSame(200, $this->create()->get_status());
        $this->assertRefused($this->create());
    }

    /** Five on one day; on the next the places come back one by one, the first after 4 hours 48 minutes. */
    public function testAFullDayOpensAgainOnePlaceAtATime(): void
    {
        $midnight = $this->now;
        $this->publishNew(5);

        foreach (['+23 hours 59 minutes' => 429, '+28 hours 47 minutes' => 429, '+28 hours 48 minutes' => 200, '+33 hours' => 429, '+48 hours' => 200] as $when => $status) {
            $this->now = $midnight + (int) strtotime($when, 0);
            self::assertSame($status, $this->create()->get_status(), $when);
        }
    }

    /** With the day full, someone else's draft still answers as an id that does not exist. */
    public function testSomeoneElsesDraftAnswersLikeAMissingOneWhenTheDayIsFull(): void
    {
        $GLOBALS['__bcc_adl']['viewer'] = self::OTHER;
        $foreign = $this->newDraft();
        $GLOBALS['__bcc_adl']['viewer'] = self::AUTHOR;
        $this->publishNew(5);

        $answer = $this->publish($foreign);
        self::assertSame(404, $answer->get_status());
        self::assertEquals($this->publish(99999)->get_data(), $answer->get_data());
        self::assertSame(['draft', 'The body'], $this->article($foreign));
    }

    public function testNothingIsWrittenOrCountedWhenTheArticlesPastCannotBeRead(): void
    {
        $draft = $this->newDraft();
        $GLOBALS['__bcc_adl']['unreadable'] = true;
        $answer = $this->edit($draft, ['content' => 'New text', 'status' => 'publish']);
        self::assertSame(503, $answer->get_status());
        self::assertSame('bcc_unavailable', $answer->get_data()['error']['code']);
        self::assertSame(['draft', 'The body'], $this->article($draft));

        $GLOBALS['__bcc_adl']['unreadable'] = false;
        $this->publishNew(5);
        $this->assertRefused($this->create());
    }

    // ── Helpers ──────────────────────────────────────────────────────

    /** @return int the last article's id */
    private function publishNew(int $count): int
    {
        $id = 0;
        for ($i = 0; $i < $count; $i++) {
            $this->now += 300; // clear of the "too fast" limit on creating
            $answer = $this->create();
            self::assertSame(200, $answer->get_status(), json_encode($answer->get_data()) ?: '');
            $id = $answer->get_data()['data']['post_id'];
        }

        return $id;
    }

    private function newDraft(): int
    {
        $this->now += 300;
        $answer = $this->create('draft');
        self::assertSame(200, $answer->get_status());

        return $answer->get_data()['data']['post_id'];
    }

    /** @param array<string, mixed> $fields */
    private function create(string $status = 'publish', array $fields = []): \WP_REST_Response
    {
        return $this->endpoint()->create(new \WP_REST_Request($fields + [
            'kind' => 'blog', 'title' => 'A title', 'excerpt' => str_repeat('A teaser. ', 10),
            'content' => 'The body', 'status' => $status,
        ]));
    }

    private function publish(int $id): \WP_REST_Response
    {
        return $this->edit($id, ['status' => 'publish']);
    }

    /** @param array<string, mixed> $fields */
    private function edit(int $id, array $fields): \WP_REST_Response
    {
        $this->now += 5; // clear of the limit on edits

        return $this->endpoint()->updateBlog(new \WP_REST_Request(['id' => $id] + $fields));
    }

    private function endpoint(): PostsEndpoint
    {
        return (new ReflectionClass(PostsEndpoint::class))->newInstanceWithoutConstructor();
    }

    /** @return array{string, string} status and body */
    private function article(int $id): array
    {
        $row = $GLOBALS['__bcc_adl']['rows'][$id];

        return [$row->post_status, $row->post_content];
    }

    /** @return int the wait the answer names, as the site sends it */
    private function assertRefused(\WP_REST_Response $answer): int
    {
        self::assertSame(429, $answer->get_status(), json_encode($answer->get_data()) ?: '');
        $error = Envelope::wrap($answer, new \WP_REST_Server(), new \WP_REST_Request())->get_data()['error'];
        self::assertSame('bcc_rate_limited', $error['code']);
        self::assertSame('You can publish 5 new articles a day. Keep this one as a draft and publish it later.', $error['message']);
        self::assertGreaterThan(0, $error['data']['retry_after_seconds']);

        return $error['data']['retry_after_seconds'];
    }
}
