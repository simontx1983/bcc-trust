<?php
/**
 * `GET /ranks` cache keying.
 *
 * The anonymous response is `public, max-age=300` (catalog plus an all-null
 * viewer block) and the signed-in one is `private, max-age=60` (the same
 * catalog plus the member's own rank). Neither sent `Vary`, so a cache that
 * had stored the anonymous body under the URL could hand it to a signed-in
 * request, and a browser shared by two members could reuse the first
 * member's stored copy for the TTL. `Vary: Authorization, Cookie` on BOTH
 * responses keys the stored copies on the credential.
 *
 * Same shape as HallDetailCacheHeadersTest. Same stubs.
 */

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\REST\RanksEndpoint;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RanksCacheHeadersTest extends TestCase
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

        return (new RanksEndpoint())
            ->handle(new \WP_REST_Request())
            ->get_headers();
    }

    /** Control: "add Vary" must not quietly become "never cache the public catalog". */
    public function testAnAnonymousReadStaysPubliclyCacheable(): void
    {
        self::assertSame('public, max-age=300', $this->headersFor(0)['Cache-Control'] ?? null);
    }

    public function testASignedInReadIsPrivate(): void
    {
        $cacheControl = $this->headersFor(77)['Cache-Control'] ?? '';

        self::assertSame('private, max-age=60', $cacheControl);
        self::assertStringNotContainsString('public', $cacheControl);
    }

    public function testVaryIsSentForBothAnonymousAndSignedInReads(): void
    {
        self::assertSame('Authorization, Cookie', $this->headersFor(0)['Vary'] ?? null);
        self::assertSame('Authorization, Cookie', $this->headersFor(77)['Vary'] ?? null);
    }

    /** The premise, asserted rather than assumed: the body really is per-viewer. */
    public function testTheViewerBlockIsAskedAboutTheViewer(): void
    {
        $this->headersFor(77);

        self::assertSame([77], $GLOBALS['__bcc_halls_cache']['calls']);
    }
}
