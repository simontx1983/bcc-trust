<?php
/**
 * F-671 — a signed-in viewer's EMPTY discovery list is `private, no-store`,
 * like the populated one.
 *
 * `GroupsDiscoveryEndpoint::getList()` answers through `respond()` from
 * five places: four early returns for an empty list (no candidates, or
 * none left after the kind, verified or chain filter) and the populated
 * path. The populated path marked a list viewer-scoped for `mine=1` OR a
 * signed-in viewer (each card carries `community_dossier.viewer_is_member`);
 * the early returns passed `mine=1` alone, so a signed-in viewer's empty
 * list went out `public, max-age=60`. One condition now serves every exit.
 *
 * Same stubs and pattern as HallsListCacheHeadersTest (§F-27): the route
 * is driven for real down to `respond()`; the one bcc-core read answers no
 * browsable groups, which is exactly the empty-list exit under test. The
 * three other early returns sit behind the group-context resolver these
 * stubs do not fake, so the last test pins at source that every exit
 * passes the one `$perViewer`.
 */

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\REST\GroupsDiscoveryEndpoint;
use BCC\Trust\Tests\Support\GateOrder;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class GroupsDiscoveryEmptyListCacheControlTest extends TestCase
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

    // ── the bug ─────────────────────────────────────────────────────

    public function testASignedInViewersEmptyListIsPrivateAndNotStored(): void
    {
        $headers = $this->headersFor(77);

        self::assertSame('private, no-store', $headers['Cache-Control'] ?? null);
        self::assertStringNotContainsString(
            'public',
            $headers['Cache-Control'] ?? '',
            'a signed-in viewer\'s list is viewer-scoped whatever it holds'
        );
    }

    // ── controls ────────────────────────────────────────────────────

    /**
     * Anonymous has no viewer bits to leak, so an empty public list stays
     * cacheable. Without this, the fix could just mean "never cache an
     * empty list", which would cost the public discovery page its cache
     * whenever a filter finds nothing.
     */
    public function testAnAnonymousEmptyListStaysPubliclyCacheable(): void
    {
        $headers = $this->headersFor(0);

        self::assertSame('public, max-age=60', $headers['Cache-Control'] ?? null);
    }

    /** `mine=1` was already viewer-scoped on the empty-list exit; it still is. */
    public function testAMineOnlyEmptyListIsPrivateWhoeverAsks(): void
    {
        self::assertSame('private, no-store', $this->headersFor(0, ['mine' => 1])['Cache-Control'] ?? null);
        self::assertSame('private, no-store', $this->headersFor(77, ['mine' => 1])['Cache-Control'] ?? null);
    }

    /**
     * The premise, asserted rather than assumed: the headers above came
     * from the empty-list exit the route really took — it asked the
     * repository for the browsable groups (the candidate cap, no name
     * query) and found none — not from some other exit.
     */
    public function testTheRouteAsksTheRepositoryBeforeAnswering(): void
    {
        $this->headersFor(77);

        self::assertSame([[500, '']], $GLOBALS['__bcc_halls_cache']['browsable']);
    }

    // ── the other three exits ───────────────────────────────────────

    /**
     * The kind, verified and chain early returns are behind the context
     * resolver these stubs do not fake, so they are pinned at source: the
     * condition is defined once, and every `respond()` call in getList()
     * passes it. A second definition, or an exit passing `$mineOnly`
     * alone again, fails here.
     */
    public function testEveryExitPassesTheOneViewerScopedCondition(): void
    {
        $body = GateOrder::body(GateOrder::code('app/Domain/Core/REST/GroupsDiscoveryEndpoint.php'), 'getList');

        self::assertSame(
            1,
            preg_match_all('/\$perViewer\s*=\s*\$mineOnly \|\| \$viewerId > 0;/', $body),
            'the viewer-scoped condition is defined exactly once'
        );

        preg_match_all('/\$this->respond\(([^;]*)\);/', $body, $m);
        self::assertCount(5, $m[1], 'five exits: four empty-list returns and the populated list');
        foreach ($m[1] as $args) {
            self::assertStringEndsWith(', $perViewer', $args, 'every exit passes the one condition');
        }
    }
}
