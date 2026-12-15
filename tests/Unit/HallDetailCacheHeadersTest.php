<?php
/**
 * F-666 — `GET /halls/:slug` is per-viewer, so its cache headers must keep
 * the anonymous and the signed-in response apart.
 *
 * The payload carries `viewer_membership` (`is_member`, `is_primary`,
 * `joined_at`). An anonymous read is `public, max-age=300`; a signed-in
 * read is `private, no-store`. `Vary: Authorization, Cookie` is sent on
 * BOTH: `private` keeps the signed-in body out of a shared cache, but says
 * nothing about an anonymous body already stored under the same URL being
 * replayed to a signed-in viewer.
 *
 * Mirrors HallsListCacheHeadersTest (§F-27), which pins the same posture
 * on the directory. Same stubs, same fixture.
 */

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\REST\HallsEndpoint;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class HallDetailCacheHeadersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/halls-cache-stubs.php';
        $GLOBALS['__bcc_halls_cache'] = ['viewer_id' => 0, 'calls' => []];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_halls_cache']);
        parent::tearDown();
    }

    /** @return array<string, string> */
    private function headersFor(int $viewerId): array
    {
        $GLOBALS['__bcc_halls_cache']['viewer_id'] = $viewerId;

        return (new HallsEndpoint())
            ->showBySlug(new \WP_REST_Request(['slug' => 'cosmos-hall']))
            ->get_headers();
    }

    /**
     * Control: anonymous has no viewer bits to leak, so it stays
     * cacheable. Without this, "add Vary" could quietly become "never
     * cache the public Hall page", a regression no suite would see.
     */
    public function testAnAnonymousReadStaysPubliclyCacheable(): void
    {
        $headers = $this->headersFor(0);

        self::assertSame('public, max-age=300', $headers['Cache-Control'] ?? null);
    }

    public function testASignedInReadIsPrivateAndNotStored(): void
    {
        $headers = $this->headersFor(77);

        self::assertSame('private, no-store', $headers['Cache-Control'] ?? null);
        self::assertStringNotContainsString(
            'public',
            $headers['Cache-Control'] ?? '',
            'a per-viewer payload must never be publicly cacheable'
        );
    }

    /**
     * ⚠ `Vary` is sent for BOTH, and that is not belt-and-braces.
     * `private` stops a shared cache storing the signed-in variant, but
     * says nothing about an ANONYMOUS response already in the cache being
     * replayed to a signed-in viewer on the same URL. Vary is what keys
     * those apart, so its absence on the anonymous response is the half
     * of the posture `private` alone does not close.
     */
    public function testVaryIsSentForBothAnonymousAndSignedInReads(): void
    {
        self::assertSame('Authorization, Cookie', $this->headersFor(0)['Vary'] ?? null);
        self::assertSame('Authorization, Cookie', $this->headersFor(77)['Vary'] ?? null);
    }

    /**
     * The premise, asserted rather than assumed: the route hands the viewer
     * id and the slug to the service, so the payload really is per-viewer.
     * If it stopped doing that, the headers above would be guarding a
     * payload that no longer needed it, and the right fix would differ.
     */
    public function testTheRouteAsksTheServiceAboutTheViewer(): void
    {
        $this->headersFor(77);

        self::assertSame([77], $GLOBALS['__bcc_halls_cache']['calls']);
        self::assertSame(['cosmos-hall'], $GLOBALS['__bcc_halls_cache']['slugs']);
    }
}
