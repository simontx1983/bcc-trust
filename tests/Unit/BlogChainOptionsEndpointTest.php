<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\REST\BlogChainOptionsEndpoint;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * `GET /blog/chain-options`, the public picker list, by what it sends.
 *
 * The real handler and ChainRepository run over a fake $wpdb and upload dir
 * (tests/Stubs/blog-chain-options-stubs.php). Until now this icon reader
 * was pinned only by its source text (LocalUploadUrlTest's wiring pin): a
 * wrapper or a later re-assignment would pass that pin while serving the
 * stored host. These tests read the output instead: the five picker
 * fields and nothing else, the sibling-host rebase of `icon_url`, null for
 * an unset or blank value, the envelope and the public cache header. A read
 * that failed is a 503 nobody keeps, never an empty list.
 *
 * Hosts are example domains: `cms.example.org` is this site's upload host,
 * `stage.example.org` a sibling (same last two labels), `cdn.example.net`
 * a foreign host.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(BlogChainOptionsEndpoint::class)]
final class BlogChainOptionsEndpointTest extends TestCase
{
    private const BASEURL = 'https://cms.example.org/wp-content/uploads';

    protected function setUp(): void
    {
        parent::setUp();
        defined('ABSPATH') || define('ABSPATH', sys_get_temp_dir() . '/');
        require_once __DIR__ . '/../Stubs/cards-search-throttle-stubs.php';
        require_once __DIR__ . '/../Stubs/page-discovery-chain-applied-stubs.php';
        require_once __DIR__ . '/../Stubs/blog-chain-options-stubs.php';
        require_once CoreSibling::require('src/Repositories/ProbesReads.php');
        eval('namespace BCC\Core\Log; final class Logger { /** @var list<string> */ public static array $lines = []; public static function error(string $m, array $c = []): void { self::$lines[] = $m; } }');
        $GLOBALS['__bcc_bco'] = [
            'chains'     => [],
            'fails'      => false,
            'upload_dir' => ['baseurl' => self::BASEURL, 'basedir' => '/srv/uploads'],
            'reads'      => [],
        ];
        $GLOBALS['__bcc_cache'] = [];
        $GLOBALS['wpdb']        = new \BccBlogChainOptionsWpdb();
        $GLOBALS['__bcc_cst'] = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_bco'], $GLOBALS['__bcc_cst'], $GLOBALS['__bcc_cache'], $GLOBALS['wpdb']);
        parent::tearDown();
    }

    /**
     * A ChainRepository row as the DB hands it over: every value a string
     * or null, the internals the picker must not see included.
     *
     * @param array<string, string|null> $overrides
     */
    private static function row(array $overrides = []): object
    {
        return (object) array_merge([
            'id'                                  => '3',
            'slug'                                => 'cosmos',
            'name'                                => 'Cosmos Hub',
            'chain_type'                          => 'cosmos',
            'chain_id_hex'                        => null,
            'rpc_url'                             => 'https://rpc.internal.example',
            'rest_url'                            => 'https://rest.internal.example',
            'explorer_url'                        => null,
            'native_token'                        => 'ATOM',
            'decimals'                            => '6',
            'bech32_prefix'                       => 'cosmos',
            'icon_url'                            => self::BASEURL . '/2026/12/atom.png',
            'color'                               => '#2E3148',
            'marketplace_template'                => null,
            'description'                         => null,
            'is_testnet'                          => '0',
            'is_active'                           => '1',
            'bcc_supports_nft_collections'        => '0',
            'manual_collection_discovery_enabled' => '0',
            'created_at'                          => '2026-01-01 00:00:00',
        ], $overrides);
    }

    private function get(): \WP_REST_Response
    {
        return (new BlogChainOptionsEndpoint())->list(new \WP_REST_Request());
    }

    /** @return list<array<string, mixed>> */
    private function items(\WP_REST_Response $response): array
    {
        $body = $response->get_data();
        self::assertIsArray($body);
        self::assertIsArray($body['data']);
        self::assertIsArray($body['data']['items']);
        self::assertTrue(array_is_list($body['data']['items']));

        /** @var list<array<string, mixed>> */
        return $body['data']['items'];
    }

    public function testEachActiveChainIsOneOptionOfExactlyTheFivePickerFields(): void
    {
        $GLOBALS['__bcc_bco']['chains'] = [
            self::row(),
            self::row([
                'id'         => '7',
                'slug'       => 'ethereum',
                'name'       => 'Ethereum',
                'chain_type' => 'evm',
                'color'      => '#627EEA',
                'icon_url'   => self::BASEURL . '/2026/12/eth.png',
            ]),
        ];

        $response = $this->get();

        self::assertSame(200, $response->get_status());
        // assertSame on the whole list: the order the read gave, the key
        // order, `id` as an int, and no row internal (rpc_url, decimals…).
        self::assertSame([
            ['id' => 3, 'slug' => 'cosmos',   'name' => 'Cosmos Hub', 'color' => '#2E3148', 'icon_url' => self::BASEURL . '/2026/12/atom.png'],
            ['id' => 7, 'slug' => 'ethereum', 'name' => 'Ethereum',   'color' => '#627EEA', 'icon_url' => self::BASEURL . '/2026/12/eth.png'],
        ], $this->items($response));
    }

    public function testASiblingHostIconIsServedFromThisSiteAndAForeignHostAsStored(): void
    {
        $GLOBALS['__bcc_bco']['chains'] = [
            self::row(['icon_url' => 'https://stage.example.org/wp-content/uploads/2026/12/atom.png']),
            self::row(['id' => '8', 'slug' => 'solana', 'name' => 'Solana', 'icon_url' => 'https://cdn.example.net/solana.png']),
        ];

        $items = $this->items($this->get());

        self::assertSame(self::BASEURL . '/2026/12/atom.png', $items[0]['icon_url']);
        self::assertSame('https://cdn.example.net/solana.png', $items[1]['icon_url']);
    }

    public function testTheRebaseReadsThisSitesUploadDirSoWithoutABaseurlTheIconIsAsStored(): void
    {
        $GLOBALS['__bcc_bco']['upload_dir'] = [];
        $GLOBALS['__bcc_bco']['chains']     = [
            self::row(['icon_url' => 'https://stage.example.org/wp-content/uploads/2026/12/atom.png']),
        ];

        self::assertSame(
            'https://stage.example.org/wp-content/uploads/2026/12/atom.png',
            $this->items($this->get())[0]['icon_url']
        );
    }

    public function testAnUnsetOrBlankColorOrIconIsNull(): void
    {
        $GLOBALS['__bcc_bco']['chains'] = [
            self::row(['color' => null, 'icon_url' => null]),
            self::row(['id' => '9', 'slug' => 'base', 'name' => 'Base', 'color' => '', 'icon_url' => '']),
        ];

        $items = $this->items($this->get());

        self::assertSame([null, null], [$items[0]['color'], $items[0]['icon_url']]);
        self::assertSame([null, null], [$items[1]['color'], $items[1]['icon_url']]);
    }

    public function testNoActiveChainIsAnEmptyListInTheContractEnvelopeWithThePublicCacheHeader(): void
    {
        $response = $this->get();
        $body     = $response->get_data();

        self::assertSame(200, $response->get_status());
        self::assertIsArray($body);
        self::assertSame(['data', '_meta'], array_keys($body));
        self::assertSame(['items' => []], $body['data']);
        self::assertIsArray($body['_meta']);
        self::assertSame('v1', $body['_meta']['version']);
        self::assertSame('public, max-age=3600', $response->get_headers()['Cache-Control'] ?? null);
    }

    public function testTheWholeActiveListIsReadOnceNotOneChainType(): void
    {
        $this->get();

        self::assertCount(1, $GLOBALS['__bcc_bco']['reads']);
        self::assertStringContainsString(' WHERE is_active = 1 ORDER BY ', $GLOBALS['__bcc_bco']['reads'][0]);
    }

    public function testWhenTheChainsCannotBeReadTheAnswerIsTryAgainAndNobodyKeepsIt(): void
    {
        $GLOBALS['__bcc_bco']['chains'] = [self::row()];
        $GLOBALS['__bcc_bco']['fails']  = true;

        // The second request meets the remembered failure: the same answer, no second read.
        foreach ([1, 2] as $ignored) {
            $response = $this->get();
            self::assertSame(503, $response->get_status());
            self::assertSame(
                ['code' => 'bcc_unavailable', 'message' => 'The requested information could not be read. Try again.', 'status' => 503],
                $response->get_data()['error']
            );
            self::assertArrayNotHasKey('data', $response->get_data());
            self::assertSame('no-store', $response->get_headers()['Cache-Control'] ?? null);
        }
        self::assertCount(1, $GLOBALS['__bcc_bco']['reads']);
        self::assertCount(1, \BCC\Core\Log\Logger::$lines, 'the failure stays visible');

        // Once the few seconds are over the list is there again.
        $GLOBALS['__bcc_bco']['fails'] = false;
        $GLOBALS['__bcc_cache']        = [];
        $response                      = $this->get();
        self::assertSame(['cosmos'], array_column($this->items($response), 'slug'));
        self::assertSame('public, max-age=3600', $response->get_headers()['Cache-Control'] ?? null);
    }

    public function testTheRouteIsAnAnonymousGetOnList(): void
    {
        BlogChainOptionsEndpoint::register();

        self::assertCount(1, $GLOBALS['__bcc_cst']['routes']);
        [$namespace, $route, $args] = $GLOBALS['__bcc_cst']['routes'][0];
        self::assertSame(['bcc/v1', '/blog/chain-options'], [$namespace, $route]);
        self::assertSame('GET', $args['methods']);
        self::assertSame('__return_true', $args['permission_callback']);
        self::assertIsArray($args['callback']);
        self::assertInstanceOf(BlogChainOptionsEndpoint::class, $args['callback'][0]);
        self::assertSame('list', $args['callback'][1]);
    }
}
