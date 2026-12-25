<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Core\REST\HallsEndpoint;
use BCC\Trust\Core\Services\AdminHallsService;
use BCC\Trust\Core\Services\HallsService;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A Halls list that could not be read says so. The real endpoint, HallsService
 * and AdminHallsService run on doubles of bcc-core's two Halls reads.
 */
#[CoversClass(HallsEndpoint::class)]
#[CoversClass(HallsService::class)]
#[CoversClass(AdminHallsService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class HallsListReadFailureTest extends TestCase
{
    private HallsService $service;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/halls-cache-stubs.php';
        require_once __DIR__ . '/../Stubs/halls-list-read-stubs.php';
        $this->service = (new \ReflectionClass(HallsService::class))->newInstanceWithoutConstructor();

        $GLOBALS['__bcc_halls_cache'] = ['viewer_id' => 0, 'calls' => [], 'service' => $this->service];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_halls_cache']);
        parent::tearDown();
    }

    /** @return array<string, array{list<object>|null, int|null, int}> rows, total, viewer */
    public static function failedReads(): array
    {
        $row = (object) ['id' => '5', 'post_name' => 'a', 'post_title' => 'A', 'member_count' => '1'];

        return [
            'the rows, signed out'  => [null, 3, 0],
            'the rows, signed in'   => [null, 3, 77],
            'the total, signed out' => [[$row], null, 0],
            'the total, signed in'  => [[$row], null, 77],
            'an empty page whose total failed' => [[], null, 0],
        ];
    }

    /**
     * ⭐ Never an empty directory, and never kept by a cache: the signed-out
     * success is `public, max-age=300`.
     *
     * @param list<object>|null $rows
     */
    #[DataProvider('failedReads')]
    public function testAFailedReadIsA503NoCacheKeeps(?array $rows, ?int $total, int $viewerId): void
    {
        PeepSoGroupRepository::$rows  = $rows;
        PeepSoGroupRepository::$total = $total;
        $GLOBALS['__bcc_halls_cache']['viewer_id'] = $viewerId;

        $response = (new HallsEndpoint())->handle(new \WP_REST_Request(['page' => 1, 'page_size' => 10]));

        self::assertSame(503, $response->get_status());
        self::assertSame('bcc_unavailable', $response->get_data()['error']['code']);
        self::assertSame('Halls are temporarily unavailable. Please try again.', $response->get_data()['error']['message']);
        self::assertSame('private, no-store', $response->get_headers()['Cache-Control'] ?? null);
    }

    /** @param list<object>|null $rows */
    #[DataProvider('failedReads')]
    public function testTheAdminListIsUnavailableToo(?array $rows, ?int $total): void
    {
        PeepSoGroupRepository::$rows  = $rows;
        PeepSoGroupRepository::$total = $total;

        self::assertSame(
            ['error' => 'bcc_unavailable', 'message' => "The Halls couldn't be read just now."],
            (new AdminHallsService())->list(1, 20, null, null, '')
        );
    }

    /** Control: a list that is empty because there are no Halls stays a 200. */
    public function testAnEmptyListThatWasReadIsStillAnEmptyList(): void
    {
        $response = (new HallsEndpoint())->handle(new \WP_REST_Request(['page' => 1, 'page_size' => 10]));

        self::assertSame(200, $response->get_status());
        self::assertSame(
            ['items' => [], 'pagination' => ['page' => 1, 'page_size' => 10, 'total' => 0, 'total_pages' => 0]],
            $response->get_data()['data']
        );
        self::assertSame('public, max-age=300', $response->get_headers()['Cache-Control'] ?? null);
        self::assertSame([], (new AdminHallsService())->list(1, 20, null, null, '')['items']);
    }

    /** Control: a chain slug nobody has is an empty page, and asks nothing. */
    public function testAnUnknownChainIsAnEmptyPageNotAFailure(): void
    {
        PeepSoGroupRepository::$rows = null;

        $found = $this->service->hallRows(1, 10, 'no-such-chain');

        self::assertSame([], $found['rows'] ?? null);
        self::assertSame([], PeepSoGroupRepository::$calls);
    }

    /** ⭐ A chain that could not be looked up is not "no such chain". */
    public function testAChainLookupThatFailedIsA503NoCacheKeeps(): void
    {
        ChainRepository::$chain = 'fails';

        $response = (new HallsEndpoint())->handle(new \WP_REST_Request(['page' => 1, 'page_size' => 10, 'chain' => 'cosmos']));

        self::assertSame(503, $response->get_status());
        self::assertSame('bcc_unavailable', $response->get_data()['error']['code']);
        self::assertSame('private, no-store', $response->get_headers()['Cache-Control'] ?? null);
        self::assertSame(
            ['error' => 'bcc_unavailable', 'message' => "The Halls couldn't be read just now."],
            (new AdminHallsService())->list(1, 20, null, 'cosmos', '')
        );
        self::assertSame([], PeepSoGroupRepository::$calls, 'no Halls are read without the filter');
    }

    /** The strict read found the chain the first one missed: filter by it. */
    public function testAChainTheStrictReadFindsIsUsed(): void
    {
        ChainRepository::$chain = 'recovers';

        self::assertNotNull($this->service->hallRows(1, 10, 'cosmos'));
        self::assertSame([7, 7], array_map(static fn (array $c): mixed => $c[1][0], PeepSoGroupRepository::$calls));
    }

    /** ⭐ The Halls were read, their names were not: unavailable, never a shorter list. */
    public function testTheAdminListIsUnavailableWhenOnlyTheNamesFail(): void
    {
        PeepSoGroupRepository::$rows  = [(object) ['id' => '5', 'post_name' => 'a', 'post_title' => 'A', 'member_count' => '1']];
        PeepSoGroupRepository::$total = 1;
        PeepSoGroupRepository::$names = null;

        self::assertSame(
            ['error' => 'bcc_unavailable', 'message' => "The Halls couldn't be read just now."],
            (new AdminHallsService())->list(1, 20, null, null, '')
        );
        self::assertSame(['list', 'count', 'names'], array_column(PeepSoGroupRepository::$calls, 0));
    }

    public function testBothReadsTakeTheSameFiltersAndTheirAnswersArePassedOn(): void
    {
        $row = (object) ['id' => '5', 'post_name' => 'a', 'post_title' => 'A', 'member_count' => '1'];
        PeepSoGroupRepository::$rows  = [$row];
        PeepSoGroupRepository::$total = 21;

        self::assertSame(
            ['rows' => [$row], 'pagination' => ['page' => 3, 'page_size' => 10, 'total' => 21, 'total_pages' => 3]],
            $this->service->hallRows(3, 10, 'cosmos', 'atom', 'chain')
        );
        self::assertSame(
            [['list', [7, 20, 10, 'atom', 'chain', false]], ['count', [7, 'atom', 'chain', false]]],
            PeepSoGroupRepository::$calls
        );
    }

    /** Secret Halls are asked for by the administrators' list, and by no other. */
    public function testOnlyTheAdminListAsksForSecretHalls(): void
    {
        $asked = static fn (): array => array_map(static fn (array $call): mixed => end($call[1]), PeepSoGroupRepository::$calls);

        (new HallsEndpoint())->handle(new \WP_REST_Request(['page' => 1, 'page_size' => 10]));
        self::assertSame([false, false], $asked());

        PeepSoGroupRepository::$calls = [];
        (new AdminHallsService())->list(1, 20, null, null, '');
        self::assertSame([true, true], $asked());
    }

    public function testAFailedFirstReadAsksNothingMore(): void
    {
        PeepSoGroupRepository::$rows = null;

        self::assertNull($this->service->hallRows(1, 10, null));
        self::assertSame(['list'], array_column(PeepSoGroupRepository::$calls, 0));
    }
}
