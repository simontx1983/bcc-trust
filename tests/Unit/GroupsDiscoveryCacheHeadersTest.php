<?php
/**
 * F-666 — `GET /groups` (discovery) sends `Vary: Authorization, Cookie`
 * on every list it answers, so a cache keeps the public and the
 * viewer-scoped response apart.
 *
 * A viewer-agnostic read is `public, max-age=60`; a viewer-scoped one
 * (`mine=1`, or a signed-in viewer's populated list, whose cards carry
 * `viewer_is_member`) is `private, no-store`. `private` keeps that body
 * out of a shared cache, but says nothing about a public body already
 * stored under the same URL being replayed to a signed-in viewer; `Vary`
 * is what keys those apart, so it is sent on BOTH.
 *
 * Mirrors HallsListCacheHeadersTest (§F-27). The route is driven for
 * real down to `respond()`, which sets the headers; the one bcc-core
 * read before it answers no browsable groups, so the list is empty and
 * nothing behind a populated list is needed (see the stubs file).
 */

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\REST\GroupsDiscoveryEndpoint;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class GroupsDiscoveryCacheHeadersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/groups-discovery-cache-stubs.php';
        $GLOBALS['__bcc_halls_cache'] = ['viewer_id' => 0, 'browsable' => []];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_halls_cache']);
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, string>
     */
    private function headersFor(int $viewerId, array $params = []): array
    {
        $GLOBALS['__bcc_halls_cache']['viewer_id'] = $viewerId;

        return (new GroupsDiscoveryEndpoint())
            ->getList(new \WP_REST_Request($params))
            ->get_headers();
    }

    /**
     * Control: a viewer-agnostic read stays cacheable. Without this, "add
     * Vary" could quietly become "never cache discovery", a regression no
     * suite would see.
     */
    public function testAnAnonymousReadStaysPubliclyCacheable(): void
    {
        $headers = $this->headersFor(0);

        self::assertSame('public, max-age=60', $headers['Cache-Control'] ?? null);
    }

    public function testAViewerScopedReadIsPrivateAndNotStored(): void
    {
        $headers = $this->headersFor(77, ['mine' => 1]);

        self::assertSame('private, no-store', $headers['Cache-Control'] ?? null);
        self::assertStringNotContainsString(
            'public',
            $headers['Cache-Control'] ?? '',
            'a viewer-scoped payload must never be publicly cacheable'
        );
    }

    /**
     * ⚠ `Vary` is sent on EVERY list, whichever Cache-Control it carries.
     * `private` stops a shared cache storing the viewer-scoped variant,
     * but says nothing about a PUBLIC response already in the cache being
     * replayed to a signed-in viewer on the same URL. Vary is what keys
     * those apart, so its absence on the public response is the half of
     * the posture `private` alone does not close.
     */
    public function testVaryIsSentWhateverTheCacheControl(): void
    {
        self::assertSame('Authorization, Cookie', $this->headersFor(0)['Vary'] ?? null);
        self::assertSame('Authorization, Cookie', $this->headersFor(77)['Vary'] ?? null);
        self::assertSame('Authorization, Cookie', $this->headersFor(77, ['mine' => 1])['Vary'] ?? null);
    }

    /**
     * The premise, asserted rather than assumed: the headers above came
     * from a list the route really built — it asked the repository for
     * the browsable groups (the candidate cap, no name query) and answered
     * through `respond()` — not from some other exit.
     */
    public function testTheRouteAsksTheRepositoryBeforeAnswering(): void
    {
        $this->headersFor(0);

        self::assertSame([[500, '']], $GLOBALS['__bcc_halls_cache']['browsable']);
    }
}
