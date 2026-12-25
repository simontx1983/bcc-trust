<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\REST\CardsSearchEndpoint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * `GET /cards/search?group=name`: one page suggestion per name, with that
 * name's pages inside. The real handler over the model of bcc-search in
 * cards-search-page-kind-stubs.php.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(CardsSearchEndpoint::class)]
final class CardsSearchNameGroupTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__bcc_cspk'] = [
            'calls'      => [],
            'gone'       => [],
            'verified'   => [11],
            'claimReads' => [],
            'pages'      => [
                11 => ['name' => 'Acme', 'type' => 'validator', 'category' => null, 'chain' => 'Cosmos Hub'],
                12 => ['name' => 'ACME', 'type' => 'validator', 'category' => null, 'chain' => 'Osmosis'],
                13 => ['name' => 'Acme', 'type' => 'builder', 'category' => null],
                14 => ['name' => 'Acme Tools', 'type' => 'builder', 'category' => null],
            ],
        ];
        require_once __DIR__ . '/../Stubs/cards-search-page-kind-stubs.php';
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_cspk']);
        parent::tearDown();
    }

    public function testAGroupSaysHowManyAndClaimsNothingElse(): void
    {
        [$group, $single] = $this->items(['q' => 'acme', 'group' => 'name']);

        self::assertSame(['card_kind', 'name', 'page_count', 'page_count_is_minimum', 'pages'], array_keys($group));
        self::assertSame(['name_group', 'Acme', 3, false], array_slice(array_values($group), 0, 4));
        self::assertSame(['project', 14], [$single['card_kind'], $single['id']]);
    }

    public function testEachPageInsideIsItsOwnSuggestion(): void
    {
        [$group] = $this->items(['q' => 'acme', 'group' => 'name']);
        $flat    = $this->items(['q' => 'acme']);

        self::assertSame(array_slice($flat, 0, 3), $group['pages'], 'the same rows as without grouping');
        self::assertSame([true, false, false], array_column($group['pages'], 'is_claim_verified'));
        self::assertSame(['Cosmos Hub', 'Osmosis', null], array_column($group['pages'], 'chain_name'));
        self::assertSame(['/v/page-11', '/v/page-12', '/p/page-13'], array_column($group['pages'], 'href'));
    }

    public function testTheClaimsOfAllPagesAreReadOnce(): void
    {
        $this->items(['q' => 'acme', 'group' => 'name']);

        self::assertSame([[11, 12, 13, 14]], $GLOBALS['__bcc_cspk']['claimReads']);
    }

    public function testBccSearchIsAskedForGroupsOnlyWhenTheCallerAsked(): void
    {
        $this->items(['q' => 'acme', 'kind' => 'validator', 'group' => 'name']);
        $this->items(['q' => 'acme', 'kind' => 'validator']);

        $calls = $GLOBALS['__bcc_cspk']['calls'];
        self::assertSame(['q' => 'acme', 'kind' => 'validator', 'group' => 'name'], $calls[0][1]);
        self::assertSame(['q' => 'acme', 'kind' => 'validator'], $calls[1][1]);
    }

    public function testAPageGoneSinceTheSearchIsNotCounted(): void
    {
        $GLOBALS['__bcc_cspk']['gone']  = [11];
        $GLOBALS['__bcc_cspk']['found'] = ['acme' => 40];

        [$group] = $this->items(['q' => 'acme', 'group' => 'name']);

        self::assertSame(39, $group['page_count']);
        self::assertTrue($group['page_count_is_minimum']);
        self::assertSame('ACME', $group['name'], "the first page's spelling");
        self::assertSame([12, 13], array_column($group['pages'], 'id'));
    }

    public function testANameWithOnePageLeftIsThatPagesOwnSuggestion(): void
    {
        $GLOBALS['__bcc_cspk']['gone'] = [11, 13];
        self::assertSame([12, 14], array_column($this->items(['q' => 'acme', 'group' => 'name']), 'id'));

        $GLOBALS['__bcc_cspk']['gone'] = [11, 12, 13];
        self::assertSame([14], array_column($this->items(['q' => 'acme', 'group' => 'name']), 'id'));
    }

    public function testAGroupIsOnePlaceInTheAllocation(): void
    {
        $GLOBALS['__bcc_cspk']['pages'] = [];
        foreach (range(1, 12) as $n) {
            $GLOBALS['__bcc_cspk']['pages'][$n * 10]     = ['name' => "Acme $n", 'type' => 'builder', 'category' => null];
            $GLOBALS['__bcc_cspk']['pages'][$n * 10 + 1] = ['name' => "Acme $n", 'type' => 'builder', 'category' => null];
        }

        $items = $this->items(['q' => 'acme', 'group' => 'name']);

        self::assertCount(12, $items);
        self::assertSame(array_fill(0, 12, 2), array_column($items, 'page_count'));
    }

    public function testAnyOtherGroupIsABadRequest(): void
    {
        $res = $this->ask(['q' => 'acme', 'group' => 'chain']);

        self::assertSame(400, $res->get_status());
        self::assertSame([], $GLOBALS['__bcc_cspk']['calls']);
    }

    /** @param array<string, string> $params */
    private function ask(array $params): \WP_REST_Response
    {
        $request = new \WP_REST_Request('GET', '/bcc/v1/cards/search');
        foreach ($params as $key => $value) {
            $request->set_param($key, $value);
        }

        return (new CardsSearchEndpoint())->handle($request);
    }

    /**
     * @param array<string, string> $params
     * @return list<array<string, mixed>>
     */
    private function items(array $params): array
    {
        $res = $this->ask($params);
        self::assertSame(200, $res->get_status());

        return $res->get_data()['data']['items'];
    }
}
