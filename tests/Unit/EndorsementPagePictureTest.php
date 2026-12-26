<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\CardViewService;
use BCC\Trust\Core\Services\EndorsementService;
use BCC\Trust\Core\Services\MemberSelfPageService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * GET /users/:handle/endorsements: a page someone vouched for carries the
 * picture on the page's own card, never its owner's profile picture.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(EndorsementService::class)]
#[CoversClass(CardViewService::class)]
final class EndorsementPagePictureTest extends TestCase
{
    private const PAGE  = 10;
    private const OWNER = 70;

    private const UPLOAD = 'https://example.test/wp-content/uploads/upload.jpg';
    private const BRAND  = 'https://example.test/wp-content/uploads/brand.jpg';
    private const LOGO   = 'https://example.test/wp-content/uploads/logo.jpg';

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/vouch-list-stubs.php';
        $GLOBALS['__bcc_vl'] = [
            'meta'        => [self::PAGE => ['_bcc_page_type' => 'validator', '_thumbnail_id' => '901']],
            'thumbs'      => [self::PAGE => self::UPLOAD],
            'operators'   => [self::PAGE => self::OWNER],
            'brands'      => [self::OWNER => 902],
            'attachments' => [902 => self::BRAND],
            'logos'       => [self::PAGE => self::LOGO],
            'owners'      => [self::PAGE => self::OWNER],
            'calls'       => [],
        ];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_vl']);
    }

    /** @return iterable<string, array{0: list<string>, 1: string}> */
    public static function pictures(): iterable
    {
        yield 'its upload comes first'        => [[], self::UPLOAD];
        yield 'then the operator\'s branding' => [['thumbs'], self::BRAND];
        yield 'then the imported logo'        => [['thumbs', 'brands'], self::LOGO];
        yield 'then none'                     => [['thumbs', 'brands', 'logos'], ''];
    }

    /** @param list<string> $missing */
    #[DataProvider('pictures')]
    public function testAVouchedForPageShowsItsOwnPicture(array $missing, string $expected): void
    {
        foreach ($missing as $source) {
            $GLOBALS['__bcc_vl'][$source] = [];
        }

        $items = self::hydrate([self::PAGE]);

        self::assertSame([$expected], array_column($items, 'avatar_url'));
        self::assertStringNotContainsString('member-', (string) json_encode($items));
    }

    /** The claimant's branding is not shown on somebody else's page; it is on one without an author yet. */
    public function testABrandedPageThatIsSomebodyElsesShowsItsImportedLogo(): void
    {
        $GLOBALS['__bcc_vl']['thumbs']  = [];
        $GLOBALS['__bcc_vl']['authors'] = [self::PAGE => self::OWNER + 1];
        self::assertSame([self::LOGO], array_column(self::hydrate([self::PAGE]), 'avatar_url'));

        $GLOBALS['__bcc_vl']['authors'] = [self::PAGE => 0];
        self::assertSame([self::BRAND], array_column(self::hydrate([self::PAGE]), 'avatar_url'));
    }

    /** Only validator pages have an operator or an imported logo. */
    public function testAPageOfAnotherKindAsksForNeither(): void
    {
        $GLOBALS['__bcc_vl']['meta'][self::PAGE]['_bcc_page_type'] = '';
        $GLOBALS['__bcc_vl']['thumbs']                             = [];

        self::assertSame([''], array_column(self::hydrate([self::PAGE]), 'avatar_url'));
        self::assertSame(['prime', 'prime'], array_column($GLOBALS['__bcc_vl']['calls'], 0));
    }

    public function testAVouchedForMemberStillShowsTheirOwnPicture(): void
    {
        $items = self::hydrate([MemberSelfPageService::ID_BASE + 71, self::PAGE]);

        self::assertSame(['https://example.test/member-71.jpg', self::UPLOAD], array_column($items, 'avatar_url'));
        self::assertContains(['member pictures', [71]], $GLOBALS['__bcc_vl']['calls'], 'no owner is asked for');
    }

    public function testTheRestOfThePageRowIsUnchanged(): void
    {
        $item = self::hydrate([self::PAGE])[0];

        self::assertSame(
            [self::PAGE, 'https://example.test/pages/10', 61, 'trusted'],
            [$item['page_id'], $item['page_url'], $item['trust_score'], $item['tier']]
        );
    }

    public function testManyPagesCostNoMoreReadsThanOne(): void
    {
        self::hydrate([self::PAGE]);
        $one = array_column($GLOBALS['__bcc_vl']['calls'], 0);

        $pages = range(101, 150);
        foreach ($pages as $id) {
            $GLOBALS['__bcc_vl']['meta'][$id]      = ['_bcc_page_type' => 'validator', '_thumbnail_id' => (string) ($id + 1000)];
            $GLOBALS['__bcc_vl']['operators'][$id] = self::OWNER;
            $GLOBALS['__bcc_vl']['logos'][$id]     = self::LOGO;
        }
        $GLOBALS['__bcc_vl']['calls'] = [];
        $items                        = self::hydrate($pages);

        self::assertCount(50, $items);
        self::assertSame($one, array_column($GLOBALS['__bcc_vl']['calls'], 0));
        self::assertSame(['prime', 'logos', 'operators', 'brands', 'prime'], $one);
        self::assertSame([...range(1101, 1150), 902], $GLOBALS['__bcc_vl']['calls'][4][1], 'every picture, the shared one once');
    }

    /** @param list<int> $pageIds @return list<array<string, mixed>> */
    private static function hydrate(array $pageIds): array
    {
        $service = (new ReflectionClass(EndorsementService::class))->newInstanceWithoutConstructor();

        return $service->hydrateEndorsementItems(array_map(
            static fn (int $id): array => ['id' => $id, 'page_id' => $id, 'page_title' => 'Page ' . $id, 'weight' => 1.0],
            $pageIds
        ));
    }
}
