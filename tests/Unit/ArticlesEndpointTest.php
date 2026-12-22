<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Contracts\ActivityReadFailedException;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\REST\ArticlesEndpoint;
use BCC\Trust\Tests\Support\CoreSibling;
use BCC\Trust\Tests\Support\GateOrder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * `GET /articles`: what the route accepts and how it answers. Which articles
 * are in the list is ArticlesListIntegrationTest's.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ArticlesEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/articles-endpoint-stubs.php';
        require_once CoreSibling::require('src/Contracts/ActivityReadFailedException.php');
    }

    public function testTheRouteIsRegisteredAndOpenToEveryone(): void
    {
        require_once __DIR__ . '/../Stubs/route-registration-stubs.php';
        ArticlesEndpoint::register();

        self::assertCount(1, $GLOBALS['__bcc_routes']);
        $route = $GLOBALS['__bcc_routes'][0];
        self::assertSame('bcc/v1/articles', $route['namespace'] . $route['route']);
        self::assertSame('GET', $route['args']['methods']);
        self::assertSame('__return_true', $route['args']['permission_callback']);

        // The class alone serves nothing: the plugin has to register it.
        self::assertStringContainsString('ArticlesEndpoint::register();', GateOrder::code('app/Domain/Core/Plugin.php'));
    }

    public function testItReadsForWhoeverAsks(): void
    {
        $cursor = self::cursor('{"t":"2026-02-01T12:00:00Z","id":7}');
        foreach ([0, 42] as $viewer) {
            $GLOBALS['__bcc_current_user'] = $viewer;
            $response = self::get(['cursor' => $cursor, 'limit' => 5]);

            self::assertSame(200, $response->get_status());
            self::assertSame(['id' => 'feed_9'], $response->get_data()['data']['items'][0]);
            // Nobody's answer may sit in a shared cache.
            self::assertSame('private, max-age=15', $response->get_headers()['Cache-Control']);
            self::assertSame('Authorization, Cookie', $response->get_headers()['Vary']);
        }
        self::assertSame([[0, $cursor, 5], [42, $cursor, 5]], Plugin::$asked);
    }

    public function testTheFirstPageHoldsTwenty(): void
    {
        self::get([]);
        self::get(['cursor' => '']);

        self::assertSame([[0, null, 20], [0, null, 20]], Plugin::$asked);
    }

    /** WordPress hands the callback what the address says, with two more arguments. */
    #[DataProvider('limitsAsSent')]
    public function testTheLimitIsReadAsSent(mixed $sent, int $status): void
    {
        require_once __DIR__ . '/../Stubs/route-registration-stubs.php';
        ArticlesEndpoint::register();
        $read = $GLOBALS['__bcc_routes'][0]['args']['args']['limit']['sanitize_callback'];

        self::assertSame($status, self::get(['limit' => $read($sent, new \WP_REST_Request([]), 'limit')])->get_status());
    }

    /** @return iterable<string, array{mixed, int}> */
    public static function limitsAsSent(): iterable
    {
        yield 'five' => ['5', 200];
        yield 'minus five' => ['-5', 400];
        yield 'none' => ['0', 400];
        yield 'too many' => ['21', 400];
        yield 'a word' => ['many', 400];
        yield 'a list' => [['5'], 400];
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function refused(): iterable
    {
        yield 'more than 20' => [['limit' => 21]];
        yield 'none' => [['limit' => 0]];
        yield 'not base64' => [['cursor' => '%%%']];
        yield 'not JSON' => [['cursor' => self::cursor('hello')]];
        yield 'a list' => [['cursor' => self::cursor('[1,2]')]];
        yield 'no id' => [['cursor' => self::cursor('{"t":"2026-02-01T12:00:00Z"}')]];
        yield 'an id of zero' => [['cursor' => self::cursor('{"t":"2026-02-01T12:00:00Z","id":0}')]];
        yield 'an id in words' => [['cursor' => self::cursor('{"t":"2026-02-01T12:00:00Z","id":"7"}')]];
        yield 'a time in words' => [['cursor' => self::cursor('{"t":"now","id":7}')]];
        yield 'no such date' => [['cursor' => self::cursor('{"t":"2026-13-45T12:00:00Z","id":7}')]];
        yield 'very long' => [['cursor' => str_repeat('A', 5000)]];
    }

    /** @param array<string, mixed> $query */
    #[DataProvider('refused')]
    public function testAnythingElseIsRefusedAndReadsNothing(array $query): void
    {
        $response = self::get($query);

        self::assertSame(400, $response->get_status());
        self::assertSame('bcc_invalid_request', $response->get_data()['error']['code']);
        self::assertSame([], Plugin::$asked);
    }

    public function testAReadThatDidNotRunIsTryAgainAndIsNotKept(): void
    {
        Plugin::$failure = new ActivityReadFailedException('read did not run');

        $response = self::get([]);

        self::assertSame(503, $response->get_status());
        self::assertSame('private, no-store', $response->get_headers()['Cache-Control']);
        self::assertArrayNotHasKey('data', $response->get_data());
    }

    /** @param array<string, mixed> $query */
    private static function get(array $query): \WP_REST_Response
    {
        return (new ArticlesEndpoint())->index(new \WP_REST_Request($query));
    }

    private static function cursor(string $json): string
    {
        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }
}
