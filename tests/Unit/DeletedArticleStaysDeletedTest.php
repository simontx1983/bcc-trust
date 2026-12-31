<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\REST\PostsEndpoint;
use BCC\Trust\Core\Security\RateLimiter;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * A deleted article stays deleted: `GET /posts/:id` and `PATCH /posts/:id`
 * answer its author exactly as they answer an id that does not exist. So they
 * do in every state but draft and published.
 *
 * Both routes, the services, the publish hook and the limiter are the real
 * ones; article-daily-limit-stubs.php is the world around them.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class DeletedArticleStaysDeletedTest extends TestCase
{
    private const MISSING = 99999;

    private int $now = 20000 * 86400;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/article-daily-limit-stubs.php';
        foreach (['PeepSo/PeepSoAddPostGuard', 'PeepSo/PeepSoStatusWriter', 'Security/Throttle'] as $file) {
            require_once CoreSibling::require("src/{$file}.php");
        }
        $GLOBALS['wpdb']      = (object) ['prefix' => 'wp_', 'options' => 'wp_options'];
        $GLOBALS['__bcc_adl'] = [
            'rows' => [], 'meta' => [], 'counters' => [], 'viewer' => 7,
            'fail_update' => false, 'fail_insert' => false, 'unreadable' => false,
            'during_update' => null, 'answer' => null,
        ];
        RateLimiter::setClockForTesting(fn (): int => $this->now);
    }

    protected function tearDown(): void
    {
        RateLimiter::setClockForTesting(null);
        parent::tearDown();
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function edits(): iterable
    {
        foreach (['publish', 'draft'] as $before) {
            yield "a deleted {$before}: publish it"        => [$before, ['status' => 'publish']];
            yield "a deleted {$before}: make it a draft"   => [$before, ['status' => 'draft']];
            yield "a deleted {$before}: change its text"   => [$before, ['content' => 'New text']];
            yield "a deleted {$before}: change its tags"   => [$before, ['tags' => ['news']]];
            yield "a deleted {$before}: change its group"  => [$before, ['group_id' => 12]];
            yield "a deleted {$before}: a text too short"  => [$before, ['excerpt' => 'Short']];
        }
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('edits')]
    public function testEditingADeletedArticleAnswersLikeAMissingOneAndWritesNothing(string $before, array $fields): void
    {
        $id = $this->article($before);
        $this->delete($id);
        $rows = $this->stored();

        $this->assertSameAnswer($this->edit(self::MISSING, $fields), $this->edit($id, $fields));
        self::assertEquals($rows, $this->stored());
        self::assertSame('trash', $this->stateOf($id));
    }

    #[DataProvider('states')]
    public function testLoadingADeletedArticleAnswersLikeAMissingOne(string $before): void
    {
        $id = $this->article($before);
        self::assertSame(200, $this->load($id)->get_status());

        $this->delete($id);

        $this->assertSameAnswer($this->load(self::MISSING), $this->load($id));
    }

    /** @return iterable<string, array{string}> */
    public static function otherStates(): iterable
    {
        foreach (['trash', 'pending', 'private', 'future', 'auto-draft'] as $state) {
            yield $state => [$state];
        }
    }

    #[DataProvider('otherStates')]
    public function testOnlyADraftOrAPublishedArticleIsTheAuthorsToOpen(string $state): void
    {
        $id = $this->article('publish');
        wp_update_post(['ID' => $id, 'post_status' => $state]);
        $rows = $this->stored();

        $this->assertSameAnswer($this->load(self::MISSING), $this->load($id));
        foreach ([['status' => 'publish'], ['status' => 'draft'], ['content' => 'New text']] as $fields) {
            $this->assertSameAnswer($this->edit(self::MISSING, $fields), $this->edit($id, $fields));
        }
        self::assertEquals($rows, $this->stored());
        self::assertSame($state, $this->stateOf($id));
    }

    /** With the day full, a deleted draft must not answer "5 new articles a day". */
    public function testADeletedDraftAnswersLikeAMissingOneWhenTheDayIsFull(): void
    {
        $id = $this->article('draft');
        $this->delete($id);
        foreach (range(1, 5) as $ignored) {
            $this->article('publish');
        }

        $this->assertSameAnswer($this->edit(self::MISSING, ['status' => 'publish']), $this->edit($id, ['status' => 'publish']));
    }

    /** @return iterable<string, array{string}> */
    public static function states(): iterable
    {
        yield 'a published article' => ['publish'];
        yield 'a draft' => ['draft'];
    }

    #[DataProvider('states')]
    public function testAnArticleThatIsNotDeletedLoadsAndSavesAsBefore(string $state): void
    {
        $id = $this->article($state);

        $loaded = $this->load($id);
        self::assertSame(200, $loaded->get_status());
        self::assertSame($state, $loaded->get_data()['data']['status']);
        self::assertSame('The body', $loaded->get_data()['data']['full_text']);

        self::assertSame(200, $this->edit($id, ['content' => 'New text'])->get_status());
        self::assertSame($state, $this->stateOf($id));
        self::assertSame('New text', $this->load($id)->get_data()['data']['full_text']);

        foreach (['draft', 'publish'] as $next) {
            self::assertSame(200, $this->edit($id, ['status' => $next])->get_status(), $next);
            self::assertSame($next, $this->stateOf($id));
        }
    }

    // ── Helpers ──────────────────────────────────────────────────────

    private function assertSameAnswer(\WP_REST_Response $missing, \WP_REST_Response $answer): void
    {
        self::assertSame(404, $missing->get_status());
        self::assertSame('bcc_not_found', $missing->get_data()['error']['code']);
        self::assertSame(404, $answer->get_status(), json_encode($answer->get_data()) ?: '');
        self::assertSame($missing->get_data(), $answer->get_data());
        self::assertSame($missing->get_headers(), $answer->get_headers());
    }

    private function article(string $status): int
    {
        $this->now += 300; // clear of the "too fast" limit on creating
        $answer = $this->endpoint()->create(new \WP_REST_Request([
            'kind' => 'blog', 'title' => 'A title', 'excerpt' => str_repeat('A teaser. ', 10),
            'content' => 'The body', 'status' => $status,
        ]));
        self::assertSame(200, $answer->get_status(), json_encode($answer->get_data()) ?: '');

        return $answer->get_data()['data']['post_id'];
    }

    /** What wp_trash_post() does to the row, with the plugin's listener on the status change. */
    private function delete(int $id): void
    {
        wp_update_post(['ID' => $id, 'post_status' => 'trash']);
        self::assertSame('trash', $this->stateOf($id));
    }

    private function load(int $id): \WP_REST_Response
    {
        return $this->endpoint()->getBlogForEdit(new \WP_REST_Request(['id' => $id]));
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

    private function stateOf(int $id): string
    {
        return $GLOBALS['__bcc_adl']['rows'][$id]->post_status;
    }

    /** @return array{array<int, \WP_Post>, array<int, array<string, mixed>>} */
    private function stored(): array
    {
        return [array_map(static fn (\WP_Post $row): \WP_Post => clone $row, $GLOBALS['__bcc_adl']['rows']), $GLOBALS['__bcc_adl']['meta']];
    }
}
