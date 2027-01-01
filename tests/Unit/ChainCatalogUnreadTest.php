<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Controllers\WalletController;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * `GET /chains`: a read that failed is a 503 nobody keeps, never an empty
 * list.
 *
 * REAL: the handler, ChainRepository and LocalUploadUrl. FAKED: $wpdb, the
 * object cache, the throttle and the upload dir. The throttled answer is
 * EnvelopeMetaTest's.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversMethod(WalletController::class, 'rest_list_chains')]
final class ChainCatalogUnreadTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        defined('ABSPATH') || define('ABSPATH', sys_get_temp_dir() . '/');
        require_once dirname(__DIR__) . '/Stubs/cards-search-throttle-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/page-discovery-chain-applied-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/blog-chain-options-stubs.php';
        require_once CoreSibling::require('src/Repositories/ProbesReads.php');
        eval('namespace BCC\Core\Log; final class Logger { /** @var list<string> */ public static array $lines = []; public static function error(string $m, array $c = []): void { self::$lines[] = $m; } }');
        eval('function rest_ensure_response(mixed $r): \WP_REST_Response { return $r instanceof \WP_REST_Response ? $r : new \WP_REST_Response($r); }');
        $GLOBALS['__bcc_cst']   = [];
        $GLOBALS['__bcc_cache'] = [];
        $GLOBALS['__bcc_bco']   = [
            'fails'      => false,
            'reads'      => [],
            'upload_dir' => ['baseurl' => 'https://cms.example.org/wp-content/uploads'],
            'chains'     => [
                (object) [
                    'id' => '3', 'slug' => 'made-up', 'name' => 'Made Up', 'chain_type' => 'evm', 'chain_id_hex' => '0x3',
                    'explorer_url' => 'https://explorer.example.net', 'native_token' => 'MADE', 'rpc_url' => 'https://rpc.example.net',
                    'icon_url' => 'https://stage.example.org/wp-content/uploads/made-up.png',
                ],
                (object) ['id' => '4', 'slug' => 'second', 'name' => 'Second', 'chain_type' => 'cosmos'],
            ],
        ];
        $GLOBALS['wpdb'] = new \BccBlogChainOptionsWpdb();
    }

    private const GOOD = [
        [
            'id' => 3, 'slug' => 'made-up', 'name' => 'Made Up', 'chain_type' => 'evm', 'chain_id_hex' => '0x3',
            'explorer_url' => 'https://explorer.example.net', 'native_token' => 'MADE',
            'icon_url' => 'https://cms.example.org/wp-content/uploads/made-up.png',
        ],
        [
            'id' => 4, 'slug' => 'second', 'name' => 'Second', 'chain_type' => 'cosmos', 'chain_id_hex' => null,
            'explorer_url' => null, 'native_token' => null, 'icon_url' => null,
        ],
    ];

    private static function ask(): \WP_REST_Response
    {
        return WalletController::rest_list_chains(new \WP_REST_Request());
    }

    private static function assertUnread(\WP_REST_Response $r): void
    {
        self::assertSame(503, $r->get_status());
        self::assertSame('no-store', $r->get_headers()['Cache-Control'] ?? null);
        $body = $r->get_data();
        self::assertArrayNotHasKey('data', $body, 'not a success answer');
        self::assertSame('bcc_unavailable', $body['error']['code']);
        self::assertSame('The requested information could not be read. Try again.', $body['error']['message']);
        self::assertSame(503, $body['error']['status']);
    }

    public function testWhenTheChainsCannotBeReadTheAnswerIsTryAgain(): void
    {
        $GLOBALS['__bcc_bco']['fails'] = true;

        self::assertUnread(self::ask());
        self::assertCount(1, \BCC\Core\Log\Logger::$lines, 'the failure stays visible');

        // The failure is remembered for a few seconds: the same answer, and no second read.
        $GLOBALS['__bcc_bco']['fails'] = false;
        $reads                         = count($GLOBALS['__bcc_bco']['reads']);
        self::assertUnread(self::ask());
        self::assertCount($reads, $GLOBALS['__bcc_bco']['reads']);

        // After that the list is back.
        $GLOBALS['__bcc_cache'] = [];
        self::assertSame(self::GOOD, self::ask()->get_data());
    }

    public function testAGoodReadListsTheChainsWithTheirPublicFieldsOnly(): void
    {
        $r = self::ask();

        self::assertSame(200, $r->get_status());
        self::assertSame(self::GOOD, $r->get_data());
        self::assertArrayNotHasKey('Cache-Control', $r->get_headers());
    }

    public function testAReadThatFindsNoChainIsAnEmptyList(): void
    {
        $GLOBALS['__bcc_bco']['chains'] = [];

        self::assertSame([200, []], [self::ask()->get_status(), self::ask()->get_data()]);
        self::assertSame([], \BCC\Core\Log\Logger::$lines);
    }
}
