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
 * GET /creators/:slug/gallery answers for a published, public creator page
 * and gives every other address the missing-page answer, by slug and by id.
 *
 * The response is cached as public, so the verdict is the same for every
 * viewer. The real endpoint, PageAccess and bcc-core rule run; WordPress and
 * the collection reader are doubles.
 */
#[CoversClass(CreatorGalleryEndpoint::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CreatorGalleryVisibilityTest extends TestCase
{
    private const OWNER   = 70;
    private const OPEN    = 10;
    private const SECRET  = 20;
    private const DRAFT   = 30;
    private const OTHER   = 40; // a page of another type
    private const MISSING = 999;

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__) . '/Stubs/profile-access-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/secret-page-list-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/creator-gallery-visibility-stubs.php';
        \bcc_spl_load_core();

        $GLOBALS['__bcc_profile_access'] = ['viewer_id' => 0, 'is_admin' => false];
        $GLOBALS['__bcc_spl'] = [
            'secret'   => [self::SECRET => true],
            'statuses' => [self::SECRET => [self::OWNER => ['member_owner']]],
            'posts'    => [
                self::OPEN   => \bcc_spl_post(self::OPEN, self::OWNER),
                self::SECRET => \bcc_spl_post(self::SECRET, self::OWNER),
                self::DRAFT  => \bcc_spl_post(self::DRAFT, self::OWNER, 'peepso-page', 'draft'),
                self::OTHER  => \bcc_spl_post(self::OTHER, self::OWNER),
            ],
        ];
        $GLOBALS['__bcc_gallery'] = [
            'types' => [self::OPEN => 'nft', self::SECRET => 'nft', self::DRAFT => 'nft', self::OTHER => 'validator'],
            'reads' => [],
        ];
        $GLOBALS['wpdb'] = new \BccSecretPageListWpdb();
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb'], $GLOBALS['__bcc_spl'], $GLOBALS['__bcc_profile_access'], $GLOBALS['__bcc_gallery']);
        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function notPublic(): iterable
    {
        yield 'secret, by slug'     => ['page-' . self::SECRET];
        yield 'secret, by id'       => [(string) self::SECRET];
        yield 'draft, by slug'      => ['page-' . self::DRAFT];
        yield 'draft, by id'        => [(string) self::DRAFT];
        yield 'other type, by slug' => ['page-' . self::OTHER];
        yield 'other type, by id'   => [(string) self::OTHER];
    }

    #[DataProvider('notPublic')]
    public function testAPageThatIsNotPublicAnswersAsAMissingPage(string $address): void
    {
        $missing = $this->get((string) self::MISSING);
        $answer  = $this->get($address);

        self::assertSame(404, $missing->get_status());
        self::assertSame('bcc_not_found', $missing->get_data()['error']['code'] ?? null);
        self::assertSame(
            [$missing->get_status(), $missing->get_data()['error'], $missing->get_headers()],
            [$answer->get_status(), $answer->get_data()['error'] ?? null, $answer->get_headers()]
        );
        self::assertSame([], $GLOBALS['__bcc_gallery']['reads'], 'no collection is read');
    }

    /** @return iterable<string, array{string}> */
    public static function forms(): iterable
    {
        yield 'by slug' => ['page-'];
        yield 'by id'   => [''];
    }

    #[DataProvider('forms')]
    public function testAPublicPageIsServedAndCachedAsPublic(string $prefix): void
    {
        $answer = $this->get($prefix . self::OPEN);

        self::assertSame(200, $answer->get_status());
        self::assertSame(88, $answer->get_data()['data']['items'][0]['id'] ?? null);
        self::assertSame([self::OPEN], $GLOBALS['__bcc_gallery']['reads']);
        self::assertStringStartsWith('public,', $answer->get_headers()['Cache-Control'] ?? '');
    }

    #[DataProvider('forms')]
    public function testTheAnswerIsTheSameForEveryViewer(string $prefix): void
    {
        $viewers = [
            'signed out'     => ['viewer_id' => 0, 'is_admin' => false],
            'the page owner' => ['viewer_id' => self::OWNER, 'is_admin' => false],
            'an admin'       => ['viewer_id' => 1, 'is_admin' => true],
        ];
        foreach ($viewers as $who => $fixture) {
            $GLOBALS['__bcc_profile_access'] = $fixture;

            self::assertSame(404, $this->get($prefix . self::SECRET)->get_status(), "$who, secret page");
            self::assertSame(200, $this->get($prefix . self::OPEN)->get_status(), "$who, public page");
        }
    }

    #[DataProvider('forms')]
    public function testAnUnreadableSettingAnswersAsAMissingPage(string $prefix): void
    {
        $GLOBALS['__bcc_spl']['fail_single'] = true;

        self::assertSame(404, $this->get($prefix . self::OPEN)->get_status());
    }

    private function get(string $address): \WP_REST_Response
    {
        return (new CreatorGalleryEndpoint())->handle(new \WP_REST_Request(['slug' => $address]));
    }
}
