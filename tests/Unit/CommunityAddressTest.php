<?php
/**
 * CommunityAddressTest: every address WordPress stores for a community opens
 * it, through `GET /groups/:slug` and `GET /halls/:slug`.
 *
 * `post_name` keeps an underscore and percent-encodes every letter outside
 * ASCII, so both routes take the same addresses as `GET /cards/:type/:id` and
 * settle the slug with the same rule (CardViewService::canonicalSlugFor()).
 * Each case goes the whole way: route pattern, argument callback, handler, and
 * the slug the service is asked for.
 */

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\REST\GroupsDetailEndpoint;
use BCC\Trust\Core\REST\HallsEndpoint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CommunityAddressTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/community-address-stubs.php';
        $GLOBALS['__bcc_halls_cache']      = ['viewer_id' => 0, 'calls' => [], 'slugs' => []];
        $GLOBALS['__bcc_community_routes'] = [];
        GroupsDetailEndpoint::register();
        HallsEndpoint::register();
    }

    /**
     * Send one GET as WordPress does: the first registered route whose
     * pattern takes the undecoded path, then the argument's own callback.
     *
     * @return array{status: int|null, asked: list<string>} status null = no route takes it
     */
    private static function get(string $path): array
    {
        foreach ($GLOBALS['__bcc_community_routes'] as $route => $args) {
            if (($args['methods'] ?? null) !== 'GET' || preg_match('@^' . $route . '$@i', $path, $m) !== 1) {
                continue;
            }
            if (!isset($m['slug'])) {
                return ['status' => null, 'asked' => []];
            }
            $slug     = ($args['args']['slug']['sanitize_callback'])($m['slug']);
            $response = ($args['callback'])(new \WP_REST_Request(['slug' => $slug]));

            return ['status' => $response->get_status(), 'asked' => $GLOBALS['__bcc_halls_cache']['slugs']];
        }

        return ['status' => null, 'asked' => []];
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function addresses(): iterable
    {
        $slugs = [
            'an underscore'                 => 'node_runners',
            'an underscore first'           => '_underscore-first',
            'an emoji'                      => 'solana-%f0%9f%9a%80',
            'Cyrillic'                      => '%d1%83%d0%b7%d0%b5%d0%bb-%d1%81%d1%82%d0%b5%d0%b9%d0%ba%d0%b8%d0%bd%d0%b3',
            'a holder group with an emoji'  => 'holders-bored-apes-%f0%9f%90%b5',
            'a delegator group in Japanese' => 'delegators-%e6%97%a5%e6%9c%ac%e3%83%90%e3%83%aa%e3%83%87%e3%83%bc%e3%82%bf',
            'plain letters'                 => 'cosmos-hall',
        ];
        foreach (['groups', 'halls'] as $route) {
            foreach ($slugs as $label => $slug) {
                yield "$route, $label, as stored"            => [$route, $slug, $slug];
                yield "$route, $label, as the website sends" => [$route, str_replace('%', '%25', $slug), $slug];
                yield "$route, $label, as a browser writes"  => [
                    $route,
                    (string) preg_replace_callback('/%[0-9a-f]{2}/', static fn (array $m): string => '%25' . strtoupper(substr($m[0], 1)), $slug),
                    $slug,
                ];
            }
        }
    }

    #[DataProvider('addresses')]
    public function testAStoredAddressReachesItsOwnCommunity(string $route, string $address, string $stored): void
    {
        $result = self::get("/$route/$address");

        self::assertSame([$stored], $result['asked']);
        self::assertSame(200, $result['status']);
    }

    /** @return iterable<string, array{string}> */
    public static function notAnAddress(): iterable
    {
        foreach (['groups', 'halls'] as $route) {
            yield "$route, a broken octet"       => ["/$route/solana%zz"];
            yield "$route, a separator"          => ["/$route/solana%2fadmin"];
            yield "$route, a separator, escaped" => ["/$route/solana%252fadmin"];
            yield "$route, longer than a slug"   => ["/$route/" . str_repeat('a', 201)];
        }
    }

    #[DataProvider('notAnAddress')]
    public function testAnythingElseIsNotFoundAndNothingIsLookedUp(string $path): void
    {
        self::assertSame(['status' => 404, 'asked' => []], self::get($path));
    }

    /** The routes beside it keep their own addresses. */
    public function testASubRouteIsNotTakenForAnAddress(): void
    {
        self::assertNull(self::get('/groups/12/members')['status']);
        self::assertSame([], $GLOBALS['__bcc_halls_cache']['slugs']);
    }
}
