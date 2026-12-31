<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\REST\PostsEndpoint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Editing an article (PATCH /posts/{id}) has a limit of its own per account:
 * 20 a minute and 120 an hour, asked before any work. The real handler and
 * the real numbers; the throttle is a recording stand-in.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ArticleEditRateLimitTest extends TestCase
{
    private const MINUTE = ['blog_edit', 20, 60, 'blog_edit:7'];
    private const HOUR   = ['blog_edit_hourly', 120, 3600, 'blog_edit_hourly:7'];

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/suspension-gate-stubs.php';
        require_once dirname(__DIR__, 2) . '/includes/config/limits.php';
        $GLOBALS['__bcc_susp_fixture'] = [
            'user_id'           => 7,
            'suspended'         => false,
            'user_meta'         => [],
            'bypass_args'       => [],
            'throttled'         => false,
            'throttled_actions' => [],
            'throttle_calls'    => [],
        ];
    }

    /** @return array<string, array{string, list<array{string, int, int, string}>, string}> */
    public static function refusals(): array
    {
        return [
            'too many this minute' => ['blog_edit', [self::MINUTE], 'You are saving very often. Please try again in a moment.'],
            'too many this hour'   => ['blog_edit_hourly', [self::MINUTE, self::HOUR], 'You have saved very often in the last hour. Please try again later.'],
        ];
    }

    /** @param list<array{string, int, int, string}> $asked */
    #[DataProvider('refusals')]
    public function testAnEditOverALimitAnswers429BeforeAnyWork(string $denied, array $asked, string $message): void
    {
        $GLOBALS['__bcc_susp_fixture']['throttled_actions'] = [$denied];

        $res = $this->edit();

        self::assertSame(429, $res->get_status());
        self::assertSame('bcc_rate_limited', $res->get_data()['error']['code'] ?? null);
        self::assertSame($message, $res->get_data()['error']['message'] ?? null);
        self::assertSame($asked, $GLOBALS['__bcc_susp_fixture']['throttle_calls'], 'a refused minute does not spend the hour');
    }

    /** The control: below both limits the handler goes on (this request names no post). */
    public function testAnEditBelowTheLimitsGoesOn(): void
    {
        $res = $this->edit();

        self::assertSame(404, $res->get_status());
        self::assertSame([self::MINUTE, self::HOUR], $GLOBALS['__bcc_susp_fixture']['throttle_calls']);
    }

    private function edit(): \WP_REST_Response
    {
        return (new ReflectionClass(PostsEndpoint::class))->newInstanceWithoutConstructor()->updateBlog(new \WP_REST_Request());
    }
}
