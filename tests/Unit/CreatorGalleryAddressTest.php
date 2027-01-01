<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\REST\CreatorGalleryEndpoint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Every address WordPress stores for a creator page opens its gallery, as it
 * opens the page itself through `GET /cards/creator/:id`.
 *
 * Each case goes the whole way: route pattern, argument callback, handler, and
 * the page whose collections are read. Who may see a page is
 * CreatorGalleryVisibilityTest's.
 */
#[CoversClass(CreatorGalleryEndpoint::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CreatorGalleryAddressTest extends TestCase
{
    private const PAGE  = 10;
    private const OTHER = 11; // the slug that is left when the octets are dropped

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__) . '/Stubs/profile-access-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/secret-page-list-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/creator-gallery-visibility-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/creator-gallery-address-stubs.php';
        \bcc_spl_load_core();

        $GLOBALS['__bcc_profile_access'] = ['viewer_id' => 0, 'is_admin' => false];
        $GLOBALS['__bcc_spl'] = [
            'secret'   => [],
            'statuses' => [],
            'posts'    => [self::PAGE => \bcc_spl_post(self::PAGE, 70), self::OTHER => \bcc_spl_post(self::OTHER, 70)],
        ];
        $GLOBALS['__bcc_spl']['posts'][self::OTHER]->post_name = 'solana-';
        $GLOBALS['__bcc_gallery'] = ['types' => [self::PAGE => 'nft', self::OTHER => 'nft'], 'reads' => [], 'routes' => []];
        $GLOBALS['wpdb'] = new \BccSecretPageListWpdb();
        CreatorGalleryEndpoint::register();
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb'], $GLOBALS['__bcc_spl'], $GLOBALS['__bcc_profile_access'], $GLOBALS['__bcc_gallery']);
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string}> */
    public static function addresses(): iterable
    {
        $slugs = [
            'plain letters'               => 'bored-apes',
            'an underscore'               => 'bored_apes',
            'an underscore first'         => '_bored-apes',
            'an emoji'                    => 'solana-%f0%9f%9a%80',
            'Cyrillic'                    => '%d1%83%d0%b7%d0%b5%d0%bb-%d1%81%d1%82%d0%b5%d0%b9%d0%ba%d0%b8%d0%bd%d0%b3',
            'the longest WordPress keeps' => str_repeat('a', 200),
        ];
        foreach ($slugs as $label => $slug) {
            yield "$label, as stored"            => [$slug, $slug];
            yield "$label, as the website sends" => [rawurlencode($slug), $slug];
        }
    }

    #[DataProvider('addresses')]
    public function testAStoredAddressOpensItsOwnGallery(string $address, string $stored): void
    {
        $GLOBALS['__bcc_spl']['posts'][self::PAGE]->post_name = $stored;

        self::assertSame(200, $this->get($address));
        self::assertSame([self::PAGE], $GLOBALS['__bcc_gallery']['reads']);
    }

    public function testTheNumberOfThePageStillOpensIt(): void
    {
        self::assertSame(200, $this->get((string) self::PAGE));
        self::assertSame([self::PAGE], $GLOBALS['__bcc_gallery']['reads']);
    }

    /** @return iterable<string, array{string}> */
    public static function notAnAddress(): iterable
    {
        yield 'a broken octet'       => ['solana%zz'];
        yield 'a separator'          => ['solana%2fadmin'];
        yield 'a separator, escaped' => ['solana%252fadmin'];
        yield 'longer than a slug'   => [str_repeat('a', 201)];
    }

    #[DataProvider('notAnAddress')]
    public function testAnythingElseIsNotFoundAndNothingIsLookedUp(string $address): void
    {
        // Such a slug isn't stored; if it were asked for, this page would open.
        $GLOBALS['__bcc_spl']['posts'][self::PAGE]->post_name = strtolower($address);

        self::assertSame(404, $this->get($address));
        self::assertSame([], $GLOBALS['__bcc_gallery']['reads']);
    }

    /** One GET as WordPress sends it: the pattern takes the undecoded path, then the argument's own callback. */
    private function get(string $address): int
    {
        $route = (string) array_key_first($GLOBALS['__bcc_gallery']['routes']);
        $args  = $GLOBALS['__bcc_gallery']['routes'][$route];
        self::assertSame(1, preg_match('@^' . $route . '$@i', "/creators/$address/gallery", $m), 'the route takes it');
        $slug = ($args['args']['slug']['sanitize_callback'])($m['slug']);

        return $args['callback'](new \WP_REST_Request(['slug' => $slug]))->get_status();
    }
}
