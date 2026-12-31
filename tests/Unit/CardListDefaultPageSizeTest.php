<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\REST\CardReviewsEndpoint;
use BCC\Trust\Core\REST\CardWatchersEndpoint;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The page size a card's lists use when the caller sends none.
 *
 * The contract gives each list a default. A missing parameter reads as 0,
 * and the services raise anything below 1 to 1, so the endpoint must put the
 * documented default in first. The numbers below are the contract's, written
 * out on purpose: a changed constant has to fail here.
 *
 * The real handler and the real service run for a page that does not exist,
 * whose empty answer still reports the page size that was used.
 */
#[CoversClass(CardReviewsEndpoint::class)]
#[CoversClass(CardWatchersEndpoint::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CardListDefaultPageSizeTest extends TestCase
{
    private const MISSING_PAGE = 4242;

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__) . '/Stubs/secret-page-card-stubs.php';
        require_once CoreSibling::require('src/Repositories/ProbesReads.php');
        require_once CoreSibling::require('src/Repositories/PeepSoPagePrivacy.php');

        $GLOBALS['__bcc_spc'] = ['posts' => [], 'meta' => [], 'meta_reads' => [], 'admin' => false, 'viewer' => 0];
        $GLOBALS['wpdb']      = new \BccSecretPageCardFakeWpdb();
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb'], $GLOBALS['__bcc_spc']);
        parent::tearDown();
    }

    /** @return iterable<string, array{0: array<string, int>, 1: int}> */
    public static function reviewPageSizes(): iterable
    {
        yield 'none sent'         => [[], 20];
        yield 'zero'              => [['per_page' => 0], 20];
        yield 'one'               => [['per_page' => 1], 1];
        yield 'the size sent'     => [['per_page' => 10], 10];
        yield 'above the maximum' => [['per_page' => 500], 50];
    }

    /** @param array<string, int> $sent */
    #[DataProvider('reviewPageSizes')]
    public function testReviews(array $sent, int $expected): void
    {
        $response = (new CardReviewsEndpoint())->list(new \WP_REST_Request(
            ['target_kind' => 'project_card', 'target_id' => self::MISSING_PAGE] + $sent
        ));

        self::assertSame(200, $response->get_status());
        self::assertSame(
            ['page' => 1, 'per_page' => $expected, 'total' => 0, 'total_pages' => 0],
            $response->get_data()['data']['pagination'] ?? null
        );
    }

    /** @return iterable<string, array{0: array<string, int>, 1: int}> */
    public static function watcherLimits(): iterable
    {
        yield 'none sent'         => [[], 24];
        yield 'zero'              => [['limit' => 0], 24];
        yield 'one'               => [['limit' => 1], 1];
        yield 'the size sent'     => [['limit' => 10], 10];
        yield 'above the maximum' => [['limit' => 500], 100];
    }

    /** @param array<string, int> $sent */
    #[DataProvider('watcherLimits')]
    public function testWatchers(array $sent, int $expected): void
    {
        $response = (new CardWatchersEndpoint())->list(new \WP_REST_Request(
            ['target_kind' => 'project_card', 'target_id' => self::MISSING_PAGE] + $sent
        ));

        self::assertSame(200, $response->get_status());
        self::assertSame(
            ['offset' => 0, 'limit' => $expected, 'total' => 0, 'has_more' => false],
            $response->get_data()['data']['pagination'] ?? null
        );
    }
}
