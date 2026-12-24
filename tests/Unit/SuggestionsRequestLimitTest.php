<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\REST\SuggestionsEndpoint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * GET /suggestions/users answers 30 requests per 60 s and member, as the
 * contract says. The real handler runs; the suggestion service is a
 * stand-in that records its calls.
 *
 * Subprocess-only; ask() loads tests/Stubs/cards-search-throttle-stubs.php
 * and stands in for Plugin.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(SuggestionsEndpoint::class)]
final class SuggestionsRequestLimitTest extends TestCase
{
    public function testOverTheLimitIs429AndNothingIsBuilt(): void
    {
        $res = $this->ask(7, false);

        self::assertSame(429, $res->get_status());
        self::assertSame('bcc_rate_limited', $res->get_data()['error']['code'] ?? null);
        self::assertSame('no-store', $res->get_headers()['Cache-Control'] ?? null);
        self::assertSame([['suggestions_users', 30, 60, null]], $GLOBALS['__bcc_cst']['throttle_calls']);
        self::assertSame([], $GLOBALS['__bcc_cst']['asked']);
    }

    public function testWithinTheLimitTheListIsBuiltOnceForTheViewer(): void
    {
        $res = $this->ask(7, true);

        self::assertSame(200, $res->get_status());
        self::assertSame('private, max-age=120', $res->get_headers()['Cache-Control'] ?? null);
        self::assertSame([[7, 12]], $GLOBALS['__bcc_cst']['asked']);
        self::assertCount(1, $GLOBALS['__bcc_cst']['throttle_calls'], 'counted once');
    }

    public function testASignedOutRequestIsRefusedWithoutCounting(): void
    {
        self::assertSame(401, $this->ask(0, true)->get_status());
        self::assertSame([], $GLOBALS['__bcc_cst']['throttle_calls']);
    }

    private function ask(int $userId, bool $allowed): \WP_REST_Response
    {
        require_once __DIR__ . '/../Stubs/cards-search-throttle-stubs.php';
        $GLOBALS['__bcc_cst'] = [
            'user_id'        => $userId,
            'throttle_allow' => $allowed,
            'throttle_calls' => [],
            'asked'          => [],
        ];

        $plugin = new class {
            public static function instance(): self
            {
                return new self();
            }

            public function suggestionService(): self
            {
                return $this;
            }

            /** @return list<array<string, mixed>> */
            public function getSuggestions(int $viewerId, int $limit): array
            {
                $GLOBALS['__bcc_cst']['asked'][] = [$viewerId, $limit];
                return [];
            }
        };
        class_alias($plugin::class, Plugin::class);

        return (new SuggestionsEndpoint())->users(new \WP_REST_Request());
    }
}
